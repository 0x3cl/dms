<?php

namespace App\Services\Files;

use App\Enums\ActivityAction;
use App\Enums\DocumentAction;
use App\Enums\DocumentVisibility;
use App\Enums\FileAbility;
use App\Enums\FileVisibility;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\File;
use App\Models\Folder;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Documents\DocumentRegistrar;
use App\Services\Documents\QrLabelService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Every operation the file manager performs.
 *
 * The controllers do no authorization of their own: each method here resolves
 * the ability on the subject — and, for a move or copy, on the destination too
 * — inside the same transaction that writes. That is requirement 7's
 * "revalidate on every access or modification", and it is why no resolver
 * result is cached across a request.
 *
 * Each method also writes its own activity row, so an operation cannot
 * succeed unrecorded.
 */
class FileManager
{
    public function __construct(
        private readonly AccessResolver $access,
        private readonly FolderService $folders,
        private readonly FileStorage $storage,
        private readonly FileEventRecorder $events,
        private readonly ThumbnailGenerator $thumbnails,
        /*
         * Indexed where the thumbnail is made, and for the same reason: both
         * are derived from the bytes, both are allowed to fail, and neither is
         * an authorization subject.
         */
        private readonly TextIndex $text,
        private readonly FileVersionService $versions,
        /*
         * The registrar, for the one operation that reaches a document.
         *
         * No cycle: it depends on the tracking-code, label, sharing, type,
         * stamp and thumbnail services, none of which depend on this class.
         */
        private readonly DocumentRegistrar $registrar,
        /*
         * For one thing only: unlinking a label when a purge erases the
         * document it belonged to. A label is the one artefact of a
         * document that is not a `files` row, so `FileStorage` cannot
         * reach it.
         */
        private readonly QrLabelService $qrLabels,
    ) {}

    public function rootFor(User $user): Folder
    {
        return $this->folders->rootFor($user);
    }

    // ----------------------------------------------------------------- folders

    public function createFolder(User $actor, Folder $parent, string $name, ?Request $request = null): Folder
    {
        $this->assert($actor, $parent, FileAbility::Rename, 'You cannot add to that folder.');
        $this->assertNameFree($parent, $name);

        return DB::transaction(function () use ($actor, $parent, $name, $request): Folder {
            $folder = $this->folders->create($actor, $parent, $name);

            $this->events->record(ActivityAction::FolderCreated, $folder, $actor, $request, [
                'parent' => $parent->is_root ? null : $parent->name,
            ]);

            return $folder;
        });
    }

    public function rename(User $actor, File|Folder $item, string $name, ?Request $request = null): File|Folder
    {
        $this->assert($actor, $item, FileAbility::Rename, 'You cannot rename that.');

        if ($item instanceof Folder && $item->is_root) {
            throw new RuntimeException('A root folder cannot be renamed.');
        }

        $from = $item instanceof File ? $item->name : $item->name;
        $this->assertNameFree($this->containerOf($item), $name, $item);

        return DB::transaction(function () use ($actor, $item, $name, $from, $request): File|Folder {
            /*
             * A rename sets both names on a file, and that is the other half
             * of "a row is called what its current version is called".
             *
             * `name` is the folder's label and half of the `(folder_id,
             * name)` unique index; `original_name` is what the current
             * version is called, and it is what a download arrives as and
             * what every other surface renders. Writing only the first meant
             * renaming `draft.pdf` to `Budget 2026.pdf` left the download
             * still arriving as `draft.pdf` — the person had renamed the
             * label and nothing they could see afterwards agreed with it.
             *
             * It rewrites no history. The superseded rows in `file_versions`
             * keep the names they were uploaded under, and the rename itself
             * is recorded below with both sides of it.
             */
            $item->update($item instanceof File
                ? ['name' => $name, 'original_name' => $name]
                : ['name' => $name]);

            $this->events->record(ActivityAction::Renamed, $item, $actor, $request, [
                'from' => $from,
                'to' => $name,
            ]);

            return $item;
        });
    }

    // ------------------------------------------------------------------- moving

    /**
     * Move an item into a folder.
     *
     * Both ends are checked: the ability to take the item *out* of where it is,
     * and the ability to put something *into* where it is going. Checking only
     * the subject would let someone with a share on one folder deposit files
     * into another they cannot write.
     */
    public function move(User $actor, File|Folder $item, Folder $target, ?Request $request = null): File|Folder
    {
        $this->assert($actor, $item, FileAbility::Move, 'You cannot move that.');
        $this->assert($actor, $target, FileAbility::Rename, 'You cannot move anything into that folder.');

        $from = $this->containerOf($item);
        $this->assertNameFree($target, $item->name, $item);

        return $this->attempt(function () use ($actor, $item, $target, $from, $request): File|Folder {
            if ($item instanceof Folder) {
                $this->folders->move($item, $target);
            } else {
                $item->update(['folder_id' => $target->id]);
            }

            $this->events->record(ActivityAction::Moved, $item->refresh(), $actor, $request, [
                'from' => $from->is_root ? 'storage root' : $from->name,
                'to' => $target->is_root ? 'storage root' : $target->name,
                // Both ends by public id as well as by name, so the row still
                // identifies the folders after either is renamed.
                'from_id' => $from->public_id,
                'to_id' => $target->public_id,
            ]);

            return $item;
        }, ActivityAction::Moved, $item, $actor, $request);
    }

    /**
     * Copy a file or a whole folder into a folder — possibly from someone
     * else's storage.
     *
     * The copy is a new row with its own bytes and its own owner, so revoking
     * the original's share, or deleting the original outright, cannot reach
     * into the storage of whoever took a copy. That copy is theirs.
     *
     * A folder copies with its contents. That used to be refused — "copying a
     * folder means copying its whole subtree, which belongs with the archive
     * work" — but a file manager whose Copy silently ignores folders is worse
     * than one that does the work: the person selected a folder and nothing
     * happened. The subtree is walked here, in one transaction, with the ability
     * resolved on **every** descendant rather than only on the folder that was
     * clicked. A descendant the actor cannot copy is skipped and counted, never
     * silently included.
     *
     * Unlike a move, a copy does not refuse a name collision: duplicating
     * something into the folder it already sits in is the ordinary case, so the
     * copy is named "report (2).pdf" the same way a second upload of one name
     * is.
     */
    public function copy(User $actor, File|Folder $item, Folder $target, ?Request $request = null): File|Folder
    {
        $this->assert($actor, $item, FileAbility::Copy, 'You cannot take a copy of that.');
        $this->assert($actor, $target, FileAbility::Rename, 'You cannot copy anything into that folder.');

        if ($item instanceof Folder) {
            return $this->copyFolder($actor, $item, $target, $request);
        }

        return $this->attempt(function () use ($actor, $item, $target, $request): File {
            $copy = $this->storage->copy($item, $target, $actor);
            $this->thumbnails->generate($copy);
            $this->text->index($copy);

            $this->events->record(ActivityAction::Copied, $copy, $actor, $request, [
                'from_owner' => $item->owner_name,
                'from' => $item->folder?->is_root ? 'storage root' : $item->folder?->name,
                'to' => $target->is_root ? 'storage root' : $target->name,
                'source' => $item->downloadName(),
            ]);

            return $copy;
        }, ActivityAction::Copied, $item, $actor, $request);
    }

    /**
     * A folder and everything beneath it.
     *
     * Breadth-first by depth, so a child's new parent always exists by the time
     * the child is created. Each descendant's ability is resolved against the
     * *original*, because that is what the actor is being allowed to take a copy
     * of; the copies are theirs outright.
     */
    private function copyFolder(User $actor, Folder $folder, Folder $target, ?Request $request): Folder
    {
        if ($folder->is_root) {
            throw new RuntimeException('A root folder cannot be copied.');
        }

        // Into itself or its own subtree the copy would recurse forever, and
        // the check has to happen before anything is written.
        if ($target->id === $folder->id || str_starts_with($target->path, $folder->childPath())) {
            throw ValidationException::withMessages([
                'target' => 'A folder cannot be copied into itself or one of its own subfolders.',
            ]);
        }

        return $this->attempt(function () use ($actor, $folder, $target, $request): Folder {
            $descendants = Folder::query()->subtreeOf($folder)->orderBy('depth')->get();

            // Original folder id => its copy. Seeded with the folder itself, so
            // the loop below needs no special case for the top of the subtree.
            $copies = [];
            $copiedFolders = 0;
            $copiedFiles = 0;
            $skipped = 0;

            foreach ($descendants as $source) {
                $parent = $source->id === $folder->id ? $target : ($copies[$source->parent_id] ?? null);

                if (! $parent) {
                    // Its parent was skipped, so there is nowhere to put it.
                    $skipped++;

                    continue;
                }

                if ($source->id !== $folder->id && ! $this->access->allows($actor, $source, FileAbility::Copy)) {
                    $skipped++;

                    continue;
                }

                $copies[$source->id] = $this->folders->create(
                    $actor,
                    $parent,
                    $this->freeFolderName($parent, $source->name),
                    // The destination's privacy wins, exactly as it does for a
                    // single file: a public folder copied under a private one
                    // must not drag its openness across.
                    $parent->visibility?->value,
                );
                $copiedFolders++;
            }

            foreach (File::query()->whereIn('folder_id', $descendants->pluck('id'))->get() as $file) {
                $destination = $copies[$file->folder_id] ?? null;

                if (! $destination || ! $this->access->allows($actor, $file, FileAbility::Copy)) {
                    $skipped++;

                    continue;
                }

                $copy = $this->storage->copy($file, $destination, $actor);
                $this->thumbnails->generate($copy);
                $this->text->index($copy);
                $copiedFiles++;
            }

            $root = $copies[$folder->id];

            // One row for the operation, on the copy, carrying what it actually
            // did — including what it could not take, so a short copy is
            // visible in the trail rather than looking complete.
            $this->events->record(ActivityAction::Copied, $root, $actor, $request, [
                'from_owner' => $folder->owner_name,
                'from' => $folder->name,
                'to' => $target->is_root ? 'storage root' : $target->name,
                'folders' => $copiedFolders,
                'files' => $copiedFiles,
                'skipped' => $skipped,
            ]);

            return $root;
        }, ActivityAction::Copied, $folder, $actor, $request);
    }

    // ------------------------------------------------------------------ uploads

    public function upload(User $actor, Folder $folder, UploadedFile $upload, ?Request $request = null): File
    {
        $this->assert($actor, $folder, FileAbility::Rename, 'You cannot upload into that folder.');

        return DB::transaction(function () use ($actor, $folder, $upload, $request): File {
            $file = $this->storage->store($upload, $folder, $actor);
            $this->thumbnails->generate($file);
            $this->text->index($file);

            $this->events->record(ActivityAction::Uploaded, $file, $actor, $request, [
                'size' => $file->size_bytes,
                'type' => $file->mime_type,
            ]);

            return $file;
        });
    }

    // ----------------------------------------------------------------- versions

    /**
     * May this person put new bytes behind this file?
     *
     * Two conditions, and the second is the one that matters.
     *
     * `FileAbility::Rename` is the "may alter this item" grant, which is right
     * — but it is reachable through a share: `ShareAbility::Manage` carries it.
     * For an ordinary file that is exactly what a manage share is for. For a
     * **tracked document** it would be a side door of a kind this application
     * does not otherwise have: whoever held a manage share could swap the bytes
     * that a tracking code *printed on a folder* names, while the code, the
     * label and the share link all stayed intact, and the uploader would never
     * have approved the content their name is against. Replacing a tracked
     * document's file has always been behind `DocumentController::owns()`, and
     * opening a second door into personal storage must not quietly widen it.
     *
     * So this is the one source of truth for both the refusal below and the
     * `can.replace` flag on a file row — they cannot disagree, because they ask
     * the same method.
     */
    public function mayReplace(User $actor, File $file): bool
    {
        if (! $this->access->allows($actor, $file, FileAbility::Rename)) {
            return false;
        }

        /*
         * The **governing** document, for the reason given above read the
         * other way round. What must not be swapped behind a manage share is
         * a document somebody deliberately filed and put their name against.
         * Every uploaded file carries a jacket now, and holding this against
         * all of them would refuse every manage-share holder the ordinary
         * replacement a manage share exists to permit. See
         * `File::governingDocument()`.
         */
        $document = $file->governingDocument();

        return $document === null || (int) $document->user_id === (int) $actor->id;
    }

    /**
     * Supersede a file's bytes: version N becomes N+1.
     *
     * The upload policy is checked by the caller, before this is reached, for
     * the reason every other upload path does it that way: a refused file must
     * store nothing, and that means refusing before a transaction opens.
     *
     * Three things here are load-bearing.
     *
     * **The row is locked.** Two replacements arriving together would both read
     * version 1 and both try to become version 2. `unique(file_id, version)`
     * turns that into a failed insert rather than a corrupted history, which is
     * the right backstop — but a lock turns it into a correct version 3, which
     * is the right outcome. `FolderService::rootFor()` already establishes
     * `lockForUpdate()` as this codebase's answer to exactly this shape.
     *
     * **Bytes written are tracked and unlinked on failure.** Disk writes are
     * not transactional, so a rollback would otherwise leave bytes that no row
     * references — and that `files:purge --orphans` could never find, because it
     * only knows about `files` rows. The outgoing version's bytes are never
     * touched, so the worst case really is one stray blob. This is the
     * `ArchiveService` pattern.
     *
     * **A tracked document's trail gets its own row**, written here rather than
     * mirrored by `FileEventRecorder`, and `TrackingCodeService` is never
     * called: the series counter never goes backwards, so issuing a code for a
     * replacement would burn a number and change the string printed on paper.
     */
    public function replace(
        User $actor,
        File $file,
        UploadedFile $upload,
        ?string $note = null,
        ?Request $request = null,
    ): File {
        $this->assertReplaceable($actor, $file);

        /*
         * **Identical bytes are allowed, and recorded as identical.**
         *
         * This used to be a refusal — "that is the file already stored" — on
         * the reasoning that a version identical to the one it replaces is a
         * fabricated entry in a history whose whole purpose is to be
         * truthful. The reasoning was right about the goal and wrong about
         * the means, in two ways.
         *
         * It is not true that nothing changed. A replacement rewrites
         * `original_name`, the extension and the MIME type, so re-uploading
         * the same document under the name a browser gave it —
         * `template(1).docx` for `template.docx`, which is what downloading
         * your own file and sending it back produces — is a real change that
         * this refused outright.
         *
         * And it was refused from the *document edit form*, where the file
         * picker sits beside the title and the type. Leaving the same file in
         * it, which is the natural thing to do, failed the whole save: the
         * title change went with it, and the message named the file rather
         * than explaining why the title would not save.
         *
         * So the history stays truthful by **saying** the bytes are
         * unchanged rather than by refusing to record what happened. That is
         * the same principle as everywhere else here: an audit trail records
         * the act, and the act was a replacement.
         */
        $unchanged = $this->versions->isUnchanged($file, $upload);

        return $this->writeVersion(
            $file,
            $actor,
            ActivityAction::VersionReplaced,
            $request,
            fn (File $locked, array &$written): File => $this->versions
                ->supersede($locked, $upload, $actor, $note, $written),
            fn (File $locked): array => [
                'version' => $locked->versionNumber(),
                'from_version' => $locked->versionNumber() - 1,
                'size' => $locked->sizeBytes(),
                // Only when it is true: a false on every other row would be
                // noise in a table read by people.
                ...($unchanged ? ['identical_bytes' => true] : []),
            ],
            fn (File $locked): ?string => $note,
        );
    }

    /**
     * Bring an earlier version back, as a new version.
     *
     * No upload-policy check, and that is deliberate rather than an oversight:
     * these bytes already satisfied the policy once, and re-checking would mean
     * a policy tightened since made a file's own history unrevertable — a
     * settings change deciding something about the past.
     */
    public function revertTo(
        User $actor,
        File $file,
        int $version,
        ?string $note = null,
        ?Request $request = null,
    ): File {
        $this->assertReplaceable($actor, $file);

        if ($version === $file->versionNumber()) {
            throw ValidationException::withMessages([
                'version' => 'That version is already the current one.',
            ]);
        }

        $source = $file->versions()->where('version', $version)->first();

        if ($source === null) {
            throw ValidationException::withMessages([
                'version' => 'That version is not part of this file\'s history.',
            ]);
        }

        return $this->writeVersion(
            $file,
            $actor,
            ActivityAction::VersionReverted,
            $request,
            fn (File $locked, array &$written): File => $this->versions
                ->revert($locked, $source, $actor, $note, $written),
            fn (File $locked): array => [
                'version' => $locked->versionNumber(),
                'restored_from' => $version,
                'size' => $locked->sizeBytes(),
            ],
            // The document trail says a replacement happened and what it was,
            // because to a reader that is what this is. The mechanics —
            // "version 4 is a copy of version 1" — stay in the activity log.
            fn (File $locked): ?string => trim("Reverted to version {$version}. ".(string) $note),
        );
    }

    /**
     * The shared body of a replacement and a revert.
     *
     * One place, because the two differ only in where the new bytes come from
     * and what the trail says about them — everything that makes either *safe*
     * is identical, and two copies of a lock, a path-cleanup and a transaction
     * boundary is how one of them silently loses a piece.
     *
     * @param  callable(File, array<int, string>): File  $write
     * @param  callable(File): array<string, mixed>  $context
     * @param  callable(File): ?string  $remarks
     */
    private function writeVersion(
        File $file,
        User $actor,
        ActivityAction $action,
        ?Request $request,
        callable $write,
        callable $context,
        callable $remarks,
    ): File {
        /** @var list<string> $written */
        $written = [];

        try {
            return $this->attempt(function () use ($file, $actor, $action, $request, $write, $context, $remarks, &$written): File {
                $locked = File::query()->whereKey($file->getKey())->lockForUpdate()->first() ?? $file;

                $write($locked, $written);

                $document = $locked->document;

                if ($document !== null) {
                    DocumentLog::record(
                        $document,
                        DocumentAction::FileReplaced,
                        $actor,
                        $remarks($locked) ?: null,
                        $request?->ip(),
                        null,
                        $locked->versionNumber(),
                    );

                    // The register prints this beside the tracking code, so it
                    // follows the bytes it names.
                    $document->update(['file_name' => $locked->original_name]);
                }

                $this->events->record(
                    $action,
                    $locked,
                    $actor,
                    $request,
                    $context($locked),
                    $locked->versionNumber(),
                );

                $file->setRawAttributes($locked->getAttributes());

                return $locked;
            }, $action, $file, $actor, $request);
        } catch (\Throwable $e) {
            /*
             * After the rollback, never inside it. These are the bytes this
             * operation wrote and nothing else: a superseded version's path is
             * never in `$written`, because those bytes predate the attempt and
             * are still the ones somebody's history points at.
             */
            foreach ($written as $path) {
                $this->storage->forget($path);
            }

            throw $e;
        }
    }

    /** The refusal behind both, phrased for whichever reason applies. */
    private function assertReplaceable(User $actor, File $file): void
    {
        if ($this->mayReplace($actor, $file)) {
            return;
        }

        throw ValidationException::withMessages([
            'file' => $file->document !== null
                ? 'Only the person who uploaded that document can replace its file.'
                : 'You cannot replace that file.',
        ]);
    }

    // ----------------------------------------------------------------- deleting

    /**
     * Soft-delete an item, and a folder's whole subtree with it.
     *
     * The subtree is walked here rather than left to a database cascade, which
     * is why `folders.parent_id` is `restrictOnDelete`: a cascade would
     * hard-delete descendants with no audit row and no way back. This writes
     * one row per subject and is reversible.
     */
    public function delete(User $actor, File|Folder $item, ?Request $request = null): void
    {
        $this->assert($actor, $item, FileAbility::Delete, 'You cannot delete that.');

        if ($item instanceof Folder && $item->is_root) {
            throw new RuntimeException('A root folder cannot be deleted.');
        }

        /*
         * One identifier across everything this delete touches.
         *
         * `restore()` reads it to bring the same set back. Without it the only
         * way to find a folder's trashed children would be "everything trashed
         * under here", which would also revive a child somebody deleted on its
         * own last week — they never asked for it back.
         */
        $batch = (string) Str::uuid();

        $this->attempt(function () use ($actor, $item, $request, $batch): void {
            if ($item instanceof Folder) {
                $descendants = Folder::query()->subtreeOf($item)->get();
                $files = File::query()->whereIn('folder_id', $descendants->pluck('id'))->get();

                $files->each(function (File $file) use ($actor, $request): void {
                    $this->events->record(ActivityAction::Deleted, $file, $actor, $request, ['via' => 'folder']);
                    $file->delete();
                });

                // Deepest first, so a parent is never removed before its child.
                $descendants->sortByDesc('depth')->each(function (Folder $folder) use ($actor, $item, $request): void {
                    if ($folder->id !== $item->id) {
                        $this->events->record(ActivityAction::Deleted, $folder, $actor, $request, ['via' => 'folder']);
                    }
                    $folder->delete();
                });

                /*
                 * Stamped after the fact, in bulk. `SoftDeletes::runSoftDelete`
                 * writes only `deleted_at`, so setting the attribute before
                 * `delete()` would not persist it.
                 */
                $this->stamp(File::query(), $files->pluck('id'), $batch);
                $this->stamp(Folder::query(), $descendants->pluck('id'), $batch);
                $this->withdrawDocumentsOf($files->pluck('id'), $batch);
            } else {
                $item->delete();
                $this->stamp(File::query(), collect([$item->id]), $batch);
                $this->withdrawDocumentsOf(collect([$item->id]), $batch);
            }

            $this->events->record(ActivityAction::Deleted, $item, $actor, $request);
        }, ActivityAction::Deleted, $item, $actor, $request);
    }

    /**
     * Bring a trashed item back to where it was.
     *
     * "Where it was" is the part that is easy to get wrong. An item's parent may
     * itself have been trashed — deleting a folder trashes its whole subtree, so
     * that is the *normal* case, not an edge one — or may have been purged
     * outright since. Restoring the row alone would leave it pointing at a
     * container no listing can reach: present in the table, absent from every
     * screen, and impossible to delete again.
     *
     * So the chain above it is restored with it, and when a link in that chain
     * is genuinely gone the item is reattached to the owner's root and the
     * activity row says so. Nothing is ever left orphaned, and nothing is
     * silently moved without a record of it.
     */
    public function restore(User $actor, File|Folder $item, ?Request $request = null): void
    {
        // Resolved against the owner, not the resolver: a soft-deleted item is
        // out of every listing, so a share on it cannot be the claim. Only
        // whoever owns it — or an administrator — can bring it back.
        if ($item->user_id !== $actor->id && ! $actor->can('files.manage')) {
            throw ValidationException::withMessages(['item' => 'You cannot restore that.']);
        }

        $this->attempt(function () use ($actor, $item, $request): void {
            $container = $this->restoreContainerOf($item, $actor);
            $reattached = false;

            if ($container === null) {
                // Its original home is gone for good. The owner's root always
                // exists, so that is where it lands.
                $container = $this->folders->rootFor($this->ownerOf($item, $actor));
                $reattached = true;
            }

            $originalName = $item->name;
            $name = $this->freeName($container, $originalName, $item);

            if ($item instanceof Folder) {
                // Captured before restore() clears it, because the subtree walk
                // is keyed on it.
                $batch = $item->deleted_batch;

                $item->restore();

                if ($reattached) {
                    $this->folders->move($item, $container);
                }

                if ($name !== $originalName) {
                    $item->update(['name' => $name]);
                }

                // Everything the same delete took, back with it.
                $item->deleted_batch = $batch;
                $this->restoreSubtreeOf($item);
            } else {
                // Captured before restore() clears it: the document withdrawn
                // with these bytes is found by it.
                $batch = $item->deleted_batch;

                $item->restore();
                $item->update([
                    'folder_id' => $container->id,
                    'name' => $name,
                ]);

                $this->reinstateDocumentsOf(collect([$item->id]), $batch);
            }

            $this->events->record(ActivityAction::Restored, $item->refresh(), $actor, $request, [
                'to' => $container->is_root ? 'storage root' : $container->name,
                // Both recorded, because "we could not put it back where it
                // was" and "we had to rename it to fit" are the two things a
                // person needs told after a restore.
                'reattached' => $reattached,
                'renamed_to' => $name !== $originalName ? $name : null,
            ]);
        }, ActivityAction::Restored, $item, $actor, $request);
    }

    /**
     * Permanently remove a trashed item, and a folder's whole subtree with it.
     *
     * Irreversible, so it is deliberately narrow: only a trashed item, only its
     * owner or an administrator, and an activity row per subject written
     * **before** the delete — afterwards there is nothing left to snapshot a
     * name from, and a purge that leaves no record of itself is the one audit
     * gap a purge must not create.
     *
     * The bytes go with the row. A `files` row is the only thing that knows
     * where its bytes are, so deleting it without unlinking them leaks storage
     * nothing can ever find again.
     */
    public function purge(User $actor, File|Folder $item, ?Request $request = null): void
    {
        if ($item->user_id !== $actor->id && ! $actor->can('files.manage')) {
            throw ValidationException::withMessages(['item' => 'You cannot delete that permanently.']);
        }

        if ($item->deleted_at === null) {
            throw ValidationException::withMessages([
                'item' => 'Only an item already in the trash can be deleted permanently.',
            ]);
        }

        if ($item instanceof Folder && $item->is_root) {
            throw new RuntimeException('A root folder cannot be deleted.');
        }

        $this->attempt(function () use ($actor, $item, $request): void {
            if ($item instanceof File) {
                $this->purgeFile($item, $actor, $request);

                return;
            }

            $subtree = Folder::withTrashed()->subtreeOf($item)->get();

            File::withTrashed()->whereIn('folder_id', $subtree->pluck('id'))->get()
                ->each(fn (File $file) => $this->purgeFile($file, $actor, $request, ['via' => 'folder']));

            // Deepest first: `folders.parent_id` is restrictOnDelete, so a
            // parent removed before its child would be refused by the database.
            $subtree->sortByDesc('depth')->each(function (Folder $folder) use ($actor, $item, $request): void {
                $this->events->record(ActivityAction::Purged, $folder, $actor, $request, [
                    'owner' => $folder->owner_name,
                    'trashed_at' => $folder->deleted_at?->toIso8601String(),
                    ...($folder->id === $item->id ? [] : ['via' => 'folder']),
                ]);

                $folder->forceDelete();
            });
        }, ActivityAction::Purged, $item, $actor, $request);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function purgeFile(File $file, User $actor, ?Request $request, array $context = []): void
    {
        $this->events->record(ActivityAction::Purged, $file, $actor, $request, [
            'size' => $file->size_bytes,
            'owner' => $file->owner_name,
            'trashed_at' => $file->deleted_at?->toIso8601String(),
            ...$context,
        ]);

        /*
         * The register entry goes with the bytes, for good.
         *
         * `documents.file_id` is `nullOnDelete`, so without this a purge left
         * a document behind reporting its file as missing — restorable, on
         * the Deleted tab, and incapable of ever opening again. A purge is
         * the one delete nothing can undo, so the document is removed rather
         * than withdrawn: there is nothing left for it to be a jacket on.
         *
         * `document_logs.document_id` is `nullOnDelete` beside a snapshot of
         * the actor and the office, so the history of what happened to it
         * survives the row, which is exactly what those snapshots are for.
         */
        Document::withTrashed()->where('file_id', $file->id)->get()
            ->each(function (Document $document): void {
                /*
                 * The label goes with it.
                 *
                 * A document's QR label is the one artefact of it that is
                 * not a `files` row, so `FileStorage::delete()` — which
                 * takes the bytes, every superseded version and every
                 * thumbnail — does not reach it. Without this a purge left
                 * a branded PNG on disk referenced by nothing that could
                 * ever find it again, one per purge, forever.
                 */
                $this->qrLabels->forget($document);
                $document->forceDelete();
            });

        $this->storage->delete($file);
        $file->forceDelete();
    }

    /**
     * Mark a set of just-trashed rows as belonging to one delete.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  Collection<int, int>  $ids
     */
    private function stamp($query, $ids, string $batch): void
    {
        if ($ids->isEmpty()) {
            return;
        }

        $query->withTrashed()->whereIn('id', $ids)->update(['deleted_batch' => $batch]);
    }

    /**
     * Bring back everything the same delete took.
     *
     * Deleting a folder trashes its whole subtree, so restoring the folder
     * alone returned an empty one — the children stayed soft-deleted and, not
     * being listed at the top level of the trash either, were reachable from
     * nowhere. Only rows carrying this item's own `deleted_batch` come back:
     * a child trashed separately and earlier stays trashed, because nobody
     * asked for that one.
     *
     * Rows trashed before the batch column existed carry null, and null
     * matches nothing — they restore item-and-ancestors as they always did,
     * rather than dragging back every unrelated row that also has no batch.
     */
    private function restoreSubtreeOf(Folder $folder): void
    {
        $batch = $folder->deleted_batch;

        if ($batch === null) {
            return;
        }

        $descendants = Folder::withTrashed()->subtreeOf($folder)->get();

        // Shallowest first, so a folder is never visible before its container.
        $descendants
            ->where('id', '!=', $folder->id)
            ->where('deleted_batch', $batch)
            ->sortBy('depth')
            ->each(fn (Folder $child) => $child->restore());

        $files = File::withTrashed()
            ->whereIn('folder_id', $descendants->pluck('id'))
            ->where('deleted_batch', $batch)
            ->get();

        $files->each(fn (File $file) => $file->restore());

        $this->reinstateDocumentsOf($files->pluck('id'), $batch);
    }

    /**
     * Withdraw the documents filed on these files, as part of one delete.
     *
     * **A document and its file are one thing to the person deleting either.**
     * Leaving the document on the register was not a smaller version of this
     * — it was a document whose page opened, whose tracking code resolved and
     * whose every byte answered 404, which is the worst of the three available
     * outcomes. So the register entry goes with the bytes, carrying the same
     * batch, and comes back with them.
     *
     * Written straight through the query rather than per model so the stamp
     * lands in the same statement: `SoftDeletes::runSoftDelete` writes only
     * `deleted_at`, so an attribute set before `delete()` would not persist.
     *
     * @param  Collection<int, int>  $fileIds
     */
    private function withdrawDocumentsOf($fileIds, string $batch): void
    {
        if ($fileIds->isEmpty()) {
            return;
        }

        Document::query()
            ->whereIn('file_id', $fileIds)
            ->update(['deleted_at' => now(), 'deleted_batch' => $batch]);
    }

    /**
     * Put back exactly the documents this delete withdrew.
     *
     * Keyed on the batch, never on the file alone: a document somebody
     * withdrew from the register a week ago, whose file is deleted and
     * restored today, must stay withdrawn — they never asked for it back. A
     * null batch is a withdrawal from before the column existed and matches
     * nothing, which is the same conservative answer.
     *
     * @param  Collection<int, int>  $fileIds
     */
    private function reinstateDocumentsOf($fileIds, ?string $batch): void
    {
        if ($batch === null || $fileIds->isEmpty()) {
            return;
        }

        Document::onlyTrashed()
            ->whereIn('file_id', $fileIds)
            ->where('deleted_batch', $batch)
            ->update(['deleted_at' => null, 'deleted_batch' => null]);
    }

    /**
     * The folder a restored item belongs in, restoring the trashed chain above
     * it on the way — or null when that chain cannot be rebuilt.
     *
     * Shallowest first, because `Folder::ancestors()` reads the materialized
     * path and a folder restored before its own parent would be visible from
     * nowhere in between.
     */
    private function restoreContainerOf(File|Folder $item, User $actor): ?Folder
    {
        $containerId = $item instanceof File ? $item->folder_id : $item->parent_id;

        if ($containerId === null) {
            return null;
        }

        $container = Folder::withTrashed()->find($containerId);

        if (! $container) {
            return null;
        }

        /*
         * `withTrashed()`, and that is the whole point of this method.
         * `Folder::ancestors()` goes through the model's default query, so the
         * soft-delete scope hides exactly the folders that need restoring —
         * deleting a folder trashes its entire subtree, so a trashed chain is
         * the normal case here rather than an unusual one.
         */
        $ancestorIds = $container->ancestorPublicIds();
        $chain = Folder::withTrashed()
            ->whereIn('public_id', $ancestorIds)
            ->orderBy('depth')
            ->get();

        // A gap in the path — an ancestor purged while its descendants sat in
        // the trash — means the chain cannot be rebuilt at all, so the caller
        // reattaches to the root instead of restoring into a folder that is
        // reachable from nowhere.
        if ($chain->count() !== count($ancestorIds)) {
            return null;
        }

        $chain->push($container)
            // Shallowest first: a folder must never be visible before the
            // folder holding it.
            ->sortBy('depth')
            ->filter(fn (Folder $folder) => $folder->trashed())
            ->each(function (Folder $folder) use ($actor): void {
                if ($folder->user_id !== $actor->id && ! $actor->can('files.manage')) {
                    return;
                }

                $folder->restore();
            });

        $container->refresh();

        return $container->trashed() ? null : $container;
    }

    private function ownerOf(File|Folder $item, User $fallback): User
    {
        return $item->owner ?? $fallback;
    }

    // --------------------------------------------------------------- visibility

    public function setVisibility(User $actor, File|Folder $item, FileVisibility $visibility, ?Request $request = null): void
    {
        $this->assert($actor, $item, FileAbility::Share, 'You cannot change the privacy of that.');

        $from = $item->visibility;

        /*
         * A filed document's level is the document's, not the file row's.
         *
         * `AccessResolver::forFile()` answers a deliberately filed file by
         * its document's rule and nothing else, so writing `files.visibility`
         * on one changed a column nothing reads: the dialog said Private,
         * saved, and the card went on reading Public — the badge answering
         * for the document while the radio answered for the file. The
         * reclassification is one act and lives in one place, which writes
         * both columns, re-answers the document's link and redraws its label.
         */
        $document = $item instanceof File ? $item->governingDocument() : null;

        if ($document !== null) {
            $this->registrar->reclassify(
                $document,
                DocumentVisibility::from($visibility->value),
                $actor,
                $request,
            );

            $this->events->record(ActivityAction::VisibilityChanged, $item->refresh(), $actor, $request, [
                'from' => $from?->value,
                'to' => $visibility->value,
                // Which register entry this answered for, since the change
                // reaches further than the row it was made on.
                'document' => $document->code,
            ]);

            return;
        }

        DB::transaction(function () use ($actor, $item, $visibility, $from, $request): void {
            $item->update(['visibility' => $visibility->value]);

            $this->events->record(ActivityAction::VisibilityChanged, $item, $actor, $request, [
                'from' => $from?->value,
                'to' => $visibility->value,
            ]);
        });
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Run a structural operation, recording it whichever way it goes.
     *
     * Everything here already writes a row on success. What this adds is the
     * other half: **a critical operation must not fail silently.** A move that
     * half-happened, a copy that ran out of disk, a purge that could not unlink
     * its bytes — each leaves the trail saying nothing at all, so the first
     * anybody knows is a folder that is not where it was put.
     *
     * Two things about it are load-bearing.
     *
     * The failure row is written **outside** the transaction, after the
     * rollback. Inside, it would be rolled back with the work it was recording
     * — which is the trap that makes "log the error in the same transaction"
     * useless exactly when it matters.
     *
     * And the exception is re-thrown untouched, so the caller still answers the
     * way it did before: a refusal is still a flash, a bug is still a 500. This
     * records, it does not handle.
     *
     * Authorization refusals are deliberately outside this: they are resolved
     * before the transaction opens, and recording them here would let anyone
     * holding an id fill the trail with rows about items they cannot touch.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function attempt(
        callable $work,
        ActivityAction $action,
        File|Folder $subject,
        User $actor,
        ?Request $request,
    ): mixed {
        try {
            return DB::transaction($work);
        } catch (\Throwable $e) {
            $this->events->record($action, $subject, $actor, $request, [
                'outcome' => 'failed',
                // The class, not the stack: the trail is read by people, and a
                // message can carry a path or a query. The log has the rest.
                'error' => class_basename($e),
            ]);

            throw $e;
        }
    }

    /**
     * Resolve an ability, or refuse.
     *
     * A validation exception rather than a 403, so the refusal arrives as a
     * flash the shell already knows how to show — the same shape every other
     * refusal in this application takes.
     */
    private function assert(User $actor, File|Folder $item, FileAbility $ability, string $message): void
    {
        if (! $this->access->allows($actor, $item, $ability)) {
            throw ValidationException::withMessages(['item' => $message]);
        }
    }

    private function containerOf(File|Folder $item): Folder
    {
        $container = $item instanceof File ? $item->folder : $item->parent;

        if (! $container) {
            throw new RuntimeException('That item is not inside a folder.');
        }

        return $container;
    }

    /**
     * `(parent_id, name)` and `(folder_id, name)` are unique, so a collision is
     * a failed insert rather than a message. Checked here so the user is told
     * what is wrong.
     *
     * **`withTrashed`, because the index does not care that a row is
     * soft-deleted.** A name held by something in the trash is still taken as
     * far as MySQL is concerned, so leaving trashed rows out turns a message
     * into a 500 — and the message has to say *why*, or the folder looks empty
     * and the refusal looks like a bug.
     */
    private function assertNameFree(Folder $container, string $name, File|Folder|null $ignore = null): void
    {
        $folderTaken = Folder::withTrashed()
            ->where('parent_id', $container->id)
            ->where('name', $name)
            ->when($ignore instanceof Folder, fn ($q) => $q->whereKeyNot($ignore->getKey()))
            ->exists();

        $fileTaken = File::withTrashed()
            ->where('folder_id', $container->id)
            ->where('name', $name)
            ->when($ignore instanceof File, fn ($q) => $q->whereKeyNot($ignore->getKey()))
            ->exists();

        if ($folderTaken || $fileTaken) {
            throw ValidationException::withMessages([
                'name' => 'Something with that name is already in this folder, or is in the trash waiting to be deleted for good.',
            ]);
        }
    }

    /**
     * A name free inside this container, suffixed if it is not.
     *
     * Where `assertNameFree()` refuses — a move, a rename, where the person
     * named a destination and deserves to be told it is occupied — a copy and a
     * restore must still land. A restore has no second chance to ask: the only
     * alternatives to renaming are leaving the item in the trash or overwriting
     * what is already there.
     */
    private function freeName(Folder $container, string $name, File|Folder|null $ignore = null): string
    {
        // withTrashed, for the same reason assertNameFree() uses it: the
        // unique index is enforced over soft-deleted rows too.
        $taken = function (string $candidate) use ($container, $ignore): bool {
            $folder = Folder::withTrashed()
                ->where('parent_id', $container->id)
                ->where('name', $candidate)
                ->when($ignore instanceof Folder, fn ($q) => $q->whereKeyNot($ignore->getKey()))
                ->exists();

            $file = File::withTrashed()
                ->where('folder_id', $container->id)
                ->where('name', $candidate)
                ->when($ignore instanceof File, fn ($q) => $q->whereKeyNot($ignore->getKey()))
                ->exists();

            return $folder || $file;
        };

        if (! $taken($name)) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : pathinfo($name, PATHINFO_FILENAME);
        $suffix = $extension === '' ? '' : ".{$extension}";

        for ($n = 2; $n < 1000; $n++) {
            $candidate = mb_substr($stem, 0, 200)." ({$n}){$suffix}";

            if (! $taken($candidate)) {
                return $candidate;
            }
        }

        return mb_substr($stem, 0, 200).' ('.now()->format('YmdHis').')'.$suffix;
    }

    private function freeFolderName(Folder $parent, string $name): string
    {
        return $this->freeName($parent, $name);
    }
}
