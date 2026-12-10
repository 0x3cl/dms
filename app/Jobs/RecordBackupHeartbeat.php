<?php

namespace App\Jobs;

use App\Services\Backups\BackupPrerequisites;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * "A worker ran this."
 *
 * Three lines, and it exists so the Backups page can say **"no queue worker is
 * running"** instead of showing a run that sits at 0% for ever. Those two states
 * are indistinguishable from the row alone — a queued job and a queued job
 * nothing will ever pick up look exactly alike — and the difference is the whole
 * question an administrator is asking.
 *
 * It has to be a queued job rather than a check, because the only thing that can
 * prove a worker is running is a worker doing something. The scheduler writes
 * its own key directly from `routes/console.php`, for the same reason read the
 * other way round.
 *
 * `forever` rather than a TTL: the value *is* the timestamp, and
 * {@see BackupPrerequisites} decides what counts as recent. A key that expired
 * on its own would make "stopped an hour ago" indistinguishable from "never
 * configured", which is the one distinction this is for.
 */
class RecordBackupHeartbeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        Cache::forever(BackupPrerequisites::WORKER_HEARTBEAT, now()->timestamp);
    }
}
