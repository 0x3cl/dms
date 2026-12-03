<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\Files\FilePathFactory;
use App\Services\Files\FileStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Move what is already on disk into the layout `FilePathFactory` describes.
 *
 * The path scheme changed from a two-character hash shard to
 * `{section}/{YYYY}/{MM}/`, for the reasons that class states. Because the
 * rule here has always been **derive on write, read from the column**, every
 * existing row went on working the moment the scheme changed — which is
 * exactly why this command has to exist: nothing would ever have forced the
 * old files to move, and a store half in each layout is worse than either.
 *
 * Three properties make it safe to run against a live deployment.
 *
 * **It is a dry run unless told otherwise.** The default prints what it would
 * move and touches nothing, because the first thing anybody wants from a
 * command that rewrites every path in the database is to see what it thinks
 * it is doing.
 *
 * **It copies, verifies, updates the column, and only then unlinks.** A move
 * that renames first and writes the column second leaves a row pointing at
 * nothing if the process dies between them. In this order the worst outcome
 * is a duplicate byte, which the orphan sweep collects.
 *
 * **It is idempotent.** A row already at its computed path is skipped, a row
 * whose bytes are missing is reported and left alone rather than having its
 * column rewritten to a path with nothing at it, and the whole thing can be
 * run again after an interruption.
 */
class ReorganizeStorage extends Command
{
    protected $signature = 'files:reorganize
        {--apply : Actually move the files; without this nothing is written}
        {--prune-empty : Remove directories left empty by the move}';

    protected $description = 'Move stored files and labels into the dated storage layout';

    private int $moved = 0;

    private int $skipped = 0;

    /** @var list<string> */
    private array $problems = [];

    public function handle(FilePathFactory $paths, FileStorage $storage): int
    {
        $apply = (bool) $this->option('apply');

        if (! $apply) {
            $this->warn('Dry run. Nothing will be written — add --apply to move anything.');
            $this->newLine();
        }

        $disk = Storage::disk(FileStorage::DISK);

        $this->components->info('Files');
        File::withTrashed()->with('versions')->chunkById(200, function ($files) use ($disk, $paths, $apply): void {
            foreach ($files as $file) {
                $this->relocate($disk, $file, (string) $file->storage_path, $paths->for($file), $apply,
                    fn (string $path) => $file->forceFill(['storage_path' => $path])->saveQuietly());

                if ($file->hasThumbnail()) {
                    // A thumbnail has no column: it is derived from the file
                    // both before and after, so moving it is a rename with
                    // nothing to write down.
                    $this->relocate($disk, $file, $this->legacyThumbnail($file->public_id, (int) ($file->version ?? 1)),
                        $paths->thumbnailFor($file), $apply, null);
                }
            }
        });

        FileVersion::query()->with('file')->chunkById(200, function ($versions) use ($disk, $paths, $apply): void {
            foreach ($versions as $version) {
                if ($version->file === null) {
                    continue;
                }

                $this->relocate($disk, $version->file, (string) $version->storage_path,
                    $paths->forVersion($version->file, (int) $version->version, (string) $version->extension),
                    $apply, fn (string $path) => $version->forceFill(['storage_path' => $path])->saveQuietly());
            }
        });

        /*
         * A label joins the bytes it labels, from wherever it happens to be
         * — the flat `qrcodes/` of the original scheme, or the `labels/`
         * section it spent one revision in. Whichever source exists is the
         * one that moves; `relocate()` treats a missing one as nothing to
         * do, which is also the normal case for a label nobody has asked
         * for yet, since they are drawn on demand.
         */
        $this->components->info('Labels');
        Document::withTrashed()->whereNotNull('qr_code_path')->with('file')
            ->chunkById(200, function ($documents) use ($disk, $paths, $apply): void {
                foreach ($documents as $document) {
                    foreach ($paths->legacyLabelsFor($document) as $legacy) {
                        $this->relocate($disk, $document, $legacy,
                            $paths->labelFor($document), $apply, null, optional: true);
                    }
                }
            });

        $this->newLine();
        $this->components->twoColumnDetail('Moved', (string) $this->moved);
        $this->components->twoColumnDetail('Already in place', (string) $this->skipped);

        if ($this->problems !== []) {
            $this->newLine();
            $this->warn(count($this->problems).' could not be moved:');

            foreach (array_slice($this->problems, 0, 20) as $problem) {
                $this->line('  · '.$problem);
            }
        }

        if ($apply && $this->option('prune-empty')) {
            $this->newLine();
            $this->components->twoColumnDetail('Empty directories removed', (string) $this->prune($disk));
        }

        if (! $apply && $this->moved > 0) {
            $this->newLine();
            $this->line('Run again with <info>--apply</info> to move them.');
        }

        return self::SUCCESS;
    }

    /**
     * Copy, verify, repoint, unlink — in that order, for the reason the class
     * docblock gives.
     *
     * @param  \Illuminate\Contracts\Filesystem\Filesystem  $disk
     * @param  (callable(string): mixed)|null  $repoint
     */
    private function relocate($disk, object $subject, string $from, string $to, bool $apply, ?callable $repoint, bool $optional = false): void
    {
        if ($from === '' || $from === $to) {
            $this->skipped++;

            return;
        }

        if (! $disk->exists($from)) {
            // Not an error worth stopping for: the row may already have been
            // moved by an interrupted run, in which case it is at $to.
            if (! $disk->exists($to)) {
                /*
                 * A label is drawn on demand, not at registration, so a
                 * document whose label nobody has asked for yet has a
                 * `qr_code_path` and no bytes. That is the normal case, not
                 * a problem to report — see `QrLabelService::materialise()`.
                 */
                if (! $optional) {
                    $this->problems[] = "{$from} (nothing on disk)";
                }
            } else {
                $this->skipped++;

                if ($apply && $repoint) {
                    $repoint($to);
                }
            }

            return;
        }

        $this->moved++;

        if (! $apply) {
            $this->line("  {$from}  →  {$to}");

            return;
        }

        $disk->makeDirectory(dirname($to));

        if (! $disk->copy($from, $to)) {
            $this->problems[] = "{$from} (copy failed)";
            $this->moved--;

            return;
        }

        if ($repoint) {
            $repoint($to);
        }

        $disk->delete($from);
    }

    /** Where a thumbnail sat under the hash-shard scheme. */
    private function legacyThumbnail(string $publicId, int $version): string
    {
        $suffix = $version > 1 ? "-v{$version}" : '';

        return substr($publicId, 0, 2)."/{$publicId}{$suffix}-thumb.webp";
    }

    /**
     * Remove the shard directories the move emptied.
     *
     * Only ones that are empty, and never a directory this layout uses — a
     * `files/2026` with nothing in it yet is this month waiting to happen,
     * not litter.
     *
     * @param  \Illuminate\Contracts\Filesystem\Filesystem  $disk
     */
    private function prune($disk): int
    {
        $removed = 0;

        foreach ($disk->directories() as $directory) {
            if (in_array($directory, FilePathFactory::SECTIONS, true)) {
                continue;
            }

            // Depth-first: a `labels/2026/11` emptied by this run leaves a
            // `labels/2026` and a `labels/` that are now empty too, and a
            // pass that only looked at the top level would leave the husk.
            $removed += $this->pruneTree($disk, $directory);
        }

        return $removed;
    }

    /**
     * @param  \Illuminate\Contracts\Filesystem\Filesystem  $disk
     */
    private function pruneTree($disk, string $directory): int
    {
        $removed = 0;

        foreach ($disk->directories($directory) as $child) {
            $removed += $this->pruneTree($disk, $child);
        }

        if ($disk->files($directory) === [] && $disk->directories($directory) === []) {
            $disk->deleteDirectory($directory);
            $removed++;
        }

        return $removed;
    }
}
