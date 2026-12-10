<?php

namespace App\Jobs;

use App\Enums\ActivityAction;
use App\Enums\NotificationKind;
use App\Jobs\Concerns\AnnouncesBackupRun;
use App\Models\BackupRun;
use App\Notifications\BackupRunReported;
use App\Services\Backups\BackupArchive;
use App\Services\Backups\BackupCreator;
use App\Services\Backups\DatabaseBackupService;
use App\Services\Backups\FileBackupService;
use App\Services\Backups\GoogleDriveFilesystemFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Produce one archive, for one target, and account for it either way.
 *
 * One job for both targets rather than two, because everything except the bytes
 * is identical: the row, the status, the progress, the notification, the audit
 * entry, the off-site hand-off, and both of the invariants below. The creator is
 * looked up from {@see CREATORS}, which is the only thing that varies.
 *
 * ## Two invariants, and they are one decision read from two ends
 *
 * `$tries = 1` **and** a `failed()` hook. Together they mean:
 *
 * - **no run is ever orphaned at `processing`.** Whatever kills the job — the
 *   timeout, a fatal error, a worker restart, an out-of-memory kill — the hook
 *   reconciles the row, so the page never shows an eternal "Creating backup…
 *   0%" that nothing will ever move. That state is the worst available answer,
 *   because it is indistinguishable from a backup still running.
 * - **a killed dump is never retried into a second archive.** A retry would
 *   start a fresh `mysqldump` over a database that may be mid-dump already, and
 *   leave two half-written archives for one run. One attempt, reconciled
 *   honestly, is what a register wants.
 *
 * ## Why the Drive copy is a separate job
 *
 * Two reasons, and both are about not letting the off-site leg reach back into
 * the local one. An upload of tens of megabytes does not fit in this job's
 * timeout, and a Drive failure must not be able to touch a backup that has
 * already succeeded — so the mirror runs under its own timeout, its own retries,
 * and a standing rule that it may write only the `drive_*` columns.
 */
class CreateBackup implements ShouldQueue
{
    use AnnouncesBackupRun, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The creator for each target.
     *
     * @var array<string, class-string<BackupCreator>>
     */
    public const CREATORS = [
        'database' => DatabaseBackupService::class,
        'files' => FileBackupService::class,
    ];

    /**
     * Deliberately under the queue connection's `retry_after`, so a slow dump is
     * never picked up a second time while the first is still running.
     *
     * The connection's window is sized for the *longest* job on it, which is the
     * Drive upload at 1500s — this one keeps its own tight bound instead,
     * because a dump that has not finished in 85 seconds on an office database
     * has gone wrong rather than slow. If a store ever genuinely outgrows this,
     * raise `DB_QUEUE_RETRY_AFTER` **and then** this timeout, in that order:
     * the reverse leaves a window where the job outlives its own lease.
     */
    public int $timeout = 85;

    public int $tries = 1;

    public function __construct(public readonly BackupRun $backupRun) {}

    public function handle(BackupArchive $archive): void
    {
        $run = $this->backupRun->fresh();

        if ($run === null || in_array($run->status, ['completed', 'failed'], true)) {
            // Already accounted for. Nothing to do, and nothing to say about it.
            return;
        }

        $creator = app(self::CREATORS[$run->target] ?? DatabaseBackupService::class);

        $run->update(['status' => 'processing', 'started_at' => now(), 'progress' => 0]);
        $this->announce($run);

        try {
            $path = $creator->create($run->type, function (int $progress) use ($run): void {
                // Only ever forward. A creator's estimate can wobble, and a bar
                // that goes backwards reads as a stall.
                if ($progress > $run->progress) {
                    $run->update(['progress' => $progress]);
                    $this->announce($run);
                }
            });
        } catch (Throwable $exception) {
            $this->markFailed($run, $exception->getMessage());

            return;
        }

        $run->update([
            'status' => 'completed',
            'progress' => 100,
            'path' => $path,
            // Read back rather than counted as we wrote: the size on disk is the
            // size somebody is about to download.
            'size' => $archive->disk()->size($path),
            'completed_at' => now(),
        ]);

        $this->announce($run);
        $this->audit($run->user, ActivityAction::BackupCompleted, $run, [
            'target' => $run->target,
            'type' => $run->type,
            'size' => $run->size,
        ]);

        Notification::send($this->recipients($run), new BackupRunReported(
            $run,
            NotificationKind::BackupReady,
            basename($path).' is ready to download.',
        ));

        $this->mirrorToGoogleDrive($run);
    }

    /**
     * Whatever kills the job must not leave the run at `processing`.
     *
     * Guarded against a status that has already been settled, because the
     * ordinary failure path above has already done this work and a second
     * notification about one failure is noise.
     */
    public function failed(?Throwable $exception): void
    {
        $run = $this->backupRun->fresh();

        if ($run === null || in_array($run->status, ['completed', 'failed'], true)) {
            return;
        }

        $this->markFailed(
            $run,
            $exception?->getMessage() ?? 'The backup stopped before it finished.',
        );
    }

    /**
     * Hand a finished archive to the mirror, or say why it was not.
     *
     * `skipped` rather than `failed` where no account is connected: nothing went
     * wrong, the copy was asked for and there is nowhere to put it. The
     * distinction is what stops the page reporting a configuration gap as a
     * fault — the same reasoning as the prerequisites strip.
     */
    private function mirrorToGoogleDrive(BackupRun $run): void
    {
        if ($run->drive_status !== 'queued') {
            return;
        }

        if (! app(GoogleDriveFilesystemFactory::class)->isConfigured()) {
            $run->update([
                'drive_status' => 'skipped',
                'drive_error' => 'No Google account is connected, so the backup was kept on this server only.',
            ]);
            $this->announce($run);

            return;
        }

        CopyBackupToGoogleDrive::dispatch($run);
    }

    /**
     * Record the run as failed and tell whoever was waiting for it.
     *
     * The off-site copy is marked `skipped` in the same write: a copy was asked
     * for, and there is now nothing to copy. Leaving it `queued` would show a
     * pending off-site upload against an archive that does not exist.
     */
    private function markFailed(BackupRun $run, string $error): void
    {
        $run->update([
            'status' => 'failed',
            'error' => $error,
            'completed_at' => now(),
        ] + ($run->drive_status === 'queued' ? [
            'drive_status' => 'skipped',
            'drive_error' => 'The backup itself failed, so there was nothing to copy.',
        ] : []));

        $this->announce($run);
        $this->audit($run->user, ActivityAction::BackupFailed, $run, [
            'target' => $run->target,
            'type' => $run->type,
            // In the trail, which is behind `activity-trails.read`, and never in
            // the broadcast — a dump's stderr can name the database host.
            'error' => $error,
        ]);

        Notification::send($this->recipients($run), new BackupRunReported(
            $run,
            NotificationKind::BackupFailed,
            'The '.self::label($run->target).' backup could not be created.',
        ));
    }
}
