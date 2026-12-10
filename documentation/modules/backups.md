# Backups

A copy of the database and a copy of the uploaded files, taken on a schedule or on demand, kept on this server and optionally mirrored to a Google account.

Gated on `backups.read` / `.write` / `.create` / `.download` / `.delete`, **SUPERADMIN only out of the box**. Nothing here is part of the `Staff` floor: taking a copy of the whole database is not an ordinary staff capability.

## Why two archives, and why they are useless apart

The database holds every tracking code, audit row, recipient list and share token the office has. `storage/app/private/documents` holds the bytes those rows point at. A dump restored beside an empty storage tree is a register of documents that cannot be opened, and a storage tree with no dump is a pile of files named after identifiers nothing can resolve.

So a **target** is `database` or `files`, a run archives exactly one of them, and the `manifest.json` inside every storage archive says so in as many words. Asking for both produces two runs, two archives, two progress bars and two downloads — not one bundle, because the two are different sizes, fail for different reasons and are restored by different commands.

## Three concepts, deliberately apart

| Concept | Lives in |
| --- | --- |
| The schedule and the retention window — one singleton row | `backup_settings` / `App\Models\BackupSetting` |
| One attempt to produce one archive | `backup_runs` / `App\Models\BackupRun` |
| The archive itself | the `backups` disk, at `{manual\|auto}/{Y-m-d}/{Y-m-d_His}_{type}{.sql.gz\|_files.zip}` |

**The archive listing is read from the disk, not from the run rows.** A row is a record of an attempt; the disk is the truth about what can actually be downloaded. That is what makes deleting an archive stop it being listed while "a backup was taken at 02:00 on the 4th and it was 61 MB" goes on being answerable — and what makes an archive restored from a tape, or copied in by hand, simply appear.

`runFor()` is the other half: an archive on the disk with no run behind it is **adopted**, getting a stand-in row dated from its own filename. That is why `backup_runs.path` is unique — two rows claiming one archive would be two answers about whether it reached Drive.

## Key files

| File | Owns |
| --- | --- |
| `app/Services/Backups/BackupArchive.php` | The archive folder: `pathFor()`, `recognises()`, `list()`, `takenAt()`, `prepare()`, `delete()` |
| `app/Services/Backups/BackupPrerequisites.php` | The three questions — is there a dump program, a worker, a writable folder |
| `app/Services/Backups/BackupCreator.php` | The interface both creators implement |
| `app/Services/Backups/DatabaseBackupService.php` | `mysqldump` streamed into gzip |
| `app/Services/Backups/FileBackupService.php` | Both source trees into a zip, with the manifest |
| `app/Jobs/CreateBackup.php` | One run, start to finish, including its own failure |
| `app/Jobs/Concerns/AnnouncesBackupRun.php` | Broadcasting and auditing from inside a job, neither able to kill it |
| `app/Jobs/RecordBackupHeartbeat.php` | How the page knows a worker is running |
| `app/Events/BackupRunProgressed.php` | Live progress on the `backups` channel |
| `app/Console/Commands/RunScheduledBackup.php` | `backups:run-scheduled`, every minute |
| `app/Console/Commands/PruneBackups.php` | `backups:prune`, nightly |
| `app/Console/Commands/BackupDoctor.php` | `backups:doctor`, for a deploy script |
| `app/Http/Controllers/BackupController.php` | The screen and its seven actions |
| `resources/js/pages/backups/index.js` | The status card, the live runs, and three tabs |

The off-site half is [cloud-backup.md](cloud-backup.md).

## The screen: state first, then three errands

The page opens with **what is true**, before any control for changing it — a headline (`health`), four tiles (last database archive, last files archive, next scheduled, what is kept) and the prerequisites strip. A backups page is read far more often than it is used, and what it is read for is one question: *is this office actually backed up?* The schedule panel cannot answer that, because a schedule says what is **meant** to happen.

Two things about that summary are deliberate. It is computed over the **whole store** rather than the page, since a summary of the ten rows that happen to be on screen is the one number nobody wants. And it names a **missing half** — a store holding only a dump, or only a files archive, is reported as half a backup rather than given a green tick, because the two are useless apart.

Beneath it: `Schedule Backup`, `Manual Backup`, `Backup History`, in `?tab=` through `useUrlTab`, **defaulting to History**. The three were stacked, which put a schedule most offices set once between the state of the thing and the archives somebody came to download. The default is the third tab because opening this page is overwhelmingly "is there a backup, and can I have it"; the other two are errands somebody arrives intending to run.

> **The status card and the live runs stay outside the tabs.** Both are *state* rather than destinations, and a scheduled backup's progress hidden behind a tab nobody is on is the one thing this page may not do.

> **The panels are `v-show`, not `v-if`.** Switching tabs must not discard a half-edited schedule.

> **The Back up now dialog states the choice and does not carry it.** The target picker lives on the Manual tab; a modal repeating it would be a second place to change one thing, and a confirmation whose controls are still editable is not a confirmation.

> **A tour step whose panel is behind a tab carries `activate`.** The tab buttons are anchored `backups-tab-{schedule,manual,history}`; without the click, driver.js highlights a `display: none` element and draws a popover against a zero-size box.

## The five grants, and why they are five

| Permission | Reaches |
| --- | --- |
| `backups.read` | The page, and the `backups` broadcast channel |
| `backups.write` | The schedule and the retention window |
| `backups.create` | Queueing a run; catching a folder up to Drive |
| `backups.download` | Taking a copy of an archive off the server |
| `backups.delete` | Minting a confirmation code; erasing an archive |

**`download` is separable from `read` because a gzipped dump is every row in the application in one file** — accounts, document bodies, share tokens. "May open the page" and "may walk out with the database" are not one grant, and `files` and `documents` already establish that split.

**`create` is separable from `write`** because editing a schedule is a settings act while queueing a run spends CPU, disk and somebody's Drive quota now.

`sync-to-drive` is gated on `backups.create`, **not** `cloud-backup.write`: *whether* an archive gets an off-site copy is this module's question, *where it goes* is the other's. Stated here so it is not later "fixed".

## Three prerequisites, reported in three places

A backup needs `mysqldump` on the worker's PATH, a running queue worker, and a writable `backups` disk. `BackupPrerequisites` answers all three, and the answers surface in three places because the three failures are noticed at three different moments:

- **An amber strip on the page**, rendered only when something is wrong. Amber rather than rose: a missing package is a configuration answer, not a fault.
- **`php artisan backups:doctor`**, for a deploy script, exiting non-zero on a real failure.
- **A clear `RuntimeException` from inside the job**, so a run that failed says why on its own row rather than carrying `sh: 1: mysqldump: not found`.

> **The verdict is three-state.** `ok` is `true`, `false`, or `null` meaning *nothing has reported in yet* — the ordinary state of a fresh deploy in its first minute, and the permanent state of an install running the array cache. Reporting that as a fault is how a strip becomes something people scroll past.

The worker heartbeat is a scheduled job writing `Cache::forever`, and the scheduler heartbeat is a scheduled closure doing the same. This is how the page says **"no queue worker is running"** instead of showing a run stuck at 0% forever.

## Data flow

A manual run:

1. `BackupController::store()` validates the targets, creates one `BackupRun` per target with `drive_status` snapshotted, dispatches `CreateBackup`, writes `ActivityAction::BackupRequested`.
2. `CreateBackup::handle()` marks the run `processing`, announces it, and calls the creator for its target with a progress callback. Progress only ever moves forward — a creator's estimate can wobble, and a bar that goes backwards reads as a stall.
3. The creator writes the archive and returns its path. `DatabaseBackupService` streams `mysqldump` stdout through `gzwrite`; `FileBackupService` enumerates both trees, then opens the zip.
4. The run is marked `completed` with the path, the size **read back off the disk** and 100%. `ActivityAction::BackupCompleted`, then a `BackupRunReported` notification.
5. If the run asked for one, `CopyBackupToGoogleDrive` is dispatched.

A scheduled run is the same from step 2; `backups:run-scheduled` replaces step 1 and stamps `last_run_at` **once** per due moment, whatever the target count.

## Traps

> **`MYSQL_PWD` goes in the environment, never in argv.** A password in a command line is visible to every process on the box through `/proc` and `ps`.

> **A failing dump must leave no file behind.** The gzip stream is opened before the subprocess starts, so without the unlink there is a file of the right name holding half a database — and somebody will restore it. `test_a_failing_dump_leaves_no_file_behind`.

> **`ZipArchive::close()` is destructive on failure, and its warning has to be silenced so the *return value* decides.** A `close()` that returns false has already thrown the archive away; treating the absence of an exception as success writes a run row pointing at nothing.

> **The whole archive is enumerated before the output file is opened.** Otherwise the zip is in the listing of the tree it is archiving — the recursion PROCMIS needs an `EXCLUDED` deny list for. Here the `backups` disk is rooted outside both source roots, so it is structurally impossible; the test asserts the property rather than the list.

> **Archives must not live on the `documents` disk.** `files:purge --disk` deletes every byte on that disk no row points at, which is exactly what an archive is. The `local` disk is wrong too — it is rooted at `storage_path('app')`, which *contains* both upload trees, so archiving it archives the archives.

> **An archive is aged by the moment in its *name*, never by its mtime.** An mtime moves when a file is copied, synced or restored, so ageing by it means a `cp -r` of the backup folder silently resets the whole retention window. `BackupArchive::takenAt()` is the one place that is answered; `backups:prune` and `runFor()` both ask it.

> **`DB_QUEUE_RETRY_AFTER` must stay above every job's timeout.** The Drive copy's timeout is 1500s, so the connection's retry window is 1800. Below a job's timeout, the queue hands a slow job to a second worker while the first is still running — and two workers made one date two Drive folders.

> **Nothing broadcast from inside a job may be able to kill it.** `BackupRunProgressed` is `ShouldBroadcastNow`, so it goes out synchronously; with no Reverb server reachable it throws. `ActivityLog::record()` dispatches its own such event unguarded. So `AnnouncesBackupRun::announce()` and `::audit()` both log and swallow — otherwise a good archive's run is stranded at `processing`, or, caught in the wrong place, a successful backup is reported as failed. `test_a_throwing_broadcast_does_not_fail_the_run`.

> **The broadcast payload carries no raw error.** `mysqldump`'s stderr can name the database host, port and username. The row keeps the full text and the page renders it from the `runs` prop, which came through the controller.

> **`CreateBackup` has `$tries = 1` and a `failed()` hook, and those are one invariant**: no run is ever left at `processing`, and a killed dump is never retried into a second archive.

> **A scheduler down through several slots queues one run, not one per missed slot.** `isDueAt()` compares `last_run_at` against the *latest already-passed* time of the day. Catching up on every missed slot is behaviour people assume a scheduler has and would hate having.

> **A monthly day is clamped to the month's length.** A schedule set to the 31st runs on 30 April; without the clamp a monthly backup set on a day most months do not have would quietly never run.

> **`backups:prune` never removes the newest archive of each target, whatever its age.** The window says how much history is kept, not "delete everything older than this" — otherwise a quiet month leaves an install with no backup at all. And **zero is off**, not "keep nothing": a column default read as a delete-all is how an unconfigured number becomes the most destructive setting on the page.

> **Deleting is local only.** Neither the dialog nor `backups:prune` reaches into the connected Google account. A mirror whose entries vanish when somebody tidies the server is not a mirror, and deleting files out of a person's own Drive from a server-side button is not this module's business.

> **Erasing an archive asserts a server-issued confirmation code** under `DeletionConfirmation::PURPOSE_BACKUP`. A code minted for a document withdrawal does not satisfy it, and a spent code does not satisfy it twice. The archive being erased may be the last copy of the database somebody is relying on, and nobody relying on it is in the room.

> **`backups.read` is the whole gate on the `backups` channel.** `/broadcasting/auth` carries `web` and no `permission:` middleware, so whatever `routes/channels.php` forgets is open.

## Realtime, and the one named exception

The application's rule is that **a trail broadcasts a signal, not the row**. This module is the one named exception, and the three reasons behind the rule are answered one at a time in `BackupRunProgressed`'s docblock: pagination does not apply (the active-runs strip is a handful of rows keyed by id); re-authorization barely applies (every subscriber has already passed `backups.read`, the same gate the page carries, so there is no per-viewer visibility to re-resolve); and the credential rule *does* apply, which is why the payload drops the raw error.

A signal for a percentage would be roughly a hundred prop reloads per run. So **the payload wins for progress**, and **a signal wins for everything server-derived**: a `drive_status` change additionally triggers `router.reload({ only: ['runs','driveStates','driveFolders'] })`, because the folder badge is computed across a whole date and splicing it from one run's event would make the badge disagree with the files under it.

It fails soft in three places: `echo.js` builds nothing without `VITE_REVERB_APP_KEY`, the page renders runs from props and polls every five seconds while anything is moving, and the announce/audit calls swallow. **The poll is what makes the whole thing correct with Reverb down**, not an optimisation on top of it.

## Operations

```bash
# 1. The scheduler. Without it no automatic backup runs and nothing is pruned.
* * * * * cd /var/www/doctrack && php artisan schedule:run >> /dev/null 2>&1

# 2. A supervised worker. Without it a run sits at "queued" forever — which the
#    page now says out loud, from the worker heartbeat.
[program:doctrack-worker]
command=php /var/www/doctrack/artisan queue:work --sleep=1 --max-time=3600
user=www-data
autostart=true
autorestart=true
numprocs=1              ; one, deliberately: two workers made one date two Drive folders
stopwaitsecs=1800       ; above the Drive job's 1500s timeout

# 3. The dump program on that worker's PATH. MariaDB 11 ships it as mariadb-dump:
#    BACKUP_MYSQLDUMP=mariadb-dump
sudo apt install mysql-client
php artisan backups:doctor

# 4. Storage ownership — a run creates a dated folder on every pass.
sudo chown -R www-data:www-data storage bootstrap/cache
```

## Restore

**There is no restore button, and there will not be.** Restoring over a live database is the one act in this application with no undo at all: it discards every row written since the dump, and it is not something to be one misclick away from. The procedure travels inside the storage archive as `manifest.json`, so it cannot be separated from the bytes it describes.

Restore **both halves of one date**, or the result is a register that disagrees with its own files.

```bash
# 0. Stop the application first — a worker or a web request writing during a
#    restore produces rows the dump does not know about and files it does not
#    carry. Take a backup of the current state before overwriting it, however
#    broken it looks: a restore is also a way to lose today's work.
php artisan down
supervisorctl stop doctrack-worker

# 1. The database. The dump carries CREATE TABLE statements, so an empty
#    database is the expected starting point.
gunzip < 2026-12-01_020000_auto.sql.gz | mysql -u doctrack -p doctrack

# 2. The files. The two prefixes in the archive are where each tree goes back.
unzip -l 2026-12-01_020000_auto_files.zip      # read manifest.json first
unzip 2026-12-01_020000_auto_files.zip -d /tmp/restore
rsync -a /tmp/restore/documents/ storage/app/private/documents/
rsync -a /tmp/restore/public/    storage/app/public/

# 3. The public symlink is not in the archive, because it is a link and not a file.
php artisan storage:link

# 4. Ownership, then back up.
sudo chown -R www-data:www-data storage
php artisan optimize:clear
php artisan up
supervisorctl start doctrack-worker
```

Two things to know before starting:

- **The target has to be a matching schema baseline.** `database/migrations` is a set of authoritative `create` migrations rather than an incremental history, so a database carrying data cannot migrate *across* to this schema — see `CLAUDE.md` → "The schema is one authoritative baseline". A restore is onto the baseline the dump was taken from.
- **`APP_KEY` must be the one that was in force.** `google_drive_settings.client_secret` and `.refresh_token` are encrypted with it; a restore under a different key leaves the Cloud Backup page reading "not set up" and needing the client entered again. Nothing else in the application is encrypted at rest, so that is the whole consequence — but it is a real one.

## ERD

```
backup_settings           one row; scope unique
  ├── updated_by_id       → users (nullOnDelete) beside updated_by_name

backup_runs
  ├── user_id             → users (nullOnDelete); null = automatic
  │                         beside requested_by_name
  ├── type                manual | auto
  ├── target              database | files
  ├── status              queued | processing | completed | failed   (indexed)
  ├── path                unique, nullable — the archive this run produced
  ├── size, error, started_at, completed_at
  └── drive_status        null = no copy asked for; queued | uploading
                          | completed | failed | skipped             (indexed)
      drive_progress, drive_file_id, drive_error, drive_completed_at
```

No foreign key points *at* `backup_runs`, deliberately: the activity trail records a run through its morph subject, which carries no constraint, so a trail row stays readable after the run it refers to is gone.
