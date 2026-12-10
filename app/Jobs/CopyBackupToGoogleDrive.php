<?php

namespace App\Jobs;

use App\Enums\NotificationKind;
use App\Jobs\Concerns\AnnouncesBackupRun;
use App\Models\BackupRun;
use App\Notifications\BackupRunReported;
use App\Services\Backups\GoogleDriveBackupMirror;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Copy a finished archive to the Google Drive mirror.
 *
 * Separate from {@see CreateBackup} for two reasons, and the second is the
 * module's standing rule rather than a convenience. An upload of tens of
 * megabytes does not fit inside that job's 85-second timeout; and **nothing here
 * may write `status`, `path`, `size`, `error` or `completed_at`** — a Drive
 * failure can only ever move the `drive_*` columns.
 *
 * That rule is what keeps the off-site leg honest. The local archive is the
 * source of truth: it was written, verified and recorded before this job
 * existed, and a Google outage must not be able to make a backup that is sitting
 * on the disk read as failed.
 */
class CopyBackupToGoogleDrive implements ShouldBeUnique, ShouldQueue
{
    use AnnouncesBackupRun, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Sized for an upload rather than a dump, which is why this does not share
     * `CreateBackup`'s 85 seconds.
     *
     * It stays under the queue connection's `retry_after`, which is raised to
     * 1800 for exactly this job, so a slow upload is never handed to a second
     * worker and the archive is never uploaded twice.
     */
    public int $timeout = 1500;

    public int $tries = 3;

    public bool $failOnTimeout = true;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly BackupRun $backupRun) {}

    /** One copy per run at a time, so a retry cannot overlap its own attempt. */
    public function uniqueId(): string
    {
        return (string) $this->backupRun->id;
    }

    public function handle(GoogleDriveBackupMirror $mirror): void
    {
        $run = $this->backupRun->fresh();

        if ($run === null
            || $run->status !== 'completed'
            || $run->path === null
            || $run->drive_status === 'completed') {
            return;
        }

        $run->update(['drive_status' => 'uploading', 'drive_progress' => 0]);
        $this->announce($run);

        /*
         * Asked before **every** upload, not only on a re-sync, because this job
         * retries: anything thrown after the bytes were written — a metadata read
         * Drive was not ready to answer, a broadcast, a notification — brought
         * the whole archive back up the wire a minute later and left two files
         * of one name in the folder. Drive permits that, so nothing downstream
         * would have complained.
         *
         * It is also what makes a folder re-sync cheap, and what corrects a run
         * still claiming to be copied after the file was deleted in Drive: such a
         * run arrives here as 'queued', and only an intact copy sends it back to
         * 'completed'.
         */
        if ($mirror->hasCopy($run->path)) {
            $run->update([
                'drive_status' => 'completed',
                'drive_progress' => 100,
                'drive_completed_at' => now(),
                'drive_error' => null,
            ]);
            $this->announce($run);

            return;
        }

        /*
         * Deliberately uncaught. Letting the exception propagate is what makes
         * $tries and $backoff work, and failed() is the only place a copy is
         * recorded as terminally failed — catching here would turn a transient
         * 503 from Google into a permanent failure on the first attempt.
         */
        $fileId = $mirror->upload($run->path);

        $run->update([
            'drive_status' => 'completed',
            'drive_progress' => 100,
            'drive_file_id' => $fileId,
            'drive_completed_at' => now(),
            'drive_error' => null,
        ]);
        $this->announce($run);

        Notification::send(
            $this->recipients($run),
            new BackupRunReported(
                $run,
                NotificationKind::BackupCopied,
                basename($run->path).' is now on Google Drive as well.',
            ),
        );
    }

    /**
     * The only path that records a failed copy, so the retries above get their
     * attempts first.
     *
     * It reports the **copy** and nothing else: the backup stayed completed and
     * downloadable throughout, and the message says so, because an administrator
     * reading "backup failed" will go and take another one for no reason.
     */
    public function failed(?Throwable $exception): void
    {
        $run = $this->backupRun->fresh();

        if ($run === null || in_array($run->drive_status, ['completed', 'skipped'], true)) {
            return;
        }

        $run->update([
            'drive_status' => 'failed',
            'drive_error' => $exception?->getMessage()
                ?? 'The Google Drive copy stopped before it finished.',
        ]);
        $this->announce($run);

        Notification::send(
            $this->recipients($run),
            new BackupRunReported(
                $run,
                NotificationKind::BackupCopyFailed,
                ($run->path !== null ? basename($run->path) : 'The '.self::label($run->target).' backup')
                    .' is safe on the server, but it could not be copied to Google Drive.',
            ),
        );
    }
}
