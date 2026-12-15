# Dashboard

The signed-in landing screen: three quick actions, a strip of figures, eight cards measuring this person's own filing, and short "recently…" lists.

## Key files

| File | Role |
| --- | --- |
| `app/Http/Controllers/DashboardController.php` | The figures and the short lists |
| `resources/js/pages/dashboard/index.js` | The page |
| `resources/js/components/CountUp.js` | The animated KPI numbers |
| `resources/js/components/StorageDonut.js` | The storage split, as a ring |
| `resources/js/tutorials/dashboard.js` | The page's own tour, a step per card |
| `tests/Feature/DashboardTest.php` | The figures' contract |

## What it shows

Everything is scoped to the signed-in user unless this says otherwise.

**Quick actions** — upload, scan a label, type a code.

**The institute's totals**, only for a reader holding `documents-all.read`:
documents filed, how many arrived this month, accounts, files, total storage. The
server sends `null` to everybody else, so this is a gate and not a hidden element.
Counts and nothing else — "how much is there" is what the All grant implies, where
a list of titles would be an unpaginated second copy of the register.

**Six tiles** — documents filed, shared with you (with the acknowledged count
beneath), storage used (with the file count), access requests awaiting your answer,
live share links (with copies taken), items in your trash. A tile that is a queue
links to the screen that empties it.

**Classification** — public, private and confidential as bars, built from
`DocumentVisibility::cases()`. A level with nothing behind it is reported at nought
rather than omitted: a breakdown that drops its empty rows reads as a complete
picture of a narrower set, and confidential is the one a reader most wants to be
sure about. The four old tiles counted public and private and left confidential
uncounted anywhere on the screen.

**Your activity** — one column per day for a fortnight, from this person's own
`document_logs`. Grouped in SQL, then *filled* in PHP: a day on which nothing
happened has no row to group, and a chart that omits it draws a fortnight as a
continuous run. The gap is the information.

**Your storage** — `StorageDonut` over the split, with the list beneath carrying
every kind's name, file count and size. The kinds are folded from one query over
the extensions present, through `FileCategory`, rather than one query per category.

**Who opens yours** and **Most opened** — readership from the trail. Grouped on the
snapshot columns, never on `actor_id`, so a closed account still reads. The viewer
is excluded: opening your own document is not readership, and counted in it they
are almost always the top row.

**Not acknowledged** — tagged to you with no `Received` entry. The one queue here;
only the person can assert that a document reached them.

**Access requests** — pending, granted and declined on your documents, one grouped
query over `AccessRequestStatus::cases()`.

**Most used types**, then the three "recently…" lists.

`App\Enums\DocumentAction::deliveries()` — `downloaded` and `received` — is the list
of actions that count as having taken delivery, read through
`User::deliveredDocumentIds()`. It lives on the enum rather than in a constant here
so the dashboard and the trail cannot disagree about what "received" means.

## Traps

> There is no "ended" figure, and this is where the lesson behind the enums comes from. It once counted `document_logs` rows with `action = 'ended'` while the writer stored `'Ended'`, so the KPI was **permanently zero** for months and nobody noticed, because nothing depended on the answer. `App\Enums\DocumentStatus` and the End Action are gone entirely — see the trap at the end of this file.

> Every list here is capped (`limit(5)`/`limit(6)`). The Blade dashboard was seven Bootstrap tab panes in one file, three of which were whole unpaginated tables — including `Document::latest()->get()`, every document in the system. Those are their own paginated screens now — `/documents`, which is one page with three tabs. Do not reintroduce an uncapped query here.

> **A chart hue follows the kind, not its size.** `DashboardController::CHART_SLOTS` fixes a slot per `FileCategory` and the ring draws in slot order, so uploading one large video cannot repaint every other wedge, and the ring's adjacent pairs stay the pairs the palette was validated on. Six slots and not eight, because eight hues fail colour-blind pair separation measurably — the three kinds an office of documents has least of share the last slot, and the list beside the ring still states all eight.

> **Nothing on this page is anybody else's data, except the office strip.** Every figure narrows by `uploadedBy($user->id)`, `where('user_id', …)` or the live `receivedDocuments()` pivot, so permissions do not come into it. `office` is the one exception and is gated in the controller — `$user->can('documents-all.read') ? $this->office() : null` — because a figure a template decides to hide is a disclosure the server still made.

> **A `can` prop decides which doors are offered, and it is not a second gate.** Nothing it hides is protected by it; the tiles and the upload action simply link to routes carrying `documents.read`, `documents.create` and `files.read`, and a control over a route that answers 403 is the sidebar's rule read backwards. It is server-computed, never read from `auth.permissions` in the template. The per-row links need none: `/documents/view/{code}` carries no permission gate at all.

> **`storage_bytes` is live storage and `trashed_bytes` is the rest.** `File` is soft-deleted, so the sum reads through that scope while a trashed file is still on disk until `files:purge` unlinks it. They are reported apart and the storage tile's note states the second, because one figure quietly covering both is how "120 MB used" beside a trash holding 400 MB reads as the whole answer.

> **A query through `document_recipients` needs qualified columns.** The "not acknowledged" list reads the pivot, so a bare `user_id` in its select is ambiguous and 500s.

> Timestamps come through `formatDay`/`formatTimestamp` from `resources/js/utils/format-date.js`. `formatDate` in that file expects a **date-only** string and will not parse a serialized Carbon value.

## The tiles count what somebody can act on

Filed, shared with you, storage, waiting on your answer, links handed out, trash —
and four of the six open the screen that acts on them, where the viewer's role
opens it. Both recent lists render
from the trail's own snapshots, so `recentActivity` needs only the document it
points at; no actor is joined.

Every bar on this page is drawn against the **largest row**, not the total. The
question each card is headed with is "how much of each", which a share of the peak
reads far better at small counts; the ring is the one place a share of the whole is
the question, and it is the only part-to-whole drawing on the page.

> **Trap.** There is no "ended" tile, and reinstating one would mean reinstating `documents.status`. That figure was permanently zero for months — one comparison looked for `'ended'` while the writer stored `'Ended'` — and nobody noticed precisely because nothing depended on it. The End Action is gone; see `documents.md`.
