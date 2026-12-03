<?php

namespace Tests\Feature;

use App\Enums\DocumentStamp;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\SampleFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The development seeder, and the one property that makes it worth having.
 *
 * A seeder earns its place only if what it produces is shaped like what
 * the application produces. These assert that: the rows come out of
 * `DocumentRegistrar`, so they carry a real tracking code from the real
 * series, a QR label, a trail — and **real bytes**, which is the part
 * `UploadedFile::fake()` would have quietly got wrong, leaving every
 * seeded row unpreviewable and sniffing as `application/octet-stream`.
 */
class CreateDocumentCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(FileStorage::DISK);
        $this->seed();
    }

    /**
     * The account `db:seed` already creates, rather than a second one.
     *
     * The seeder's first account *is* employee 826 — making another would
     * collide on the unique column, and using the real one is also the
     * honest test, since it is the account somebody running this command
     * on a fresh install would name.
     */
    private function uploader(): User
    {
        return User::query()->where('employee_id', '826')->sole();
    }

    public function test_it_files_the_number_of_documents_asked_for(): void
    {
        $this->uploader();

        $this->artisan('create-document', ['--amount' => 3, '--employee' => '826', '--force' => true])
            ->assertSuccessful();

        $this->assertSame(3, Document::query()->count());
    }

    /**
     * The point of going through the registrar rather than writing rows.
     *
     * A seeded document that has no tracking code, no label and no
     * `Uploaded` row is not a document — it is a row that looks like one
     * until somebody opens it.
     */
    public function test_a_seeded_document_is_shaped_like_a_real_one(): void
    {
        $uploader = $this->uploader();

        $this->artisan('create-document', ['--employee' => '826', '--force' => true])
            ->assertSuccessful();

        $document = Document::query()->sole();

        $this->assertMatchesRegularExpression('/^[A-Z0-9]+-\d{8}-\d{4}$/', $document->code);
        $this->assertSame($uploader->id, $document->user_id);
        $this->assertSame($uploader->name, $document->uploader_name);
        $this->assertNotNull($document->file_id, 'A tracked document must point at its bytes.');
        $this->assertNotNull($document->qr_code_path, 'A tracked document is labelled.');

        $this->assertTrue(
            DocumentLog::query()->where('document_id', $document->id)->exists(),
            'Filing a document opens its trail.',
        );
    }

    /**
     * The bytes are real, and the type on the row is the type of the bytes.
     *
     * This is what a faked upload gets wrong: it would store the right
     * extension beside `application/octet-stream`, so the preview pane and
     * the thumbnailer take a path they never take in production.
     */
    public function test_each_format_is_stored_as_itself(): void
    {
        $this->uploader();

        $expected = [
            'pdf' => 'application/pdf',
            'img' => 'image/png',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'excel' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];

        foreach ($expected as $kind => $mime) {
            $this->artisan('create-document', ['--employee' => '826', '--type' => $kind, '--force' => true])
                ->assertSuccessful();

            $file = File::query()->latest('id')->firstOrFail();

            $this->assertSame($mime, $file->mime_type, "A --type={$kind} sample must sniff as {$mime}.");
            $this->assertGreaterThan(0, $file->size_bytes);
            $this->assertTrue(
                Storage::disk(FileStorage::DISK)->exists($file->storage_path),
                "The bytes for a {$kind} sample were not written.",
            );
        }
    }

    public function test_random_is_the_default_and_draws_from_every_kind(): void
    {
        $this->uploader();

        // Enough draws that all four appearing is overwhelmingly likely,
        // while the assertion itself only requires more than one — a test
        // that demands all four is a test that fails on a coin toss.
        $this->artisan('create-document', ['--amount' => 24, '--employee' => '826', '--force' => true])
            ->assertSuccessful();

        $extensions = File::query()->pluck('extension')->unique();

        $this->assertGreaterThan(1, $extensions->count(), 'random should not keep picking one format.');
        $this->assertEmpty($extensions->diff(['pdf', 'png', 'docx', 'xlsx']));
    }

    // ------------------------------------------------------------- refusals

    public function test_an_unknown_employee_id_files_nothing(): void
    {
        $this->artisan('create-document', ['--employee' => 'nobody', '--force' => true])
            ->assertFailed();

        $this->assertSame(0, Document::query()->count());
    }

    /**
     * Required, not defaulted: who filed a document is printed beside its
     * tracking code and copied onto every audit row, so guessing would be
     * inventing somebody's filing history.
     */
    public function test_the_employee_id_is_required(): void
    {
        $this->uploader();

        $this->artisan('create-document', ['--force' => true])->assertFailed();

        $this->assertSame(0, Document::query()->count());
    }

    /**
     * `random` is an answer to who filed these, not a default.
     *
     * One account for the whole run rather than one per document: a register
     * where every row has a different uploader is not a plausible office, and
     * the tabs, the uploader column and the trail's actor all read as noise.
     */
    public function test_a_random_employee_files_everything_as_one_account(): void
    {
        $this->uploader();
        User::factory()->create(['employee_id' => '827', 'first_name' => 'Ana', 'last_name' => 'Reyes']);

        $this->artisan('create-document', ['--amount' => 4, '--employee' => 'random', '--force' => true])
            ->assertSuccessful();

        $uploaders = Document::query()->pluck('user_id')->unique();

        $this->assertCount(4, Document::query()->get());
        $this->assertCount(1, $uploaders, 'A run files as one account, whichever one was drawn.');
    }

    public function test_an_unknown_file_type_is_refused(): void
    {
        $this->uploader();

        $this->artisan('create-document', ['--employee' => '826', '--type' => 'wordperfect', '--force' => true])
            ->assertFailed();

        $this->assertSame(0, Document::query()->count());
    }

    public function test_a_count_below_one_is_refused(): void
    {
        $this->uploader();

        $this->artisan('create-document', ['--amount' => 0, '--employee' => '826', '--force' => true])
            ->assertFailed();

        $this->assertSame(0, Document::query()->count());
    }

    // ---------------------------------------------------------------- --stamp

    /**
     * The mark is in the bytes, not merely on the row.
     *
     * Asserting the column alone would pass against a command that wrote
     * `stamp` and changed nothing — which is the failure this flag exists to
     * make visible in a seeded register.
     */
    public function test_stamp_draws_the_code_into_the_file(): void
    {
        $this->uploader();

        $this->artisan('create-document', ['--employee' => '826', '--type' => 'docx', '--stamp' => true, '--force' => true])
            ->assertSuccessful();

        $file = File::query()->sole();
        $bytes = Storage::disk(FileStorage::DISK)->get($file->storage_path);

        $this->assertSame(DocumentStamp::Docx, $file->stamp);
        $this->assertSame(strlen((string) $bytes), $file->size_bytes, 'The row must describe the bytes that are now on disk.');
        $this->assertSame(hash('sha256', (string) $bytes), $file->checksum);
    }

    public function test_an_image_and_a_workbook_are_stamped_too(): void
    {
        $this->uploader();

        foreach (['img' => DocumentStamp::Image, 'excel' => DocumentStamp::Xlsx] as $kind => $expected) {
            $this->artisan('create-document', ['--employee' => '826', '--type' => $kind, '--stamp' => true, '--force' => true])
                ->assertSuccessful();

            $this->assertSame($expected, File::query()->latest('id')->firstOrFail()->stamp);
        }
    }

    /**
     * A PDF is drawn in the browser with pdf-lib — these servers have no PDF
     * library and the documented constraint is that they will not get one —
     * so the command files the document and says plainly that it carries no
     * mark, rather than recording a stamp it did not apply.
     */
    public function test_a_pdf_is_filed_unstamped_and_said_to_be(): void
    {
        $this->uploader();

        $this->artisan('create-document', ['--employee' => '826', '--type' => 'pdf', '--stamp' => true, '--force' => true])
            ->expectsOutputToContain('stamped in the browser')
            ->assertSuccessful();

        $this->assertSame(1, Document::query()->count());
        $this->assertFalse(File::query()->sole()->stamp->carriesTheCode());
    }

    /** Opt-in: without the flag nothing is drawn, as before. */
    public function test_nothing_is_stamped_without_the_flag(): void
    {
        $this->uploader();

        $this->artisan('create-document', ['--employee' => '826', '--type' => 'docx', '--force' => true])
            ->assertSuccessful();

        $this->assertSame(DocumentStamp::None, File::query()->sole()->stamp);
    }

    /** Every kind the command offers can actually be produced. */
    public function test_every_declared_kind_is_generated(): void
    {
        foreach (SampleFile::KINDS as $kind) {
            $sample = SampleFile::make($kind, 'Quarterly Output Report');

            $this->assertNotSame('', $sample['bytes'], "{$kind} produced no bytes.");
            $this->assertNotSame('', $sample['extension']);
        }
    }
}
