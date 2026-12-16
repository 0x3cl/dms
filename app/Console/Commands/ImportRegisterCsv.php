<?php

namespace App\Console\Commands;

use App\Enums\DocumentAction;
use App\Enums\DocumentVisibility;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bring an office's existing register in from a spreadsheet.
 *
 * An office that has been filing documents on paper for years has a register
 * already: a book or a spreadsheet of codes, titles, dates and who filed them.
 * Keying it in one document at a time through the upload form is not a thing
 * anybody will do, and leaving it out means the system's first year answers
 * "no such code" for every document the office actually holds.
 *
 * **An imported row has no file, and that is the point.** The bytes are in a
 * cabinet. `documents.file_id` is nullable and `file_path` is written empty,
 * which is the same state a document reaches when `files:purge` takes its bytes
 * — a register entry that records what was filed and cannot be opened. The
 * alternative, refusing a row without a file, would refuse the entire history
 * this exists to carry.
 *
 * **The tracking code comes from the sheet**, never from `TrackingCodeService`.
 * The code in the office's book is printed on the folder in the cabinet, so it
 * is the one fact an import must not invent. That is also why the series reads
 * `max(highest code on record, the counter)`: importing a history is all it
 * takes for a series to continue from where the paper trail left off, which is
 * the self-correcting half of that design finally being used for what it was
 * for.
 *
 * **It is a dry run unless given `--apply`.** Every other command here that
 * reaches the office's own records says what it would do first, and a bulk
 * write is the case where that matters most: one column mapped wrong writes
 * five hundred register entries that each look deliberate. Nothing is
 * destructive here, which is why the refusals are per row and the run goes on —
 * reporting line 12 and stopping would mean discovering the sheet's problems
 * twelve at a time.
 */
class ImportRegisterCsv extends Command
{
    protected $signature = 'documents:import-register
        {path : A CSV file with a heading row}
        {--uploader= : Employee ID to file rows that name nobody}
        {--apply : Actually write; without it, report only}';

    protected $description = "Import an office's existing register from a CSV file";

    /** The headings, and which of them a row cannot do without. */
    private const REQUIRED = ['code', 'title'];

    private const KNOWN = ['code', 'title', 'type', 'uploaded_at', 'uploader', 'visibility', 'remarks'];

    public function handle(): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("No readable file at {$path}.");

            return self::FAILURE;
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            $this->error("Could not open {$path}.");

            return self::FAILURE;
        }

        $headings = $this->headings($handle);

        if ($headings === null) {
            fclose($handle);

            return self::FAILURE;
        }

        $fallback = $this->fallbackUploader();

        if ($fallback === false) {
            fclose($handle);

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $written = 0;
        $skipped = 0;
        $line = 1;

        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $line++;

            // A blank line is not a problem anybody needs telling about.
            if ($row === [null] || $row === ['']) {
                continue;
            }

            $entry = $this->entry($headings, $row);

            try {
                $resolved = $this->resolve($entry, $fallback);
            } catch (Throwable $refusal) {
                $this->line("  line {$line}: ".$refusal->getMessage());
                $skipped++;

                continue;
            }

            if ($apply) {
                $this->write($resolved);
            }

            $written++;
        }

        fclose($handle);

        $this->newLine();
        $this->info(($apply ? 'Imported ' : 'Would import ').$written.' document(s).');

        if ($skipped > 0) {
            $this->warn($skipped.' row(s) skipped — see above.');
        }

        if (! $apply && $written > 0) {
            $this->line('Nothing was written. Re-run with --apply.');
        }

        return self::SUCCESS;
    }

    /**
     * The heading row, normalised, or null when the sheet cannot be read.
     *
     * Headings are matched by name rather than by position, because a column
     * order nobody stated is a column order somebody will change — and a
     * silently shifted mapping writes every row wrong while reporting success.
     * An unknown column is reported and ignored rather than refused: a real
     * office register has columns this application has no field for.
     *
     * @param  resource  $handle
     * @return array<string, int>|null
     */
    private function headings($handle): ?array
    {
        $first = fgetcsv($handle, 0, ',', '"', '\\');

        if ($first === false) {
            $this->error('The file is empty.');

            return null;
        }

        $headings = [];

        foreach ($first as $index => $heading) {
            // A UTF-8 BOM written by Excel would otherwise make the first
            // heading unmatchable, which reads as a missing `code` column.
            $name = strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $heading) ?? ''));
            $name = str_replace([' ', '-'], '_', $name);

            if ($name === '') {
                continue;
            }

            $headings[$name] = $index;
        }

        $missing = array_diff(self::REQUIRED, array_keys($headings));

        if ($missing !== []) {
            $this->error('The heading row is missing: '.implode(', ', $missing).'.');
            $this->line('Recognised headings: '.implode(', ', self::KNOWN).'.');

            return null;
        }

        $extra = array_diff(array_keys($headings), self::KNOWN);

        if ($extra !== []) {
            $this->warn('Ignoring unrecognised column(s): '.implode(', ', $extra).'.');
        }

        return $headings;
    }

    /**
     * The account rows that name nobody are filed under, or `false` when the
     * option names an account that does not exist.
     *
     * Optional rather than required: a register whose every row names its
     * filer does not need one, and `documents.user_id` is nullable beside a
     * `uploader_name` snapshot precisely so an entry can outlive — or precede —
     * any account.
     */
    private function fallbackUploader(): User|null|false
    {
        $employeeId = $this->option('uploader');

        if ($employeeId === null || $employeeId === '') {
            return null;
        }

        $user = User::query()->where('employee_id', $employeeId)->first();

        if (! $user) {
            $this->error("No account with employee ID {$employeeId}.");

            return false;
        }

        return $user;
    }

    /**
     * @param  array<string, int>  $headings
     * @param  list<string|null>  $row
     * @return array<string, string>
     */
    private function entry(array $headings, array $row): array
    {
        $entry = [];

        foreach ($headings as $name => $index) {
            $entry[$name] = trim((string) ($row[$index] ?? ''));
        }

        return $entry;
    }

    /**
     * Turn one line into the row that would be written, or throw saying why not.
     *
     * Everything a row can get wrong is decided here, before anything is
     * written, so `--apply` and a dry run refuse exactly the same lines.
     *
     * @param  array<string, string>  $entry
     * @return array<string, mixed>
     */
    private function resolve(array $entry, ?User $fallback): array
    {
        $code = strtoupper($entry['code'] ?? '');
        $title = $entry['title'] ?? '';

        if ($code === '') {
            throw new \RuntimeException('no tracking code.');
        }

        if ($title === '') {
            throw new \RuntimeException("“{$code}” has no title.");
        }

        if (Document::withTrashed()->where('code', $code)->exists()) {
            throw new \RuntimeException("“{$code}” is already on the register.");
        }

        $type = $this->type($entry['type'] ?? '');
        $uploader = $this->uploader($entry['uploader'] ?? '', $fallback);
        $visibility = $this->visibility($entry['visibility'] ?? '');
        $filedAt = $this->filedAt($entry['uploaded_at'] ?? '');

        return [
            'code' => $code,
            'title' => $title,
            'type' => $type,
            'uploader' => $uploader,
            'visibility' => $visibility,
            'filed_at' => $filedAt,
            'remarks' => $entry['remarks'] ?? '',
        ];
    }

    /**
     * The type, by code first and then by name.
     *
     * By code first because that is the stable handle a register prints, and
     * an unknown type is a refusal rather than a null: `documents.type` is the
     * snapshot every later screen reads, and a register imported with that
     * column empty is a register nobody can filter.
     */
    private function type(string $value): ?DocumentType
    {
        if ($value === '') {
            return null;
        }

        $type = DocumentType::query()
            ->where('code', strtoupper($value))
            ->orWhere('name', $value)
            ->first();

        if (! $type) {
            throw new \RuntimeException("no document type “{$value}”. Add it under Document Types first.");
        }

        return $type;
    }

    private function uploader(string $employeeId, ?User $fallback): ?User
    {
        if ($employeeId === '') {
            return $fallback;
        }

        $user = User::query()->where('employee_id', $employeeId)->first();

        if (! $user) {
            throw new \RuntimeException("no account with employee ID {$employeeId}.");
        }

        return $user;
    }

    /**
     * An unrecognised level is **refused**, not quietly made public.
     *
     * This is the one field where a tolerant default would be a disclosure: a
     * row the sheet marked "confidential" in a spelling this does not know,
     * imported as public, puts a document on a register everybody can read.
     */
    private function visibility(string $value): DocumentVisibility
    {
        if ($value === '') {
            return DocumentVisibility::Public;
        }

        $level = DocumentVisibility::tryFrom(strtolower($value));

        if (! $level) {
            throw new \RuntimeException('“'.$value.'” is not an access level. Use '
                .collect(DocumentVisibility::cases())->map(fn ($case) => $case->value)->implode(', ').'.');
        }

        return $level;
    }

    /** A date the sheet could not express is left to today rather than guessed at. */
    private function filedAt(string $value): ?Carbon
    {
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw new \RuntimeException("“{$value}” is not a date this can read.");
        }
    }

    /**
     * Write one register entry and the trail row that says it was filed.
     *
     * The trail row carries the sheet's own date, not today's: an imported
     * history whose every entry says it was filed on the afternoon of the
     * import is a history that answers the question wrongly for every document
     * in it. `DocumentLog::record()` is still the one writer, so the row has
     * the shape every other row has — the timestamp is corrected afterwards,
     * because that factory deliberately does not take one.
     *
     * @param  array<string, mixed>  $resolved
     */
    private function write(array $resolved): void
    {
        DB::transaction(function () use ($resolved): void {
            /** @var User|null $uploader */
            $uploader = $resolved['uploader'];
            /** @var DocumentType|null $type */
            $type = $resolved['type'];
            /** @var Carbon|null $filedAt */
            $filedAt = $resolved['filed_at'];

            $document = Document::create([
                'code' => $resolved['code'],
                'title' => $resolved['title'],
                'document_type_id' => $type?->id,
                'type' => $type?->name,
                // No bytes: the document is in a cabinet. Empty rather than
                // null because the column is not nullable, and a path that
                // points at nothing is what every reader of it already
                // expects from a purged document.
                'file_path' => '',
                'file_name' => null,
                'user_id' => $uploader?->id,
                'uploader_name' => $uploader?->name,
                'visibility' => $resolved['visibility']->value,
            ]);

            if ($filedAt) {
                $document->forceFill(['created_at' => $filedAt, 'updated_at' => $filedAt])->saveQuietly();
            }

            $log = DocumentLog::record(
                $document,
                DocumentAction::Uploaded,
                $uploader,
                $resolved['remarks'] !== '' ? $resolved['remarks'] : 'Imported from the office register.',
            );

            if ($filedAt && $log) {
                $log->forceFill(['created_at' => $filedAt, 'updated_at' => $filedAt])->saveQuietly();
            }
        });
    }
}
