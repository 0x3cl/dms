<?php

namespace Tests\Feature;

use App\Jobs\CreateBackup;
use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Services\Backups\BackupArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * When an automatic backup is due, and how many are queued when one was missed.
 *
 * `isDueAt()` compares `last_run_at` against the **latest already-passed** time
 * of the day rather than against each saved time in turn, and that is the whole
 * subtlety: a server off through three of the day's slots takes **one** backup
 * when it comes back, not three in a row at nine in the morning. Catching up on
 * every missed slot is the behaviour people assume a scheduler has and would
 * hate having.
 *
 * The monthly clamp is the other one worth holding onto. A schedule set to the
 * 31st has to run in February, so the day is clamped to the month's length —
 * otherwise a monthly backup set on a day most months do not have would quietly
 * never run, which is the failure mode this module exists to prevent.
 */
class BackupScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(BackupArchive::DISK);
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * `last_run_at` is deliberately not fillable — nothing in a request may
     * write it, and the command stamps it with `forceFill`. So this helper does
     * the same rather than widening the model for the convenience of a test.
     */
    private function schedule(array $attributes = []): BackupSetting
    {
        $lastRunAt = $attributes['last_run_at'] ?? null;
        unset($attributes['last_run_at']);

        $setting = BackupSetting::query()->orderBy('id')->first() ?? new BackupSetting;

        $setting->fill([
            'is_enabled' => true,
            'frequency' => 'daily',
            'targets' => ['database'],
            'weekdays' => [],
            'month_days' => [],
            'times' => ['02:00'],
            'keep_for_days' => 30,
            ...$attributes,
        ])->forceFill(['last_run_at' => $lastRunAt])->save();

        return $setting->refresh();
    }

    private function at(string $moment): Carbon
    {
        return Carbon::parse($moment);
    }

    // ----------------------------------------------------------- is it due

    /** Off is off, whatever the clock says. */
    public function test_a_disabled_schedule_is_never_due(): void
    {
        $this->assertFalse($this->schedule(['is_enabled' => false])->isDueAt($this->at('2026-12-10 09:00')));
    }

    /** Before the day's first saved time, nothing has come due yet. */
    public function test_nothing_is_due_before_the_first_saved_time(): void
    {
        $this->assertFalse($this->schedule()->isDueAt($this->at('2026-12-10 01:59')));
    }

    /** At it, and after it, it is. */
    public function test_a_daily_schedule_is_due_once_its_time_has_passed(): void
    {
        $setting = $this->schedule();

        $this->assertTrue($setting->isDueAt($this->at('2026-12-10 02:00')));
        $this->assertTrue($setting->isDueAt($this->at('2026-12-10 09:00')));
    }

    /** And not twice: a run recorded after that time settles the day's slot. */
    public function test_a_slot_already_run_is_not_due_again(): void
    {
        $setting = $this->schedule(['last_run_at' => $this->at('2026-12-10 02:00')]);

        $this->assertFalse($setting->isDueAt($this->at('2026-12-10 09:00')));
    }

    /** The next day's slot is a new one, however recently the last ran. */
    public function test_the_next_day_is_due_again(): void
    {
        $setting = $this->schedule(['last_run_at' => $this->at('2026-12-10 02:00')]);

        $this->assertTrue($setting->isDueAt($this->at('2026-12-11 02:00')));
    }

    /** Weekly runs on the days named and no others. */
    public function test_a_weekly_schedule_runs_only_on_its_own_days(): void
    {
        // 2026-12-10 is a Thursday (4); 2026-12-11 a Friday (5).
        $setting = $this->schedule(['frequency' => 'weekly', 'weekdays' => [5]]);

        $this->assertFalse($setting->isDueAt($this->at('2026-12-10 09:00')));
        $this->assertTrue($setting->isDueAt($this->at('2026-12-11 09:00')));
    }

    /**
     * Monthly on the 31st runs on 30 April, because the alternative is a
     * schedule that silently skips every short month.
     */
    public function test_a_monthly_schedule_on_the_31st_runs_on_the_last_day_of_a_short_month(): void
    {
        $setting = $this->schedule(['frequency' => 'monthly', 'month_days' => [31]]);

        $this->assertTrue($setting->isDueAt($this->at('2027-04-30 09:00')));
        $this->assertFalse($setting->isDueAt($this->at('2027-04-29 09:00')));
        $this->assertTrue($setting->isDueAt($this->at('2027-05-31 09:00')));
    }

    /**
     * **One run after downtime, not one per missed slot.** This is the test the
     * comparison against the latest passed time exists for.
     */
    public function test_a_scheduler_down_through_several_slots_queues_one_run(): void
    {
        Bus::fake();

        $this->schedule(['times' => ['02:00', '08:00', '14:00'], 'last_run_at' => null]);

        // Nine in the morning: 02:00 and 08:00 have both gone by.
        $this->travelTo($this->at('2026-12-10 09:00'));
        $this->artisan('backups:run-scheduled')->assertExitCode(0);

        $this->assertSame(1, BackupRun::query()->count());
        Bus::assertDispatchedTimes(CreateBackup::class, 1);

        // And running the scheduler again a minute later adds nothing.
        $this->travelTo($this->at('2026-12-10 09:01'));
        $this->artisan('backups:run-scheduled');

        $this->assertSame(1, BackupRun::query()->count());
    }

    /** The slot after it, though, is its own due moment. */
    public function test_the_next_slot_of_the_same_day_queues_again(): void
    {
        Bus::fake();

        $this->schedule(['times' => ['02:00', '14:00']]);

        $this->travelTo($this->at('2026-12-10 09:00'));
        $this->artisan('backups:run-scheduled');

        $this->travelTo($this->at('2026-12-10 14:00'));
        $this->artisan('backups:run-scheduled');

        $this->assertSame(2, BackupRun::query()->count());
    }

    // --------------------------------------------------------- what it queues

    /**
     * One run per target, and `last_run_at` stamped **once** however many there
     * are — two targets is two archives of one due moment, not two due moments.
     */
    public function test_both_targets_are_queued_and_the_moment_is_stamped_once(): void
    {
        Bus::fake();

        $this->schedule(['targets' => ['database', 'files']]);
        $this->travelTo($this->at('2026-12-10 09:00'));

        $this->artisan('backups:run-scheduled');

        $this->assertSame(2, BackupRun::query()->count());
        $this->assertSame(
            ['database', 'files'],
            BackupRun::query()->orderBy('target')->pluck('target')->all(),
        );

        $this->assertSame(
            '2026-12-10 09:00:00',
            BackupSetting::current()->last_run_at->toDateTimeString(),
        );
    }

    /** An automatic run has no requester, which is what `auto` means on the row. */
    public function test_an_automatic_run_names_nobody(): void
    {
        Bus::fake();

        $this->schedule();
        $this->travelTo($this->at('2026-12-10 09:00'));
        $this->artisan('backups:run-scheduled');

        $run = BackupRun::query()->sole();

        $this->assertSame('auto', $run->type);
        $this->assertNull($run->user_id);
        $this->assertNull($run->requested_by_name);
        $this->assertTrue($run->isAutomatic());
    }

    /**
     * With no Google account connected, a scheduled run asks for no copy — the
     * flag is snapshotted at creation precisely so that connecting or
     * disconnecting while a run sits in the queue cannot change what it does.
     */
    public function test_a_scheduled_run_snapshots_the_drive_decision(): void
    {
        Bus::fake();

        $this->schedule();
        $this->travelTo($this->at('2026-12-10 09:00'));
        $this->artisan('backups:run-scheduled');

        $this->assertNull(BackupRun::query()->sole()->drive_status);
    }

    /** Nothing due, nothing queued, and the command says so quietly. */
    public function test_nothing_is_queued_when_nothing_is_due(): void
    {
        Bus::fake();

        $this->schedule(['is_enabled' => false]);
        $this->travelTo($this->at('2026-12-10 09:00'));

        $this->artisan('backups:run-scheduled')->assertExitCode(0);

        Bus::assertNothingDispatched();
        $this->assertSame(0, BackupRun::query()->count());
    }
}
