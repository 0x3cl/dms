<?php

namespace App\Services\Backups;

use App\Services\Files\ArchiveService;
use App\Services\Files\FilePathFactory;
use App\Services\Files\FileStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * The storage half of a backup: every uploaded byte the database points at, in
 * one zip beside the dumps.
 *
 * **The two archives are only useful together**, and that is the whole reason
 * this exists. A restored database with no storage tree is a register whose
 * every row opens a 404: the documents themselves, every superseded version,
 * every thumbnail, every QR label printed onto a folder somewhere in the
 * building. None of it is derivable from the rows that describe it.
 *
 * ## No deny list, and that is structural rather than tidy
 *
 * PROCMIS needs one, because its archives are written inside a disk it also
 * archives — so without naming its own folder, every run would swallow every
 * earlier run. Here the archives live on a disk of their own, rooted outside
 * both source trees, so an archive *cannot* appear in its own listing. That is
 * the same shape of argument {@see FilePathFactory} makes
 * about path traversal: there is nothing to filter, because there is nothing to
 * filter out.
 *
 * It also means a new upload directory is archived because it exists, rather
 * than because somebody remembered to add it to a list.
 *
 * ## Nothing here is reusable from ArchiveService, deliberately
 *
 * {@see ArchiveService} exists to make *extraction* safe: it
 * never calls `extractTo()` and regenerates every path, because a path inside an
 * archive is attacker-controlled. This writes paths we generated into entries we
 * name, which is the opposite problem — so the two share the `ZipArchive`
 * dependency and nothing else, and consolidating them would mean one class
 * holding two opposite assumptions about who chose the path.
 */
class FileBackupService implements BackupCreator
{
    /**
     * The disks holding uploads, mapped to the prefix they take inside the
     * archive. **The prefix is the restore target**, which is what the manifest
     * spells out: `documents/` unpacks to storage/app/private/documents and
     * `public/` to storage/app/public.
     *
     * @var array<string, string>
     */
    public const SOURCES = [
        FileStorage::DISK => 'documents',
        'public' => 'public',
    ];

    public function __construct(private readonly BackupArchive $archive) {}

    /**
     * Zip every uploaded file into `{type}/{Y-m-d}/{Y-m-d_His}_{type}_files.zip`.
     *
     * `$onProgress` receives an estimated 0–99: bytes handed to the archive
     * against bytes to be archived. An estimate for a specific reason —
     * `ZipArchive` writes nothing until `close()`, so the last step does the
     * real work and the percentage sits near its cap while it runs.
     *
     * @param  (callable(int): void)|null  $onProgress
     */
    public function create(string $type, ?callable $onProgress = null): string
    {
        $path = $this->archive->pathFor($type, 'files');

        /*
         * One retry, because `close()` is destructive. A source file deleted
         * while the run is in flight makes the whole archive fail and leaves
         * nothing behind; re-enumerating simply drops the file that went away,
         * which is the right answer — it is not there to back up any more.
         *
         * Capped at one so a genuinely unreadable file still fails loudly rather
         * than looping. Two attempts is the difference between tolerating a
         * race and hiding a fault.
         */
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->writeArchive($path, $onProgress);
            } catch (RuntimeException $exception) {
                if ($attempt > 1) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  (callable(int): void)|null  $onProgress
     */
    private function writeArchive(string $path, ?callable $onProgress): string
    {
        $disk = $this->archive->disk();

        // Enumerated in full before the output file is opened.
        $sources = $this->sources();
        $totalBytes = array_sum(array_column($sources, 'size'));

        $absolute = $this->archive->prepare($path);
        $zip = new ZipArchive;

        if ($zip->open($absolute, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException(BackupArchive::unwritableMessage($path));
        }

        $zip->addFromString('manifest.json', $this->manifest($sources, $totalBytes));

        $addedBytes = 0;
        $reportedProgress = -1;

        foreach ($sources as $source) {
            /*
             * A file deleted between the listing above and this line is no
             * longer there to back up, so it is skipped rather than failing the
             * run. Silenced for the same reason as `close()` below: Laravel's
             * error handler would promote the warning to an exception.
             */
            @$zip->addFile($source['absolute'], $source['entry']);

            $addedBytes += $source['size'];
            $progress = $totalBytes > 0 ? min(99, intdiv($addedBytes * 100, $totalBytes)) : 0;

            if ($onProgress !== null && $progress !== $reportedProgress) {
                $reportedProgress = $progress;
                $onProgress($progress);
            }
        }

        /*
         * Every byte of content I/O happens here, and a failure leaves nothing
         * behind rather than a truncated file.
         *
         * The warning `close()` raises on its way out is silenced deliberately:
         * Laravel's error handler would promote it to an exception that escapes
         * the retry above and skips the cleanup below, so the **return value**
         * is what decides. This is the trap worth remembering about ZipArchive —
         * a failed close destroys the archive it was writing, so there is no
         * second chance to inspect it.
         */
        if (! @$zip->close()) {
            $status = $zip->getStatusString();
            $disk->delete($path);

            throw new RuntimeException('File backup failed: '.$status);
        }

        return $path;
    }

    /**
     * Every file to archive, read **through the disks** rather than through
     * `storage_path()`, so a faked disk redirects the sources too and a test
     * never walks a developer's real storage.
     *
     * @return list<array{absolute: string, entry: string, size: int}>
     */
    private function sources(): array
    {
        $files = [];

        foreach (self::SOURCES as $name => $prefix) {
            $disk = Storage::disk($name);

            foreach ($disk->allFiles() as $relative) {
                $files[] = [
                    'absolute' => $disk->path($relative),
                    'entry' => "{$prefix}/{$relative}",
                    'size' => $disk->size($relative),
                ];
            }
        }

        return $files;
    }

    /**
     * What the archive holds and — just as importantly — where each part of it
     * goes back to, so whoever restores it at two in the morning is not
     * guessing.
     *
     * This is the module's whole answer to "there is no restore button": the
     * instructions travel inside the archive, where they cannot be separated
     * from it.
     *
     * @param  list<array{absolute: string, entry: string, size: int}>  $sources
     */
    private function manifest(array $sources, int $totalBytes): string
    {
        $counts = [];

        foreach (self::SOURCES as $prefix) {
            $counts[$prefix] = count(array_filter(
                $sources,
                fn (array $source): bool => str_starts_with($source['entry'], $prefix.'/'),
            ));
        }

        return (string) json_encode([
            'application' => config('app.name'),
            'generated_at' => now()->toIso8601String(),
            'files' => $counts,
            'bytes' => $totalBytes,
            'restore' => [
                'documents/ -> storage/app/private/documents',
                'public/ -> storage/app/public',
                'then run: php artisan storage:link',
                'this archive is only half a backup — restore the matching .sql.gz dump too',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
