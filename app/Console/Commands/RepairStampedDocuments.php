<?php

namespace App\Console\Commands;

use App\Enums\DocumentStamp;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\Documents\WordCoverPage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Put back the relationship a half-stamped Word document never got.
 *
 * `WordCoverPage::withRelationship()` appended to `</Relationships>`, and a
 * `.docx` carrying no images, hyperlinks or headers writes a **self-closing**
 * `<Relationships/>` root — so on exactly those documents the cover block and
 * the symbol were written and the one line making `r:embed` resolvable was
 * not. Word calls that unreadable content, a browser renderer draws a broken
 * image where the tracking code should be, and the row said the bytes carried
 * their code the whole time.
 *
 * Fixing the writer stops it happening again and does nothing for the
 * documents already filed, which are the ones people are looking at. This is
 * the other half, and it exists as a command for the reason the other five do:
 * it has to be runnable from a shell on a deployment, against the whole store,
 * with no session and no request.
 *
 * **It is a repair, not a re-stamp.** Re-stamping means removing the cover and
 * drawing a fresh one, which rewrites the author's document to fix a line of
 * ours — and the cover is drawn from the document's *current* title and
 * classification, so one reclassified since would come back saying something
 * the printed copy does not. The block already there is the block `add()`
 * wrote; all it lacks is the pointer.
 *
 * **Superseded versions are repaired too.** A version is what a reader who
 * downloaded it on Monday is holding, and the version history opens them — a
 * sweep that fixed only what is current would leave the broken ones exactly
 * where somebody goes looking when the current one puzzles them.
 *
 * A dry run unless `--apply`, like `files:reorganize` and for the same reason:
 * it rewrites bytes somebody filed, so the safe answer is the default.
 */
class RepairStampedDocuments extends Command
{
    protected $signature = 'documents:repair-stamps
        {--apply : Write the repaired documents back. Without this it only reports}';

    protected $description = 'Declare the symbol relationship missing from Word documents stamped by the old writer';

    public function handle(WordCoverPage $cover): int
    {
        $apply = (bool) $this->option('apply');

        $repaired = 0;
        $sound = 0;
        $failed = 0;

        foreach ($this->subjects() as $subject) {
            $label = $this->labelFor($subject);

            try {
                $disk = Storage::disk($subject->disk);
                $bytes = $disk->get($subject->storage_path);
            } catch (Throwable $e) {
                $this->warn("  {$label}: its bytes could not be read — {$e->getMessage()}");
                $failed++;

                continue;
            }

            if (! is_string($bytes) || $bytes === '') {
                $this->warn("  {$label}: nothing at {$subject->storage_path}");
                $failed++;

                continue;
            }

            // Null means there is nothing to repair, which is every correctly
            // stamped document — so this is safe to run over a whole store.
            $fixed = $cover->repair($bytes);

            if ($fixed === null) {
                $sound++;

                continue;
            }

            $repaired++;

            if (! $apply) {
                $this->line("  would repair {$label}");

                continue;
            }

            $disk->put($subject->storage_path, $fixed);

            /*
             * The size and the checksum are the row's claim about the bytes,
             * and the repair changes both by a hundred-odd characters. A
             * `files` row left saying the old length is the same class of
             * quiet untruth this command exists to end. `FileVersion` carries
             * the same pair, which is why the update is written through
             * whichever row this is rather than assuming a `File`.
             */
            $subject->forceFill([
                'size_bytes' => strlen($fixed),
                'checksum' => hash('sha256', $fixed),
            ])->saveQuietly();

            $this->line("  repaired {$label}");
        }

        $this->newLine();
        $this->info($apply
            ? "Repaired {$repaired}; {$sound} already sound; {$failed} could not be read."
            : "Would repair {$repaired}; {$sound} already sound; {$failed} could not be read.");

        if (! $apply && $repaired > 0) {
            $this->comment('Run it again with --apply to write them back.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Every Word document this application believes it stamped, current
     * versions and superseded ones alike.
     *
     * Narrowed by the `stamp` column rather than by extension, because that
     * column is this application's own claim that these bytes carry a code —
     * which is exactly the claim the defect made false. A `.docx` nobody
     * stamped has no cover block, so `repair()` would answer null for it
     * anyway; narrowing here is what keeps the sweep from reading every Word
     * document in the institute to find that out.
     *
     * @return iterable<int, File|FileVersion>
     */
    private function subjects(): iterable
    {
        $this->line('Current versions:');

        foreach (File::query()->where('stamp', DocumentStamp::Docx->value)->cursor() as $file) {
            yield $file;
        }

        $this->newLine();
        $this->line('Superseded versions:');

        foreach (FileVersion::query()->where('stamp', DocumentStamp::Docx->value)->cursor() as $version) {
            yield $version;
        }
    }

    private function labelFor(File|FileVersion $subject): string
    {
        return $subject instanceof File
            ? "{$subject->name} (version {$subject->versionNumber()})"
            : "{$subject->file?->name} (version {$subject->version}, superseded)";
    }
}
