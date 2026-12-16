# Setup

Whether this installation is actually ready to be used, asked of the installation.

| | |
| --- | --- |
| Route | `GET /setup` → `setup.index`, `role:SUPERADMIN` |
| Controller | `App\Http\Controllers\SetupController` |
| Service | `App\Services\Setup\SetupInspector` |
| Command | `php artisan setup:doctor [--all]` |
| Page | `resources/js/pages/setup/index.js` |
| Sidebar | `AdminShell.js` → `setup`, **last under Settings**, filtered on `auth.role` |
| Tour | `resources/js/tutorials/setup.js` |
| Tables | none — it writes nothing and reads no state of its own |

## What it is for

Everything it reports is a fact about the *server* that no migration, seeder or test can put
right: a symlink, a filesystem permission, a PHP extension, a daemon, a cron entry, an OAuth
consent, a compiled bundle. They all fail in one shape — **the application reports success and
the thing does not work**:

- no `php artisan storage:link`, and every uploaded file and QR label 404s while the register
  looks perfectly healthy;
- no GD, and every upload throws while drawing its label;
- no `reverb:start`, and the **first** preview of a file 500s and the second one works, because
  the activity row that fails to broadcast is written only once per five minutes. That one shipped
  (see `App\Support\Realtime`) and is why this module exists.

## It is gated on the role, not on a permission

Every other module here carries `{module}.{action}` because an administrator decides who holds it.
This one has no entry in `App\Support\Modules` at all, and `SetupTest` asserts that as a property.
The remedy for every line on the page is a shell on the server, so there is nobody to grant it to
who is not already SUPERADMIN — a permission would be a checkbox handing somebody a diagnosis of a
machine they cannot reach, and that registry deliberately holds only permissions that gate
something an administrator would really vary.

The sidebar entry is therefore the one that names a `role` rather than a `permission`, and the
route carries `role:SUPERADMIN`, which is the half that enforces it. Both halves land together,
for the reason the roles doc gives: a hidden entry over an open route reads as protection that is
not there.

## Three states, and two kinds of check — different axes

`ok` is `true`, `false` or **`null`**, which is `BackupPrerequisites`' vocabulary and its reason:
the worker and the scheduler report themselves through the cache, so an install on the array store
can only answer "nothing has reported". A check that cries wolf on a healthy server is one nobody
reads when something really is wrong.

`required` is the other axis. Google Drive is not a defect when nobody has connected it, and a
local `APP_URL` is right on a laptop and wrong on a deployment. Optional checks are excluded from
`healthy()` and drawn amber; required ones are rose. Conflating the two would make a green screen
impossible on any install that does not use every feature, which is the point at which a readiness
screen stops being read.

> **Trap.** The page does not decide which failures matter. The server marks each check, because a
> page applying that rule is a page that can quietly stop reporting one.

## The checks

| Group | Checks |
| --- | --- |
| Application | `APP_KEY`; `APP_URL` reachable (required only in production); debug off in production |
| Storage and PHP | **one check per required directory** — the documents and public disk roots, `storage/framework/{cache,sessions,views}`, `storage/logs`, `bootstrap/cache`, and the backup root (optional) — the `public/storage` link **and where it points**, a write probe on the `documents` disk, and the `gd`, `zip` and `fileinfo` extensions |
| Database | connection; pending migrations; document types; the SUPERADMIN role; an upload policy row (optional) |
| Realtime | Reverb configured; Reverb answering on its port — both optional |
| Email | a mailer is configured; it reaches somebody rather than the log; how many accounts have an address and have not turned email off — all optional |
| Searching contents | `pdftotext`; `tesseract`; whether any stored file has been read — all optional |
| Backups | `BackupPrerequisites::all()` verbatim, plus the Drive account — all optional |
| Frontend assets | `public/build/manifest.json`, or the Vite dev server |

`BackupPrerequisites` is **reused, not restated**: a second answer to "is there a dump tool" is how
two screens come to disagree about one server. Its four checks are required on the Backups page and
optional here, which is the audience rule — an office that has not set backups up is not a broken
install, and the Backups page is where somebody who wants one is told what it needs.

The Email group is optional throughout, and that is the honest answer rather than a lenient one:
every notification is written to the bell and broadcast whatever happens there, so an install with
no mailer is configured differently, not broken. Its first two checks are asked of
`App\Support\Notifier` — which is also what decides whether the `mail` channel is used — so the
screen cannot report something different from what the send does. The third counts accounts rather
than configuration, because a perfectly configured mailer with nobody to write to is the failure
that looks like success.

The Searching contents group is optional for the same shape of reason, and its detail lines are the point of it. `.docx`, `.xlsx` and plain text are read in PHP and need nothing installed, so an install with neither program still searches most of its store — what is lost is *named*, because "search does not work" is a complaint nobody can act on and "no PDF has been read because poppler-utils is not installed" is one anybody can. The third check catches the ordinary mistake: both programs present and `files:index-text` never run, so the store that existed before the feature is invisible to every search.

## The directories are one check each, named by path

This is the check the module was written after. A deployment whose `storage/` was owned by the
wrong user reported a **spreadsheet preview** as "no in-browser preview": the local adapter creates
its root lazily, so `Storage::disk('documents')->exists()` threw `UnableToCreateDirectory`, the
preview request 500d, and the page — which reads a refusal as a descriptor — blamed the file's
format. Three screens between the cause and the symptom, and not one of them said "permission".

So each directory is its own line carrying its **absolute path**, and the detail says which of the
three things is wrong — it is not there, it is not a directory, or it cannot be written to — with
the `mkdir`/`chown` to run. "Storage is not writable" is true and useless: the person has to know
which path to chown, and `SetupTest` asserts the path is in the remedy rather than asserting the
wording.

Two deliberate details. The roots come from the **disk configuration**, never from
`storage_path('app/private/documents')` written out again, because a deployment is free to move
them and a check describing the default is a check about somebody else's server. And the disk is
probed *as well as* its directory: a directory answers about this filesystem, a disk answers about
whatever it is configured to be, so the two failing together means a permission and the second
failing alone means the disk points somewhere else.

> **Trap.** `public/storage` is checked for **where it points**, not only for existing. A link left
> by an earlier deployment passes `is_link()` and resolves into a directory nothing writes to any
> more — so every uploaded file 404s while the check meant to catch it reports green.

## It only ever reads

No check repairs anything or shells out. The one write is a probe directory on a disk, removed
immediately — the only honest way to ask whether a disk is writable, and `BackupPrerequisites`'
own answer to the same question. `mysqldump` is found by walking `PATH` rather than by running
`which`, and Reverb is probed with a 0.3-second TCP connect rather than an HTTP request.

A readiness page that changes what it describes is one nobody can trust twice. There is also no
cache and no "last run": every check is read live, so re-running them is a reload, which is what
the button does.

## Operations

`php artisan setup:doctor` asks the same inspector the same questions and **exits non-zero when
something required is missing**, so a provisioning run can fail on the answer rather than the
office discovering it the first time somebody uploads a document. Optional checks are reported only
when they have actually failed, or with `--all`.

`backups:doctor` stays: it answers the narrower question, and a deploy that only takes backups
should not have to read this whole list.

## Adding a check

One entry in the right group in `SetupInspector`, carrying `key`, `label`, `ok`, `required` and
`detail`. `detail` is not optional and is not a restatement of the label: it is the remedy, which
is the thing somebody came to the page for. `SetupTest` asserts that shape over whatever the
inspector returns rather than over a list of today's checks, so a new one cannot invent a fourth
state or ship without its remedy.
