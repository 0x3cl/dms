# Data integrity

Requirement 10: deleting or changing one record must not destroy another.

The claim, stated once: **no deletion anywhere in the organisation chart removes a file, a folder, a document or an audit row.**

## The three delete strategies

Which one a foreign key uses is a statement about what the child *is*.

| Strategy | Used for | Why |
| --- | --- | --- |
| `nullOnDelete` | every audit row, and every ownership/office column | The row is a record of something that happened, or a live record that outlives its office. It must survive the thing it points at. |
| `cascadeOnDelete` | a share's grantee, a document's recipient | The child is meaningless without the parent. A share whose grantee is gone grants access to nobody. |
| `restrictOnDelete` | `folders.parent_id`, `files.folder_id` | Deleting a tree is a *service* operation that soft-deletes the subtree and writes an audit row per subject. A cascade would hard-delete descendants with no record and no way back. |

> **Trap.** `employees.section_id` used to cascade, so deleting a section silently deleted everyone recorded in it. (That table is gone — merged into `users` — and `users.section_id` nulls.) `documents.user_id` used to cascade, so deleting an account — which `/profile` lets a user do to their own — deleted every document that account had uploaded, including ones other offices were still tracking.

## Soft deletes, and the two guarantees

`users`, `divisions`, `sections`, `documents`, `folders` and `files` are soft-deleted.

**Two different guarantees, and the tests assert both separately:**

| | What it protects |
| --- | --- |
| `delete()` — soft | The **link** survives. A closed account cannot sign in (the auth provider applies the model's global scopes) while everything it owns still knows who owns it. |
| `forceDelete()` — hard | The **history** survives. `nullOnDelete` fires, and the name snapshot on each audit row is what the page renders. |

Soft-deleting `users` is what makes an ownership transfer possible rather than archaeology. Before it, a hard delete preserved the document row and destroyed its link, so a document survived its uploader and immediately had **no owner** — meaning nobody could edit or end it. That was the intended outcome of a worse earlier design, not a good one.

> **Trap.** Five existing tests asserted the old hard-delete semantics (`$user->delete()` nulling `documents.user_id`). They now use `forceDelete()` where they mean "the row is gone for good", and new tests cover the soft-delete behaviour. If you find yourself reaching for `delete()` in a test about audit survival, you want `forceDelete()`.

> **Trap.** Audit rows keep `nullOnDelete` and were **not** changed to soft deletes. An audit trail has to survive a permanent erasure too.

> **Worth knowing:** `users.employee_id` is unique and the constraint ignores soft deletes, so a closed account still holds its employee ID and it cannot be reused. That is arguably correct — the ID identifies a person the office has records about — but it is a surprise if you expect to re-register someone.

## Closing an account

`ProfileController::destroy()` refuses while the account still owns anything, and names the count. Otherwise its files would point at an account nobody can sign into, editable by nobody, with nothing saying so.

The request either names an account to hand everything to, or it is refused. The account page shows the holdings up front rather than at the moment of refusal.

An administrator closing *somebody else's* account on `/users` has a second answer available, `keep_files`: the account closes and its storage stays exactly where it is, owned by the closed account and reachable through `files.manage`, an existing share, or a tracked document's own rule. Neither answer is the default — a request giving neither is still refused with a count — and neither deletes a file. The self-service page has no equivalent, because the person closing their own account is not the one who would have to find that storage afterwards. See `directory.md` → Closing an account.

## Ownership transfer

`App\Services\Files\OwnershipTransferService::transfer()` moves folders, files and documents from one account to another, in one transaction.

Three things it deliberately does **not** do:

- **It does not touch the audit trail.** Every `activity_logs`, `document_logs` and `document_downloads` row keeps the actor it recorded. Ownership is a fact about *now*; an audit row is a fact about *then*, and rewriting one to match the other is falsifying the record.
- **It does not rewrite `documents.uploader_name`.** That is the snapshot of who filed the document, printed alongside a tracking code. The successor can edit and end it; they did not upload it.
- **It does not move the source's root folder.** The children are reparented under the target's root and the source root stays. Moving it would give the target two roots, which breaks the one-root rule `unique(parent_id, name)` depends on — and because MySQL treats the NULL parent of every root as distinct, nothing at the database level would catch it.

It operates `withTrashed()` throughout: a soft-deleted file in the leaver's trash is still theirs, and leaving it behind would make it unrestorable by anyone.

## Purging

Two things purge, and they are for different situations.

**By hand, out of the trash.** `FileManager::purge()` erases a trashed item — a folder's whole subtree with it, deepest first, because `parent_id` restricts — and the bytes go with the row. Only a trashed item, only its owner or an administrator, and behind a four-digit confirmation code the server issued and spends (`App\Services\Files\DeletionConfirmation`, and its own purpose, so a code issued for the trash does not satisfy this). One activity row per subject, written **before** the delete while there is still a name to snapshot.

> **A purge takes every version's bytes.** `file_versions.file_id` cascades, so purging a file drops its version rows by itself — which is the danger, not the safety: without `FileStorage::delete()` unlinking each version's `storage_path` and thumbnail, the rows vanish while their bytes stay on disk, referenced by nothing that could ever find them again. A `files` row is the only thing that knows where its versions are. Covered by `test_a_purge_removes_every_versions_bytes`.

> **A transfer moves ownership, not the record of who did what.** `OwnershipTransferService` rewrites `user_id` and `owner_name` and pointedly leaves `files.version_created_by_*` and every `file_versions` row alone — the same distinction it already draws for `documents.uploader_name`. Ownership is a fact about now; who put a version there is a fact about then.

> **A replacement no longer orphans a row**, so `files:purge --orphans` has nothing new to sweep. It is kept for what the old behaviour left behind, which is unattributable by construction and is swept rather than adopted as version 1 — see `files.md` → Versioning.

> **The database is what makes a restore safe.** `files.folder_id` and `folders.parent_id` are `restrictOnDelete`, so nothing can be purged out from under a descendant — which is why `FileManager::restore()`'s "the original folder is gone" branch is a fail-safe rather than a routine path. Purging a folder works because the service walks the subtree in the right order, not because the constraint is lax.

**On a schedule, for everything nobody came back for:**

```bash
php artisan files:purge [--days=30] [--orphans] [--dry-run]
```

Scheduled weekly in `routes/console.php` — weekly rather than nightly because the point is to stop storage growing without bound, not to erase things promptly, and a longer gap gives a mistake longer to be noticed.

> Nothing is queued in this application, so this needs a real cron entry running `php artisan schedule:run` to fire at all.

**It keeps, whatever the age:**

- anything trashed more recently than `--days`;
- a file a tracked document still points at — a tracking code is printed on paper, and removing its bytes would leave the code pointing at nothing;
- a file that is shared, or that has a live share link.

Folders are purged last and only once empty, so a folder holding a kept file stays.

> The activity row is written **before** the delete, while there is still a name to snapshot. A purge that leaves no record of itself is the one audit gap a purge must not create.

### `--orphans` closes a standing leak

Replacing a document's file repointed `documents.file_id` at the replacement and left the old `files` row and its bytes in place **forever**, with nothing pruning them. Not web-reachable since storage moved to the private disk, so wasted space rather than an exposure — but unbounded.

### `files:flatten-tracked-folders`

Empties the `Tracked Documents {year}` folders the register used to create, moving every file into its owner's storage root and removing the folder. `--dry-run` reports without moving.

Removing a default only half-removes it: nothing creates such a folder any more, but everything filed before that is still sitting in one, which is what people actually see. Three rules: it moves through `FileManager::move()`, so the ability check, the transaction and the `moved` activity row are the ones every other move gets — a sweep that rearranges somebody's storage with no trail is indistinguishable afterwards from files going missing; a name already taken at the root is **numbered first** through `rename()`, because this runs unattended and the alternative to renaming is leaving the file where it is; and a folder that still has anything in it, **including trashed files**, is kept and reported, since `files.folder_id` is `restrictOnDelete` and a restore needs its container.

Only a folder directly under a storage root is touched. One somebody named that themselves, deeper in their tree, is their filing.

The orphan sweep is narrow on purpose: only files under a `Tracked Documents%` folder, with `source` of `upload` or `import`, that no `documents` row points at. **A private file with no shares is not an orphan, it is a private file.** The folder condition now also dates the sweep: nothing creates such a folder any longer — the register's form asks where to save and defaults to the uploader's root — so this collects the wreckage of the pre-versioning replacement, which all landed there. Dropping the condition would start collecting ordinary files somebody uploaded and never tracked.

## Dependencies are checked before the delete, not after

A record still in use is refused, and the refusal names what is using it with a count — "Research Division cannot be deleted because it is still used by: 3 sections and 2 staff accounts." Three things carry it.

**One inspector, declarations on the models.** `App\Support\Deletion\DependencyInspector` is the rule; each model's `dependents()` is the facts. The inspector decides what a declaration *means* — in particular that a soft-deleted child is **counted**, which a per-module `exists()` call could not see: `Division::sections()`, `Division::users()` and `Section::users()` all apply the soft-delete scope, so a division holding nothing but closed accounts read as empty.

**A trashed-only child is stated, not enforced.** There is no trash screen for a division or a section, so a parent refused because of a row nobody can see and nobody can restore would be a parent nobody can ever delete. It is counted, marked "(deleted)" in the breakdown, and the delete goes through — the cascade that would guard against fires on a force delete, which nothing in this application does.

**History is not a dependency.** `document_logs`, `activity_logs`, `document_downloads` and `access_requests` all point at these records and none is declared, because every one is `nullOnDelete` beside a name snapshot. An audit row outliving its division is the schema working. Do not add them.

### Blocking and advisory are different answers

| Record | Blocks | States a consequence |
| --- | --- | --- |
| Division | sections, staff | shares to it (they cascade) |
| Section | staff | shares to it |
| Role | accounts holding it | shares granted to it |
| Document type | — | documents filed under it, its code series |
| Type group | — | its types (they fall to Other) |
| Account | — | folders, files, tracked documents |

A document type in use **stays deletable**, and that is load-bearing rather than an omission: it soft-deletes, every document keeps its `type` snapshot and goes on opening, and what the delete does is take the option off the upload form — which is what retiring a type means. Refusing would leave an office stuck with the first type anybody mistyped the moment one document was filed through it. `DependencyCheckTest` asserts that as a *property* over the declaration, so a later "let us be consistent" change cannot reverse it quietly.

Role shares are advisory for a different reason: `item_shares.role_id` cascades and nothing said so, but no screen lists shares by role, so a refusal would send somebody hunting through everyone's storage for rows they cannot see.

### Two halves, and both are gated

`GET /{module}/{id}/dependencies` is what the dialog asks when it opens — the `files.delete-preview` shape, because a refusal arriving *after* the decision is the wrong moment and because the two flash keys are plain strings that cannot carry a breakdown. Each route sits inside its module's own `permission:{module}.delete` group: the breakdown names sections, people and documents, so a count of what is inside a record is a disclosure about that record.

Every `destroy()` then asks the same inspector and refuses on its own authority, because a disabled button is a rule only the page keeps. `ConfirmDependencyModal` is the one dialog, used by divisions, sections, roles, both document-type screens and the close-account flow; a failed check leaves Confirm **enabled** and says the server will refuse if the record is still in use, since enforcing from the browser would make a network blip look like a policy.

> **Fixed here.** `holdings()` counted live rows while `transfer()` moved trashed ones too, so an account whose every file sat in its own trash reported nothing: the dialog offered no choice, the account was closed, and those rows ended up owned by somebody who can never sign in to restore them.

> **Fixed here.** `ItemShare::granteeLabel()` said "Deleted account" for a closed one — wrong twice, since nothing was deleted and the account still owns what it owned. `User::displayName()` is the one place "(closed account)" is written now, with `PersonName`'s `closed` prop as its Vue half. Audit rows are deliberately **not** marked: `actor_name` is a fact about *then*, and "(closed account)" is a fact about *now*.

## Key files

| File | Role |
| --- | --- |
| `app/Services/Files/OwnershipTransferService.php` | `transfer()` and `holdings()` |
| `app/Console/Commands/PurgeTrashedFiles.php` | The purge, and the orphan sweep |
| `app/Http/Controllers/ProfileController.php` | The closure guard |
| `routes/console.php` | The weekly schedule |
| `database/migrations/*_add_soft_deletes_for_integrity.php` | |
| `app/Support/Deletion/` | The inspector, the declarations' contract, the subject registry |
| `app/Http/Controllers/DependencyController.php` | The six `/dependencies` endpoints |
| `resources/js/components/ConfirmDependencyModal.js` | The one delete dialog |
| `tests/Feature/DataIntegrityTest.php` | |
| `tests/Feature/DependencyCheckTest.php` | Blocking vs advisory, the gate, registry completeness |
