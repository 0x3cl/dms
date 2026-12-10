<?php

namespace Database\Seeders;

use App\Models\BackupSetting;
use Illuminate\Database\Seeder;

/**
 * The backup schedule. One row, for the whole application.
 *
 * **Disabled out of the box, and that is the decision rather than the default.**
 * Automatic backups need a supervised queue worker and a `schedule:run` cron,
 * and a fresh install has neither. Seeding this enabled would queue a run every
 * night that nothing ever picks up — so the first thing an administrator would
 * see on the Backups page is a column of jobs stuck at "queued", which reads as
 * a broken module rather than as an unconfigured one. The page says what is
 * missing instead, and turning the schedule on is one tick once it is fixed.
 *
 * The rest is a sensible shape to turn on rather than a policy: both targets,
 * once a night at 02:00, kept for 30 days — the same window `files:purge`
 * already uses for trashed files, so an office has one number to think about
 * rather than two.
 *
 * Idempotent, and it does **not** overwrite a schedule an administrator has
 * since edited. There is deliberately no repair clause of the kind
 * `UploadSettingSeeder` carries for a policy permitting nothing: every state of
 * this row is a state somebody could have meant, including disabled.
 */
class BackupSettingSeeder extends Seeder
{
    public function run(): void
    {
        BackupSetting::query()->firstOrCreate([], [
            'is_enabled' => false,
            'frequency' => 'daily',
            'targets' => ['database', 'files'],
            'times' => ['02:00'],
            'keep_for_days' => 30,
        ]);
    }
}
