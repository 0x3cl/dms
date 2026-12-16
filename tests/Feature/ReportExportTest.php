<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\DocumentDownload;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two evidence reports, as files.
 *
 * What is worth pinning is not the format — a CSV writer can hardly surprise
 * anybody — but the three properties that make an export different from a
 * screen: it is behind the screen's own grant, it carries exactly the rows
 * the filters asked for, and a value somebody typed cannot become a formula
 * in the spreadsheet an administrator opens it in.
 */
class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::SUPERADMIN);

        return $user;
    }

    private function body($response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    // --------------------------------------------------------- the grant

    public function test_the_download_register_export_needs_its_own_permission(): void
    {
        $staff = User::factory()->create();
        $staff->assignRole(Roles::STAFF);

        $this->actingAs($staff)->get('/admin/download-logs/export')->assertForbidden();
    }

    public function test_the_activity_export_needs_its_own_permission(): void
    {
        $staff = User::factory()->create();
        $staff->assignRole(Roles::STAFF);

        $this->actingAs($staff)->get('/activity-trails/export')->assertForbidden();
    }

    // ---------------------------------------------------------- the rows

    public function test_the_download_register_exports_what_is_on_screen(): void
    {
        $admin = $this->admin();
        $document = Document::factory()->create([
            'user_id' => $admin->id,
            'uploader_name' => $admin->name,
            'title' => 'Annual Report',
        ]);

        DocumentDownload::query()->create([
            'document_id' => $document->id,
            'user_id' => $admin->id,
            'user_name' => 'Juan Dela Cruz',
            'user_employee_id' => '826',
            'division_name' => 'Research',
            'section_name' => 'Records',
            'ip_address' => '10.0.0.5',
            'downloaded_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get('/admin/download-logs/export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));

        $csv = $this->body($response->baseResponse);

        $this->assertStringContainsString('Juan Dela Cruz', $csv);
        $this->assertStringContainsString('Annual Report', $csv);
        $this->assertStringContainsString($document->code, $csv);
        // The one value this report exists to carry and the document trail
        // deliberately does not.
        $this->assertStringContainsString('10.0.0.5', $csv);
    }

    /** The export is the filtered rows, not the table. */
    public function test_the_search_narrows_the_file(): void
    {
        $admin = $this->admin();
        $document = Document::factory()->create(['user_id' => $admin->id, 'uploader_name' => $admin->name]);

        foreach (['Juan Dela Cruz', 'Maria Santos'] as $name) {
            DocumentDownload::query()->create([
                'document_id' => $document->id,
                'user_id' => $admin->id,
                'user_name' => $name,
                'downloaded_at' => now(),
            ]);
        }

        $csv = $this->body($this->actingAs($admin)->get('/admin/download-logs/export?search=Maria')->baseResponse);

        $this->assertStringContainsString('Maria Santos', $csv);
        $this->assertStringNotContainsString('Juan Dela Cruz', $csv);
    }

    public function test_the_activity_trail_exports_its_snapshots(): void
    {
        $admin = $this->admin();

        ActivityLog::query()->create([
            'actor_id' => $admin->id,
            'actor_name' => 'Juan Dela Cruz',
            'division_name' => 'Research',
            'section_name' => 'Records',
            'subject_type' => 'file',
            'subject_label' => 'budget.xlsx',
            'action' => ActivityAction::Downloaded->value,
            'occurred_at' => now(),
        ]);

        $csv = $this->body($this->actingAs($admin)->get('/activity-trails/export')->baseResponse);

        $this->assertStringContainsString('Juan Dela Cruz', $csv);
        $this->assertStringContainsString('budget.xlsx', $csv);
        $this->assertStringContainsString('Research', $csv);
    }

    public function test_the_action_filter_narrows_the_activity_file(): void
    {
        $admin = $this->admin();

        foreach ([ActivityAction::Downloaded, ActivityAction::Previewed] as $action) {
            ActivityLog::query()->create([
                'actor_id' => $admin->id,
                'actor_name' => 'Juan Dela Cruz',
                'subject_type' => 'file',
                'subject_label' => $action->value.'-subject.pdf',
                'action' => $action->value,
                'occurred_at' => now(),
            ]);
        }

        $csv = $this->body($this->actingAs($admin)
            ->get('/activity-trails/export?action='.ActivityAction::Downloaded->value)->baseResponse);

        $this->assertStringContainsString('downloaded-subject.pdf', $csv);
        $this->assertStringNotContainsString('previewed-subject.pdf', $csv);
    }

    // ------------------------------------------------------ the spreadsheet

    /**
     * A title beginning `=` is a formula in Excel, and this report is opened
     * by administrators. The cell is written as text instead.
     */
    public function test_a_value_that_looks_like_a_formula_is_defused(): void
    {
        $admin = $this->admin();

        ActivityLog::query()->create([
            'actor_id' => $admin->id,
            'actor_name' => '=cmd|/c calc',
            'subject_type' => 'file',
            'subject_label' => 'ordinary.pdf',
            'action' => ActivityAction::Downloaded->value,
            'occurred_at' => now(),
        ]);

        $csv = $this->body($this->actingAs($admin)->get('/activity-trails/export')->baseResponse);

        $this->assertStringNotContainsString(',=cmd', $csv);
        $this->assertStringContainsString("\t=cmd|/c calc", $csv);
    }

    /** Excel on Windows reads a BOM-less UTF-8 file as its legacy code page. */
    public function test_the_file_carries_a_byte_order_mark(): void
    {
        $csv = $this->body($this->actingAs($this->admin())->get('/activity-trails/export')->baseResponse);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
    }
}
