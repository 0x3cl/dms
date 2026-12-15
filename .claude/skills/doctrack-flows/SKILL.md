---
name: doctrack-flows
description: "Use when the task is about how something travels through this system end to end rather than about one file — filing a document and getting its code and label, who may open it and how a refusal is answered, sharing by link, replacing a file and what that does to versions and trails, editing a document in place, deleting and restoring, and taking a backup. Also use when tracing a bug across modules, when asked what happens when a user does X, or when deciding which of several existing doors a new feature belongs behind. Activate before adding a second way to do something that already has one."
---

# DocTrack flows

The paths through the system, and — the point of this file — **which door each one
already has**. Nearly every defect this codebase has recorded came from a second
door onto one act. Before adding a path, find the existing one here.

## Filing a document

Two doors, **one implementation**: `App\Services\Documents\DocumentRegistrar`.

1. `DocumentController::store()` (the register's upload form, with a **Save to**
   folder picker) or `FileActionController::upload()` (My Files, where the fields
   are asked for whenever a single file is chosen).
2. Both store bytes first — `FileStorage` at a path `FilePathFactory` derives —
   then hand the **already stored** `File` to the registrar.
3. The registrar issues a code (`TrackingCodeService`, a per-type daily series read
   from both the highest code on record *and* a locked `document_series` row),
   writes the `documents` row, draws the QR label (`QrLabelService`), stamps the
   bytes where the format allows, opens the trail with `DocumentAction::Uploaded`,
   tags recipients and notifies them.
4. A public or private document gets a share link minted with it, because the
   printed label encodes that link. A confidential one never does, and its label
   falls back to the tracking URL.

**Neither door invents a folder.** A destination the uploader cannot write into is
refused, not quietly swapped for their root.

## Opening a document

Every read goes through `AccessResolver`, first-match-wins: share link → the
tracked-document rule → ownership → a share on the item → a share inherited from
the nearest ancestor folder → effective visibility → the administrator's read.
Fails closed.

- **Three levels, two questions.** Public is readable by anyone with the code.
  Private and confidential are the uploader plus the tagged list, *identically* —
  what separates them is whether a session-less URL may exist. Ask
  `linkableNow()`, never `=== Confidential`.
- **A tracking code is not a credential.** It is printed on the folder and
  guessable. `/track` is public and describes a public document to a visitor with
  no account; a restricted one answers that it exists, says the reader cannot open
  it, and offers the ask — never the title, the type or the uploader.
- **A refusal is a page about the document**, `documents/restricted`, carrying the
  code so a reload or a forwarded URL still works. `unauthorizedRedirect()` is for
  editing, deleting and minting — acts with no page to stand on.
- **Two refusals, not one.** "Never tagged" invites an ask; "removed by the
  uploader" describes a decision. `refusalMessage()` asks `wasRemovedAsViewer()`.

## Asking for access

`documents/restricted` → `AccessRequestController::store()` → the uploader answers
from `AccessRequestsMenu`. Granting creates a `document_recipients` row **and
nothing else** — the resolver already reads that table, so the feature adds no new
way in. There is deliberately **no decide permission**: the question is per-record.

## Sharing by link

`SharingService` owns it. **One live link per item**, edited rather than replaced —
revoke-and-recreate silently breaks every message the old URL was pasted into.
`regenerateLink()` is the act for "it has gone further than I meant": new token,
same row, same ability and cap, and `view_count` **is** reset there (and is
deliberately *not* reset by an ordinary edit).

A link's ability and the item's live visibility are re-checked on **every**
redemption, not only at creation: an item can be reclassified after a URL has been
sent. A `restricted` link resolves to the holder's own access and is what a
printed label on a private document carries, so photographing the folder gives
away nothing.

## Replacing a file

One implementation, `FileManager::replace()`, three doors: the Replace dialog, the
document edit form, and the editor's **Save this version**.

The `files` row **is** the current version; only superseded ones move to
`file_versions`. That is what leaves the tracking code, the label, the link and its
token, every recipient and the whole trail standing — `documents.file_id` never
changes. It takes `lockForUpdate()`, writes the activity row including the failure
row, and puts `DocumentAction::FileReplaced` on the document's own trail.

Only a tracked document's **uploader** may replace its bytes, even against a manage
share — otherwise anyone holding one could swap what a printed code names.

## Editing in place

`/files/editor/{file}`, for Word, plain text, Markdown and `.xlsx`. Two buttons and
the whole design is the line between them: **autosave writes a draft**
(`file_edit_drafts`, private per author, no version, no trail, no bytes served from
it) and **Save this version** commits through `FileManager::replace()`. Who may
edit is `FileManager::mayReplace()` and nothing else; refused *before* the editor
opens, never at the commit.

`App\Support\EditorHtml` and `App\Support\EditorGrid` each state one subset in both
directions — a tag the editor accepts that the converter cannot write back is
formatting somebody applies and silently loses. An unsaved draft holds navigation
through `HoldTheOpenEditor` middleware, released only by leaving deliberately.

## Deleting and restoring

A document and its file are **one act**: deleting either trashes both under one
`deleted_batch`, and restoring either brings both back. `FileManager::delete()` and
`::restore()` own it; the controllers delegate.

Restoring revives the ancestor chain above the item (shallowest first, *not*
through `Folder::ancestors()`, whose default scope hides the trashed folders that
need reviving) and everything else sharing the batch. A restore renames on
collision rather than refusing, because it has no second chance to ask.

Two ways out of the trash, both on the same grant: restore, and purge. Purging, a
withdrawal, and erasing a backup archive each assert a **server-issued** four-digit
code (`DeletionConfirmation`, bound to a `$purpose`). Moving a file to the trash
does not — friction applied to everything stops being read.

## Taking a backup

`database` and `files` are **separate runs producing separate archives** — one
without the other restores to nothing usable. The listing is read from the **disk**,
not from `backup_runs`; an archive's age is the moment in its **name**, never its
mtime. A Drive copy failing is not a backup failing, and nothing in
`CopyBackupToGoogleDrive` may write the run's status. There is no restore button
and there will not be one; the procedure lives in `manifest.json` inside every
storage archive.

Backups need a supervised `queue:work` *and* a `schedule:run` cron —
`php artisan backups:doctor` asks the three questions from a shell.

## Where a new feature belongs

Ask in this order:

1. **Does an existing service already own this act?** Then it goes there, and the
   new screen calls it. Two implementations of one act is the defect this codebase
   keeps recording.
2. **Is this a different subset of a list, or a different screen?** A subset is a
   tab or a filter. "My Documents" and "All Documents" were two screens over one
   query; Shared with Me was a destination for a filter.
3. **Is the gate a module permission or a per-record question?** "Can this role do
   this at all" is a permission; "may they do it to *this* row" is the resolver or
   `owns()`. Deciding an access request is per-record, so it has no permission.
4. **Who is not in the room?** An act whose consequences reach people who are not
   on screen — a withdrawal, a regenerated link, an erased archive — is confirmed
   against the server and states what stops working and for whom.
