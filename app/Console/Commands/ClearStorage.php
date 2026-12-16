<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\Files\FileStorage;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Empty the stores, for the state `db:wipe` leaves behind.
 *
 * **`db:wipe` drops tables and does not touch the filesystem**, which is
 * correct — Laravel has no idea the rows it dropped pointed at bytes. The
 * result is an empty database beside a full store: every uploaded file, every
 * superseded version, every thumbnail and every QR label, referenced by
 * nothing and reachable by nothing, because none of it was ever named after
 * anything a person typed. It is wasted space rather than an exposure, and
 * before this command the only way to reclaim it was a hand-written
 * `rm -rf` against paths somebody had to look up.
 *
 * **It is the other side of `files:purge --disk`'s refusal, not a second
 * version of it.** That sweep reads the reference set from `files`,
 * `file_versions` and `documents` and deletes nothing when the set comes
 * back empty, because an empty set means an unmigrated or wiped database far
 * more often than it means an empty store — and acting on it would erase
 * everything. That guard is right and is deliberately not relaxed. So the
 * two commands divide the work by which state they are for, and each refuses
 * the other's: `files:purge` reconciles a store against a database that has
 * rows, and this one empties a store whose database has none. A single
 * command spanning both would be one whose most destructive behaviour is
 * reached by its reference set happening to come back empty, which is
 * precisely the accident the guard exists to prevent.
 *
 * Which is why the check here is the inverse rather than an override: if any
 * row still points at storage, this refuses and names `files:purge` instead.
 * There is no flag to force past it. A store with live rows has exactly one
 * safe tool and it is not this one; a flag saying otherwise would be a way to
 * delete an office's documents by typing the wrong command twice.
 *
 * **Three stores, because user content lives in three places**, and leaving
 * one behind would make "cleared" false in a way nobody discovers until a
 * face or a photo resolves for an account that no longer exists:
 *
 * - the `documents` disk, **whole** — tracked bytes, versions, thumbnails
 *   and labels;
 * - the `public` disk, **whole** — uploaded profile photos, keyed on
 *   `users.profile_image`;
 * - the `local` disk's `avatars/` — the generated face cache, which is the one
 *   store here that is pure derived data: it is a rendering of a seed, so
 *   clearing it costs one fetch per face and never loses anything. It is
 *   included by default for that reason, and `--keep-avatars` is there for
 *   the case where the database survived and only the uploads are going.
 *
 * **The first two are swept whole rather than section by section, and that
 * is a correction rather than a widening.** They were named directories —
 * `FilePathFactory`'s `files/` and `tmp/`, the pre-reorganize `labels/`,
 * `profile-images/` — which quietly meant "every directory this version of
 * the application knows how to write". A real store holds more than that: a
 * deployment found mid-change had 211 directories of the **two-character hash
 * shard** the path scheme used before the dated layout, none of which any
 * constant here names, so a clear would have reported success and left the
 * entire old store on disk. A layout that has been superseded once will be
 * superseded again, and a sweep that has to be taught each new directory is
 * one that is wrong every time somebody forgets. These two disks have exactly
 * one purpose each and nothing else writes to them, so what is on them *is*
 * the store, whatever it is called.
 *
 * The root itself is left in place and only its contents go, because
 * `storage/app/public` is the target of the `storage:link` symlink —
 * removing the directory would break a link that `php artisan storage:link`
 * then has to be run again to repair, for no gain.
 *
 * **`local` is the exception and must stay a named directory.** That disk is
 * rooted at `storage/app`, which *contains* both of the others plus the
 * framework's own trees; sweeping it whole would take the private store, the
 * public store and anything else living there. Only `avatars/` is ours to
 * clear.
 *
 * **Backups are deliberately not in that list.** They are on their own disk
 * outside both upload roots, which is the whole reason they were put there —
 * a command that empties the store must not be able to take the copies of the
 * database with it. `backups:prune` is where an archive is removed, and it
 * refuses to remove the newest of each target.
 *
 * It reports and does nothing unless given `--apply`, which is the rule every
 * command that unlinks other people's bytes follows here, read from the safe
 * end: `files:reorganize` and `documents:repair-stamps` invert `--dry-run` the
 * same way. `ConfirmableTrait` asks again outside local, because the dry run
 * tells you what would go and the confirmation is the one that notices you are
 * pointed at production.
 */
class ClearStorage extends Command
{
    use ConfirmableTrait;

    protected $signature = 'storage:clear
        {--apply : Actually delete; without this it only reports}
        {--keep-avatars : Leave the generated face cache alone}
        {--force : Skip the confirmation outside local}';

    protected $description = 'Empty the file stores, for the state db:wipe leaves behind';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        /*
         * Counted before anything is listed, because a refusal here must not
         * be preceded by a report of what would have gone: that reads as a
         * plan this command is about to carry out.
         */
        if (($rows = $this->rowsPointingAtStorage()) > 0) {
            $this->error("Refusing: {$rows} row(s) still point at storage.");
            $this->line('  This command is for the state `db:wipe` leaves behind — an empty');
            $this->line('  database beside a full store. While there are rows, the safe tool is');
            $this->line('  `php artisan files:purge --disk --dry-run`, which reconciles the store');
            $this->line('  against them instead of emptying it.');

            return self::FAILURE;
        }

        $this->info($apply ? 'Clearing the stores.' : 'Clearing the stores (dry run).');

        /*
         * A null directory means the whole disk: everything under its root,
         * whatever it is called. See the class docblock for why the two
         * upload disks are swept that way and `local` is not.
         */
        $targets = [
            [FileStorage::DISK, null, 'tracked bytes, versions, thumbnails and labels'],
            ['public', null, 'uploaded profile photos'],
        ];

        if (! $this->option('keep-avatars')) {
            $targets[] = ['local', 'avatars', 'generated face cache'];
        }

        $files = 0;
        $bytes = 0;

        foreach ($targets as [$diskName, $directory, $what]) {
            $disk = Storage::disk($diskName);

            if ($directory !== null && ! $disk->directoryExists($directory)) {
                continue;
            }

            $found = $directory === null ? $disk->allFiles() : $disk->allFiles($directory);

            if ($found === []) {
                continue;
            }

            $size = 0;

            foreach ($found as $path) {
                // Guarded, because a file unlinked by something else between
                // the listing and this read is not a failure of the sweep.
                $size += rescue(fn () => $disk->size($path), 0, false);
            }

            $files += count($found);
            $bytes += $size;

            $this->line(sprintf(
                '  %s: %d file(s), %s — %s',
                $directory === null ? "{$diskName} (whole disk)" : "{$diskName}:{$directory}",
                count($found),
                $this->readable($size),
                $what,
            ));

            if ($apply) {
                if ($directory === null) {
                    /*
                     * The contents, not the root: see the docblock on the
                     * `storage:link` symlink. Directories first, so the
                     * file sweep after it has only loose entries left.
                     */
                    foreach ($disk->directories() as $child) {
                        $disk->deleteDirectory($child);
                    }

                    $disk->delete($disk->files());
                } else {
                    $disk->deleteDirectory($directory);
                }
            }
        }

        if ($files === 0) {
            $this->info('Nothing to clear.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->info(sprintf(
            '%s %d file(s), %s.',
            $apply ? 'Removed' : 'Would remove',
            $files,
            $this->readable($bytes),
        ));

        if (! $apply) {
            $this->line('Run again with --apply to remove them.');
        }

        return self::SUCCESS;
    }

    /**
     * How many rows still name something in the store.
     *
     * A dropped table counts as none rather than throwing, because that is the
     * ordinary state after `db:wipe` and the whole situation this command is
     * written for — `Schema::hasTable()` is asked first so the answer is "no
     * references" instead of an exception about a table that is meant to be
     * gone.
     */
    private function rowsPointingAtStorage(): int
    {
        $rows = 0;

        if (Schema::hasTable('files')) {
            $rows += File::withTrashed()->count();
        }

        if (Schema::hasTable('file_versions')) {
            $rows += FileVersion::count();
        }

        if (Schema::hasTable('documents')) {
            $rows += Document::withTrashed()->whereNotNull('qr_code_path')->count();
        }

        return $rows;
    }

    private function readable(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;
        $size = (float) $bytes;

        while ($size >= 1024 && $index < count($units) - 1) {
            $size /= 1024;
            $index++;
        }

        return round($size, $index === 0 ? 0 : 1).' '.$units[$index];
    }
}
