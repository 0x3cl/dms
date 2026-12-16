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
| Storage and PHP | `public/storage` link; the `documents` disk is writable; `storage/framework` and `storage/logs`; the `gd`, `zip` and `fileinfo` extensions |
| Database | connection; pending migrations; document types; the SUPERADMIN role; an upload policy row (optional) |
| Realtime | Reverb configured; Reverb answering on its port — both optional |
| Backups | `BackupPrerequisites::all()` verbatim, plus the Drive account — all optional |
| Frontend assets | `public/build/manifest.json`, or the Vite dev server |

`BackupPrerequisites` is **reused, not restated**: a second answer to "is there a dump tool" is how
two screens come to disagree about one server. Its four checks are required on the Backups page and
optional here, which is the audience rule — an office that has not set backups up is not a broken
install, and the Backups page is where somebody who wants one is told what it needs.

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
