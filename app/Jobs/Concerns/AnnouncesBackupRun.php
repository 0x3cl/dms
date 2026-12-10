<?php

namespace App\Jobs\Concerns;

use App\Enums\ActivityAction;
use App\Events\BackupRunProgressed;
use App\Models\ActivityLog;
use App\Models\BackupRun;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Throwable;

/**
 * The two things a backup job does besides the backup, and the one rule both
 * obey: **neither may ever decide whether the work succeeded.**
 *
 * This is the hardest-won part of the module, and it is worth stating plainly
 * because the failure is invisible. {@see BackupRunProgressed} is
 * `ShouldBroadcastNow`, so it goes out synchronously inside the job — and with
 * Reverb down, or misconfigured, or simply not started, the dispatch **throws**.
 * Unguarded, the consequences are both wrong and both silent:
 *
 * - announcing "processing, 0%" throws before `mysqldump` is ever reached, so
 *   the run is marked failed with a websocket error and no backup is attempted;
 * - and a dispatch from *inside* a `try` around the dump would report a
 *   perfectly good archive as a failure, because the only exception the caller
 *   saw came from telling somebody about it.
 *
 * `ActivityLog::record()` has the same shape — it dispatches
 * `ActivityTrailUpdated`, also `ShouldBroadcastNow`, with no guard of its own.
 * That is right for every other caller, which is inside an HTTP request where
 * the throw is visible and arguably wanted; it is wrong here. Guarding it at
 * this seam rather than in the model is deliberate, and narrow: a global guard
 * is probably the better eventual answer, and it would change the behaviour of
 * every writer in the application, which is not a change to make inside a
 * backup feature.
 *
 * So: both log and swallow, and the job carries on.
 */
trait AnnouncesBackupRun
{
    /**
     * Tell the page a run moved.
     *
     * Failure here is a logged warning and nothing else. Nobody's backup is
     * worth less because the progress bar did not update.
     */
    protected function announce(BackupRun $run): void
    {
        try {
            BackupRunProgressed::dispatch($run);
        } catch (Throwable $exception) {
            Log::warning('A backup\'s progress could not be broadcast.', [
                'backup_run_id' => $run->id,
                'status' => $run->status,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Write an audit row from inside a job.
     *
     * Same guard, same reason: the row matters, and it matters less than the
     * archive. A trail that is missing one entry because a websocket was down is
     * a gap; a backup that did not happen because a websocket was down is a
     * disaster that looks like a gap.
     *
     * @param  array<string, mixed>  $context
     */
    protected function audit(?User $actor, ActivityAction $action, BackupRun $run, array $context = []): void
    {
        try {
            ActivityLog::record($actor, $action, $run, $context);
        } catch (Throwable $exception) {
            Log::warning('A backup\'s activity row could not be written.', [
                'backup_run_id' => $run->id,
                'action' => $action->value,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Who hears about a run.
     *
     * A **manual** run reports to the person who asked for it, and to nobody
     * else: they are standing in front of the page waiting for it, and a backup
     * somebody else requested is not news.
     *
     * An **automatic** one has no requester, so it reports to everybody who may
     * read the Backups page. That is the whole point of the notification: a
     * scheduled backup that failed at two in the morning is the one failure this
     * module can have that nobody would otherwise notice, and "nobody asked for
     * it" is exactly why it needs an audience.
     *
     * The permission is checked for existence first, because `User::permission()`
     * throws on a permission that has never been created — which is the state of
     * an install mid-migration, and not a reason to fail a backup.
     *
     * @return Collection<int, User>
     */
    protected function recipients(BackupRun $run): Collection
    {
        if ($run->user_id !== null) {
            return User::query()->whereKey($run->user_id)->get();
        }

        if (! Permission::query()->where('name', 'backups.read')->exists()) {
            return new Collection;
        }

        return User::permission('backups.read')->get();
    }

    /** What this target is called in a sentence somebody reads. */
    protected static function label(string $target): string
    {
        return $target === 'files' ? 'uploaded files' : 'database';
    }
}
