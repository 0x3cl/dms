# DocTrack — features

What the application does, named, with what each one is for. One entry per
feature: a sentence of explanation and the office situation it answers.

Written for an office audience. The architectural *why* behind each of these is
in [`CLAUDE.md`](../CLAUDE.md); the per-module detail is in
[`modules/`](modules/README.md).

The exported deck of this, with screenshots, is
[`presentations/doctrack-features.pdf`](presentations/doctrack-features.pdf).

---

## Filing and tracking

**Tracking codes.** Every document filed gets `ABBR-YYYYMMDD-NNNN` — a per-type,
per-day series issued under a row lock, so two uploads at the same moment can
never share one.
*Use case:* somebody rings about "the turnover report" and there are four. The
code says which.

**QR Trackers.** A printable label per document. On a public or private document
it encodes a share link, so scanning it opens the document without an account;
on a confidential one it encodes the tracking URL, so staff scan it and sign in.
*Use case:* the label goes on the physical folder. Whoever receives it scans it
instead of asking where the soft copy is.

**Label sheets.** Tick several documents on the register and print their labels
as one sheet, 2.5in cells, sized not to be cut across a page.
*Use case:* a batch of forty case folders being labelled in one sitting.

**Stamping.** The tracking code and a QR symbol can be drawn *into* the file —
a cover page for Word, a cover sheet for a workbook.
*Use case:* the copy that gets emailed carries its code, so a printout made from
it is still traceable.

**Public tracking page.** `/track` answers anyone with a code: a public document
is described and previewed with no account; a restricted one says only that it
exists and cannot be opened, and points at the two real doors — sign in, or ask
the uploader.
*Use case:* the courier holding the folder, who has no account and never will.

**Importing an existing register.** `documents:import-register` brings years of
paper filing in from a CSV. Imported entries carry their own codes and dates and
have no file attached.
*Use case:* the day the system goes live, the register answers for the documents
the office already holds rather than only for new ones.

---

## Who can read what

**Three classifications.** *Public* — anyone holding the code. *Private* — the
uploader and the people tagged, and a link can be sent to someone with no
account. *Confidential* — the named list and nothing else; no URL exists that
opens it.
*Use case:* a circular, a memo for three sections, and a disciplinary file are
not the same kind of thing.

**One access rule.** Every read of a document, file or folder is decided in one
place and fails closed; the listings restate it in SQL and a differential test
holds the two together.
*Use case:* nobody has to remember which screen enforces what.

**Access requests.** A reader refused a document can ask its uploader from the
refusal page itself. Granting adds them to the recipient list and nothing else.
*Use case:* the name that was left off the list on Friday afternoon.

**Revoking a viewer.** Removing somebody stamps the row rather than deleting it,
so the trail records the withdrawal and the person is told they were removed
rather than that they were never on the list.
*Use case:* staff who move section and should stop seeing the old office's work.

**Share links.** One live link per item, with an ability (view or download), an
optional expiry and an optional view cap. Editable, revocable, and re-addressable
without losing the record of what it had been doing.
*Use case:* sending a document to a supplier who will never have an account.

**Who opened a link.** A visitor with no account is asked once who they are, and
may stay anonymous under a stable handle.
*Use case:* a hand-off trail that says "Unknown, four times" answers nothing.

---

## The record

**Audit trail per document.** Upload, views, downloads, acknowledgements,
hand-offs, replacements, reclassifications, relations — readable by anyone who
may read the document, filtered by action, office, date and version.
*Use case:* "who has seen this, and when did it reach Finance?"

**Mark received.** Scanning a label opens the document with a Mark received
button on it. Only the person can say a document reached them, so the system
never claims it for them — and it can be recorded again when the document comes
back round.
*Use case:* the paper folder that arrived at a desk, with nothing downloaded.

**Activity trail.** Everything that happens to a file or folder, including
failures, behind its own permission.
*Use case:* a file that is not where somebody left it.

**Download register.** Who took a copy, when, and to which address.
*Use case:* the one report an auditor asks for by name.

**CSV export.** Both reports export as streamed CSV with every filter in force.
*Use case:* evidence that goes in an email rather than in a screenshot.

**Snapshots, not joins.** Audit rows carry the actor's name, office and face as
they were at the time.
*Use case:* a division renamed this year does not rewrite where a document was
two years ago.

---

## Working with files

**Personal storage.** Folders, uploads, a trash that restores what one delete
took — and what others have shared with you listed at the top of your own
storage rather than on a page you have to remember.

**Versions.** Replacing a file keeps every earlier one, with who put it there
and when. The tracking code, the printed label, the share link and the trail all
survive a replacement.
*Use case:* "the version I downloaded on Monday" is a thing that still exists.

**Editing in place.** Word documents, text, Markdown and spreadsheets open in the
browser, autosave to a private draft, and **Save this version** writes an
ordinary new version.
*Use case:* a typo in a filed memo, fixed without a download-edit-reupload round
trip that loses the code.

**Previews.** PDFs, images, video, audio, Word and Excel are drawn in the browser
from our own stream — nothing leaves the building. PowerPoint and legacy Office
go through Microsoft's viewer, and a confidential document never does.

**Duplicates.** The same bytes filed twice, found by the checksum every upload
already carries, ordered by what deleting the extras would recover — and said on
the upload itself, when somebody can still do something about it.
*Use case:* the quarterly "why is the disk full".

**Searching contents.** The words inside a file are read when it is uploaded, so
a phrase finds the document even when nobody remembers its title. Scanned
documents are read by OCR, and results found that way say so.
*Use case:* "the memo that mentioned the dye trials" — which is how people
actually remember documents.

**Storage allowances.** A per-account ceiling, with a per-account override. The
trash and superseded versions count, so tidying is what frees space.
*Use case:* one account's video library is not the whole institute's disk.

**Archives.** Zip files are extracted entry by entry to paths this application
generates, so nothing in an archive can choose where it lands.

---

## Being told

**Notifications.** A document shared with you, a request waiting on your answer,
its outcome, and how a backup run went — on the bell, and by email where the
account has an address and wants them.
*Use case:* the colleague who is not in the application today.

**Reminders.** A weekly, once-only chase for documents tagged on somebody and
never acknowledged. Nobody is chased twice in a window.
*Use case:* the hand-off that stalled and nobody noticed.

**Live updates.** Trails and notifications update without a reload, and the
wordmark's colour says whether that connection is up.

---

## Administration

**Roles and permissions.** One role per account, `{module}.{action}` permissions
per role, every route gated on one, and the sidebar showing exactly what the
role reaches.

**Accounts.** One list for people and sign-ins. Closing an account asks what
becomes of what it holds — hand it over, or leave it — and never deletes it.

**Divisions and sections.** The office structure, with a stable code beside each
name so renaming is safe. A refused delete says what is using the record.

**Document types and groups.** The filing vocabulary, and the code prefix each
type stamps into its tracking codes.

**Upload rules.** One administrator-edited policy: which formats, what size
window per format, how many files, what archives may do. Program and script
formats cannot be permitted by anybody.

**Account security.** A sign-in audit of every attempt on your own account, a
password policy, and optional two-factor with ten one-time recovery codes.

**Backups.** The database and the uploaded files as two archives, scheduled,
retained, downloadable, and optionally mirrored to a Google account. Restoring is
documented rather than wired to a button.

**Readiness check.** `/setup` and `php artisan setup:doctor` answer "is this
installation actually set up" — the storage link, directory permissions, PHP
extensions, the queue worker, the scheduler, mail, Reverb, the compiled bundle.
*Use case:* every one of these fails the same way otherwise — the application
reports success and the thing does not work.

**Guided tours.** A walkthrough per module, offered only where the role can
reach the screen.
