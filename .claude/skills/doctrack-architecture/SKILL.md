---
name: doctrack-architecture
description: "Use when changing anything behind the page in this project — a controller, service, model, migration, route, permission, enum, job or command, or any work that crosses two modules. Covers the one-place rules (AccessResolver, FileManager, DocumentRegistrar, DocumentLog::record, FilePathFactory, UploadPolicy, TrackingCodeService), the snapshot convention on audit tables, the foreign-key strategy, the permission registry, and the traps that have already shipped as defects here. Activate before adding a route, writing a query that decides access, touching an audit table, adding an enum case, or deciding where a rule should live."
---

# DocTrack architecture

`AGENTS.md` is the source map — read first, for *where* things are. `CLAUDE.md` is the
reasoning — read for *why* a rule is shaped the way it is before you change one.
This skill is the short form: the rules you can break without a test failing.

## The shape of the system

Laravel 12 + Inertia 2 + Vue 3 (inline-template `.js`, never SFCs) + Tailwind 4 (CSS-first,
no config file) + Pest + Pint. One store, two modules over it: a **document register**
(tracking codes, QR labels, an audit trail, recipients) and a **file manager**
(folders, shares, versions, trash). A tracked document is a `files` row with a
`documents` row pointing at it — that is the whole difference.

## One place per rule

Each of these is the *only* implementation. A second one is how the two drift,
and every one of them is on this list because a second one already existed.

| Question | The one answer |
|---|---|
| May this person read this file / folder / document? | `App\Services\Access\AccessResolver` |
| …and the same rule as a paginated query? | `File::scopeVisible()` / `Folder::scopeVisible()`, held honest by `FileListingTest` |
| Any structural file operation | `App\Services\Files\FileManager` — move, copy, delete, restore, purge, replace |
| Filing a tracked document | `App\Services\Documents\DocumentRegistrar` |
| Where bytes go on disk | `App\Services\Files\FilePathFactory` |
| What may be uploaded | `App\Services\Files\UploadPolicy` over `App\Support\FileTypes` |
| The next tracking code | `App\Services\TrackingCodeService::issue()` |
| A document trail row | `DocumentLog::record()` |
| An activity row | `ActivityLog::record()` |
| A download register row | `DocumentDownload::register()` |
| Both trails written together | `App\Services\Files\FileEventRecorder` |
| A share link's terms | `App\Services\Files\SharingService` |
| A destructive act's confirmation | `App\Services\Files\DeletionConfirmation` |
| What a delete would break | `App\Support\Deletion\DependencyInspector` |

**If you are about to write a `where` that decides who may see something, stop.**
It belongs in the resolver or in `scopeVisible()`, and the two have a differential
test precisely so they cannot disagree.

## Conventions that are load-bearing

1. **An audit row snapshots its actor; it never joins one.** Every row carries a
   foreign key *and* a copy — `actor_id`/`actor_name`, `division_id`/`division_name`,
   plus `actor_avatar_seed` and `actor_profile_image`. The snapshot is what renders.
   The key is `nullOnDelete` so the row outlives what it points at. Renaming a
   division must not rewrite where a document was two years ago.
2. **A foreign key states intent.** `nullOnDelete` for anything that records
   something that happened or outlives its office; `cascadeOnDelete` only where the
   child is meaningless without the parent; `restrictOnDelete` on the folder tree,
   because deleting a tree is a *service* operation that writes an audit row per
   subject.
3. **A case that backs stored rows is never removed from an enum.** Removing one
   does not remove the rows holding its value — it makes them unreadable, and
   Eloquent's cast throws. `DocumentAction::Reclassified` is written by nothing and
   stays forever. The vocabulary for reading a trail can only grow.
4. **`DocumentAction::postable()` is the gate on what a client may claim.** A
   download is something the server observes; `Received` is something only the
   person can assert. Never validate an action as `string`.
5. **Permissions are `{module}.{action}` and live only in `App\Support\Modules`.**
   A permission that gates nothing must not be in it. A new sidebar entry needs its
   `permission:` route gate **in the same change** — a hidden entry over an open
   route is protection that is not there.
6. **`auth.permissions` is for navigation, not authorization.** A button's
   visibility comes from a server-computed `can` prop; the gate is route middleware
   plus the per-record rule. Nothing is ever decided by that array.
7. **No path ever contains user input.** A stem is a generated `public_id` or an
   issued tracking code; the typed name survives only as `original_name`. There is
   nothing to sanitise because there is no input — which is why `ArchiveService`
   never calls `extractTo()`.
8. **An audit row never carries a live credential.** A share link's ability,
   expiry and cap are recorded; its token never is.
9. **A realtime event is a signal, not a payload.** The page refetches through the
   controller that already authorizes and serializes it. `routes/channels.php` is
   the whole gate — it carries `web` and no `permission:` middleware.

## Traps that have already shipped here

- **`finfo` is inconclusive, not lying.** Every OOXML file sniffs as
  `application/zip`; text has no magic number. Only a *positive contradiction* is a
  refusal. Two lists of one fact (extensions and MIME types) is what produced a
  spreadsheet refused for "not being the kind of file it claims to be".
- **Soft-delete scopes hide the rows a reconciliation needs.** `(folder_id, name)`
  is unique over trashed rows too, so every name check needs `withTrashed()`;
  `DependencyInspector` counts trashed children because the relations it replaced
  silently did not.
- **A timestamp cannot identify a delete.** `deleted_at` is second-precision, so
  restoring "everything trashed at the same moment" is a guess. `deleted_batch` is
  the uuid that makes it a fact.
- **A query over a pivot needs qualified columns.** `documents.user_id`, not
  `user_id` — a bare column through `document_recipients` is ambiguous and 500s.
- **`Builder::pluck()` casts values, not keys.** `pluck('total', 'visibility')`
  gives raw string keys even where the model casts that column to an enum.
- **A sweep that refuses nothing deletes everything.** `files:purge --disk` refuses
  to act when the reference set comes back empty, because an empty set is far more
  often an unmigrated database than an empty store.

## Before you finish

- [ ] `vendor/bin/pint` after PHP edits
- [ ] `npm run build` after any frontend edit — an inline template fails only there
- [ ] A regression test for the behaviour, run narrowest-first:
      `php artisan test --compact --filter=testName`
- [ ] **One** test run at a time — two concurrent runs share `dms_test` and the
      fake disk, and the failures look like real flakes
- [ ] Routes diffed if you touched the declaration block:
      `php artisan route:list --json` before and after
- [ ] `CLAUDE.md` rewritten, not appended to, if you reversed a decision it states
