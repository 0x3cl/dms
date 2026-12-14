<?php

namespace App\Services\Backups;

use App\Services\Files\FilePathFactory;
use App\Services\Files\FileStorage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The archive folder itself: what may live in it, where the next archive goes,
 * and what is already there.
 *
 * Deliberately separate from the two creators. {@see DatabaseBackupService}
 * writes the dumps and {@see FileBackupService} writes the storage archives, but
 * neither owns the tree they share and neither should list files it did not
 * create — the same cut {@see FilePathFactory} makes between
 * deciding a path and writing to it.
 *
 * ## Its own disk, and not the documents disk
 *
 * `files:purge --disk` walks the documents disk and deletes every byte no row
 * points at. An archive is exactly that byte, so a dump stored there would be
 * swept away by a command whose whole job is to be safe. The `local` disk is no
 * better: it is rooted at `storage_path('app')`, which *contains* both upload
 * trees, so an archive written there would end up inside the next storage
 * archive.
 *
 * A disk of its own settles both, and settles a third thing structurally: the
 * storage archive cannot contain the archive folder, so there is no deny list to
 * keep in step with anything.
 *
 * ## Two rules, borrowed from FilePathFactory
 *
 * **Derive on write, read from the column.** This class decides where the next
 * archive goes; `backup_runs.path` is the authority at read time.
 *
 * **Nothing a user supplied ever reaches a path.** Every component is generated
 * here — a type from a closed list, a target from a closed list, and a
 * timestamp. There is no input to sanitise because there is no input, which is
 * what makes {@see PATH_PATTERN} a sufficient check on the way back in rather
 * than one filter among several.
 *
 * Everything goes through {@see disk()} rather than `storage_path()`, so
 * `Storage::fake(BackupArchive::DISK)` intercepts it in tests. That is not
 * tidiness: this application has already paid for the alternative once, in 713
 * real archives left behind in developers' `storage/` by a service that called
 * `storage_path()` directly.
 */
class BackupArchive
{
    /**
     * Where archives live.
     *
     * A class constant rather than a string spread around, matching
     * {@see FileStorage::DISK}.
     */
    public const DISK = 'backups';

    /** Whether a run was asked for by a person or by the schedule. */
    public const TYPES = ['manual', 'auto'];

    /** What a run archives. One archive, and one run, per target. */
    public const TARGETS = ['database', 'files'];

    /**
     * Every path this module will serve.
     *
     * Anchored, fully specified, and with no optional groups: there are no
     * legacy archives here to keep listable, and an optional group in a pattern
     * that doubles as a traversal check is surface bought for nothing.
     *
     * The `backup/` prefix PROCMIS carries is absent because the disk *is* the
     * archive root; repeating it in every path is the duplication
     * `FilePathFactory` exists to argue against.
     */
    public const PATH_PATTERN = '#^(manual|auto)/\d{4}-\d{2}-\d{2}/\d{4}-\d{2}-\d{2}_\d{6}_(manual|auto)(?:\.sql\.gz|_files\.zip)$#';

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * The one place an archive's path is built, so the two creators cannot
     * drift apart.
     */
    public function pathFor(string $type, string $target, ?string $at = null): string
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new RuntimeException("Unknown backup type [{$type}].");
        }

        if (! in_array($target, self::TARGETS, true)) {
            throw new RuntimeException("Unknown backup target [{$target}].");
        }

        $now = $at ?? now()->format('Y-m-d_His');
        $date = substr($now, 0, 10);
        $suffix = $target === 'files' ? '_files.zip' : '.sql.gz';

        return "{$type}/{$date}/{$now}_{$type}{$suffix}";
    }

    /**
     * The moment an archive's own name says it was taken.
     *
     * Null for anything this module did not generate, which `list()` has
     * already excluded — so a null here is a name that passed the pattern and
     * then failed to parse, and the caller treats that as "do not touch it"
     * rather than as "treat it as ancient".
     */
    public static function takenAt(string $filename): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})_(\d{2})(\d{2})(\d{2})_/', $filename, $matches) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse("{$matches[1]} {$matches[2]}:{$matches[3]}:{$matches[4]}");
        } catch (Throwable) {
            return null;
        }
    }

    /** Whether a stored filename holds a dump or a storage archive. */
    public function targetOf(string $filename): string
    {
        return str_ends_with($filename, '_files.zip') ? 'files' : 'database';
    }

    /** Whether a path is one this module would have written. */
    public function recognises(string $path): bool
    {
        return preg_match(self::PATH_PATTERN, $path) === 1;
    }

    /**
     * Every archive on the disk, newest first.
     *
     * Tolerates a missing directory and returns an empty list, because the
     * Backups page has to render on an install where no backup has ever been
     * taken — which is every install, on the day this ships.
     *
     * `size()` and `lastModified()` are only ever called for paths `allFiles()`
     * has just returned, so neither can throw on a file that went away.
     *
     * @return list<array{type: string, target: string, date: string, filename: string, size: int, created_at: string}>
     */
    public function list(): array
    {
        $disk = $this->disk();

        return collect(self::TYPES)
            ->flatMap(fn (string $type): array => $disk->allFiles($type))
            ->filter(fn (string $path): bool => $this->recognises($path))
            ->map(function (string $path) use ($disk): array {
                [$type, $date, $filename] = explode('/', $path);

                return [
                    'type' => $type,
                    'target' => $this->targetOf($filename),
                    'date' => $date,
                    'filename' => $filename,
                    'size' => $disk->size($path),
                    /*
                     * The moment in the **name**, not the mtime, for the same
                     * reason the ordering below is by name: an mtime moves when
                     * a file is copied, synced or restored, and the name carries
                     * the moment the archive was actually taken. This is what
                     * `backups:prune` ages an archive by, so the retention
                     * window cannot be defeated by `cp -r`.
                     */
                    'taken_at' => self::takenAt($filename)?->toDateTimeString(),
                    'created_at' => date('Y-m-d H:i:s', $disk->lastModified($path)),
                ];
            })
            // By filename, not by mtime: the name carries the moment the archive
            // was asked for, which is what a reader is ordering by. An mtime
            // moves when a file is copied or restored from a backup of a backup.
            ->sortByDesc('filename')
            ->values()
            ->all();
    }

    /**
     * Make sure an archive's dated folder exists, returning the absolute path to
     * write to.
     *
     * Both creators call this **before** they start work, so a permissions
     * problem is reported as a permissions problem rather than discovered as a
     * failed dump halfway through.
     */
    public function prepare(string $path): string
    {
        $disk = $this->disk();

        if (! $disk->makeDirectory(dirname($path))) {
            throw new RuntimeException(self::unwritableMessage($path));
        }

        return $disk->path($path);
    }

    /**
     * Remove an archive, and the dated folder with it once it holds nothing.
     *
     * The empty-folder sweep matters because the listing's top level *is* the
     * set of date folders: one left behind empty reads as a date that holds a
     * backup until somebody opens it.
     */
    public function delete(string $path): bool
    {
        $disk = $this->disk();

        if (! $disk->delete($path)) {
            return false;
        }

        $folder = dirname($path);

        if ($disk->files($folder) === [] && $disk->directories($folder) === []) {
            $disk->deleteDirectory($folder);
        }

        return true;
    }

    public static function unwritableMessage(string $path): string
    {
        return 'Cannot create the backup file in '
            .Storage::disk(self::DISK)->path(dirname($path))
            .". Make sure the queue worker's user can write to storage/"
            .' (e.g. sudo chown -R www-data:www-data storage).';
    }
}
