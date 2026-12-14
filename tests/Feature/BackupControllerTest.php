<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Jobs\CreateBackup;
use App\Models\ActivityLog;
use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Models\User;
use App\Services\Backups\BackupArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Backups screen, and the five grants that reach it.
 *
 * Two of these tests are the ones that would actually have failed in
 * production, and they are the reason this file leads with them rather than
 * with the happy path:
 *
 * - **The page has to render on a bare install.** No `mysqldump`, no queue
 *   worker, no Google account, an empty archive directory and no settings row.
 *   That is the state of every install on the day this ships, and it is also
 *   what `RolePermissionAcceptanceTest` sweeps the module in — a page that only
 *   renders once somebody has configured it is a page nobody can configure.
 * - **Reading is not downloading.** A gzipped dump is every row this
 *   application holds — accounts, document bodies, share tokens — in one file,
 *   so `backups.read` must not carry it. Each action is asserted against a role
 *   holding only `backups.read`.
 */
class BackupControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(BackupArchive::DISK);
    }

    /** An account holding exactly the named backup permissions and nothing else. */
    private function administrator(string ...$actions): User
    {
        $role = Role::findOrCreate('Backups '.implode('-', $actions), 'web');

        foreach ($actions as $action) {
            $role->givePermissionTo(Permission::findOrCreate("backups.{$action}", 'web'));
        }

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** Put an archive on the disk, as a run would have. */
    private function archive(string $path, string $contents = 'gz'): string
    {
        Storage::disk(BackupArchive::DISK)->put($path, $contents);

        return $path;
    }

    // ------------------------------------------------------------- the page

    /**
     * The whole point of this one: nothing is configured, and the page still
     * answers. A settings row is not created either, because
     * `BackupSetting::current()` has to cope with its absence — the seeder runs
     * on a real install but a fresh deploy's first request may beat it.
     */
    public function test_the_page_renders_on_a_bare_install(): void
    {
        BackupSetting::query()->delete();
        config()->set('backups.mysqldump', '/nonexistent/mysqldump');

        $this->actingAs($this->administrator('read'))
            ->get('/backups')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('backups/index', false)
                ->where('driveConfigured', false)
                ->where('items.data', [])
                ->where('runs', []));
    }

    /**
     * The missing prerequisite is *named*, because the three failures are
     * noticed at three different moments and only one of them is visible from a
     * shell.
     */
    public function test_a_missing_dump_program_is_reported_as_a_problem(): void
    {
        config()->set('backups.mysqldump', '/nonexistent/mysqldump');

        $this->actingAs($this->administrator('read'))
            ->get('/backups')
            ->assertInertia(fn ($page) => $page->where('prerequisites.mysqldump.ok', false));
    }

    /** Archives are read from the disk, grouped into a folder per date. */
    public function test_the_listing_is_read_from_the_disk(): void
    {
        $this->archive('manual/2026-12-01/2026-12-01_020000_manual.sql.gz');
        $this->archive('auto/2026-12-02/2026-12-02_020000_auto_files.zip');

        $this->actingAs($this->administrator('read'))
            ->get('/backups')
            ->assertInertia(fn ($page) => $page->where('items.data', fn ($folders) => count($folders) === 2));
    }

    /** Opening a date folder lists that date's archives and no other's. */
    public function test_opening_a_folder_lists_only_its_own_archives(): void
    {
        $this->archive('manual/2026-12-01/2026-12-01_020000_manual.sql.gz');
        $this->archive('manual/2026-12-01/2026-12-01_020000_manual_files.zip');
        $this->archive('auto/2026-12-02/2026-12-02_020000_auto.sql.gz');

        $this->actingAs($this->administrator('read'))
            ->get('/backups?folder=2026-12-01')
            ->assertInertia(fn ($page) => $page->where('items.data', fn ($files) => count($files) === 2));
    }

    /**
     * The summary is the first thing on the page and it reads the **archives**,
     * not the runs: a run row says an attempt was made, where the only thing
     * worth reassuring anybody about is a file that exists and can be
     * downloaded.
     */
    public function test_the_summary_counts_what_is_actually_on_the_disk(): void
    {
        $this->archive('manual/2026-12-01/2026-12-01_020000_manual.sql.gz', 'four');
        $this->archive('auto/2026-12-02/2026-12-02_020000_auto_files.zip', 'zipbytes');

        $this->actingAs($this->administrator('read'))
            ->get('/backups')
            ->assertInertia(fn ($page) => $page
                ->where('summary.count', 2)
                ->where('summary.size', 12)
                // The moment in the *name*, never the mtime — the files were
                // written just now and the newest still reads as December 2nd.
                ->where('summary.last_at', '2026-12-02 02:00:00')
                ->where('summary.database_at', '2026-12-01 02:00:00')
                ->where('summary.files_at', '2026-12-02 02:00:00'));
    }

    /**
     * Half a backup is named as such. The two archives are only useful
     * together, so a store holding one of them is not "backed up" — and the
     * page says which half is missing rather than reporting a green tick.
     */
    public function test_the_summary_reports_a_missing_half_as_absent(): void
    {
        $this->archive('manual/2026-12-01/2026-12-01_020000_manual.sql.gz');

        $this->actingAs($this->administrator('read'))
            ->get('/backups')
            ->assertInertia(fn ($page) => $page
                ->where('summary.database_at', '2026-12-01 02:00:00')
                ->where('summary.files_at', null));
    }

    /**
     * The next run is a projection of the saved schedule and is null while
     * automatic backups are off — conflating "a schedule describes this" with
     * "this will happen" would turn a configuration into a reassurance, which
     * is what the prerequisites strip exists to keep separate.
     */
    public function test_the_summary_projects_the_next_scheduled_run(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $this->actingAs($this->administrator('read', 'write'))->put('/backups', [
            'is_enabled' => true,
            'frequency' => 'daily',
            'targets' => ['database'],
            'times' => ['02:00'],
            'keep_for_days' => 30,
        ]);

        $this->get('/backups')->assertInertia(fn ($page) => $page
            ->where('summary.enabled', true)
            // 02:00 today has gone, so the next one is tomorrow's.
            ->where('summary.next_at', '2026-12-11 02:00:00'));
    }

    /** And off is off, with nothing projected. */
    public function test_a_disabled_schedule_projects_no_next_run(): void
    {
        $this->actingAs($this->administrator('read'))
            ->get('/backups')
            ->assertInertia(fn ($page) => $page
                ->where('summary.enabled', false)
                ->where('summary.next_at', null));
    }

    // ------------------------------------------------------- per-action gates

    /**
     * Read is read. Each of the other four actions is refused to a role holding
     * only `backups.read` — and `download` is in that list deliberately, which
     * is the separation this module exists to make.
     */
    public function test_read_alone_reaches_nothing_else(): void
    {
        $reader = $this->administrator('read');
        $path = $this->archive('manual/2026-12-01/2026-12-01_020000_manual.sql.gz');

        /*
         * A refused *page* renders a 403; a refused action redirects back with
         * the error flash the shell already watches for, because an Inertia XHR
         * shown a raw 403 body shows the reader nothing at all. That is this
         * application's own answer to a permission failure (bootstrap/app.php),
         * so these assert it rather than a status reasoned out from the gate.
         */
        foreach ([
            ['put', '/backups', []],
            ['post', '/backups', ['targets' => ['database']]],
            ['post', '/backups/sync-to-drive', []],
            ['post', '/backups/confirm-code', ['purpose' => 'backup']],
            ['post', '/backups/delete', []],
        ] as [$method, $url, $payload]) {
            $this->actingAs($reader)
                ->from('/backups')
                ->{$method}($url, $payload)
                ->assertRedirect('/backups')
                ->assertSessionHas('error');
        }

        $this->actingAs($reader)->get("/backups/download/{$path}")->assertForbidden();
    }

    /** And nobody signed out reaches any of it. */
    public function test_a_visitor_reaches_nothing(): void
    {
        $this->get('/backups')->assertRedirect('/login');
    }

    // ------------------------------------------------------------ the schedule

    /** Enabling with nothing to back up is refused: it would schedule nothing. */
    public function test_an_enabled_schedule_must_name_a_target(): void
    {
        $this->actingAs($this->administrator('read', 'write'))
            ->put('/backups', [
                'is_enabled' => true,
                'frequency' => 'daily',
                'targets' => [],
                'times' => ['02:00'],
                'keep_for_days' => 30,
            ])
            ->assertSessionHasErrors('targets');
    }

    /** Weekly with no day named is the same emptiness, one level down. */
    public function test_a_weekly_schedule_must_name_a_day(): void
    {
        $this->actingAs($this->administrator('read', 'write'))
            ->put('/backups', [
                'is_enabled' => true,
                'frequency' => 'weekly',
                'targets' => ['database'],
                'weekdays' => [],
                'times' => ['02:00'],
                'keep_for_days' => 30,
            ])
            ->assertSessionHasErrors('weekdays');
    }

    /**
     * There is a ceiling on how many times a day, and it is the model's own
     * constant rather than a number written here, so raising it is one edit.
     */
    public function test_more_times_than_the_ceiling_is_refused(): void
    {
        $times = array_map(
            fn (int $hour): string => sprintf('%02d:00', $hour),
            range(1, BackupSetting::MAX_TIMES + 1),
        );

        $this->actingAs($this->administrator('read', 'write'))
            ->put('/backups', [
                'is_enabled' => true,
                'frequency' => 'daily',
                'targets' => ['database'],
                'times' => $times,
                'keep_for_days' => 30,
            ])
            ->assertSessionHasErrors('times');
    }

    /** A saved schedule is one row, and the change is on the activity trail. */
    public function test_saving_the_schedule_writes_one_row_and_one_trail_entry(): void
    {
        $this->actingAs($this->administrator('read', 'write'))
            ->put('/backups', [
                'is_enabled' => true,
                'frequency' => 'weekly',
                'targets' => ['database', 'files'],
                'weekdays' => [1, 3],
                'times' => ['02:00'],
                'keep_for_days' => 14,
            ])
            ->assertSessionHas('success');

        $setting = BackupSetting::query()->sole();

        $this->assertTrue($setting->is_enabled);
        $this->assertSame([1, 3], $setting->weekdays);
        $this->assertSame(14, $setting->keep_for_days);

        $this->assertDatabaseHas('activity_logs', [
            'action' => ActivityAction::BackupScheduleChanged->value,
        ]);
    }

    // ----------------------------------------------------------- backing up

    /** One target, one run, one job — and two targets, two of each. */
    public function test_each_target_is_queued_as_its_own_run(): void
    {
        Bus::fake();

        $this->actingAs($this->administrator('read', 'create'))
            ->post('/backups', ['targets' => ['database', 'files']])
            ->assertSessionHas('success');

        $this->assertSame(2, BackupRun::query()->count());
        $this->assertSame(
            ['database', 'files'],
            BackupRun::query()->orderBy('target')->pluck('target')->all(),
        );

        Bus::assertDispatchedTimes(CreateBackup::class, 2);
    }

    /** Asking for nothing is refused with the sentence the dialog shows. */
    public function test_backing_up_nothing_is_refused(): void
    {
        Bus::fake();

        $this->actingAs($this->administrator('read', 'create'))
            ->post('/backups', ['targets' => []])
            ->assertSessionHasErrors('targets');

        Bus::assertNothingDispatched();
    }

    /**
     * The requester is snapshotted beside the key, so "who took this backup"
     * survives the account being closed — the convention every audit row in
     * this application follows.
     */
    public function test_a_run_snapshots_who_asked_for_it(): void
    {
        Bus::fake();
        $administrator = $this->administrator('read', 'create');

        $this->actingAs($administrator)->post('/backups', ['targets' => ['database']]);

        $run = BackupRun::query()->sole();

        $this->assertSame($administrator->id, $run->user_id);
        $this->assertSame($administrator->name, $run->requested_by_name);
    }

    /**
     * With no Google account connected, a run is not marked as awaiting a copy
     * — `drive_status` doubles as the request flag, so a stray `queued` here
     * would leave the page reporting a copy that nothing will ever make.
     */
    public function test_with_no_google_account_a_run_asks_for_no_copy(): void
    {
        Bus::fake();

        $this->actingAs($this->administrator('read', 'create'))
            ->post('/backups', ['targets' => ['database']]);

        $this->assertNull(BackupRun::query()->sole()->drive_status);
    }

    /**
     * And *asking* for one is refused outright rather than quietly ignored.
     *
     * The dialog does not offer the control with no account connected, but a
     * control a page merely hides is a rule only the page keeps — and silently
     * dropping the request would leave somebody believing an off-site copy was
     * made, which is the one belief this module must not create falsely.
     */
    public function test_asking_for_a_copy_with_no_google_account_is_refused(): void
    {
        Bus::fake();

        $this->actingAs($this->administrator('read', 'create'))
            ->post('/backups', ['targets' => ['database'], 'copy_to_drive' => true])
            ->assertSessionHasErrors('copy_to_drive');

        Bus::assertNothingDispatched();
        $this->assertSame(0, BackupRun::query()->count());
    }

    // ----------------------------------------------------------- downloading

    /** The ordinary case, and the activity row that records the copy leaving. */
    public function test_an_archive_downloads_and_is_recorded(): void
    {
        $path = $this->archive('manual/2026-12-01/2026-12-01_020000_manual.sql.gz', 'dump');

        $this->actingAs($this->administrator('read', 'download'))
            ->get("/backups/download/{$path}")
            ->assertOk()
            ->assertDownload('2026-12-01_020000_manual.sql.gz');

        $this->assertDatabaseHas('activity_logs', ['action' => ActivityAction::Downloaded->value]);
    }

    /**
     * Anything that is not a name this module generated is a 404 — asserted
     * before the disk is touched, which is what makes the pattern the whole
     * traversal defence rather than one check among several.
     */
    public function test_a_name_this_module_did_not_generate_is_not_served(): void
    {
        $this->archive('manual/2026-12-01/2026-12-01_020000_manual.sql.gz');
        $reader = $this->administrator('read', 'download');

        // Right shape, wrong type segment.
        $this->actingAs($reader)
            ->get('/backups/download/weekly/2026-12-01/2026-12-01_020000_manual.sql.gz')
            ->assertNotFound();

        // A real archive under a name the pattern does not admit.
        $this->archive('manual/2026-12-01/notes.txt');
        $this->actingAs($reader)
            ->get('/backups/download/manual/2026-12-01/notes.txt')
            ->assertNotFound();

        // And a date that is not a date.
        $this->actingAs($reader)
            ->get('/backups/download/manual/not-a-date/2026-12-01_020000_manual.sql.gz')
            ->assertNotFound();
    }

    /**
     * Traversal, stated as its own test because it is the thing the pattern is
     * for. Both the encoded and the bare form are refused, and the second is
     * refused by the router before the controller is reached — which is the
     * answer either way, and the test says so rather than asserting a status it
     * has reasoned out.
     */
    public function test_traversal_is_refused(): void
    {
        $reader = $this->administrator('read', 'download');

        $this->actingAs($reader)
            ->get('/backups/download/manual/2026-12-01/..%2F..%2F..%2F.env')
            ->assertNotFound();

        $this->actingAs($reader)
            ->get('/backups/download/manual/2026-12-01/../../.env')
            ->assertNotFound();
    }

    /** An archive that is gone answers 404 rather than a stream of nothing. */
    public function test_a_missing_archive_is_not_found(): void
    {
        $this->actingAs($this->administrator('read', 'download'))
            ->get('/backups/download/manual/2026-12-01/2026-12-01_020000_manual.sql.gz')
            ->assertNotFound();
    }

    /** No activity row is written for a download that did not happen. */
    public function test_a_refused_download_records_nothing(): void
    {
        $this->actingAs($this->administrator('read', 'download'))
            ->get('/backups/download/manual/2026-12-01/notes.txt')
            ->assertNotFound();

        $this->assertSame(0, ActivityLog::query()->where('action', ActivityAction::Downloaded->value)->count());
    }
}
