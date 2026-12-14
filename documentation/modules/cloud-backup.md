# Cloud Backup

The Google account [Backups](backups.md) copies its archives to.

Gated on `cloud-backup.read` / `.write`, **SUPERADMIN only**.

## Why it is its own module

It is a **credential, not a schedule**. The Backups page decides whether a run is copied and when runs happen; this one decides *where to* and holds the means. Two names for one grant is how a role ends up holding half of it — and the two halves have genuinely different audiences: an office may well want somebody who takes and downloads backups without being able to re-address where every future copy of the database is sent.

There is no Cloud Backup *module* in the sense of a second store. It is one row.

## Why OAuth and not a service account

A service account is the obvious answer and it does not work. **A service account owns no Drive storage**, so every upload into a personal Drive is refused with `storageQuotaExceeded` — the file is accepted by the API and then rejected by quota, which reads as an intermittent failure rather than as a configuration mistake. A Shared Drive would solve it and needs Workspace.

So this acts **as** the account: an OAuth client is saved, consent is given once in a browser, and Google hands back a refresh token this server keeps. The grant asked for is `Drive::DRIVE_FILE` — this application can see and change only the files it created itself, never the rest of the account's Drive.

`access_type=offline` **and** `prompt=consent` are both required. Without the first there is no refresh token at all; without the second Google omits it on a *second* authorisation of an already-approved client, so reconnecting quietly produces a connection that works until the access token expires an hour later.

## Key files

| File | Owns |
| --- | --- |
| `app/Models/GoogleDriveSetting.php` | The one row: encrypted casts, `$hidden`, `folderOrDefault()` |
| `app/Services/Backups/GoogleDriveOAuth.php` | The consent URL, the code exchange, the authenticated client |
| `app/Services/Backups/GoogleDriveFilesystemFactory.php` | The Flysystem adapter, and `isConfigured()` |
| `app/Services/Backups/GoogleDriveFolderResolver.php` | Finding or creating the folder for a date, exactly once |
| `app/Services/Backups/GoogleDriveBackupMirror.php` | `upload()`, `hasCopy()`, `test()` |
| `app/Jobs/CopyBackupToGoogleDrive.php` | One run's copy, with retries |
| `app/Http/Controllers/CloudBackupController.php` | The screen, connect, callback, disconnect, test |
| `resources/js/pages/cloud-backup/index.js` | The connection badge, the client form, the four buttons |

The `google` disk is registered lazily through `Storage::extend('google', …)` in `AppServiceProvider`, so an install with no account configured builds no client and makes no network call.

## Traps

> **The OAuth `state` check must not be simplified away, and it has two halves.** Without it, anyone can hand a signed-in administrator a callback URL carrying *their own* authorization code — and every backup from then on uploads to the attacker's Drive. That is a complete, silent exfiltration of the database, arranged by getting one person to click one link. `hash_equals` is the first half; **pulling the state from the session whether or not it matched** is the second, or a captured callback URL can be replayed. Three tests.

> **The callback is exempt from `HoldTheOpenEditor`.** That middleware redirects every GET navigation while an unsaved editor draft is open — and the callback is a top-level GET navigation carrying a **single-use** code, so redirecting it does not delay the journey, it destroys it. The person lands back in the editor and this page reports that no code came back, with nothing on either screen connecting the two. `PASSES_THROUGH`.

> **Connect is a plain `<a href>`, never `router.visit`.** The response redirects to another origin and a browser will not let an XHR follow one. Same family of constraint as the file routes reached with an anchor.

> **A blank secret keeps the stored one.** That is what lets the folder be corrected without pasting a credential again — and it is why the page never has to render a secret in order to let somebody edit the field beside it.

> **Changing either half of the client drops the connection.** A different client cannot use the old client's refresh token, so leaving it in place produces a copy that only fails hours later on somebody else's screen.

> **`Storage::forgetDisk('google')` after every write.** The adapter is built from the row and cached for the request; without this, a disconnect is followed by an upload through the connection that was just removed.

> **A decrypt failure is swallowed, and `hasClient()` / `isConfigured()` answer false.** An `APP_KEY` rotation must not 500 this page — *or the Backups page with it*, which reads the same row to decide whether to offer a copy. Tested.

> **The folder is resolved here, not by the adapter.** The adapter addresses a file by display path, which is not unique in Drive: two folders may carry one name, and `writeStream` into a name that exists twice is undefined. `GoogleDriveFolderResolver` finds or creates by id under a `Cache::lock`, because two copy jobs for one date — the database archive and the storage archive — otherwise each created the folder and left two of them with the same date on them.

> **`hasCopy()` is asked before *every* upload, not only on a re-sync.** This job retries: anything thrown after the bytes were written — a metadata read Drive was not ready to answer, a broadcast, a notification — brought the whole archive back up the wire a minute later and left two files of one name in the folder. Drive permits that and nothing downstream complains.

> **Size is verified after the write, and a mismatch is deleted.** Drive has no atomic write, so a worker killed mid-stream leaves a short file that looks fine in the Drive UI.

> **Nothing in `CopyBackupToGoogleDrive` may write `status`, `path`, `size`, `error` or `completed_at`.** A copy failing is not a backup failing — the archive is on the server and downloadable throughout — and an administrator reading "backup failed" will take another one for no reason. The notification says the backup is safe. Asserted.

> **The failure is recorded in `failed()` and nowhere else.** The upload is deliberately uncaught in `handle()`: letting it propagate is what makes `$tries` and `$backoff` work, where catching it would turn a transient 503 from Google into a permanent failure on the first attempt.

> **`ShouldBeUnique` on the run id**, so a retry cannot overlap its own attempt and a folder re-sync cannot queue a second copy of a run already in flight.

> **The connection test is synchronous**, so a bad setup fails the request with a message while somebody is still looking at the page rather than silently failing a queued copy at two in the morning. It writes `GoogleDriveBackupMirror::PROBE` and removes it; the probe's name deliberately fails `BackupArchive::PATH_PATTERN`, so it can never be mistaken for an archive.

> **Disconnecting does not revoke the grant at Google.** That lives in the account's own third-party access list, and the page says so — an administrator who believes they have revoked something they have not is worse off than one who knows.

> **Nothing here deletes from Drive except the two narrow cases above** — a duplicate of a name being replaced, and a short upload being cleaned up. Deleting an archive on this server leaves the Drive copy alone; see [backups.md](backups.md).

## ERD

```
google_drive_settings     one row
  ├── client_id           not a secret — the browser carries it to Google
  ├── client_secret       encrypted; text, because the cast base64-expands
  ├── refresh_token       encrypted; text
  ├── account_email, folder, connected_at
  ├── last_tested_at, last_test_error   stamped with saveQuietly — checking is
  │                                     not editing, so it stays off the trail
  └── updated_by_id       → users (nullOnDelete) beside updated_by_name
```
