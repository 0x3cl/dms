<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Models\ActivityLog;
use App\Models\BackupSetting;
use App\Services\Backups\BackupArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `backups:prune`, and the one guard that makes a retention window safe.
 *
 * **The newest archive of each target is never pruned, whatever its age.** An
 * office that stops taking backups for a year still has the one it took, and a
 * window set to 30 days must not be what deletes it — the window says how much
 * history is kept, not "delete everything older than this". Without that guard
 * a quiet month leaves an install with no backup at all, which is precisely the
 * state the module exists to prevent.
 *
 * Zero is **off**, not "keep nothing". A column default read as a delete-all is
 * how an unconfigured number becomes the most destructive setting on the page.
 *
 * `--dry-run` rather than `--apply`, matching `files:purge`: a command that
 * unlinks other people's bytes says what it would do before it does it, and the
 * safe answer is the default.
 */
class BackupPruneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(BackupArchive::DISK);
    }

    /** An archive dated by its own filename, which is what the command reads. */
    private function archive(string $date, string $target, string $type = 'auto'): string
    {
        $suffix = $target === 'files' ? '_files.zip' : '.sql.gz';
        $path = "{$type}/{$date}/{$date}_020000_{$type}{$suffix}";

        Storage::disk(BackupArchive::DISK)->put($path, str_repeat('x', 16));

        return $path;
    }

    private function exists(string $path): bool
    {
        return Storage::disk(BackupArchive::DISK)->exists($path);
    }

    /** @param  array<string, mixed>  $attributes */
    private function schedule(array $attributes = []): void
    {
        $setting = BackupSetting::query()->orderBy('id')->first() ?? new BackupSetting;

        $setting->fill([
            'is_enabled' => true,
            'frequency' => 'daily',
            'targets' => ['database', 'files'],
            'times' => ['02:00'],
            'keep_for_days' => 30,
            ...$attributes,
        ])->save();
    }

    // -------------------------------------------------------------- the window

    /** Past the window goes; inside it stays. */
    public function test_an_archive_past_the_window_is_removed(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $old = $this->archive('2026-10-01', 'database');
        $recent = $this->archive('2026-12-05', 'database');
        $newest = $this->archive('2026-12-09', 'database');

        $this->artisan('backups:prune', ['--days' => 30])->assertExitCode(0);

        $this->assertFalse($this->exists($old));
        $this->assertTrue($this->exists($recent));
        $this->assertTrue($this->exists($newest));
    }

    /**
     * **The guard.** Every archive is past the window, and the newest of each
     * target is still there afterwards.
     */
    public function test_the_newest_archive_of_each_target_is_never_removed(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $oldDump = $this->archive('2025-01-01', 'database');
        $newerDump = $this->archive('2025-06-01', 'database');
        $oldFiles = $this->archive('2025-02-01', 'files');
        $newerFiles = $this->archive('2025-07-01', 'files');

        $this->artisan('backups:prune', ['--days' => 30]);

        $this->assertFalse($this->exists($oldDump));
        $this->assertFalse($this->exists($oldFiles));
        $this->assertTrue($this->exists($newerDump));
        $this->assertTrue($this->exists($newerFiles));
    }

    /** One archive, far past the window, is kept — there is nothing else. */
    public function test_a_single_ancient_archive_is_kept(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $only = $this->archive('2020-01-01', 'database');

        $this->artisan('backups:prune', ['--days' => 1]);

        $this->assertTrue($this->exists($only));
    }

    // ------------------------------------------------------------- the switches

    /** A dry run removes nothing and says what it would have removed. */
    public function test_a_dry_run_removes_nothing(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $old = $this->archive('2026-01-01', 'database');
        $this->archive('2026-12-09', 'database');

        $this->artisan('backups:prune', ['--days' => 30, '--dry-run' => true])
            ->expectsOutputToContain('would remove')
            ->assertExitCode(0);

        $this->assertTrue($this->exists($old));
    }

    /** Zero is off, and the command says so rather than emptying the folder. */
    public function test_a_zero_window_is_a_no_op_that_says_so(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $old = $this->archive('2020-01-01', 'database');
        $older = $this->archive('2019-01-01', 'database');

        $this->schedule(['keep_for_days' => BackupSetting::KEEP_FOREVER]);

        $this->artisan('backups:prune')
            ->expectsOutputToContain('Retention is off')
            ->assertExitCode(0);

        $this->assertTrue($this->exists($old));
        $this->assertTrue($this->exists($older));
    }

    /** With no option, the saved window is what applies. */
    public function test_the_saved_window_is_used_when_no_option_is_given(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $this->schedule(['keep_for_days' => 7]);

        $old = $this->archive('2026-11-01', 'database');
        $this->archive('2026-12-09', 'database');

        $this->artisan('backups:prune');

        $this->assertFalse($this->exists($old));
    }

    // -------------------------------------------------------------- the record

    /**
     * Each removal is on the activity trail with a null actor, so `actor_name`
     * reads `System` — the `PurgeTrashedFiles` precedent. A scheduled sweep that
     * deleted somebody's archive and recorded nobody would be the one gap in
     * this module's history.
     */
    public function test_each_removal_is_recorded_as_the_system(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $this->archive('2026-01-01', 'database');
        $this->archive('2026-12-09', 'database');

        $this->artisan('backups:prune', ['--days' => 30]);

        $row = ActivityLog::query()->where('action', ActivityAction::BackupDeleted->value)->sole();

        $this->assertNull($row->actor_id);
        $this->assertSame('System', $row->actor_name);
        $this->assertStringContainsString('30 days', $row->context['reason']);
    }

    /** A dry run records nothing either — it did nothing. */
    public function test_a_dry_run_records_nothing(): void
    {
        $this->travelTo('2026-12-10 09:00');

        $this->archive('2026-01-01', 'database');
        $this->archive('2026-12-09', 'database');

        $this->artisan('backups:prune', ['--days' => 30, '--dry-run' => true]);

        $this->assertSame(
            0,
            ActivityLog::query()->where('action', ActivityAction::BackupDeleted->value)->count(),
        );
    }

    /** An empty store is not an error. */
    public function test_an_empty_store_prunes_cleanly(): void
    {
        $this->artisan('backups:prune', ['--days' => 30])->assertExitCode(0);
    }
}
