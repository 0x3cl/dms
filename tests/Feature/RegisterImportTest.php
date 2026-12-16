<?php

namespace Tests\Feature;

use App\Enums\DocumentAction;
use App\Enums\DocumentVisibility;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\TrackingCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Bringing an office's paper register in from a spreadsheet.
 *
 * The tests are about the three things an import can get wrong in a way nobody
 * notices: a column mapped to the wrong field, a row written twice, and an
 * access level the sheet spelled differently being quietly made public.
 */
class RegisterImportTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'register').'.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    private function sheet(string $contents): string
    {
        file_put_contents($this->path, $contents);

        return $this->path;
    }

    private function type(string $code = 'MEMO', string $name = 'Memorandum'): DocumentType
    {
        // firstOrCreate: the seeder already ships a type list, and a test that
        // insisted on inserting its own would fail on the unique code rather
        // than on anything it was asserting.
        return DocumentType::query()->firstOrCreate(
            ['code' => $code],
            ['name' => $name, 'is_active' => true],
        );
    }

    // ---- The happy path ----------------------------------------------------

    public function test_a_dry_run_writes_nothing(): void
    {
        $path = $this->sheet("code,title\nMEMO-20200101-0001,Old memo\n");

        $this->artisan('documents:import-register', ['path' => $path])
            ->expectsOutputToContain('Would import 1 document(s).')
            ->assertSuccessful();

        $this->assertSame(0, Document::query()->count());
    }

    public function test_apply_writes_the_register_entry(): void
    {
        $this->type();
        $user = User::factory()->create(['employee_id' => 'EMP-0001']);

        $path = $this->sheet(
            "code,title,type,uploader,visibility,uploaded_at\n"
            ."MEMO-20200101-0001,Old memo,MEMO,EMP-0001,private,2020-01-01\n"
        );

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->assertSuccessful();

        $document = Document::query()->sole();

        $this->assertSame('MEMO-20200101-0001', $document->code);
        $this->assertSame('Old memo', $document->title);
        $this->assertSame('Memorandum', $document->type);
        $this->assertSame($user->id, $document->user_id);
        $this->assertSame($user->name, $document->uploader_name);
        $this->assertSame(DocumentVisibility::Private, $document->visibility);
        $this->assertSame('2020-01-01', $document->created_at->toDateString());
    }

    /** The bytes are in a cabinet; the entry records what was filed. */
    public function test_an_imported_document_has_no_file(): void
    {
        $path = $this->sheet("code,title\nMEMO-20200101-0001,Old memo\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])->assertSuccessful();

        $document = Document::query()->sole();

        $this->assertNull($document->file_id);
        $this->assertSame('', $document->file_path);
    }

    /**
     * An imported history whose every entry says it was filed on the afternoon
     * of the import is a history that answers the question wrongly.
     */
    public function test_the_trail_row_carries_the_sheet_own_date(): void
    {
        $path = $this->sheet("code,title,uploaded_at\nMEMO-20200101-0001,Old memo,2020-01-01\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])->assertSuccessful();

        $log = DocumentLog::query()->sole();

        $this->assertSame(DocumentAction::Uploaded, $log->action);
        $this->assertSame('2020-01-01', $log->created_at->toDateString());
    }

    /** Headings are matched by name, so a reordered sheet still maps correctly. */
    public function test_columns_are_matched_by_name_not_position(): void
    {
        $this->type();

        $path = $this->sheet("title,type,code\nOld memo,MEMO,MEMO-20200101-0001\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])->assertSuccessful();

        $document = Document::query()->sole();

        $this->assertSame('MEMO-20200101-0001', $document->code);
        $this->assertSame('Old memo', $document->title);
    }

    /** Excel writes a BOM, which would otherwise make `code` unmatchable. */
    public function test_a_byte_order_mark_does_not_hide_the_first_column(): void
    {
        $path = $this->sheet("\xEF\xBB\xBFcode,title\nMEMO-20200101-0001,Old memo\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->assertSuccessful();

        $this->assertSame(1, Document::query()->count());
    }

    public function test_an_unrecognised_column_is_ignored_with_a_warning(): void
    {
        $path = $this->sheet("code,title,cabinet\nMEMO-20200101-0001,Old memo,Shelf 3\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->expectsOutputToContain('cabinet')
            ->assertSuccessful();

        $this->assertSame(1, Document::query()->count());
    }

    // ---- What is refused ---------------------------------------------------

    public function test_a_missing_required_heading_refuses_the_whole_sheet(): void
    {
        $path = $this->sheet("title\nOld memo\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->expectsOutputToContain('code')
            ->assertFailed();

        $this->assertSame(0, Document::query()->count());
    }

    /** One bad row does not stop the rest: the sheet's problems are reported together. */
    public function test_a_bad_row_is_skipped_and_the_rest_are_written(): void
    {
        $path = $this->sheet(
            "code,title\n"
            ."MEMO-20200101-0001,Old memo\n"
            .",No code here\n"
            ."MEMO-20200101-0002,Another memo\n"
        );

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->expectsOutputToContain('1 row(s) skipped')
            ->assertSuccessful();

        $this->assertSame(2, Document::query()->count());
    }

    public function test_a_code_already_on_the_register_is_skipped(): void
    {
        Document::factory()->create(['code' => 'MEMO-20200101-0001']);

        $path = $this->sheet("code,title\nMEMO-20200101-0001,Old memo\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->expectsOutputToContain('already on the register')
            ->assertSuccessful();

        $this->assertSame(1, Document::query()->count());
    }

    /**
     * The one field where a tolerant default would be a disclosure: a row the
     * sheet marked confidential in a spelling this does not know must not be
     * imported onto a register everybody can read.
     */
    public function test_an_unknown_access_level_is_refused_rather_than_made_public(): void
    {
        $path = $this->sheet("code,title,visibility\nMEMO-20200101-0001,Old memo,restricted-internal\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->expectsOutputToContain('is not an access level')
            ->assertSuccessful();

        $this->assertSame(0, Document::query()->count());
    }

    public function test_an_unknown_document_type_is_refused(): void
    {
        $path = $this->sheet("code,title,type\nMEMO-20200101-0001,Old memo,Nonexistent\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->expectsOutputToContain('no document type')
            ->assertSuccessful();

        $this->assertSame(0, Document::query()->count());
    }

    public function test_an_unknown_employee_id_is_refused(): void
    {
        $path = $this->sheet("code,title,uploader\nMEMO-20200101-0001,Old memo,EMP-9999\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])
            ->expectsOutputToContain('no account with employee ID')
            ->assertSuccessful();

        $this->assertSame(0, Document::query()->count());
    }

    public function test_a_missing_file_is_reported_rather_than_thrown(): void
    {
        $this->artisan('documents:import-register', ['path' => '/no/such/register.csv'])
            ->expectsOutputToContain('No readable file')
            ->assertFailed();
    }

    public function test_the_fallback_uploader_files_rows_that_name_nobody(): void
    {
        $user = User::factory()->create(['employee_id' => 'EMP-0001']);

        $path = $this->sheet("code,title\nMEMO-20200101-0001,Old memo\n");

        $this->artisan('documents:import-register', [
            'path' => $path,
            '--uploader' => 'EMP-0001',
            '--apply' => true,
        ])->assertSuccessful();

        $this->assertSame($user->id, Document::query()->sole()->user_id);
    }

    // ---- What it does to the series ----------------------------------------

    /**
     * The self-correcting half of `TrackingCodeService` finally used for what
     * it was built for: importing a history is all it takes for a series to
     * continue from where the paper trail left off.
     */
    public function test_an_imported_code_continues_the_series(): void
    {
        $type = $this->type();
        $today = Carbon::now()->format('Ymd');

        $path = $this->sheet("code,title,type\nMEMO-{$today}-0007,Seventh memo,MEMO\n");

        $this->artisan('documents:import-register', ['path' => $path, '--apply' => true])->assertSuccessful();

        $issued = app(TrackingCodeService::class)->issue($type);

        $this->assertSame("MEMO-{$today}-0008", $issued);
    }
}
