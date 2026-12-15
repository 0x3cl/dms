<?php

namespace App\Console\Commands;

use App\Enums\DocumentVisibility;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\DocumentRegistrar;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use App\Support\SampleFile;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Seed the register with tracked documents, for looking at.
 *
 * An empty register is the hardest version of this application to work on:
 * the tabs, the filters, the type picker, the trail and the preview pane
 * all render their empty state, so none of them can be judged. This fills
 * it with plausible rows.
 *
 * **It is a command rather than a seeder class, and that is the point of
 * its shape.** A `DatabaseSeeder` entry runs once, for everybody, with no
 * arguments — but the thing somebody actually wants is "forty spreadsheets
 * belonging to employee 826", and the answer varies every time they ask.
 * `db:seed` also runs on a fresh install, where inventing documents nobody
 * filed would be the system arranging an office's register for them.
 *
 * **It goes through `DocumentRegistrar::register()`, the same door the two
 * upload screens use.** Writing `documents` rows directly would be a third
 * statement of what a tracked upload *is*, and it would produce rows that
 * are wrong in the ways that matter least visibly: no tracking code from
 * the real series, no QR label, no `Uploaded` trail row, no share link on
 * a public document. Seeded data whose shape differs from real data is
 * worse than no seeded data, because it is believed.
 *
 * **The bytes are real.** See `App\Support\SampleFile` — a fake file of
 * forty kilobytes of nothing sniffs as `application/octet-stream`, which
 * means the preview pane, the thumbnailer and the type inference all take
 * a path they would never take in production.
 *
 * Usage:
 *
 *     php artisan create-document --employee=826
 *     php artisan create-document --amount=25 --employee=826 --type=excel
 *     php artisan create-document --amount=10 --employee=random --type=random
 *     php artisan create-document --amount=5 --employee=826 --type=docx --stamp
 *
 * **`--employee=random` picks one account for the whole run, not one per
 * document.** A register where every row was filed by a different person is
 * not a plausible office and it is the harder thing to look at: the "Uploaded
 * by me" tab, the uploader column and the trail's actor all read as noise.
 * Somebody who wants several people's filing history runs the command once
 * per person, which is also the only way to say how much each of them filed.
 *
 * **`--stamp` goes through `DocumentRegistrar::stampFile()`**, the same door
 * both upload screens use, so a seeded stamped document is stamped the way a
 * real one is: a cover page in a Word file, a cover sheet in a workbook, a
 * mark drawn into an image — and `files.stamp` recording which, beside bytes
 * whose size and checksum were corrected to what is actually on disk. A
 * seeder that drew its own mark would be a second statement of what a stamp
 * is, and the first thing to drift would be the one column every screen
 * reads to tell somebody whether printing this carries the code.
 *
 * **A PDF is the one format it cannot do**, and the command says so rather
 * than reporting a stamp it did not apply: a PDF is drawn in the browser
 * with pdf-lib, because these servers have no PDF library and the documented
 * constraint is that they will not get one. So `--type=pdf --stamp`
 * files perfectly good documents that carry no mark, and the summary names
 * how many.
 */
class CreateDocument extends Command
{
    /*
     * Development tooling that writes real rows, so it asks before running
     * where that would matter. `--force` is the trait's own escape hatch.
     */
    use ConfirmableTrait;

    protected $signature = 'create-document
        {--amount=1 : How many documents to file}
        {--employee= : The employee ID of the account filing them, or random}
        {--type=random : excel, pdf, img, docx, or random}
        {--stamp : Draw the tracking code into the bytes, where the format allows}
        {--force : Run without confirming, outside local environments}';

    protected $description = 'File sample tracked documents against an account, for development';

    /** Enough variety that a seeded list does not read as one row repeated. */
    private const SUBJECTS = [
        'Quarterly Output Report', 'Procurement Request', 'Travel Authority',
        'Memorandum of Agreement', 'Inspection Checklist', 'Budget Realignment',
        'Training Attendance', 'Equipment Turnover', 'Laboratory Findings',
        'Monthly Accomplishment', 'Supply Requisition', 'Project Terminal Report',
        'Leave Application', 'Technical Evaluation', 'Fabric Testing Summary',
    ];

    public function handle(
        DocumentRegistrar $registrar,
        FileStorage $storage,
        FolderService $folders,
    ): int {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $count = (int) $this->option('amount');
        $kind = (string) $this->option('type');
        $stamp = (bool) $this->option('stamp');

        if ($count < 1) {
            $this->error('--amount must be at least 1.');

            return self::FAILURE;
        }

        if ($kind !== 'random' && ! in_array($kind, SampleFile::KINDS, true)) {
            $this->error('--type must be one of: '.implode(', ', SampleFile::KINDS).', random.');

            return self::FAILURE;
        }

        $uploader = $this->uploader();

        if ($uploader === null) {
            return self::FAILURE;
        }

        $types = DocumentType::query()->where('is_active', true)->get();

        if ($types->isEmpty()) {
            $this->error('No active document types. Run `php artisan db:seed` first — a tracking code needs a type to take its prefix from.');

            return self::FAILURE;
        }

        $folder = $folders->rootFor($uploader);

        $this->line("Filing {$count} document(s) as <info>{$uploader->name}</info> ({$uploader->employee_id}).");

        $bar = $this->output->createProgressBar($count);
        $bar->start();

        $filed = 0;
        $stamped = 0;
        $unstampable = 0;
        $failures = [];

        for ($i = 0; $i < $count; $i++) {
            try {
                $document = $this->fileOne($registrar, $storage, $uploader, $folder, $types, $kind, $stamp);
                $filed++;

                if ($stamp) {
                    $document->stamp->carriesTheCode() ? $stamped++ : $unstampable++;
                }

                // Verbose only: a progress bar interleaved with a line per
                // row is unreadable at forty, and the codes are on the
                // register afterwards anyway.
                if ($this->output->isVerbose()) {
                    $this->newLine();
                    $this->line("  {$document->code}  {$document->title}");
                }
            } catch (Throwable $e) {
                $failures[] = $e->getMessage();
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        if ($filed > 0) {
            $this->info("Filed {$filed} document(s).");
        }

        if ($stamp && $filed > 0) {
            $this->line("  {$stamped} carry the code in the bytes.");

            if ($unstampable > 0) {
                /*
                 * Named rather than counted silently. A PDF is stamped in
                 * the browser with pdf-lib — see `DocumentStampService` on
                 * GD versus a PDF library — so there is no server-side path
                 * to one, and a run that quietly reported nothing would
                 * read as a bug in the stamp rather than a property of the
                 * format.
                 */
                $this->line("  {$unstampable} could not be: a PDF is stamped in the browser, not here.");
            }
        }

        /*
         * Reported rather than swallowed, and counted rather than fatal: a
         * run that files 38 of 40 has done something useful, and the two
         * that failed are the interesting part.
         */
        if ($failures !== []) {
            $this->warn(count($failures).' failed:');

            foreach (array_count_values($failures) as $message => $times) {
                $this->line("  ({$times}×) {$message}");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The account these are filed as.
     *
     * Required rather than defaulted to the first administrator, because
     * who filed a document is printed beside its tracking code and copied
     * onto every audit row — a seeder that guesses would be inventing a
     * person's filing history.
     *
     * `random` is the one way out of that, and it is an answer rather than a
     * guess: somebody who types it has said they do not care which account
     * these are filed as, where a default would have decided it for somebody
     * who never considered the question. It is drawn from live accounts only,
     * since a closed one cannot sign in to see what it supposedly filed.
     */
    private function uploader(): ?User
    {
        $employeeId = (string) ($this->option('employee') ?? '');

        if ($employeeId === '') {
            $this->error('--employee is required: a document records who filed it. Pass an employee ID, or `random`.');
            $this->line('  Accounts: '.$this->accountList());

            return null;
        }

        if ($employeeId === 'random') {
            $uploader = User::query()->inRandomOrder()->first();

            if ($uploader === null) {
                $this->error('No accounts to file as. Run `php artisan db:seed` first.');

                return null;
            }

            return $uploader;
        }

        $uploader = User::query()->where('employee_id', $employeeId)->first();

        if ($uploader === null) {
            $this->error("No account with employee ID [{$employeeId}].");
            $this->line('  Accounts: '.$this->accountList());
        }

        return $uploader;
    }

    /**
     * The employee IDs somebody could have meant, with `random` named beside
     * them — a list of twenty numbers that does not mention the one token
     * that always works is a list that reads as the only way in.
     */
    private function accountList(): string
    {
        return User::query()->orderBy('name')->pluck('employee_id')->implode(', ').', random';
    }

    /**
     * One document, end to end, exactly as an upload screen would file it.
     *
     * @param  Collection<int, DocumentType>  $types
     */
    private function fileOne(
        DocumentRegistrar $registrar,
        FileStorage $storage,
        User $uploader,
        Folder $folder,
        $types,
        string $kind,
        bool $stamp = false,
    ): Document {
        $title = $this->title();
        $sample = SampleFile::make($kind === 'random' ? Arr::random(SampleFile::KINDS) : $kind, $title);

        /*
         * Through a temporary file and `UploadedFile`, because that is what
         * `FileStorage::store()` takes — and it takes it because every real
         * caller has one. Passing bytes instead would mean a second entry
         * point into storage that exists only for this command.
         *
         * `$test: true` skips PHP's is-uploaded-file check, which is the
         * documented way to hand a real file to that class outside a
         * request.
         */
        $path = tempnam(sys_get_temp_dir(), 'doc-');
        file_put_contents($path, $sample['bytes']);

        try {
            $upload = new UploadedFile(
                $path,
                $this->filename($title, $sample['extension']),
                null,
                null,
                true,
            );

            $file = $storage->store($upload, $folder, $uploader);
        } finally {
            @unlink($path);
        }

        $document = $registrar->register(
            file: $file,
            type: $types->random(),
            title: $title,
            visibility: Arr::random(DocumentVisibility::cases()),
            recipientIds: [],
            uploader: $uploader,
        );

        if ($stamp) {
            /*
             * After the document exists, because the mark contains its code
             * — which is why this is a second call rather than an argument
             * to `register()`. It rewrites the bytes in place and corrects
             * `files.size_bytes` and `files.checksum` to match, so the file
             * has to be re-read before anything asks what it now carries.
             */
            $registrar->stampFile($document, $file);
            $document->setRelation('file', $file->fresh());
        }

        return $document;
    }

    /**
     * A subject and a month, drawn without Faker.
     *
     * **`fake()` is not defined on a deployment and never will be.** Laravel
     * declares that helper only when Faker is actually installed, and
     * `fakerphp/faker` is in `require-dev` — so on a server installed with
     * `--no-dev` the function does not exist at all, and every call is a
     * fatal undefined-function error, reported against this namespace
     * because PHP falls back to the namespaced name before giving up. This
     * command catches per document, so one missing helper read as
     * twenty-five identical failures.
     *
     * The alternative was moving Faker into `require`, which ships a
     * code-generation library to production so that a development-only
     * command can pick a word out of a list. `Arr::random()` and `Carbon`
     * are already there, and what this needed was never more than that.
     */
    private function title(): string
    {
        $month = Carbon::create(now()->year, random_int(1, now()->month), 1);

        return Arr::random(self::SUBJECTS).' — '.$month->format('M Y');
    }

    /** A filename somebody might plausibly have chosen. */
    private function filename(string $title, string $extension): string
    {
        $stem = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $title));

        return trim($stem, '-').'.'.$extension;
    }
}
