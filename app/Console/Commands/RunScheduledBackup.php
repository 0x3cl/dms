<?php

namespace App\Console\Commands;

use App\Jobs\CreateBackup;
use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Services\Backups\GoogleDriveFilesystemFactory;
use Illuminate\Console\Command;

/**
 * Queue the automatic backups the saved schedule asks for, when it is due.
 *
 * Runs **every minute** and almost always does nothing. The cadence in
 * `routes/console.php` is deliberately not the office's cadence: the schedule
 * lives in a database row an administrator edits, so a cron entry that encoded
 * it would have to be rewritten on every change — and would be wrong, silently,
 * until somebody noticed a backup had stopped happening.
 *
 * Two invariants, and both are about not producing extra runs.
 *
 * **`last_run_at` is stamped once per due moment**, before anything is queued
 * and whatever number of targets the schedule asks for. Stamping it per target
 * would make the second target's dispatch look like a second due moment; not
 * stamping it until the runs finished would queue the same backup again on the
 * next tick, sixty seconds later, for as long as the first took.
 *
 * **`drive_status` is snapshotted here**, at creation, rather than read by the
 * mirror when it eventually runs. So disconnecting the Google account while a
 * run is queued cannot change what that run does — it was asked for under one
 * configuration and it finishes under it.
 *
 * `saveQuietly()` keeps the stamp out of the model's events: it is scheduler
 * bookkeeping, not an edit anybody made, and an administrator reading "last
 * changed by" on this row should see the person who set the schedule.
 */
class RunScheduledBackup extends Command
{
    protected $signature = 'backups:run-scheduled';

    protected $description = 'Queue the automatic backups the saved schedule asks for, when it is due';

    public function handle(GoogleDriveFilesystemFactory $drive): int
    {
        $setting = BackupSetting::query()->first();
        $now = now();

        if ($setting === null || ! $setting->isDueAt($now)) {
            return self::SUCCESS;
        }

        $setting->forceFill(['last_run_at' => $now])->saveQuietly();

        $targets = $setting->scheduledTargets();
        $driveStatus = $drive->isConfigured() ? 'queued' : null;

        foreach ($targets as $target) {
            CreateBackup::dispatch(BackupRun::query()->create([
                'type' => 'auto',
                'target' => $target,
                // No requester, and deliberately no 'System' stand-in: the
                // notification renders a face from a name, and a word that is
                // not a person gets initials in a circle beside real people.
                'user_id' => null,
                'requested_by_name' => null,
                'drive_status' => $driveStatus,
            ]));
        }

        $this->components->info(sprintf(
            'Queued %d automatic backup%s (%s).',
            count($targets),
            count($targets) === 1 ? '' : 's',
            implode(', ', $targets),
        ));

        return self::SUCCESS;
    }
}
