# Realtime

Notifications and both audit trails update without a reload, over **Laravel Reverb**. There is no screen and no permission of its own: realtime is a property of pages that already exist, gated by the rules those pages already apply.

## Key files

| Path | What it holds |
| --- | --- |
| `routes/channels.php` | Who may listen — **the entire gate** |
| `app/Events/DocumentTrailUpdated.php` | A document's trail changed: id + timestamp, nothing more |
| `app/Events/ActivityTrailUpdated.php` | The file-and-folder trail changed |
| `resources/js/echo.js` | The one connection, `listen()` — a no-op unsubscribe when there is no socket — and `connection`, the live state the header lamp reads |
| `resources/js/composables/useLiveTrail.js` | What the client does with a signal |
| `resources/js/components/NotificationBell.js` | Listens on `users.{id}` |
| `resources/js/components/AppNavbar.js` | The wordmark, coloured by `connection` |
| `config/reverb.php`, `config/broadcasting.php`, `.env.example` | The server and the four `VITE_` values |
| `deploy/supervisor/doctrack-reverb.conf`, `deploy/nginx/doctrack-reverb.conf` | Keeping the daemon alive, and routing the socket to it — see `deploy/README.md` |
| `tests/Feature/BroadcastingTest.php` | That a row announces itself, and what the payload may contain |
| `tests/Feature/ChannelAuthorizationTest.php` | A matrix of readers and levels, differential against `AccessResolver` |

## The header says whether it is connected

The **DocTrack** wordmark in `AppNavbar` is the lamp: green while the websocket is connected, amber while it is being opened, red once an attempt has failed, and plain white on a deployment that has no `VITE_REVERB_APP_KEY` at all.

Four states rather than two, and two of them are the point.

**White** is "not configured". Realtime is optional by design — every page works from the Inertia props it already carries — so painting that red would call a deliberate choice a fault, on every page, forever.

**Amber** is "nobody has failed yet". The socket cannot begin opening until this module executes, which is after the bundle parses and the first page component resolves, and the handshake takes a moment after that — so every full page load has a window in which no attempt has been made. That window was painted red, which meant the lamp reported a fault on every refresh and on every hard reload, and a lamp that cries wolf on each load is one nobody reads when the daemon really is down. Amber covers a reconnection for the same reason: a dropped socket being retried is not yet a failed one.

A dot sits beside the name because colour alone is not a signal everybody can read, and the tooltip and `aria-label` carry the sentence.

`echo.js` exports `connection` for it: a ref holding `off`, `connecting`, `live` or `down`, seeded from Pusher's connection object and kept current by its `state_change` event. `LAMP_STATES` is the map, and the split is Pusher's own: `initialized` and `connecting` are amber, `connected` is green, and `unavailable`, `failed` and `disconnected` — the states that mean an attempt *ended* — are red, as is any state the map does not name. It is deliberately **not** `realtime()`, which answers "was an Echo built" — a question about configuration. The two part company exactly where it matters: a key compiled into the bundle with no `reverb:start` listening behind it is the ordinary failure, and a header that read the key would report the deployment's own configuration back as if it were a connection. Every access is wrapped, because this is decoration and a broadcaster that changes shape must not take the site header down with it.

## A trail broadcasts a signal, not the row

`DocumentTrailUpdated` carries a document id, a log id and a timestamp. The obvious implementation pushes the new row and the page prepends it; it is wrong here for three separate reasons.

1. **These lists are paginated.** Splicing a pushed row into page two produces a list whose totals disagree with its contents — the same class of bug `FileListingTest` exists to catch on the listing side. A refetch goes back through the controller, which re-paginates correctly.
2. **A refetch is re-authorized and re-serialized by the one code path that already gets it right.** A broadcast payload is a second serializer, and a second serializer is how a field nobody meant to expose gets exposed.
3. **No audit row ever carries a live credential.** A signal cannot violate that invariant; a payload has to be re-checked every time it changes. `test_the_payload_carries_no_record_and_no_credential` holds the line.

The events are dispatched from `DocumentLog::record()` and `ActivityLog::record()` — the same single factories that build the rows — so nothing can write to a trail without the page hearing about it.

> **Trap.** They are `ShouldBroadcastNow`, not `ShouldBroadcast`. Queued, they would reach no browser until a worker ran, which on an installation without a supervised `queue:work` is never. The payload is two values and the write is already inside a request.

### Backups is the one named exception, and the three reasons are answered one at a time

`BackupRunProgressed` carries the **whole run**. That is a deliberate departure, not a drift, and it holds only here because all three arguments above are answered:

1. **Pagination does not apply.** The active-runs strip is a handful of rows keyed by id, rendered from `runs`; the paginated archive listing is read from the disk and is not driven by the payload at all.
2. **Re-authorization barely applies.** Every subscriber has already passed `backups.read`, which is the same gate the page carries, so there is no per-viewer visibility to re-resolve — unlike a document trail, where two readers of one channel may be entitled to different things.
3. **The credential rule does apply**, and it is obeyed: `toBroadcastArray()` drops the raw `error`, because `mysqldump`'s stderr can name the database host, port and username. The row keeps the full text and the page renders it from the `runs` prop, which came through the controller.

What tips it is cost. A signal for a progress percentage would be something like a hundred prop reloads per run — a refetch storm the rule was never aimed at.

**So the payload wins for progress and a signal wins for everything server-derived.** A `drive_status` change additionally triggers `router.reload({ only: ['runs','driveStates','driveFolders'] })`, because the folder badge (`copied of total`) is computed across a whole date and splicing it from one run's event would make the badge disagree with the files beneath it — exactly the drift the rule exists to prevent.

> **The poll is the mechanism here, not the fallback.** While anything on screen is `queued` or `uploading` the page reloads those three props every five seconds and stops as soon as nothing is. That is what makes the Backups page correct on an install with no `reverb:start`, on a dropped socket, and on a page opened after the finishing event was already sent.

> **Trap.** `ActivityLog::record()` dispatches a `ShouldBroadcastNow` event unguarded, and a backup runs inside a queued job. With Reverb down that throw strands the run at `processing` — or, caught in the wrong place, reports a good archive as failed. `AnnouncesBackupRun::announce()` and `::audit()` therefore log and swallow. A global guard in `record()` is the better eventual answer; it was not taken now because every other caller is inside an HTTP request, where that throw is visible and arguably wanted.

## The client decides what to do with it, and usually that is "offer"

`useLiveTrail(channel, { prop, isLive })`:

- **Page one, no filter** (`isLive()`): reload *that prop only*, and let the server re-paginate.
- **Anywhere else**: count, and show a pill — *"3 new entries — refresh"*. A viewer on page two must not have page-one rows injected under them, and a filtered viewer must not be told a new row matched their filter when nobody has checked.

Two guards keep it from becoming a refetch storm: a burst inside `COALESCE_MS` (1500 ms) becomes one reload, and nothing happens at all while the tab is hidden — ten people with a trail open must not mean ten reloads per event. The unsubscribe runs in `onBeforeUnmount`, because Inertia keeps the app alive across visits and a missed unsubscribe accumulates one subscription per navigation.

## `routes/channels.php` is the whole gate

`/broadcasting/auth` carries `web` and `auth` and **no `permission:` middleware**, so anything these callbacks forget is open.

| Channel | Who |
| --- | --- |
| `documents.{document}` | `documents.read` **and** `AccessResolver` granting `View` on the document — the same rule that decides whether the trail page opens |
| `activity-trails` | `activity-trails.read`, the permission its route carries |
| `backups` | `backups.read` — the grant that opens the page is the grant that opens the socket, since the payload carries when this installation's whole database was copied and whether that worked |
| `users.{id}` | That user, and nobody else |

A document's travel history is exactly as sensitive as the document: a log listing who received a confidential case file is a disclosure of its own. So `ChannelAuthorizationTest` resolves a matrix of readers and visibility levels through `AccessResolver` and asserts the channel answers **identically**, in the same spirit as `FileListingTest` — the two statements of one rule cannot drift.

> **Trap.** `find()`, never `findOrFail()`. An exception inside an authorization callback is a 500, not a refusal. A missing or soft-deleted document returns null and is refused, which is correct — its trail page is unreachable too.

> **Trap.** In a channel test, swap the broadcaster **and** `Broadcast::forgetDrivers()`. Channels are registered on the *resolved* driver, so swapping without re-registering means every assertion passes against a driver that has no callbacks.

## It fails soft, and the secret stays server-side

`echo.js` builds no connection when `VITE_REVERB_APP_KEY` is absent, and `listen()` hands back a no-op unsubscribe, so every page still works from its Inertia props on a deployment with no websocket — a dashboard that breaks because a daemon is not running is worse than one that simply does not live-update. A misconfigured host is caught and treated the same way. `phpunit.xml` sets `BROADCAST_CONNECTION=null`, so the suite needs no server.

The server half fails soft through `App\Support\Realtime::announce()`, which every dispatch goes through: it logs a warning and carries on. Every event here is `ShouldBroadcastNow`, so the dispatch is synchronous inside the writer, and with no daemon running a bare `event()` throws a `BroadcastException` out of the middle of whatever was being recorded.

> **Trap.** That is the shape of defect this costs, and it names the wrong thing twice. The **first** `/files/preview` for a file wrote its `previewed` row, threw while announcing it and 500d — and the page, which reads a refusal as a descriptor, said "no in-browser preview". A reload then worked, because `FileEventRecorder::recordOnce()`'s five-minute window suppressed the row and therefore the broadcast: the bug read as a preview that only appears after a refresh. Inside `FileManager` the same throw rolls a move, a copy or a restore back after it had succeeded.

The guard is one seam rather than a `try` per writer. `App\Jobs\Concerns\AnnouncesBackupRun` held the only local copy — guarded there because a throw before `mysqldump` marked a run failed with a websocket error — and now calls the shared one.

> **Trap.** `REVERB_APP_SECRET` must never gain a `VITE_` twin. Anything prefixed that way is compiled into the browser bundle and served to every visitor. Only the key, host, port and scheme are exposed.

## Running it

`composer run dev` starts `reverb:start` alongside `php artisan serve`, the queue listener and Vite. In production it needs a supervised `reverb:start` and a websocket route proxied to `REVERB_SERVER_PORT`; without them, leave `VITE_REVERB_APP_KEY` empty rather than pointing the browser at a socket that will not answer.
