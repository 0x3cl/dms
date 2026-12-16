<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Announcing something to the browser, where failing to announce it is never
 * a failure of the thing being announced.
 *
 * Every live event in this application is `ShouldBroadcastNow` — the payload is
 * two integers and the write is already inside a request, and queued they would
 * reach no browser until a worker ran, which on an installation with no
 * supervised `queue:work` is never. The cost of that choice is that the
 * dispatch happens **synchronously, inside the caller**: with Reverb down,
 * misconfigured, or simply not started, `event()` throws a
 * `BroadcastException` out of the middle of whatever was being recorded.
 *
 * Unguarded, that is a defect of exactly the shape this codebase keeps warning
 * about, because the symptom names the wrong thing. `ActivityLog::record()`
 * dispatches from the one place an activity row is built, so with no websocket
 * daemon running:
 *
 * - the **first** preview of a file 500s `/files/preview` — the row is written,
 *   then telling the page about it throws — and the page, which treats a
 *   refusal as a descriptor, says "no in-browser preview". A second request
 *   inside `recordOnce()`'s five-minute window writes no row, so it broadcasts
 *   nothing and succeeds: the preview appears only after a reload. The bug
 *   reads as a broken preview and is a missing daemon.
 * - and a structural file operation is worse, because `FileManager` runs inside
 *   a transaction: the throw rolls back the move, the copy or the restore that
 *   had already succeeded, over a progress bar nobody was watching.
 *
 * So this is the global guard {@see \App\Jobs\Concerns\AnnouncesBackupRun}
 * predicted. The rule is the one that trait states for backups, applied
 * everywhere: realtime is an optional extra on every screen that uses it —
 * `resources/js/echo.js` builds no connection at all without a key and every
 * page works from its Inertia props — so the server half must fail soft for
 * the same reason the client half does. A warning is logged, naming the event,
 * because an installation that *meant* to have Reverb running needs to find
 * out from somewhere.
 *
 * It is deliberately not a `try` around each call site: a guard per writer is
 * how one writer ends up without one.
 */
final class Realtime
{
    /**
     * Dispatch a broadcast event; log and carry on if it cannot be sent.
     */
    public static function announce(object $event): void
    {
        try {
            event($event);
        } catch (Throwable $exception) {
            Log::warning('A realtime event could not be broadcast.', [
                'event' => $event::class,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
