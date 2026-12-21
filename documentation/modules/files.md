# File storage

The substrate every document's bytes sit on, and the obfuscated URL they are served at.

## Why it exists

Documents used to be stored with `$file->store('documents', 'public')`. That put every upload on the **public** disk, behind the `public/storage` symlink, which means every document in the office was readable at `/storage/documents/<hash>.pdf` by anyone who had or guessed the URL — **with no authorization check of any kind**. The three read paths also built their paths with `storage_path()` by hand, which hard-coupled them to that disk and put them out of reach of `Storage::fake()`.

## Key files

| File | Role |
| --- | --- |
| `config/filesystems.php` | The private `documents` disk. **No entry in `links`** |
| `app/Models/Concerns/HasPublicId.php` | The opaque identifier, and route binding by it |
| `app/Models/{Folder,File}.php` | The tree and the files in it |
| `app/Models/FileVersion.php` | A file as it was before it was replaced — superseded versions only |
| `app/Contracts/StoredBytes.php` | Bytes on a disk, whichever version they are. **Never an authorization subject** |
| `app/Services/Files/FileVersionService.php` | Superseding, reverting, and assembling the history |
| `app/Services/Files/DocumentEditor.php` | Editing a document in place: the draft, the commit, and who may |
| `app/Services/Documents/WordDocumentConverter.php` | A `.docx` read as markup and written back from it |
| `app/Services/Documents/SpreadsheetConverter.php` | A `.xlsx` read as a grid and written back from one; the one formula evaluator |
| `app/Support/EditorHtml.php` | **The one place editor markup is cleaned**, on the way in |
| `app/Support/EditorGrid.php` | **The one place an edited workbook is bounded**, on the way in |
| `app/Models/FileEditDraft.php` | One person's unsaved work on one file. Not a version of anything |
| `app/Services/Files/FilePathFactory.php` | **The only place a disk path is built** |
| `app/Services/Files/FileStorage.php` | Everything that reads or writes bytes |
| `app/Services/Files/FolderService.php` | Tree invariants: roots, paths, depths, the cycle guard |
| `app/Services/Access/AccessResolver.php` | **The one place access is decided** |
| `app/Http/Controllers/FileStreamController.php` | Serves bytes at the obfuscated URL |
| `app/Console/Commands/ImportDocumentsIntoStorage.php` | Carries pre-existing documents over |
| `app/Http/Controllers/DocumentEditorController.php` | The editor page, the autosave, the commit |
| `tests/Feature/{FileAccessTest,DocumentImportTest,FileVersionTest,DocumentEditorTest}.php` | |

## The obfuscated URL

```
GET /files/{ownerPublicId}/{filePublicId}[?disposition=inline]
```

Both segments are `public_id` — 26 characters of `Str::random()`, 155 bits from the CSPRNG, in a `char(26) ascii_bin` unique column. The primary key stays a bigint; this is an extra column, so every existing foreign key, index and join is untouched.

> **Not a ULID or a UUIDv7.** Both lead with a timestamp, so they leak creation order and time. The requirement is that an identifier be *unpredictable*.

> **Not 12 characters**, as the brief's example showed. 48 bits is enumerable by a patient script, on a route whose entire job is to resist enumeration.

Three things make the URL safe, and they are layered on purpose:

1. **The route constraints.** `->where(['owner' => '[A-Za-z0-9]{26}', 'file' => '[A-Za-z0-9]{26}'])`. A segment that must be exactly 26 alphanumeric characters cannot carry `..`, a slash or a null byte, so traversal is refused by the router before any controller code runs.
2. **The owner segment is checked**, not decorative. It must match the file's actual owner or the request 404s, so a file identifier someone was legitimately given cannot be recombined under a different owner segment to probe what else exists.
3. **Everything 404s.** A refusal, a wrong owner and a non-existent file are indistinguishable. A 403 would confirm the identifier is real.

> **Trap.** The 404-for-refusal rule is specific to this route. Everywhere else an unauthorized read redirects to the dashboard with an explanation, because the person is looking at a *page* and deserves one. Here the caller is an iframe, an `<img>` or a download, which cannot render an explanation.

## On disk

Path is `{first two characters of public_id}/{public_id}.{ext}`, built only by `FilePathFactory`.

**Nothing a user supplied ever reaches the filesystem.** The uploaded name is kept as `original_name` metadata, used for the download filename and nothing else.

That is the whole defence against traversal and collision, and it is structural rather than a filter: there is no input to sanitise because there is no input. It is also why extracting a zip will be safe — an archive entry never gets to choose where its bytes land.

The two-character shard keeps the tree from becoming one flat directory of hundreds of thousands of files.

> `throw => true` on the disk, deliberately. The `public` disk's silent `false` on a failed write is how a file that was never stored becomes a confusing 404 much later, at download time.

## Serving bytes

`FileStorage::inline()` renders in place **only** for an allow-list — `application/pdf` and the four common image types.

> **Trap.** This is an allow-list, not a block-list, and it is enforced in the service rather than at each call site. An uploaded SVG or HTML file rendered inline executes its own script against this origin; on a file that is also reachable by a share-link holder, that is a cross-account disclosure. Anything outside the list is handed back as an attachment instead.

Inline responses also carry `X-Content-Type-Options: nosniff` and a `Content-Security-Policy: sandbox`, because a PDF can carry JavaScript and a sandboxed document has no origin of its own to use it against.

## The folder tree

Every account has exactly **one** `is_root` folder, created on demand by `FolderService::rootFor()` under a row lock. Everything else has a parent.

> **Trap.** That one-root rule is what makes `unique(parent_id, name)` work at all. MySQL treats NULLs as distinct, so a unique index over a nullable parent silently permits duplicates at the top level. The constraint is in the index for children and in `rootFor()` for roots — not in one place.

`folders.path` is the materialized ancestor path (`/{public_id}/{public_id}/`). Visibility inheritance and ancestor lookups read it, so they cost one query regardless of depth instead of one per level.

> **Trap.** `path` and `depth` are derived columns. Set them anywhere but `FolderService` and they drift — and a drifted path breaks visibility inheritance, which fails **open** for a confidential subtree whose ancestor chain is wrong.

> **Trap.** `parent_id` and `folder_id` are `restrictOnDelete`, not `cascadeOnDelete`. Deleting a tree is a service operation that soft-deletes the subtree in a transaction and writes an audit row per subject; a database cascade would hard-delete descendants with no record of it. That is exactly what `employees.section_id` used to do, where deleting a section silently deleted everyone recorded in it.

`user_id` is `nullOnDelete` beside an `owner_name` snapshot, the same rule the audit tables follow: a file outlives the account that uploaded it.

## Visibility

`App\Enums\FileVisibility` — `private`, `public`, `confidential`.

**Effective visibility is the most restrictive value on an item and every folder above it.** A file marked public inside a confidential folder is confidential: the rule cannot be widened from below, and it fails closed. It lives in `FileVisibility::mostRestrictive()` so the resolver, the listing scopes and the share-link service cannot each implement it differently.

`FileVisibility::linkable()` is `false` for `confidential`, which is what keeps a confidential item out of a share link.

> `case PublicItem = 'public'` — `public` is a reserved word and cannot be a case name. The *value* is what is stored and what the UI sends.

## Documents are a layer over this

A tracked document is a `files` row **plus** its existing `documents` row — a tracking jacket over the bytes. `documents.file_id` is the whole of the link.

`documents.code` is printed on paper, and `document_logs`, `document_recipients` and `document_downloads` all point at `documents.id`, so repointing those was the disruptive option and adding one foreign key was not. `document_logs` and `document_downloads` are entirely unchanged.

`file_id` is `nullOnDelete`: a document's *record* — its code, its trail, its recipients — must outlive the bytes. With the file gone, `accessFile()` reports the stored file is missing, which it already did for a file deleted off the disk.

> **Trap.** A tracked file's access is decided by the **document's** rule, not by the file's visibility. There must not be a second, looser way to reach a document's bytes than the one the trail and the recipient list were built around. `AccessResolver::forFile()` checks for a document first and defers to it.

### `documents.file_path` is legacy and read-only

It is nullable now and nothing writes it. It holds the old public-disk path so rows that predate the move keep serving, via `Document::storedFile()`, which prefers `file_id` and falls back. Keeping it populated as well would be a second, drifting copy of where a file lives.

## Importing pre-existing documents

```bash
php artisan files:import-documents [--dry-run]
```

Per document: ensure a `Tracked Documents {year}` folder in the uploader's tree (this importer alone still does — it is placing files that *were* filed that way), create the `files` row, copy the bytes to the private disk, set `file_id`, and move the QR label. Idempotent, transactional per document, and a failure is reported and skipped so the rest carry over.

The bytes are **copied, not moved**, and the source is left in place: the command has to be re-runnable, and a half-finished move that has already deleted its source is not recoverable. Only once it reports nothing left to do is it safe to delete `storage/app/public/documents`.

> A document whose file has already gone is skipped rather than given an empty file row. The record, its code and its trail are still the office's account of what happened, and inventing a file would hide that the file is missing.

> A document whose uploader has been deleted is filed under an `UNASSIGNED` holding account. `documents.user_id` is `nullOnDelete`, so that is an expected state, not a corruption — but the bytes still need a folder and a folder needs an owner. The `files` row keeps `user_id` null and its `owner_name` snapshot.

## Versioning

A file is a sequence of versions. The first upload is version 1, a replacement is version 2, and **nothing is ever thrown away**.

**The `files` row is the current version.** Only superseded versions move to `file_versions`; the current one stays on the row, where `storage_path` has always been the single statement of where its bytes are.

That choice is what keeps everything else still:

| Invariant | Why it survives |
| --- | --- |
| `unique(folder_id, name)` | Still one row per file in `files`, so the index never had to move |
| `AccessResolver::scopeVisible()` and `FileListingTest` | A version is not a listed item. The listing rule did not change, and `test_a_version_is_never_a_listed_item` says so |
| `documents.file_id` (UNIQUE) | A document points at the same row forever, so a replacement leaves the tracking code, the stored QR label, the share link **and its token and view count**, every recipient row and the whole trail untouched |
| `public_id`, and therefore every URL | Unchanged by a replacement; `/files/{owner}/{file}` keeps working |
| `item_shares`, `share_links` | Attached to the file, so they survive too |

### What a replacement is

One sentence: **move the current-version descriptor off `files` into `file_versions` verbatim, then write the new descriptor onto `files`.** Nothing is invented and nothing is derived, which is why the history reads out of two tables with one shape.

`App\Services\Files\FileVersionService` does that; `FileManager::replace()` and `::revertTo()` own the authorization, the transaction and the audit row, because every structural file operation in this application goes through that class.

**A row describes the version it holds, not the act that ended it.** `file_versions` carries `created_by_id`/`created_by_name`, `note`, `reverted_from`, `became_current_at` and `superseded_at`, and `files` mirrors the first four as `version_created_by_*`, `version_note`, `version_reverted_from`, `version_created_at`. The obvious alternative — only "who superseded this" — records who put version 3 there on version 2's row, and who put the **current** version there nowhere at all. It cannot be borrowed from `activity_logs` either: that table is behind `activity-trails.read`, while this history must be readable by anyone who may read the file.

> **Trap.** A version carries a full copy of the metadata rather than a diff, because it has to be servable on its own — and because a replacement may be a **different format**. `report.doc` replaced by `report.docx` is ordinary office work, so `extension`, `mime_type`, `size_bytes` and `checksum` are per version, and the viewer is chosen from the version's.

> **Trap.** **Identical bytes are allowed and labelled, not refused.** `replace()` used to throw *"that is the file already stored"* when the incoming checksum matched, on the reasoning that an identical version is a fabricated entry in a history whose purpose is to be truthful. Right goal, wrong means, twice over. It is not true that nothing changed — a replacement rewrites `original_name`, the extension and the MIME type, so re-uploading a document under the name a browser gave it (`template(1).docx` for `template.docx`, which is what downloading your own file and sending it back produces) is a real change that this refused outright. And it fired from the *document edit form*, where the file picker sits beside the title: leaving the same file in it, which is the natural thing to do, failed the whole save and blamed the file for a title that would not update. `FileVersionService::isUnchanged()` is a label now, recorded as `identical_bytes` on the activity row and only when true, so the history stays truthful by saying what happened rather than by refusing to record it.

> **Trap.** Because of that, nothing describing the *bytes* may read `files.name`. The preview descriptor did, so a `.wav` uploaded over a `.docx` drew an audio player titled "template.docx" — mode, size, type and bytes all the new version's, and only the name the old one's. It is `downloadName()` now, which is the version's own `original_name` and what a download of it arrives as.

> **Trap.** A replacement must change the URL the preview is fetched from. `/files/{owner}/{file}` is stable across one by design — `public_id` never changes, which is what the tracking code, the stored QR label and the share link rest on — and the stream response is cacheable for ten minutes, so a descriptor that named the version only when superseded served the *previous* bytes at exactly the URL the new ones live at. An ETag cannot save this: `max-age` means "do not even ask", so the revalidating request is never made. Every preview URL names its version now, which also makes each one immutable, and the thumbnail URL in `FileGrid` carries it for the same reason.

> **Trap.** `files.name` is never rewritten by a replacement. A version is the same file by definition, and a rename would have to consult `assertNameFree()`, which can *refuse* — a replacement refused because somebody's trashed file holds the new name would be absurd. So the listing keeps the name it had while the download name, the viewer and the thumbnail follow the real bytes.

### Paths

`FilePathFactory` gained `forVersion($publicId, $version, $extension)` and `thumbnailForVersion($publicId, $version)`. Still a pure function of values this application generated; the only change is a `-v{N}` segment.

**Version 1 has no segment**, which is why nothing needed rewriting: every path already on disk is exactly what `forVersion(..., 1, ...)` produces. All of a file's versions also land under its own two-character shard, so "everything this file occupies" is one directory listing.

> **The rule: derive on write, read from the column.** The factory decides where the *next* write goes. `files.storage_path` and `file_versions.storage_path` are the only authority at read time, because a version's extension may differ and recomputing a path from the wrong one points at bytes that are not there.

> **Trap.** Thumbnails are versioned for a reason that is not tidiness. At one shared path a replacement would overwrite it, and every superseded image in the history list would render the *newest* picture — a quiet lie in exactly the screen the history exists for.

### A version is not an access subject

`AccessResolver` never learns about versions, and must not. Whoever may read a file may read its history: a version has no visibility, no shares and no links of its own, so `grant()` keeps its `File|Folder|Document` signature and the tracked-document rule still reaches a superseded version through `forFile()` → `forDocument()`.

`App\Contracts\StoredBytes` exists so this stays true in practice. `File` and `FileVersion` both implement it, and `FileStorage`, `ThumbnailGenerator` and `FilePreview` read bytes through it — so serving version 1 is the same code path as serving the current version, rather than `$version?->storage_path ?? $file->storage_path` repeated at nine call sites. Nothing on that interface is ever the subject of an authorization call.

**A download is named after the version it holds.** `report.docx` at version 3 arrives as `report (v3).docx`, through `App\Support\VersionedFilename`. Two downloads of one file used to land under the same name, which is the problem versioning exists to solve reproduced in the one place a reader keeps the file — a folder holding `report.docx` and `report(1).docx` says which one the browser saved second and nothing about which version either is. An existing stamp is replaced rather than appended to, because downloading version 1, re-uploading it as version 2 and downloading again is an ordinary sequence now that an identical replacement is allowed.

> **Trap.** The stamp is applied where a download is *served* — `FileStorage::download()` and the document file route — and never on `StoredBytes::downloadName()`. That method is the file's **name**, and `ActivityLog::record()` snapshots it as `subject_label`: stamping the model put "(v3)" into the trail's record of what a file was called, which is a presentation choice rewriting history. `DataIntegrityTest` caught it, and `test_the_version_stamp_does_not_reach_the_audit_label` holds the line.

> **Trap.** The document page's Download button must carry `?version=` for the version on screen. It was a bare `/documents/{id}/file/download`, which always served the current bytes — so a reader on version 1, with the page warned and watermarked to say so, pressed Download and silently received version 3: the exact failure the warning exists to prevent, handed out by the control beside it. One computed `downloadUrl` feeds both buttons, because two links to one thing is how one keeps a bug the other fixed.

**Full screen is in the URL too.** `?fullscreen=true` beside `?version=`, for the same reason: it is part of what somebody is looking at, so a reload or a pasted link reproduces it rather than dropping the reader back to a closed frame. Only `true` is ever written — the absence of the parameter already means closed, and `?fullscreen=false` on every other URL would be a parameter that says nothing.

**The version history renders in two places and is written once.** `VersionList` is the drawer beside the document and the aside inside the full-screen preview; two copies of "what does a version row look like" is how one of them quietly stops showing something the other learned to show. It decides nothing — which versions exist and whether they may be downloaded are the caller's answers — and `dark` is its only concession to where it is used, because the drawer sits on white and the aside on near-black.

> **Trap.** Showing a version from the *drawer* closes it; showing one from the *full-screen aside* does not. They look inconsistent and are the same rule: close whatever is covering the thing that just changed. The drawer sits over the preview, so leaving it open hides the only visible effect of the press; at full size the file *is* the screen, so closing would throw that effect away.

**And a superseded version is tiled with a watermark.** The badge above the frame says which version is on screen; the watermark says it *on* the document, because the failure case is a screenshot, a print or a glance away — none of which carry a label outside the frame. The **current** file carries none: a mark on every document would make the whole register look like a draft, and a mark that is on everything stops being read. The condition is `shownVersion === null`, the same value the badge, the URL and the preview request read, so the four cannot disagree about which version this is. It is one repeating `background-image` built from an inline SVG rather than a grid of rotated nodes: one element, crisp at any zoom, and the only form that works over an `<iframe>`, whose content nothing on this page can draw inside. The layer is `pointer-events-none`, so the document underneath still scrolls, selects and clicks.

> **Trap.** The tile goes in a CSS `url("…")`, so the SVG uses single-quoted attributes and the whole string is `encodeURIComponent`'d — a double quote would close the url early and a raw `#` would be read as a fragment. Both fail by producing *no background at all* rather than an error, which is the kind of breakage nobody notices until a screenshot turns up without its watermark.

> **Trap.** The watermark is slate, not red, even for a superseded version. The badge and the field ring carry that alarm; a red wash over a page of text makes the text harder to read, which is the opposite of what somebody checking an old version needs.

**Which version a reader is looking at lives in the URL, always.** `documents/show` reads `?version=` on mount and writes it back with `history.replaceState` — including for the current version, so a document opened without one ends up naming the version it is showing. A reload, a bookmark or a pasted link therefore still shows the version that was being read; silently handing back the current file is the one outcome versioning exists to prevent. The parameter is written for the *current* version too because a bare document URL otherwise means "whatever is current when you open it", so a link shared today quietly becomes a link to different bytes after somebody replaces the file. A reader who wants "whatever is latest" deletes the parameter. The number drawn and the number current are tracked separately, since while an older version is on screen the descriptor's `version` is that older one. `replaceState` rather than an Inertia visit, because the page's props do not change when the preview does and a visit would re-render the trail and the recipient list to alter a query string; Inertia's own history state is passed through untouched. A version the file does not have falls back to the current file *and clears the parameter*, rather than leaving an empty frame under an address bar that still claims a version.

`test_a_superseded_version_answers_what_the_current_version_answers` holds the line differentially: for every kind of viewer and both dispositions, `?version=1` must answer exactly what the current version answers. It asserts the property rather than a list of status codes, so it cannot rot.

> **A reclassification protects the history for free.** `effectiveVisibility()` reads the file's own visibility and its ancestors', so marking a file confidential — or moving it into a confidential folder — closes its whole history at the same moment. Do not "optimise" this by caching a version's visibility when it is superseded.

### Who may replace

`FileManager::mayReplace()` is the one source for both the refusal and the `can.replace` flag on a file row, so a button and a 422 cannot disagree.

Two conditions: `FileAbility::Rename` on the file, **and**, when the file carries a tracking code, that the actor owns the document.

> **Trap, and the most security-relevant line here.** `Rename` is reachable through a share — `ShareAbility::Manage` carries it. Without the second condition, anybody holding a manage share could swap the bytes that a tracking code *printed on a folder* names, keeping the code, the label and the link intact, and the uploader would never have approved the content their name sits beside. There is deliberately **no** `FileAbility::Replace`: no grant source wants to express "may replace" independently of "may write", and an ability nothing distinguishes is the dormant-capability lie this file warns about elsewhere.

### Reverting goes forward

Reverting to version 1 **copies it forward** as the next version rather than moving the pointer back, so the history stays append-only and still reads as a true sequence of what the file was over time. `version_reverted_from` records what it is a copy of.

A revert runs no upload-policy check, deliberately: these bytes satisfied the policy once, and re-checking would let a policy tightened since make a file's own history unrevertable — a settings change deciding something about the past.

### Two things that must not be forgotten

1. **`FileStorage::delete()` unlinks every version's bytes.** `file_versions.file_id` cascades, so a purge drops the version *rows* by itself — which is exactly the danger: without this the rows vanish while their bytes stay on disk, referenced by nothing that could ever find them again. Covered by `test_a_purge_removes_every_versions_bytes`.
2. **`replace()` takes `lockForUpdate()` on the row.** Two replacements arriving together would both read version 1 and both try to become version 2. `unique(file_id, version)` turns that into a failed insert rather than a corrupted history; the lock turns it into a correct version 3. Both, not either.

Beyond those, `PurgeTrashedFiles::reasonToKeep()` needed **no** new clause, and the `(folder_id, name)` index needed no change — see the retraction below.

### What the old note predicted, and what actually happened

This section replaced one titled *"Built to allow versioning later, not built for it"*. Its inventory of what already helped was right — `storage_path` derived from `public_id`, one path builder, `documents.file_id` as the whole document→bytes link, a keyless subject morph, morph-based shares, one service with transactions and audit rows, a stored checksum. Two of its predictions were wrong, and both are worth recording so nobody goes looking for a change that never happened:

- It said **"a current-version pointer has to be the thing `(folder_id, name)` is unique over"**. That assumed a `files` row per version, which would indeed have broken the index, since versions share a name by definition. Making the current row *be* the pointer avoids the question entirely: the index is untouched.
- It said **`PurgeTrashedFiles::reasonToKeep()` would need a clause** for "a later version points at it". It does not — a version cannot outlive its file. The clause that *was* needed is in `FileStorage::delete()`, above.

Its trap has been narrowed rather than kept. It said a version action "belongs in `activity_logs` only". That holds for an untracked file; for a **tracked document** the file *is* the document, so a replacement also writes `DocumentAction::FileReplaced` — see `documents.md`. The crossover is written directly by `FileManager::replace()`, not through `FileEventRecorder::DOCUMENT_EQUIVALENTS`, which stays at two entries.

### Retention, stated plainly

Every version is kept indefinitely. **Nothing prunes them**: `files:purge --orphans` only knows `files` rows, so a superseded version's bytes are reclaimed only when the whole file is purged. Storage therefore grows with every replacement. That is a deliberate choice for a document register, and if it ever needs changing, a pruning flag on an audit trail is the most dangerous kind of capability to add quietly.

Pre-existing orphans — the rows the old replacement left behind — are **unattributable by construction** and are swept rather than adopted as version 1. The old `update()` wrote nothing to either trail and overwrote `documents.file_name`, so nothing records which document a given orphan belonged to; all of one uploader's tracked documents for a year sit in one folder, and `created_at` can only order them. Inventing that linkage would put a fabricated version 1 under a real tracking code.

## Editing a document in place

`GET /files/editor/{file}` opens the editor on a file's **current** version. Word (`.docx`), workbooks (`.xlsx`), plain text and Markdown; nothing else, and the list lives in `App\Enums\EditorFormat::forExtension()` so the route, the preview descriptor and the file row's kebab cannot disagree about it.

One page, three surfaces, and the page is the same page: the band of notices, the autosave, the draft, the hold, the leave dialog and the commit are shared, and only the thing in the middle differs — `RichTextEditor` for a Word document, `SheetEditor` for a workbook, a `textarea` for text. Everything below applies to all three unless it names a format.

### Two buttons, two promises

**Autosave** writes a `file_edit_drafts` row and changes nothing else — no version, no bytes, no trail row, nothing another reader can see. **Save this version** goes through `DocumentEditor::commit()` into `FileManager::replace()`, which is the same door the Replace dialog and the document edit form use, so the result is an ordinary version N+1 with the row lock, the transaction, the `file_versions` row, the activity row, the `FileReplaced` entry on a tracked document's trail and the register's `file_name` all taken from the one place that owns them.

Collapsing the two is the obvious simplification and it is wrong in both directions: autosaving through `replace()` writes a version every two seconds — a history of keystrokes, in a list people read — while keeping a draft only in the browser means the work exists in exactly one place, which is the place that crashes.

### A draft is private, and one per person per file

`unique(file_id, user_id)`. A shared draft is collaborative editing, which this application has no mechanism for: it would mean one person's half-finished sentence becoming another's starting point with nothing on screen saying so, and whoever committed last silently discarding the other's work. Private drafts make the conflict visible instead — `base_version` records which version the editing session started from, is never refreshed by a later autosave, and is what the page reads to say *"this draft was started from version 1 and the file is now at version 2"*. It states that and never resolves it, because which of the two to keep is not a question a program can answer.

Both foreign keys cascade. A draft is not a record of something that happened — that is `activity_logs`, which a commit writes to — so a draft of a purged file is editing nobody can open, and a draft belonging to an erased account is text nobody can claim.

### Who may edit is who may replace

`FileManager::mayReplace()` and nothing beside it, including the rule that only a tracked document's own uploader may swap the bytes its printed code names. No new permission: the routes carry `files.edit`, which already names altering an item that exists. A second question here would be a document somebody can type into and then cannot save, which is why the editor is **refused before it opens** rather than at the commit.

Three further refusals, each with its own sentence on screen rather than a disabled button:

- **above `DocumentEditor::MAX_BYTES`** (8 MB). This ceiling is about *saving*, not rendering: the editor holds the whole document and a commit writes the whole document back, so a file it could only partly load would be truncated by its own save. `FilePreview`'s text mode is allowed to read to a ceiling and stop — a reader wants the top of a log — and that is exactly what an editor may not do.
- **a drawn mark this cannot lift out.** A stamp is written *into* the file; for a `.docx` it is `WordCoverPage`'s cover page with the code, the title and the symbol. That block is **stripped before the document is shown and redrawn after the save** — it is this application's mark, not the author's content, and the editor can hold neither the symbol nor the page geometry. `WordCoverPage::remove()` removes exactly what `add()` wrote: the span from the body's first child to the end of the first page-break paragraph, and only when the symbol's relationship id appears inside it, so an author's own leading page break is never mistaken for a cover. **It is asked of the bytes, not of `files.stamp`** — a cover can be in a document whose row honestly says `none`, because replacing a tracked file with a copy of another tracked one brings one in with the bytes, and keyed on the row the editor showed another document's code as editable text and flattened it into prose on the first save. `stampIsInTheWay()` still asks the row, because it runs on every file row of every listing. `DocumentEditorController::commit()` then calls `restampAfterReplacement()` with `$wanted` set from what the superseded version carried, so an unstamped document stays unstamped. What remains refused is a Word document whose mark this does not recognise, and every other format with a code drawn into it — none of which this editor opens anyway.

  > Writing that removal found a defect in `WordCoverPage::add()`: the symbol's relationship was appended by replacing `</Relationships>`, and a `.docx` with no images, hyperlinks or headers writes a **self-closing** root, so on those documents the relationship was never written while `verify()` passed — it only checked that the parts parsed. The stored file referenced an image through a relationship that did not exist, which Word reports as unreadable content, with the row claiming the bytes carried their code. `verify()` now asserts the relationship landed; `parses()` is the weaker check `remove()` uses, because what comes out of a removal is an *unstamped* document. `remove()` is anchored on the paragraph in `word/document.xml` rather than on the relationships part, so a half-written stamp is recognised and **repaired** when the edit is saved. `WordCoverPageTest` covers all four cases.
- **a superseded version.** A replacement is written on top of whatever is current, so editing an old version and saving would silently discard what replaced it. Bringing one back is `revertTo()`, from the version history, where the act is named for what it is.

The ribbon's selects carry `.ribbon-select`, because the global chevron rule reserves 3.5rem to the right of every `<select>` — right for a full-width form field, and more than two thirds of a 76px size control, which ellipsized `12`.

**Leaving with unsaved work is answered on the way out, and leaving means leaving the work behind.** A navigation off the editor while a draft exists is intercepted in Inertia's `before` hook, which cancels the visit and states the cost rather than a reassurance: everything typed since the current version is thrown away, nothing here is kept, and the document stays where it is unless this version is saved first. Two answers, both final — **Save this version**, or **Leave without saving**, which discards — and the second is drawn as the destructive one it is, because it is.

It briefly offered a third, *leave and keep the draft for later*, and that answer is what makes the hold below meaningless: a draft somebody has walked away from would hold the editor open against everything they do next, and the way out of that is to come back and deal with it rather than to collect another one. So the only ways past the dialog are to finish the edit or to let it go.

**It is caught at the click, not only at the visit.** Inertia's `before` hook is the tidy place for this and it is not enough on its own: it only sees a visit the router starts, so a plain anchor or anything routing by another path leaves without reaching it — and a guard that holds for some of the doors is worse than none, because somebody learns to trust it. A capture-phase `click` listener on the document runs before a `<Link>`'s own handler, so one rule covers every link on the page whatever it is made of; the `before` hook stays for programmatic visits. Only a plain left click on a same-site `href` is intercepted — a modified click opens a new tab, which leaves this editor exactly where it is.

There are four doors and each needs its own answer, which is why this is not one check. A **link** is caught at the click. A **programmatic visit** is caught in `before`. The **browser's Back button** fires neither, so a duplicate history entry is pushed the moment there is unsaved work — same URL, same state, so nothing about the page changes — and Back consumes that instead of leaving. A **typed address, a reload or a closed tab** can only be answered by `beforeunload`, which is now raised for any unsaved work rather than only for an outstanding keystroke: the narrower test was defensible, since the autosave means nothing is at risk, and it meant somebody who typed another address walked out of an unfinished edit with no mention of it.

Only the third is best-effort, and that is why none of the four is the rule. **`App\Http\Middleware\HoldTheOpenEditor` is**: while an edit is open and unsaved, every navigation anywhere else redirects back to the editor, which opens the same dialog with the page the reader was trying to reach already in hand. The page's four guards become what they should always have been — the courteous version, answering without a round trip — and a typed address, a bookmark, a second tab and a history list are all covered by the one check that cannot be stepped around.

Three things stop it becoming a lockout, and every one of them is load-bearing. It is keyed on the **session**, not on the draft row, so an edit opened last week or on another device holds nothing — a draft is deliberately long-lived, and a lock keyed on "does this person have a draft anywhere" would hold the whole application shut with no screen naming it. It is **released by leaving deliberately**: the dialog's two answers — save the version, or leave without saving — each end the hold, the second by discarding the draft and then calling `POST /files/editor/release`, which ends the hold and touches the draft not at all. That endpoint is the session half of leaving and only that: discarding is the discard endpoint's job, and one that quietly did the other's work would be a second way to throw somebody's typing away. And it **releases itself** when the draft is gone, because it checks the row rather than trusting the session, so a commit, a discard or a draft cleared by anything else ends it without that code having to remember to.

> **Trap.** It holds a **navigation** and nothing else — an Inertia visit, or a request the browser marks `Sec-Fetch-Mode: navigate`. An image, a download, a stream and the autosave itself are not navigations, and redirecting any of them would break the editor rather than guard it; the editor's own pictures are fetched by GET while the hold is in force. `acceptsHtml()` cannot make that distinction, because an image request sends a wildcard Accept header.

> **Trap.** The guard only intercepts a **GET**. The commit is a POST and the redirect it answers with is followed inside that one visit, so neither reaches the hook — a guard that stopped them would be a guard against *saving*. Inertia also cancels on a literal `false` and nothing else, so the hook returns early rather than returning a falsy expression.

**Discard throws away the changes, never a version**, and the wording is the whole of that. It was called "Discard this draft" over *"the editor goes back to version N"*, which reads as a **revert** — the one act it must never be mistaken for, told to somebody about to throw away ten minutes of typing. It writes no version, removes none, and affects nobody else, because a draft was never visible to anybody else. The control is "Discard changes" and the sentence says those three things in that order.

A share link never gets an editor URL either. A token is a credential for reading bytes; nothing about holding one says who is writing.

### A workbook is edited as a grid

`SpreadsheetConverter` reads a `.xlsx` into the shape `App\Support\EditorGrid` describes and writes a **fresh** workbook back from it. `EditorGrid` is `EditorHtml`'s opposite number and holds the same property — **one subset, stated once, in both directions** — and the admission test for every property in it was the same: the converter must write it *and* read it back out of the workbook it just wrote. That is why there is a single hairline box rather than a border palette, nine named number formats rather than a code box, and no rotation, indentation or conditional formatting.

What is in: values, formulas, the nine number formats, bold, italic, underline, strike-through, the typeface list `EditorHtml` already states, size, text colour, fill colour, horizontal and vertical alignment, wrapped text, a hairline box, merged ranges, column widths, row heights, a frozen header row, and sheets — added, renamed, reordered by deletion, up to twelve.

**The gate is a shape, not an allowlist over markup**, and that is the one place this parts company with the Word editor. Bold and a table *are* markup there, so the defence has to be a `DOMDocument` allowlist; a grid has an inert representation — a cell is a string and a style is a handful of named values — and the page draws it from data, never from markup. A cell holding `<script>` is a cell holding eight characters. `EditorGrid::sanitize()` therefore drops unknown keys, bounds every number and closes every enumeration, and it **never throws**: a malformed draft is answered with the nearest grid, because a refusal belongs at the commit and not at an autosave.

**Nothing in the browser evaluates a formula.** The answers come back on the way out of the autosave, computed by `SpreadsheetConverter::calculate()` — the library that will write the file. A second evaluator in the browser is a second implementation of Excel's function library, disagreeing with the first the moment either is extended and disagreeing *silently*, because a number looks like a number. The cost is that a formula is answered a second or two after it is typed, which the formula bar says out loud; the alternative was a screen that could confidently show a different number from the file.

**A date is carried as text and a formula is a data type.** The serial number a workbook stores is the honest representation of the file and a hopeless one to type, so a cell whose format is one of the three date formats is read out `yyyy-mm-dd` and written back as a serial. And whether a cell is a formula is asked of the file's own data type, never of a leading `=`: a cell holding the literal text `=rate x hours` is a note somebody typed, and reading it as a formula turns it into `#NAME?` on the next calculation.

**A bound is a refusal, not a truncation.** 2,000 rows and 64 columns a sheet, for the reason `MAX_BYTES` exists: the editor holds the whole document and a commit writes the whole document back, so a workbook it could only partly load would be cut down by its own save. The refusal is a sentence on the page — `DocumentEditorController::show()` catches a `RuntimeException` out of either converter and renders it as the read-only explanation, rather than a crash page that says the application is broken when the file is simply larger than this promises to handle.

> **Trap.** Every cell in a workbook carries a *resolved* font, so reading the face and the size off each one records "Calibri 11" against every empty cell in the sheet — a draft of megabytes, written every two seconds, describing nothing anybody chose. Both are read only where they differ from the workbook's own default style.

> **Trap.** Inserting or deleting a row rewrites the addresses of every cell below it and **does not rewrite formulas**, which the fidelity notice states. Excel can do that because Excel parses formulas; this does not, and moving the cells a formula points at without understanding the formula is how a total silently starts summing the wrong column. Merges are dropped by the same operation, for the same reason.

`.xlsm` is deliberately not editable. It is OOXML and this could read it perfectly well — and a macro workbook re-written without its macros is a working file turned into a broken one, invisible until somebody presses the button that is no longer there. `.csv` stays **plain text**, because the one thing it has that a workbook does not is an exact round trip, and a grid would give it back with this application's quoting, line endings and idea of what `007` means.

> **Trap.** The strip is the editor's second line, not its first. A cover page arrives in a file's bytes whenever somebody replaces a tracked Word document with a copy of another tracked one, or files such a copy — so `DocumentRegistrar::stampFile()` lifts one out **before** the `$wanted` check, where the bytes are filed. Before the `$wanted` check because declining a stamp means "these bytes carry no code", which a foreign cover makes false; and because with `$wanted` true the alternative is a second cover drawn on top of the first. Word only — `remove()` is the one removal primitive at the bytes. A cover already flattened into prose by the old path cannot be recovered: at that point it is indistinguishable from content.

**A workbook's stamp is a sheet, so there is nothing to lift out of the bytes.** `ExcelCoverSheet::SHEET_NAME` is the one statement of what ours is called, and `DocumentEditor::withoutCoverSheet()` leaves it out of the grid — exactly when the sheet is the first one, it carries that name, **and** a cell holds a string shaped like a code this application issues. Without that last condition this would be "delete the first sheet if it is called Tracking", which on somebody's own tracking sheet deletes their work. It asks for **a** code rather than *this document's*, and neither asks the row, for the Word reason above: a workbook can carry another document's cover sheet. `restampAfterReplacement()` draws a fresh one into the saved version, as it does after a replacement from any other door. It is checked at the read and **not** in `stampIsInTheWay()`, because that is asked on every file row of every listing and parsing a workbook per row is not a thing a listing can afford; the honest residue is the safe one, since a cover sheet this does not recognise stays in the grid as an ordinary sheet, in front of the person, rather than being silently deleted.

### The grid's own tools

`SheetEditor` carries one ribbon row — undo and redo, typeface and size, the four marks, text and fill colour from one palette of sixty rather than a picker, three horizontal alignments and a vertical centre, wrapped text, the hairline box, the number format, merge and unmerge, a total under the selection, insert and delete for a row and a column, and the freeze. Sheet tabs sit at the bottom where every spreadsheet puts them; a double-click renames one.

Three details are load-bearing. **Every change goes through `mutate()`**, which snapshots, applies and publishes — one path, which is what makes undo possible at all and what keeps the parent page's dirty flag honest. **The model is re-read only when the page replaces it wholesale** (a discarded draft, a committed version), because re-reading on every emit rebuilds the grid under the caret. And **typing a printable character begins an edit seeded with it**, which is the behaviour every spreadsheet has and the one whose absence makes a grid feel broken.

**Only the rows in front of the reader are drawn.** A sheet is up to 2,000 rows by 64 columns, and a browser asked to lay out 128,000 table cells is a browser that has stopped answering the keyboard — which is what it was, because the cost was paid again on *every keystroke*: the cell being typed into lives in the same template as the grid, so each character re-rendered the whole sheet. `band` is the rows the scroll position puts on screen plus a few either side, the space above and below is held open by one padding row each so the scrollbar still describes the whole sheet, and `view` is the drawing of that band as a computed — a keystroke reuses it untouched and only a change to the sheet itself rebuilds it.

Three things fall out of that and each is load-bearing. The band is **widened upward to the head of any merge it cuts through**, because a merged block is drawn by its top-left cell and a band starting below that cell would lose the block entirely. **Keeping the active cell on screen becomes this component's job**, since a cell outside the band is not in the document at all — `reveal()` scrolls to it and takes the new offset from the element rather than waiting for the scroll event, because the cell has to be in the band before anything goes looking for it to type into. And the scroll position is read **once per frame**: a scroll event fires far faster than a browser paints, and every one of them moves the band.

Two smaller costs went with it. The merges are parsed once per change rather than once per cell asking — `mergeAt()` is consulted three times about every cell, so a few thousand cells re-parsed the same handful of ranges tens of thousands of times a render. And a cell's drawing, which includes an `Intl` number format, is built in `describe()` inside that computed rather than by four functions called from the template, each allocating a fresh object or array per cell per render. Selection is deliberately left *out* of the computed and applied inline, because a scalar comparison per drawn cell is cheaper than rebuilding every descriptor on each arrow key.

**Text and fill share one palette.** They were two lists of ten — dark inks for text, pale washes for fill — and the split was the defect: a fill could be one of ten tints and nothing else, so a heading on a dark band was something the grid could not express. Nothing in the file justifies the division, since `EditorGrid::colour()` admits any `#rrggbb` for either. It is still a grid of named values and not a picker, for the reason the typefaces are a list rather than a text box: every colour offered is one the round trip keeps, stated in one place.

> **Trap.** The ribbon is one row that scrolls sideways, and a box that scrolls on one axis clips on both — there is no such thing in CSS as a strip that scrolls horizontally and lets a panel hang out of the bottom of it. The two colour palettes are therefore teleported to the page and placed against their button's own rectangle, which is also what puts them above the formula bar: the bar comes later in the document and paints over anything the ribbon contains, whatever its z-index.

`.ribbon-key`, `.ribbon-on` and `.ribbon-split` are stated once in `app.css` and used by both ribbons: there are some forty controls between them, and a toolbar spelled out inline is one where the thirty-first key is a pixel different from the thirtieth.

### There is no lossless `.docx` round trip, and the design says so out loud

`WordDocumentConverter` reads a `.docx` into markup and writes a **fresh** document back from it. It is not a patch: headers and footers, images, page layout, revision marks, fields and the style hierarchy have no HTML equivalent and do not survive being represented as one. The editor states that before the first keystroke — not after the save — and every earlier version keeps everything, which is the real mitigation.

**One subset, stated once, in both directions.** Paragraphs with an alignment, six heading levels, bold, italic, underline, strike-through, bulleted and numbered lists, links, tables and the page break. `EditorHtml` admits exactly that and no more, which is the property that matters: a tag the editor accepts but the converter cannot write back is formatting somebody applies, autosaves, and then silently loses. A block quote, a header cell and a `rowspan` are each things PHPWord can *write* and cannot read back, so all three are out of the allowlist. Whether a table is **ruled** is in, as `border="1"` and nothing finer: PHPWord's HTML parser builds `w:tblBorders` from that attribute and from a CSS `border` not at all, and its reader hands the sizes back, so the boolean is the whole of what survives. The editor's stylesheet follows it — solid rules where the document has them, a dotted guide where it does not, which is the surface's own chrome and not formatting. `toDocx()` also states a border **colour** and a width of 100% after the HTML pass, because `Html::addHtml()` writes neither: Word reads a missing colour as black, `docx-preview` emits `1.875pt solid null` and draws nothing, and an `auto` width comes back laid out by its content rather than across the text column. `DocumentEditorTest` asserts the round trip over the vocabulary rather than against a fixed string, so it cannot rot.

PHPWord's own HTML writer is deliberately not used for the reading half: it flattens a heading to `<p>` and a list to a run of `<p>`s, so a document opened through it came back structurally poorer than the editor can represent — and poorer than `Html::addHtml()` can write back.

It is a likeness and not a print preview, and **it paginates**: a block that would run off the bottom of a page is moved to the next one whole, the sheet beneath it is drawn, and the writing carries on an inch from its top edge. **Inside a table the unit is the row.** A table is one child of the surface, so one taller than a page failed the "would it fit?" guard and was left to overrun — which drew the gutter through the middle of a row. The push goes onto the row's cells, since padding on a `tr` does nothing; its side rules are then `hidden` and the three that should be there are painted inside the box with a gradient offset by the gap, so nothing is drawn down the blank or across the gutter. The gutter is drawn *over* the writing as well as the sheets being drawn under it.

> **Trap.** A `tr`'s `offsetParent` is its **table**, not the nearest positioned ancestor, so `offsetTop` reports a row's position from the top of the table. Measuring rows that way put every push a page edge or two from where it belonged and still cut rows, while looking plausible. The layout pass measures with `getBoundingClientRect()` against the surface's own rect, which is the same number for a block and for a row. That is the behaviour the page is drawn to promise, and a canvas that draws a page and then writes past the bottom of it is making a claim it breaks on the next line.

What it does **not** claim is that these are Word's pages. This lays out its own measurement of its own drawing; Word lays the document out with its own metrics when it opens the file, so the two agree closely and not exactly. The thing that is certain is the break somebody put there on purpose: Ctrl+Enter writes an `<hr>`, which `EditorHtml` admits *between blocks and nowhere else* — half a page break inside a table cell is not something Word can express — and which `WordDocumentConverter` turns into a real `addPageBreak()`. It is in the file, Word honours it, and it comes back on the next open.

Pagination is a layout pass and never a change to the document: a break's spacing is the height of the `<hr>`, a pushed block's is `padding-top`, and both are written into a stylesheet the component owns rather than onto the elements — an inline style would be in the markup the editor saves from, so every measurement would mark the document dirty and the autosave would write drafts that differ from what the sanitiser keeps. The sheets are white cards laid *behind* the writing, one per page, at the offsets the pass worked out — the text has to be one continuous editable surface or the caret could not cross a page, so the pages cannot be boxes the text lives in, and the gap between two of them is the canvas itself rather than a band painted across one long sheet. Two guards keep the pass from looping: a block already at the top of its page has nowhere further to go, and one taller than a page would never fit on any, so both are left to overrun. The whole sweep costs one layout per *page*, not per paragraph, because the blocks below a gap are re-measured in a single read.

**The paper turns, and the orientation travels beside the markup rather than in it.** Portrait or landscape is a property of the document's *section*, and there is no element in this subset that could mean "the rest of this is landscape" — inventing one would be a mark in the text standing for a page setting. So it is a parameter on `toDocx()`, a column on `file_edit_drafts`, and a prop and an event on the editor. The draft's answer wins over the stored document's while an edit is open, because turning the page is an edit like any other and an autosave that kept the text and dropped the setting would reopen somebody's landscape document as portrait. It is read back from the **first** section only: the editor flattens sections, so a document that was two orientations is one of the things the round trip does not keep.

**The sheet is Letter, A4, Long or Legal, and the size is stated once.** The orientation says which way up the paper is and nothing about how big it is, so an edit moved to A4 reopened as Letter and committed as Letter — a page size somebody chose, discarded by the autosave meant to keep their work. It travels exactly as the orientation does: a parameter on `toDocx()`, a column on `file_edit_drafts`, a prop and an event on the editor. What is new is where the numbers live. `WordDocumentConverter::PAPERS` holds the four sheets **in twips**, which is the unit the section is written in, and `choices()` hands them to the page in pixels — so the canvas measures a page from the same numbers the writer puts in the file, where a second copy in the component would be a drawing that disagrees with the document it saves. A list and not a width and a height somebody types, because a number in a box is a page size no reader's printer has. Long is Folio, 8.5 × 13in, and is a separate sheet from Legal's 8.5 × 14 however often an office treats the two as one word: an inch of paper is a line of text, so the last line of a document written on one and printed on the other moves. The sheets go down portrait side up and the editor turns them itself, as the writer does when it sets the section; in `toDocx()` the orientation is written **before** the size, because `Style\Section::setOrientation()` swaps the two sides itself and a size written after it stands. A picture's ceiling is the text column of the page actually in force rather than Letter portrait's, or one would hang off a landscape page's edge and shrink on A4 for nothing. Reading it back matches on the **long** side, so the paper is not a second way of asking the orientation, and an unrecognised size reads as Letter rather than as a refusal: the editor has to draw some page, and a page slightly the wrong shape is better than a document that will not open.

Reading one back needs no inference: `Document::readWPNode()` adds a `PageBreak` element **beside** the paragraph it found the break in, so a break arrives as two elements and the second is swallowed where it is one bare break and nothing else — which is why a page break typed mid-paragraph in Word keeps its text.

> **Trap.** PHPWord writes a line break inside a paragraph as a bare `<w:br/>` sitting beside the runs rather than in one, and its own reader walks `w:br` only as a child of `w:r`. So every `<br>` in the editor survived until the document was saved and reopened, and then was gone — silently, as with the `<br>` XML parse and the unescaped `&` before it. `encloseLineBreaks()` puts each one in a run on the saved file; the object model was right and only the writer's spelling of it was not.

A text file is the other case entirely: the editor holds the file's own characters and a save keeps it byte for byte. `EditorFormat::isExact()` is what the page says that with.

### Content is cleaned where it enters

Everywhere else in this application escaping is a property of the mechanism — a spreadsheet's cells are read as data, Markdown goes into a `<pre>`. A rich-text editor cannot be built that way, because bold and a table *are* markup. So the defence moves to the one place it can be made once: every write passes through `EditorHtml::sanitize()`, so what is in the column is already safe and no reader has to remember to be careful. It is an allowlist built with `DOMDocument` — nothing matched by regular expression — and an element not on it is *unwrapped*, keeping its children, except for `<script>` and its relatives, whose contents go with them. Images are dropped: an image in a contenteditable arrives as a `data:` URI, which would put arbitrarily many megabytes into a column written on every autosave and then into a document built with no upload policy anywhere in the path.

> **Trap.** The editor's routes are exempt from `TrimStrings` **and** `ConvertEmptyStringsToNull`, in `bootstrap/app.php`. Both are right for a form field and wrong for a document: trimming strips the trailing newline every text file ends with, so opening a `.txt` and saving it unchanged rewrote the file, and the empty-to-null conversion turns a document somebody deliberately cleared into a payload that reads as "no body was sent". Scoped to the editor's own paths rather than exempting a key name, because `body` is an ordinary field elsewhere.

### The page, and why it is a page

Editing is work measured in minutes, so it needs the window — and a page can be reloaded, linked to and left open in a second tab, none of which a modal can. The autosave is a `fetch` and never an Inertia visit: it fires every few seconds, and a visit would re-render the page, re-read the document off the disk to convert it again, and push a history entry for every pause in somebody's typing. It is debounced at two seconds **and** floored at twenty, because a debounce alone never fires for somebody who types continuously for an hour — exactly the person with the most to lose — and it is flushed on `beforeunload` and on Inertia's own `before` hook, since an in-app navigation never raises the first.

Where it is offered: `editor_url` on `FilePreview::describe()`, read by the document page's **Edit contents** button and by the file manager's preview modal, and on each file row for the kebab's **Edit contents**. One field, resolved by `DocumentEditor::mayEdit()`, so no page works out for itself whether a format is editable — a page deciding that is a page offering a door somebody loses work behind.

### A document may hold pictures

The editor dropped images, and the reasoning was right about the thing it refused and too wide in what it concluded. An image in a `contenteditable` arrives as a `data:` URI, so admitting one puts arbitrarily many megabytes of base64 into a column written every two seconds, and then into a `.docx` built from it, with no upload policy anywhere in the path. What that argues for is that **the column holds a link and never a payload** — not that a Word document may have no pictures in it, which is not an office document.

So a picture is stored the way every other byte here is: it passes `UploadPolicy`, its bytes go through `FileStorage` at a path `FilePathFactory` derives, and the markup carries `/files/editor/image/{public_id}`. `EditorHtml` admits `<img>` with exactly that shape of `src` and refuses every other — a `data:` URI is the payload this exists to keep out, an external URL reports every reader of a confidential document to whoever owns that host and breaks the day they take the picture down, and `javascript:` is the ordinary reason a sanitiser exists. An `<img>` whose `src` is refused is **dropped**, not kept bare: every other attribute degrades gracefully, where an image is only its source.

**`file_editor_images` is its own table and not `files`.** A `files` row is somebody's storage — listed, counted, moved, shared, versioned, trashed. A picture inside a document is a *part* of one, like a version or a thumbnail or a QR label, and giving it a `files` row would put a dozen fragments of a memorandum into the owner's file list the first time they pasted a chart. `unique(file_id, sha256)` makes reading idempotent: every open lifts the document's pictures out of the archive, and without it a document opened forty times would cost forty copies of its letterhead. Per file rather than globally, because a row reachable from two documents is deleted by whichever is purged first.

**The converter's whole vocabulary for a picture is the `data:` URI**, in both directions, and that is what keeps `WordDocumentConverter` ignorant of this application — the property that lets it be tested against a `.docx` and a string with no database at all. `DocumentEditor::internalise()` turns them into stored images on the way in and `externalise()` turns them back on the way out, so a data URI exists for the length of one call, which is exactly the lifetime the old refusal was asking for.

**`WordDocumentConverter::IMAGE_EXTENSIONS` is PHPWord's list, not ours** — PNG, JPEG and GIF. WebP is the live absence and is worth naming, because it is in the catalogue's image group and somebody will try it: admitting it would mean an upload that works, a draft that shows the picture, and a commit that refuses the whole document.

> **Trap.** `externalise()` **removes** an `<img>` it cannot resolve rather than leaving it. PHPWord's parser *throws* on a `src` it cannot load — having first tried to fetch it over HTTP — so one unresolvable picture does not lose the picture, it refuses the entire save. The lookup is by `file_id` as well as `public_id`, because the markup arrives from a request: without the first clause, a URL naming a picture from somebody else's document would be fetched and written into this one.

> **Trap.** Serving a picture resolves against the **file**, never the image. `AccessResolver` has not heard of `FileEditorImage` and must not — a second subject is a second, quieter door to one document's contents. It is `view` and not `download`, because the bytes are streamed by us to a reader already admitted; `download` marks a copy leaving the server, and a picture drawn inside an editor is not one. 404 rather than 403, so "not yours" and "no such image" stay indistinguishable.

> **Trap, and it was live, and it was reported.** PHPWord interpolates a run's text straight into `word/document.xml` unless `Settings::setOutputEscapingEnabled(true)`, which is **off by default** — so one `&`, `<` or `>` anywhere in a document produced a main part that was not well-formed XML. Word calls that unreadable content; reading it back here yields *nothing*. The save reported success and the next open showed an empty document where somebody's work had been, and `Finance & Admin` was enough to do it. The setting is turned on in `toDocx()` rather than in a provider, because this is the one class that writes a document from text a person typed and a setting whose reason lives three files away is a setting somebody removes; it is deliberately not restored, since escaping output is correct for every writer there is.

> **Trap, the other half of the same one.** PHPWord's Word2007 reader hands back the *raw* characters of `<w:t>`, so a correctly escaped document — which is now every document this class writes, and every document Word writes — comes back with `&amp;` as four characters. Left alone that round trip **grows**: `&` renders as `&amp;` after one save and `&amp;amp;` after the next. `appendText()` decodes once, at the one seam where text leaves a PHPWord element, and the test asserts three passes rather than one, because a single round trip cannot tell a stable answer from one that has escaped exactly once.

> **The guard, rather than a third instance.** `addHtml()` cannot be trusted to complain — it parses with `loadXML`, and libxml's answer to markup it dislikes is to abandon the parse and hand back a document PHPWord walks to the end of, adding nothing. That has now shipped twice, and both times what reached the disk was a valid, perfectly empty `.docx` written over somebody's work. So `toDocx()` asserts the invariant instead of reasoning about it: a fragment with text or a picture in it must produce at least one element, or the save is refused. A refusal costs one save; writing the empty document costs the document, and tells the person it worked.

> **Trap, and it was live.** `Html::addHtml()` parses its fragment with `loadXML`, so `<br>` and `<img>` — which is exactly what `DOMDocument::saveHTML()` writes, because they are void in HTML — are a tag mismatch in XML. libxml abandons the parse, PHPWord adds **nothing**, and `addHtml()` returns without raising anything this application can catch: the commit succeeds and writes a valid, perfectly empty `.docx` over somebody's document. **One line break anywhere was enough**, and the editor's whole test corpus happened not to contain one. `forWriting()` closes void elements, at the one seam where the vocabulary stops being HTML and starts being XML.

### What the toolbar offers is what the round trip keeps

Bold, italic, underline, strike-through, four alignments, six heading levels, two kinds of list, a link, a table, a picture — and now **typeface, size, colour, superscript and subscript**. Every one of those is in the ribbon because it passed one test and for no other reason: PHPWord has to be able to write it from the markup *and* read it back out of the document it just wrote.

Three things people ask for failed that test and are therefore **refused where markup enters** rather than lost after a save. **Highlighting** is written as `w:shd` and the reader loses it. **Line height** is written as `w:spacing` and the reader loses it. **Indentation** is not even written. A button for any of them would be formatting somebody applies, autosaves, and finds gone — and the sanitiser dropping it means nothing is ever *shown* that will not be there next time, which is the property that matters to whoever is typing.

**The `style` attribute is the one exception to "no style", and it is admitted as values re-serialised.** `EditorHtml::typographyOf()` parses four properties — `font-family`, `font-size`, `color`, `font-variant: small-caps` — refuses what it cannot name, and writes the attribute out again from what survived; a `<span>` left with nothing is unwrapped, so a browser's own stray spans cannot accumulate one per autosave. That is the same rule `alignmentOf()` follows, and the alternative is a CSS parser's whole attack surface for the sake of three dropdowns.

**The typefaces are a list, not a text box.** A font name is a reference to *software on the machine that opens the document*: a name nothing there provides is substituted silently, so a document set in something exotic looks different to every reader. `EditorHtml::FONT_FAMILIES` is the eleven families Word ships with on both Windows and macOS, it is sent to the page as a prop, and `WordDocumentConverter` checks against the same constant when it reads one back — because a face emitted by the converter and dropped by the sanitiser is a document that looks one way when it opens and another after the first autosave. Small capitals are **read and kept but not offered**: a document arriving from Word may be set in them, and dropping somebody's formatting because we have no button for it is the opposite failure.

> **Trap.** `execCommand('fontSize')` only speaks the seven-step HTML scale, which has no points in it, and there is no command that sets a real size. The size control therefore asks for the sentinel step with `styleWithCSS` **off**, which wraps exactly the runs the selection covers — including a selection crossing three paragraphs or starting mid-word, which a hand-rolled range walk gets wrong — and then rewrites those `<font size="7">` tags into spans carrying the size actually chosen. The browser does the selection arithmetic; we do the units.

### A picture has layout, and the editor keeps only what the round trip keeps

Word's Picture Format tab is large and most of it has no HTML equivalent. What survives in both directions is **a size and one of four layouts** — in line with text, text wrapped around it, behind the text, in front of the text — carried as `width`, `height` and `data-wrap` on the `<img>`, and that is exactly what the editor offers. A control for anything else would be a control somebody uses and then silently loses, which is the one failure this feature is built to avoid.

**Correspondence is by order, in both directions.** `wrapsIn()` reads the `data-wrap` of each `<img>` in document order on the way out and `applyImageLayout()` walks PHPWord's own `Image` elements in the same order; `geometryIn()` reads the geometry of each picture in `word/document.xml` in order on the way in and `imageElement()` shifts one off per picture it emits. Matching on the `src` or on the media part is the tempting alternative and it is wrong: one picture placed twice at two sizes is one media part and two layouts.

**PHPWord's Word2007 reader keeps no geometry at all** — not the extent, not the wrap — so the archive is parsed directly. Two dialects have to be read, because two writers produce them: `w:drawing` (DrawingML, which is what Word writes, sized in EMUs at 9525 per pixel and floating via `wp:anchor`) and `w:pict` (VML, which is what PHPWord writes, sized in CSS units on `v:shape` and floating via `w10:wrap`).

**A picture with no size of its own is written to fit the page, and that is not a preference.** PHPWord writes a picture that carries no `width` at its natural pixel count and emits that number as *points*, so an ordinary 1,919px screenshot was saved 26 inches wide: off the page in Word, drawn far outside the page by the browser's renderer, and so indistinguishable on screen from a save that had lost the picture. It looked right on the writing surface the whole time, because a canvas is CSS and CSS has `max-width` — a Word document has no such thing, so the size has to be written down. `withPictureSizes()` measures the picture's own bytes and bounds it to the text column the editor draws, 624px, keeping the ratio. It is a **ceiling, not an override**: a picture somebody sized themselves is untouched.

> **Trap.** The seam that closes void elements for XML used a lazy `[^>]*?` with an optional slash after it, which backtracks across the whole attribute list — and a picture's `src` at that point is megabytes of base64. So on exactly the documents that held a picture it passed PCRE's `backtrack_limit`, `preg_replace` returned **null**, and the cast around it handed the writer an empty string; the guard above caught the empty document, so every real picture reported *"These edits could not be written as a Word document"*. Greedy `[^>]` cannot cross the bracket and is linear, so the patterns here are greedy; a null from PCRE is now refused with `preg_last_error_msg()` rather than cast, in `forWriting()` and in `DocumentEditor`'s two rewrites alike. Nothing that walks a document's markup here may be lazy, and nothing may cast the result.

> **Trap.** PHPWord writes `<w10:wrap type="inline"/>` on **every** picture it draws, so the element's presence says nothing about whether the picture floats. Reading it as "this is positioned" reported every ordinary inline picture as `front`, so a document opened and saved unchanged came back with each picture lifted out of the flow. `pictGeometry()` tests `type="inline"` first, and `test_each_picture_layout_comes_back_as_itself` asserts the absence of `data-wrap` for the inline case rather than only the presence of the other three.

**On screen it is a likeness, and says so.** Selecting a picture draws an overlay — a ring, a panel of the four layouts, a width in pixels, and one corner handle — and nothing is written into the markup to mark the selection: no class, no attribute, so what the surface holds is what gets saved and the sanitiser is not asked to strip an editing artefact. Wrapping is *drawn* (a float, which is what "square" means on a page); layering is **indicated** with a dashed ring and, for behind, a faded picture, with the word spelled out in a line under the canvas. Text flowing over or under a picture needs the picture taken out of the flow, and a picture out of the flow in a `contenteditable` is one the caret can neither reach nor delete — so Word lays those two out when it opens the document, and the editor marks them instead. One handle and not eight, because the aspect ratio is kept whichever way the drag goes.

`EditorHtml` is the gate on all of it: `data-wrap` is an allowlisted attribute with an allowlisted **value**, and `width` and `height` are bounded to 16–4000, because the converter matches on the word and a word it does not know would fall through to a default — laying a picture out some way nobody chose.

### It is drawn as a document, not as a form

A ribbon that does not scroll, a grey canvas, and a page on it with an edge and a shadow — 816px wide, which is 8.5in at 96dpi, with a real inch of margin. The surface was a panel with wide padding, and the complaint was exactly what that shape produces: the reader cannot tell where the document ends and the application begins, so a writing surface reads as a large text field. A sheet lying on a canvas says "this rectangle is the document" without a word of explanation. `.doc-sheet` and `.doc-canvas` in `app.css` own the shadow and the inset; the shadow is written out rather than taken from the `shadow-*` scale, because what is wanted is a sheet lying *on* something and not a card floating above it, and the hairline outline is what keeps the edge legible in the dark theme where canvas and sheet are close in value.

It is a **likeness and not a print preview**: one page however long the document is, and no pagination, because `WordDocumentConverter` cannot promise where a page ends — Word lays the document out when it opens it. Drawing page breaks we cannot keep would be a claim the reader has no way to check. The canvas scrolls and the ribbon does not, which is why the scroll region is inside the panel rather than on the window.

A plain-text file gets the same canvas and the same sheet, monospaced and unmargined, because the reader is doing the same thing on both and only the typography differs.

**And it takes the window, not a page inside `AdminShell`.** Every other screen here is a card in a shell with a sidebar, a header and a breadcrumb, which is right for a table somebody is scanning on the way somewhere else. Editing is not that: it is work measured in minutes on a document that is 816px wide before its margin, and the shell's chrome took something like a third of a laptop screen before a word could be typed — so the page somebody came here to write on was the smallest thing on the screen. The editor is therefore `fixed inset-0` at `z-30`, over the shell rather than inside it, the way a word processor is a window and not a tab in a file browser. Nothing is lost by it, because the one way out of an editor is the one way out of an edit, and Back and `Save this version` are both in the strip at the top; the modals and the toasts keep their own higher layers.

Two consequences follow from leaving the shell, and both are put back rather than dropped. The `error` flash has nowhere to be shown, so the page carries its own `FeedbackModal` — a refusal nobody sees is a refusal the reader acts as though never happened. And the canvas is sized by `flex-1` against the page's own column rather than by a viewport calculation, which is what stops a notice added above it from silently cropping the document below.

### Back, and where a saved version lands

Both go to **where the editor was opened from**, and neither is the server's first answer.

`DocumentEditorController::returnUrl()` can only guess — the document's page for a tracked file, the containing folder otherwise — and it has to, because the editor is reachable from a bookmark, a second tab and a reload, none of which has a history. The guess is wrong about half the time: somebody who opened the editor from My Files was put on a document page they had not asked to see. So each door leaves a note in `sessionStorage` through `resources/js/editorReturn.js`, keyed on the editor's own URL — the one string the kebab, the preview modal's anchor and the document page's button all hold — and the editor resolves it once on arrival, falling back to the server's guess.

**A save ends the edit.** It used to re-render the editor, which is tidy and wrong: somebody who has just said "this is the version" is done with the document, and leaving them on the writing surface invites a second edit of bytes they have already published. The page sends `return_to` with the commit rather than navigating afterwards, so the success flash lands on the page the reader ends up on instead of being consumed on the way past.

> **Trap, and it was reported as a save that did nothing.** A return target may not pin a version. The document page and the preview both take `?version=N`, and the note of where the editor was opened from is written *before* the edit — so somebody who opened the editor from version 1 was redirected back to version 1 after saving version 2, where the page rendered the bytes they had just replaced and called them current. The parameter is dropped in `editorReturn.js` **and** in `safeReturn()`, because the second is the side that issues the redirect and a rule only the page keeps is not a rule. Everything else in the query survives: a filter, a tab or a scroll target is still where the reader was.

> **Trap, the other half of that report.** A refused commit used to close its dialog, which put the one explanation of what had gone wrong — `form.errors.body`, rendered inside it — behind a dialog that was no longer there. A refusal then looked exactly like a save that had worked and produced no version: nothing moved, nothing was said, and the file was still at the version it started at. There are three real reasons for one — the ability was taken away mid-edit, which `DocumentEditor::assertEditable()` reports as a validation error on `body`; the document is over the ceiling; the bytes could not be written — and none of them is served by silence. The dialog now stays open and a toast is raised beside it.

> **Trap.** A return target is a **redirect**, and a redirect taken from the request is an open redirect unless the server narrows it. `safeReturn()` accepts one leading slash and no second one and no backslash, which rules out `//host` — protocol-relative, reads as a path and is not one — a scheme, and a path separator enough user agents accept. Anything else falls back to `returnUrl()`. The narrowest rule that accepts the paths this application generates is the one least likely to be widened by accident later.

## Searching contents

`file_texts` holds the words inside one version of one file. `App\Services\Files\TextExtractor` reads them; `App\Services\Files\TextIndex` writes and searches them.

| Extension | Read by | `source` |
| --- | --- | --- |
| `text/*` (txt, md, csv…) | PHP | `plain` |
| `.docx` | `word/document.xml` out of the zip | `word` |
| `.xlsx`, `.xlsm` | PhpSpreadsheet, values only | `sheet` |
| `.pdf` | `pdftotext` | `pdf` |
| images, and a PDF `pdftotext` found nothing in | `tesseract` | `ocr` |

- **A scanned PDF falls through to OCR.** `pdftotext` on a scanner's output returns whitespace; believing it would report the files an office has most of as having no text.
- **Every extractor may fail, and a failure is "no text".** Nothing here may assume a toolchain. `setup:doctor` → *Searching contents* reports which programs are present and names what is unsearchable without them.
- **Bounded on the way in**: `MAX_BYTES` read, `MAX_CHARACTERS` kept.
- **Never interpreted.** Text in, text stored, text searched, text interpolated. External programs take an argument list, never a shell string.
- **Indexed beside the thumbnail**, at each caller (`FileManager`, `FileVersionService`, `DocumentRegistrar`) rather than inside `FileStorage` — `TextIndex` depends on `FileStorage`, so that would be a container cycle. The whole call is wrapped.
- **One row per `(file_id, version)`**, so a replacement adds rather than overwrites.
- **The search clause lives inside `File::scopeMatching()` and `Document::scopeMatching()`**, so it only ever widens within rows the caller's access rules already allowed. `AccessResolver` has never heard of a `file_texts` row.
- `php artisan files:index-text --apply` backfills a store that predates the feature; `--force` re-reads indexed versions, for after an extractor or a program is added.

### Traps

- `FileTypes::group()` answers `images`, plural. `image` matches nothing.
- `like`, not `MATCH … AGAINST`: a full-text predicate matches whole words against a stop list and a minimum length, so `PTRI-2026` and three-letter acronyms would return nothing. The index is on the column for ordering; the predicate is substring.

## Storage allowances

`App\Services\Files\StorageQuota` is the one answer to both "what may this account occupy" and "what does it occupy now".

**The ceiling.** `users.storage_quota_bytes` when it is not null, otherwise `upload_settings.default_quota_bytes`. Zero means *no ceiling* in both places. The account column is nullable rather than zero-defaulted so that a real `0` there can mean "this one account is unbounded" — an override the office default must not be able to overrule.

**The usage.** The sum of `files.size_bytes` **including trashed rows**, plus every `file_versions.size_bytes` belonging to those files. Both halves are deliberate: a trash that did not count would make deleting the way round a quota, and nothing prunes a version by design, so versions are bytes only this account's history keeps alive. The refusal message says so, because the trash is usually where somebody's room has gone and only they can empty it.

**Where it is enforced.** `FileStorage::store()`, `copy()`, `putVersion()` and `copyVersionForward()` — every path that puts new bytes on the disk — each *before* the transaction opens, so a refusal writes nothing. It throws `ValidationException`, like `UploadPolicy`, because the file is permitted and simply will not fit. A replacement is charged to the **file's** owner, not to whoever replaced it.

**Where it is shown.** `StorageAllowance`, one component, on My Files, the account's Security tab and the Users form. Every figure arrives pre-formatted from `summaryFor()`, so no screen can round differently from the refusal. An account with no ceiling draws no bar.

### Traps

- A mass `UploadSetting::query()->update(...)` fires no model events, so the policy's cache-busting `saved` hook never runs and `current()` keeps answering with the row it already read. Update through the model.
- `usedBy()` reaches `file_versions` by `whereIn` over the owner's file ids rather than by `whereHas`, because the relation applies the file's soft-delete scope and would drop exactly the versions a trashed file consists of.

## Testing

`Storage::fake('documents')` **and** `Storage::fake('public')` in `setUp()`: the first for the real path, the second so a legacy-path read in a test cannot reach the real filesystem.

> **Trap.** `actingAs()` persists for the rest of a test. A "signed out visitor" case has to call `Auth::logout()` explicitly, or it passes while asserting nothing. `FileAccessTest` does, and also asserts the resolver directly for a null user.
