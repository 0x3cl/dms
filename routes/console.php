<?php

use App\Jobs\RecordBackupHeartbeat;
use App\Services\Backups\BackupPrerequisites;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Everything scheduled here needs a real cron entry running
 * `php artisan schedule:run` for it to fire at all. The backups module also
 * needs a supervised `queue:work`, because its archives are produced on the
 * queue — see documentation/modules/backups.md for both lines, and
 * `php artisan backups:doctor` for whether this server has them.
 *
 * This file used to say "nothing is queued in this application", which was true
 * until backups landed and is the reason that sentence is gone rather than
 * qualified: a comment stating an invariant the code no longer holds is worse
 * than no comment, because somebody will rely on it.
 */

/*
 * Clear out long-trashed files and superseded document uploads.
 *
 * Weekly rather than nightly: the point is to stop storage growing without
 * bound, not to erase things promptly, and a longer gap means a mistake has
 * longer to be noticed. The command keeps anything a document, a share or a
 * live share link still points at, whatever its age.
 */
Schedule::command('files:purge --days=30 --orphans')
    ->weeklyOn(0, '02:00')
    ->withoutOverlapping();

/*
 * Automatic backups.
 *
 * Every minute, and almost always a no-op. The cadence the office actually
 * chose lives in `backup_settings`, which an administrator edits — so encoding
 * it here would mean rewriting a cron entry on every change, and being silently
 * wrong until somebody noticed a backup had stopped happening. The command asks
 * the row whether this minute is a due moment.
 *
 * `withoutOverlapping()` because a dump can outlive a minute, and a second
 * invocation would read a `last_run_at` the first has not written yet.
 */
Schedule::command('backups:run-scheduled')
    ->everyMinute()
    ->withoutOverlapping();

/*
 * The retention sweep. Nightly, after the usual 02:00 backup window, so a
 * fresh archive is already on disk before anything old is removed.
 *
 * It never removes the newest archive of a target whatever the window says, and
 * it never touches the off-site copy; see App\Console\Commands\PruneBackups.
 */
Schedule::command('backups:prune')
    ->dailyAt('03:30')
    ->withoutOverlapping();

/*
 * The two heartbeats the Backups page reads to say whether this server can
 * actually take a backup.
 *
 * They are a pair of one-line writes, and they are the only way to tell a
 * queued run apart from a queued run nothing will ever pick up — which from the
 * row alone look identical, and which are the whole question an administrator
 * is asking when a backup has not appeared.
 *
 * The worker's is a **queued job**, because the only thing that can prove a
 * worker is running is a worker doing something. The scheduler's is written
 * here, directly, for the same reason read the other way round.
 */
/*
 * Chase what nobody else can clear.
 *
 * Weekly rather than daily, and on a Monday morning: the acknowledgement is
 * somebody's own act, so the reminder is a prompt at the start of a working
 * week and not a thing that arrives while they are reading yesterday's. The
 * command refuses to chase the same person about the same document twice
 * inside its window whatever the schedule says — see RemindUnacknowledged,
 * where the window lives, because a schedule and a guard disagreeing about
 * how often somebody is asked is how the guard stops being read.
 */
Schedule::command('documents:remind --apply')
    ->weeklyOn(1, '08:00')
    ->withoutOverlapping();

Schedule::job(new RecordBackupHeartbeat)->everyMinute();

Schedule::call(fn () => Cache::forever(BackupPrerequisites::SCHEDULER_HEARTBEAT, now()->timestamp))
    ->everyMinute()
    ->name('backups-scheduler-heartbeat');
