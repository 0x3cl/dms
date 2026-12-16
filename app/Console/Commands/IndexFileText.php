<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\FileText;
use App\Services\Files\TextExtractor;
use App\Services\Files\TextIndex;
use Illuminate\Console\Command;

/**
 * Build the text index over files that are already stored.
 *
 * Indexing happens on upload, which does nothing for the store an office
 * already has — and that store is exactly the one whose contents nobody can
 * search. It is also how an index is rebuilt after an extractor is added, after
 * `tesseract` is installed on a server that did not have it, or after the
 * ceiling is raised.
 *
 * **A dry run unless given `--apply`**, like everything else here that sweeps
 * the whole store, although this only adds rows: OCR over a few thousand
 * scanned documents is minutes of CPU, and knowing how many files it will even
 * attempt before starting is the point.
 *
 * `--force` re-reads versions already indexed, which is the "a better extractor
 * exists now" case. Without it an indexed version is left alone, so the command
 * is cheap to re-run and safe to put in a deploy script.
 */
class IndexFileText extends Command
{
    protected $signature = 'files:index-text
        {--force : Re-read versions that are already indexed}
        {--limit=0 : Stop after this many files (0 for all)}
        {--apply : Actually index; without it, report only}';

    protected $description = 'Extract searchable text from stored files';

    public function handle(TextIndex $index, TextExtractor $extractor): int
    {
        $apply = (bool) $this->option('apply');
        $force = (bool) $this->option('force');
        $limit = max(0, (int) $this->option('limit'));

        $indexed = 0;
        $skipped = 0;
        $nothing = 0;
        $seen = 0;

        /*
         * `lazyById` rather than `get`: this runs over an entire store, and a
         * collection of every file row is the one thing a maintenance command
         * must not build.
         */
        foreach (File::query()->withTrashed()->orderBy('id')->lazyById(200) as $file) {
            if ($limit > 0 && $seen >= $limit) {
                break;
            }

            if (! $extractor->handles((string) $file->extension)) {
                continue;
            }

            if ((int) $file->size_bytes > TextExtractor::MAX_BYTES) {
                $skipped++;

                continue;
            }

            $already = FileText::query()
                ->where('file_id', $file->id)
                ->where('version', (int) ($file->version ?: 1))
                ->exists();

            if ($already && ! $force) {
                continue;
            }

            $seen++;

            if (! $apply) {
                $indexed++;

                continue;
            }

            $index->index($file, force: $force) ? $indexed++ : $nothing++;
        }

        $this->newLine();
        $this->info(($apply ? 'Indexed ' : 'Would index ').$indexed.' file(s).');

        if ($nothing > 0) {
            $this->line($nothing.' file(s) had no readable text.');
        }

        if ($skipped > 0) {
            $this->line($skipped.' file(s) are larger than the '
                .round(TextExtractor::MAX_BYTES / 1024 / 1024).' MB read ceiling.');
        }

        if (! $apply && $indexed > 0) {
            $this->line('Nothing was written. Re-run with --apply.');
        }

        return self::SUCCESS;
    }
}
