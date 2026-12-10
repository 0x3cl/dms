<?php

namespace App\Events;

use App\Jobs\Concerns\AnnouncesBackupRun;
use App\Models\BackupRun;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A backup moved: queued, started, some percentage, finished or failed.
 *
 * ## This one carries the row, and the rest of the application does not
 *
 * Every other broadcast here is a **signal** — `ActivityTrailUpdated` and
 * `DocumentTrailUpdated` send an id and a timestamp, and the page refetches
 * through the controller that already knows how to authorize and serialize the
 * row. The three reasons for that rule are worth taking one at a time, because
 * two of them genuinely do not apply here:
 *
 * 1. *Splicing a pushed row into a paginated list makes totals disagree with
 *    contents.* Not applicable. The active-runs strip is a handful of rows keyed
 *    by id, and the paginated half of the page — the archive listing — is read
 *    from the disk and is never driven by this payload.
 * 2. *A refetch is re-authorized and re-serialized by the one path that gets it
 *    right.* Barely applicable. Every subscriber has already passed
 *    `backups.read`, which is the same gate the page itself carries, so there is
 *    no per-viewer visibility to re-resolve — unlike a document trail, where two
 *    readers of one channel may be entitled to different rows.
 * 3. *No audit row ever carries a live credential.* **Fully applicable**, and it
 *    is the one that shaped this class. See below.
 *
 * What decided it is cost: a run reports progress tens of times, and a signal
 * for each would be tens of full prop reloads per backup — a refetch storm the
 * rule was never aimed at. So the payload wins for progress, and a Drive state
 * change *additionally* asks the page to reload the two server-derived props
 * (`driveStates`, `driveFolders`), because those are computed across a date
 * folder and splicing them is exactly the drift the rule warns about.
 *
 * ## The payload is narrow on purpose
 *
 * {@see BackupRun::toBroadcastArray()} deliberately omits the raw `error`:
 * `mysqldump` writes its complaints to stderr and those routinely name the
 * database host, port and user. The row keeps the full text, the page renders it
 * from the controller's props, and the broadcast says only *that* it failed.
 *
 * ## ShouldBroadcastNow, and what that costs
 *
 * Queued, this would reach no browser until a worker ran — and the thing it is
 * reporting on *is* the worker, so the progress of a job would be queued behind
 * that same job. Synchronous is the only coherent choice, and it means the
 * dispatch happens inside the job and **can throw** when Reverb is down. That is
 * why nothing ever dispatches this directly; see
 * {@see AnnouncesBackupRun::announce()}.
 */
class BackupRunProgressed implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public readonly BackupRun $backupRun) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('backups')];
    }

    public function broadcastAs(): string
    {
        return 'backup.progressed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->backupRun->toBroadcastArray();
    }
}
