<?php

namespace App\Services\Backups;

use App\Models\GoogleDriveSetting;
use Google\Service\Drive\DriveFile;
use Google\Service\Drive\Resource\Files;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Masbug\Flysystem\GoogleDriveAdapter;
use RuntimeException;
use Throwable;

/**
 * Copies an archive the creators already wrote to the Google Drive mirror.
 *
 * The local archive stays the source of truth; this is a second copy of it and
 * nothing more. It reuses the path BackupArchive::pathFor() built, so the Drive
 * tree and the local tree cannot drift apart.
 */
class GoogleDriveBackupMirror
{
    /**
     * Where the connection test writes its probe.
     *
     * Deliberately fails BackupArchive::PATH_PATTERN, so neither list() nor
     * download() can ever serve it — a probe file that showed up as an archive
     * would be a zero-byte backup on the page.
     */
    public const PROBE = '.doctrack-drive-check';

    /** How many times a just-written file's metadata is asked for. */
    private const VERIFY_ATTEMPTS = 3;

    private const VERIFY_BACKOFF_MICROSECONDS = 2_000_000;

    public function __construct(
        private readonly GoogleDriveFolderResolver $folders,
        private readonly GoogleDriveFilesystemFactory $factory,
    ) {}

    /**
     * The id-addressed view of Drive, built once per instance because every
     * build costs an OAuth round trip and one folder sync uploads many files.
     */
    private ?Filesystem $byFolderId = null;

    private ?Files $driveFiles = null;

    /**
     * Stream one already-written archive to Drive and return its file id.
     *
     * @param  string  $path  The archive's path on the backups disk, reused verbatim.
     */
    public function upload(string $path): string
    {
        $local = Storage::disk(BackupArchive::DISK);

        if (! $local->exists($path)) {
            throw new RuntimeException('The local archive is no longer on the server, so there is nothing to copy.');
        }

        [$drive, $remote, $folderId] = $this->writeTarget($path);

        $this->clearExisting($drive, $remote, $folderId);

        $stream = $local->readStream($path);

        try {
            $drive->writeStream($remote, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        /*
         * Drive has no atomic write, so a worker killed mid-stream leaves a
         * short file at the mirror path that looks fine in the Drive UI. Size
         * is the only check available: a mismatch is deleted and reported
         * rather than kept.
         */
        $expected = $local->size($path);
        $actual = $this->uploadedSize($drive, $remote, $folderId);

        if ($actual !== $expected) {
            $drive->delete($remote);

            throw new RuntimeException("The copy on Google Drive is incomplete ({$actual} of {$expected} bytes), so it was removed.");
        }

        return $this->fileId($drive, $remote);
    }

    /**
     * Remove whatever the folder already holds under this name.
     *
     * Deleted **by id**, because the point is a folder that may hold the name
     * more than once: the adapter addresses a file by name and cannot say
     * which of two it means. This is also what repairs a folder an earlier
     * blind retry duplicated into.
     */
    private function clearExisting(Filesystem $drive, string $remote, ?string $folderId): void
    {
        try {
            if ($folderId === null) {
                if ($drive->exists($remote)) {
                    $drive->delete($remote);
                }

                return;
            }

            foreach ($this->copiesIn($folderId, basename($remote)) as $copy) {
                $this->driveFiles()->delete($copy->getId());
            }
        } catch (Throwable) {
            // Nothing to clear, which is what we wanted anyway.
        }
    }

    /**
     * Every non-trashed file of this name in the folder, oldest first.
     *
     * @return list<DriveFile>
     */
    private function copiesIn(string $folderId, string $name): array
    {
        return array_values($this->driveFiles()->listFiles([
            'q' => sprintf("name = '%s' and '%s' in parents and trashed = false", str_replace(['\\', "'"], ['\\\\', "\\'"], $name), $folderId),
            'fields' => 'files(id,name,size,createdTime)',
            'orderBy' => 'createdTime',
            'pageSize' => 20,
            'spaces' => 'drive',
        ])->getFiles());
    }

    private function driveFiles(): Files
    {
        return $this->driveFiles ??= $this->factory->driveService(GoogleDriveSetting::query()->first() ?? new GoogleDriveSetting)->files;
    }

    /**
     * The size Drive reports for something written a moment ago.
     *
     * Drive does not promise a file is readable the instant its upload
     * returns, and a metadata read that raised here used to escape as a failed
     * copy — which the job then retried, uploading the whole archive a second
     * time into the same folder and leaving two files with one name. The write
     * already succeeded by this point, so a lookup that is merely early is
     * worth waiting out rather than reporting.
     */
    private function uploadedSize(Filesystem $drive, string $remote, ?string $folderId): int
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $folderId === null ? $drive->size($remote) : $this->writtenSize($folderId, basename($remote));
            } catch (Throwable $exception) {
                if ($attempt >= self::VERIFY_ATTEMPTS) {
                    throw $exception;
                }

                usleep(self::VERIFY_BACKOFF_MICROSECONDS);
            }
        }
    }

    /**
     * The size of the single copy the write just left behind.
     *
     * More than one means something wrote the same name concurrently; the
     * newest is the one this job produced, so the rest are removed rather than
     * left for the next run to trip over.
     */
    private function writtenSize(string $folderId, string $name): int
    {
        $copies = $this->copiesIn($folderId, $name);

        if ($copies === []) {
            throw new RuntimeException('Google Drive has not listed the uploaded archive yet.');
        }

        $newest = array_pop($copies);

        foreach ($copies as $stale) {
            $this->driveFiles()->delete($stale->getId());
        }

        return (int) $newest->getSize();
    }

    /**
     * Where a write goes: the folder resolved (and created if need be) by
     * GoogleDriveFolderResolver, addressed by its id.
     *
     * Handing the adapter a display path instead is what produced duplicate
     * dated folders — it re-resolves the path itself, and treats a lookup that
     * missed as permission to create the folder again. A faked disk keeps the
     * display path, since it is an ordinary local filesystem with no Drive
     * behind it and no ids to address.
     *
     * @return array{0: Filesystem, 1: string, 2: string|null}
     */
    private function writeTarget(string $path): array
    {
        $drive = Storage::disk('google');
        $remote = $this->remotePath($path);

        if (! $this->isDriveAdapter($drive)) {
            return [$drive, $remote, null];
        }

        $directory = trim(dirname($remote), '.');
        $folderId = $directory === '' ? GoogleDriveFolderResolver::ROOT : $this->folders->ensure($directory);

        return [$this->byFolderId(), $folderId.'/'.basename($remote), $folderId];
    }

    private function byFolderId(): Filesystem
    {
        return $this->byFolderId ??= $this->factory->makeForFolderIds();
    }

    /**
     * Whether Drive already holds this archive, intact.
     *
     * Size is the same evidence upload() verifies with — Drive has no
     * checksum this adapter exposes, and a half-written object is the failure
     * worth catching. A Drive error is deliberately **not** swallowed: "the
     * listing failed" must never be read as "the copy is gone", or a transient
     * 503 would re-upload every archive or mark a good copy missing.
     */
    public function hasCopy(string $path): bool
    {
        $local = Storage::disk(BackupArchive::DISK);

        if (! $local->exists($path)) {
            return false;
        }

        $drive = Storage::disk('google');
        $remote = $this->remotePath($path);

        /*
         * The folder is checked before the file, because asking the adapter
         * about a path whose folders do not exist yet is not a quiet "no" —
         * it resolves display paths segment by segment and raises when a
         * segment is missing. On the first copy of a new day that would fail
         * the job rather than report an absent copy. idFor() answers without
         * creating anything and still lets a genuine Drive failure through.
         */
        if ($this->isDriveAdapter($drive)) {
            $directory = trim(dirname($remote), '.');
            $folderId = $directory === '' ? GoogleDriveFolderResolver::ROOT : $this->folders->idFor($directory);

            if ($folderId === null) {
                return false;
            }

            /*
             * Asked of Drive rather than of the adapter, which cannot resolve
             * a name that exists twice — and two files of one name is exactly
             * what an earlier blind retry left behind. **Exactly one** intact
             * copy counts as copied: a folder holding duplicates is something
             * to repair, so it reads as no copy and the upload below clears
             * them and writes one.
             */
            $copies = $this->copiesIn($folderId, basename($remote));

            return count($copies) === 1 && (int) $copies[0]->getSize() === $local->size($path);
        }

        return $drive->exists($remote) && $drive->size($remote) === $local->size($path);
    }

    /**
     * Write and remove a probe file, returning the folder it reached, so a bad
     * configuration is reported while the admin is still looking at the page.
     */
    public function test(): string
    {
        [$drive, $remote] = $this->writeTarget(self::PROBE);

        $drive->put($remote, 'DocTrack Google Drive connection test '.now()->toDateTimeString());
        $drive->delete($remote);

        return (GoogleDriveSetting::query()->first() ?? new GoogleDriveSetting)->folderOrDefault().'/';
    }

    /**
     * The same path, inside the account's backup folder — the one configured
     * on the Cloud Backup page, or the environment-derived default.
     */
    public function remotePath(string $path): string
    {
        $folder = (GoogleDriveSetting::query()->first() ?? new GoogleDriveSetting)->folderOrDefault();

        return $folder.'/'.$path;
    }

    /**
     * Whether this disk really is Google Drive.
     *
     * Storage::fake('google') swaps in a local filesystem, which has no Drive
     * behind it to call and cannot hold two folders of one name in the first
     * place — the same reasoning that lets
     * GoogleDriveFilesystemFactory::isConfigured() read the settings row
     * instead of resolving the disk.
     */
    private function isDriveAdapter(Filesystem $drive): bool
    {
        return $drive instanceof FilesystemAdapter && $drive->getAdapter() instanceof GoogleDriveAdapter;
    }

    /** Drive's own id for a path, recorded on the run for traceability. */
    private function fileId(Filesystem $drive, string $remote): string
    {
        try {
            $metadata = $drive->getMetadata($remote);

            return is_array($metadata) ? (string) ($metadata['extra_metadata']['id'] ?? $metadata['path'] ?? $remote) : $remote;
        } catch (Throwable) {
            return $remote;
        }
    }
}
