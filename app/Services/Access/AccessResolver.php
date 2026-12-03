<?php

namespace App\Services\Access;

use App\Enums\FileAbility;
use App\Enums\FileVisibility;
use App\Models\Document;
use App\Models\File;
use App\Models\Folder;
use App\Models\ItemShare;
use App\Models\ShareLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The one place access to a file, folder or document is decided.
 *
 * `DocumentController::isAuthorized()` and `DocumentLogController::canSee()`
 * were a deliberate, documented duplicate of each other — a document's travel
 * history is exactly as sensitive as the document, so the rule had to exist
 * twice and be remembered twice. They both delegate here now, which is the only
 * thing that stops that being a standing hazard.
 *
 * Resolution is **first match wins**, in this order:
 *
 *   1. a share link, when one is presented
 *   2. the tracked-document rule, for a file carrying a tracking code
 *   3. ownership
 *   4. an explicit share on the item itself
 *   5. a share inherited from the nearest ancestor folder carrying one
 *   6. effective visibility
 *   7. the `files.manage` module permission — read only
 *   8. otherwise denied
 *
 * Clause 7 is also the one thing reached *after* clause 2: a filed file the
 * document's rule refuses still answers the administrator's read, because
 * `scopeVisible()` has always listed it for them. Nothing else about clause 2
 * is qualified — a share, an inherited share and a visibility level are all
 * still shut out of a filed document's bytes.
 *
 * Everything fails closed: an unrecognised subject, a null user, a missing
 * folder chain and an expired grant all resolve to denied rather than to "no
 * rule said no".
 */
class AccessResolver
{
    /**
     * What a reader who is not the uploader may do with a tracked document.
     *
     * A flat constant rather than a method, because there is no longer a
     * document state that narrows it: the End Action, which took `download`
     * away from everyone but the uploader once a document was closed, has been
     * removed along with `documents.status`.
     *
     * @var list<FileAbility>
     */
    private const READER_ABILITIES = [FileAbility::View, FileAbility::Download];

    public function allows(?User $user, File|Folder|Document $subject, FileAbility $ability, ?ShareLink $link = null): bool
    {
        return $this->grant($user, $subject, $link)->allows($ability);
    }

    public function grant(?User $user, File|Folder|Document $subject, ?ShareLink $link = null): AccessGrant
    {
        if ($link !== null) {
            return $this->fromLink($link, $subject, $user);
        }

        return $this->withoutLink($user, $subject);
    }

    /**
     * The chain with no link in it — clauses 2 to 8.
     *
     * Factored out because a `restricted` link resolves to exactly this: it
     * names the subject and grants nothing, so whoever follows it gets the
     * access they would have had by typing the tracking code.
     */
    private function withoutLink(?User $user, File|Folder|Document $subject): AccessGrant
    {
        return match (true) {
            $subject instanceof Document => $this->forDocument($user, $subject),
            $subject instanceof File => $this->forFile($user, $subject),
            $subject instanceof Folder => $this->forFolder($user, $subject),
        };
    }

    /**
     * A link's grant, capped by the link's own state.
     *
     * A confidential item is refused outright, and the check is here rather
     * than only at creation because an item can be reclassified as
     * confidential *after* a link has been handed out. The link has to stop
     * working at that moment, not at the next time somebody thinks to revoke
     * it.
     *
     * The link must also actually point at the subject being asked about:
     * without that, a link for one file would authorize a request for any
     * other, which is the whole value of the token.
     */
    private function fromLink(ShareLink $link, File|Folder|Document $subject, ?User $user = null): AccessGrant
    {
        if (! $link->isUsable()) {
            return AccessGrant::denied();
        }

        if (! $this->linkCovers($link, $subject)) {
            return AccessGrant::denied();
        }

        if (! $this->linkableNow($subject)) {
            return AccessGrant::denied();
        }

        /*
         * A `restricted` link is an address, not a key, and the address is
         * **the named list**.
         *
         * It resolves to the uploader and the people tagged on the document,
         * with everything their own grant allows — including download, which
         * the link itself never conferred — and to nobody else.
         *
         * It used to resolve the subject's whole rule instead, by asking the
         * resolver what the holder could do without a link at all. On a
         * restricted document those are the same answer, which is why it
         * read as correct; on a **public** one they are not, and the term
         * silently meant nothing there — a link the uploader had marked
         * Restricted opened for whoever held the URL, because the document
         * did. A term that means "only the named people" has to mean that
         * wherever it is set, or it is a control that lies on exactly the
         * documents somebody is most likely to be careless with.
         *
         * The three refusals above still ran, deliberately. A revoked,
         * expired, spent or reclassified link stops resolving whatever its
         * term is, so "the link no longer works" means one thing rather than
         * two.
         */
        if (! $link->ability->isBearer()) {
            /*
             * The term only means something where the document *is* a named
             * list, which is the only place it can now be set.
             *
             * `SharingService::assertLinkable()` refuses `restricted` on a
             * public document, so a public document carrying one is a row
             * from the window when the term was offered everywhere — and
             * honouring it would enforce a rule that no longer exists: the
             * link would open for nobody but the uploader while the document
             * itself opens for anyone holding its tracking code. The URL is
             * the thing people actually have, so that reads as the link
             * being broken.
             *
             * Resolved as the document's own rule instead, which is what the
             * term always meant — the holder's own access — and which on a
             * public document is a read for anybody, account or not. Nothing
             * is widened: it grants exactly what `/track` already grants the
             * same person with the same code.
             */
            $document = match (true) {
                $subject instanceof Document => $subject,
                $subject instanceof File => $subject->document,
                default => null,
            };

            if ($document !== null && ! $document->restrictsToNamedPeople()) {
                return $this->withoutLink($user, $subject);
            }

            return $this->forNamedAudience($user, $subject);
        }

        /*
         * Narrowed to what a link may ever carry, so a row holding `manage` —
         * however it got there — cannot grant write to whoever has the URL.
         *
         * A strict in_array rather than array_intersect: the latter compares by
         * string, and an enum case has no string form, so it throws.
         */
        $allowed = [FileAbility::View, FileAbility::Download];
        $abilities = array_values(array_filter(
            $link->ability->abilities(),
            fn (FileAbility $ability) => in_array($ability, $allowed, true),
        ));

        return AccessGrant::of($abilities, AccessSource::Link);
    }

    /**
     * Does this link actually point at the thing being asked about?
     *
     * Without this, a link for one file would authorize a request for any
     * other, which is the whole value of the token.
     *
     * The one indirection is a document's own bytes. A document's link is
     * minted against the **document**, because that is the thing somebody
     * decided to share and the thing the trail is written about — but the
     * bytes live in a `File` row, so a link on the document covers that file
     * too. It covers nothing else: the file must be *this* document's.
     */
    private function linkCovers(ShareLink $link, File|Folder|Document $subject): bool
    {
        if ($link->shareable_type === $subject::class && (int) $link->shareable_id === (int) $subject->getKey()) {
            return true;
        }

        /*
         * `files` has no `document_id` column — the link between the two is
         * `documents.file_id`, pointing the other way. This read the absent
         * attribute, which Eloquent answers with null, so the whole branch was
         * dead and a document's share link could not authorize that document's
         * bytes: the landing page resolved (the subject is the Document there,
         * so the first branch matched) and the download 404'd.
         */
        return $subject instanceof File
            && $link->shareable_type === Document::class
            && $subject->document !== null
            && (int) $link->shareable_id === (int) $subject->document->id;
    }

    /**
     * May this subject be reached by a link *at this moment*?
     *
     * Asked on every redemption rather than only at creation, because an item
     * can be reclassified as confidential after a link has been handed out. The
     * link has to stop working then, not at the next time somebody thinks to
     * revoke it.
     *
     * A file carrying a tracking code is answered by its **document's**
     * classification, not its own — the same rule as everywhere else: the
     * obfuscated file URL is not a looser second door to a tracked document.
     *
     * **Public, because a link is not the only session-less door.** The
     * Office viewer is the other one: Microsoft fetches a signed URL from
     * their own servers, so those bytes are as reachable without a session as
     * a share link's are, and the question "may this leave on a URL that
     * answers to nobody" is the same question. `FilePreview` asked it with
     * its own `effectiveVisibility($file)->linkable()`, which is this rule
     * with the tracked-document clause missing — so a **confidential**
     * document stored as a `.pptx` or a legacy `.doc` had a viewer URL
     * minted for it, because the `files` row underneath was merely private.
     * One statement, asked by both.
     */
    public function linkableNow(File|Folder|Document $subject): bool
    {
        if ($subject instanceof Document) {
            return $subject->visibility->linkable();
        }

        // The governing document, for the reason `forFile()` asks for one: an
        // automatic filing has no say over its file's visibility, so it must
        // not decide whether that file may be reached by a link either.
        if ($subject instanceof File && $subject->governingDocument()) {
            return $subject->governingDocument()->visibility->linkable();
        }

        return $this->effectiveVisibility($subject)->linkable();
    }

    /**
     * The tracked-document rule, unchanged from the one it replaces.
     *
     * Reproduced clause for clause and in the same order, because
     * tests/Feature/DocumentAuthorizationTest.php is the contract for it and
     * that file is not permitted to move:
     *
     *   a public document is readable by anyone, the uploader can always read
     *   their own, and a named recipient can read a private one.
     *
     * Reading and writing are separate questions. A *public* document is
     * readable by everyone and still editable only by its uploader, which is
     * why ownership grants the full set and visibility grants only a read.
     *
     * **Confidential joins the recipient clause, not a clause of its own.**
     * Private and confidential grant identical *reading* — the uploader and the
     * tagged list — and differ only in whether a link may be minted, which is
     * `linkableNow()`'s question and is asked on the link path. Writing a
     * fourth clause here that repeated the third would be a second statement of
     * one rule, which is exactly the duplication this resolver exists to end.
     * The public clause asks `restrictedToNamedPeople()` rather than
     * `=== Public`, so a level added later cannot join the public side by
     * being forgotten.
     */
    /**
     * Who a `restricted` link opens for: the document's named audience.
     *
     * The uploader and the live recipient list, and nothing else — not the
     * level, which is the whole point. A public document's restricted link
     * is therefore closed to the public, which is what the uploader asked
     * for by choosing the term.
     *
     * The clauses are the first and third of `forDocument()` deliberately
     * and in the same order: this is that rule with the *level* clause
     * removed, not a new rule beside it. The recipient check goes through
     * `recipients()`, the live list, so a removed viewer loses the link with
     * everything else.
     *
     * A link pointing at anything but a document resolves to nothing here,
     * which is unreachable in practice — `ShareAbility::documentOnly()` and
     * `SharingService` refuse to mint the term on a file — and is the right
     * answer if one ever existed.
     */
    private function forNamedAudience(?User $user, File|Folder|Document $subject): AccessGrant
    {
        $document = match (true) {
            $subject instanceof Document => $subject,
            $subject instanceof File => $subject->document,
            default => null,
        };

        if ($document === null) {
            return AccessGrant::denied();
        }

        if ($user && $document->user_id !== null && $document->user_id === $user->id) {
            return AccessGrant::of(FileAbility::all(), AccessSource::Uploader);
        }

        if ($user && $document->recipients()->where('user_id', $user->id)->exists()) {
            return AccessGrant::of(self::READER_ABILITIES, AccessSource::Recipient);
        }

        return AccessGrant::denied();
    }

    private function forDocument(?User $user, Document $document): AccessGrant
    {
        if ($user && $document->user_id !== null && $document->user_id === $user->id) {
            return AccessGrant::of(FileAbility::all(), AccessSource::Uploader);
        }

        /*
         * Asked as a question — "does anything restrict this to a named
         * list" — rather than as `=== Public`, so a level added later cannot
         * join the public side by being forgotten.
         *
         * `Document::restrictsToNamedPeople()` is the one place that
         * question is answered, for this clause and for the three screens
         * that have to agree with it.
         */
        if (! $document->restrictsToNamedPeople()) {
            return AccessGrant::of(self::READER_ABILITIES, AccessSource::PublicItem);
        }

        if ($user && $document->recipients()->where('user_id', $user->id)->exists()) {
            return AccessGrant::of(self::READER_ABILITIES, AccessSource::Recipient);
        }

        return AccessGrant::denied();
    }

    /**
     * A file.
     *
     * When the file carries a tracking code the document's rule decides, and
     * decides alone. There must not be a second, looser way to reach a
     * document's bytes than the one its trail and recipient list were built
     * around — the obfuscated file URL is not a side door.
     */
    private function forFile(?User $user, File $file): AccessGrant
    {
        /*
         * The document that *governs* these bytes, not merely one that
         * points at them.
         *
         * Every uploaded file is filed now, so `$file->document` is true of
         * almost every file and deferring on it would apply this clause to
         * all of them — which is an outage rather than a protection: a
         * colleague would lose the files inside a folder shared with them,
         * and an administrator's read across storage would go blank, because
         * both of those live in `forItem()` below and a deferred file never
         * reaches it. Only a deliberate filing governs. See
         * `File::governingDocument()`.
         */
        $document = $file->governingDocument();

        if ($document) {
            $grant = $this->forDocument($user, $document);

            /*
             * The administrator's read reaches a filed document's bytes too.
             *
             * It did not, and the gap showed as a contradiction on one
             * screen: `scopeVisible()` short-circuits for `files.manage`, so
             * Browse Storage *listed* every tracked document in the
             * institute — name, size, owner, classification — while every
             * ability on the row resolved false, because this clause
             * returned the document's own refusal and never reached the
             * module read in `forItem()`. The administrator could see that a
             * confidential file existed and could do nothing with it: the
             * disclosure without the capability, which is the wrong half of
             * the trade.
             *
             * So the document's rule still decides first, and decides alone
             * for everybody it answers — what is added underneath it is the
             * same read `files.manage` already grants over every untracked
             * file, no shares and no visibility clause, which is why only
             * `administratorRead()` is consulted rather than `forItem()`.
             * There is no new door here: the listing already said this.
             */
            return $grant->isDenied() ? $this->administratorRead($user) : $grant;
        }

        return $this->forItem($user, $file);
    }

    /**
     * `files.manage` — the administrator's read across other people's storage.
     *
     * Read only, and deliberately so: somebody auditing storage needs to be
     * able to look, not to edit or delete in another person's name. Write
     * still requires ownership or a share.
     */
    private function administratorRead(?User $user): AccessGrant
    {
        if ($user?->can('files.manage')) {
            return AccessGrant::of([FileAbility::View, FileAbility::Download], AccessSource::ModuleManage);
        }

        return AccessGrant::denied();
    }

    private function forFolder(?User $user, Folder $folder): AccessGrant
    {
        return $this->forItem($user, $folder);
    }

    /**
     * The shared path for an untracked file or a folder.
     */
    private function forItem(?User $user, File|Folder $item): AccessGrant
    {
        if ($user && $item->user_id !== null && $item->user_id === $user->id) {
            return AccessGrant::of(FileAbility::all(), AccessSource::Owner);
        }

        $visibility = $this->effectiveVisibility($item);

        if ($user) {
            // An explicit share on the item itself. This is the only route into
            // a confidential item, which is what "confidential" means here.
            $direct = $this->bestShare(ItemShare::query()->for($item)->active()->reaching($user)->get());

            if ($direct) {
                return AccessGrant::of($direct->ability->abilities(), AccessSource::Share, $direct->id);
            }

            if ($visibility !== FileVisibility::Confidential) {
                $inherited = $this->inheritedShare($user, $item);

                if ($inherited) {
                    return AccessGrant::of(
                        $inherited->ability->abilities(),
                        AccessSource::InheritedShare,
                        $inherited->id,
                    );
                }
            }
        }

        $byVisibility = $this->fromVisibility($user, $visibility);

        if (! $byVisibility->isDenied()) {
            return $byVisibility;
        }

        return $this->administratorRead($user);
    }

    /**
     * The best share reaching this person from the nearest ancestor that has
     * one.
     *
     * **Nearest wins, and the walk stops there.** Shares travel downward, so a
     * grant on a subfolder is the more specific statement about it — continuing
     * up past one and unioning everything above would let a broad grant near
     * the root silently widen a narrower one made deliberately further down.
     */
    private function inheritedShare(User $user, File|Folder $item): ?ItemShare
    {
        $chain = $this->ancestorChain($item);

        if ($chain->isEmpty()) {
            return null;
        }

        // Nearest first.
        $ordered = $chain->sortByDesc('depth')->values();

        $shares = ItemShare::query()
            ->where('shareable_type', Folder::class)
            ->whereIn('shareable_id', $ordered->pluck('id'))
            ->active()
            ->reaching($user)
            ->get()
            ->groupBy('shareable_id');

        foreach ($ordered as $folder) {
            $candidates = $shares->get($folder->id);

            if ($candidates && $candidates->isNotEmpty()) {
                return $this->bestShare($candidates);
            }
        }

        return null;
    }

    /**
     * The most generous of several grants reaching the same person.
     *
     * Someone can be reached by their division *and* their section *and* a
     * role, and those may say different things. Taking the widest is the only
     * answer that does not depend on row order; it also matches what a person
     * granting the broader of the two intended.
     *
     * @param  Collection<int, ItemShare>  $shares
     */
    private function bestShare(Collection $shares): ?ItemShare
    {
        return $shares
            ->sortByDesc(fn (ItemShare $share) => count($share->ability->abilities()))
            ->first();
    }

    /**
     * Every folder above an item, root-first.
     *
     * @return Collection<int, Folder>
     */
    private function ancestorChain(File|Folder $item): Collection
    {
        // Both models expose ancestors() off the materialized `path`, so this
        // costs one query regardless of how deep the tree is.
        return $item->ancestors();
    }

    /**
     * The visibility that actually applies: the most restrictive value on the
     * item and every folder above it.
     *
     * A file marked public inside a confidential folder is confidential. The
     * rule cannot be widened from below and it fails closed, which is why it
     * lives in one place rather than being re-expressed by each caller.
     */
    public function effectiveVisibility(File|Folder $item): FileVisibility
    {
        /*
         * The account's root is excluded.
         *
         * A root is a container, not a folder anyone sees or sets a visibility
         * on — it is named `root-{id}` and never rendered. It is created
         * `private`, so leaving it in the chain would make "most restrictive
         * wins" clamp *everything* to private and a public folder could never
         * actually be public.
         *
         * Nothing is weakened by this: a folder created under the root inherits
         * `private` as its own value, so the default is still private. What
         * changes is that it becomes the *item's* privacy rather than an
         * unalterable ceiling.
         */
        $chain = $this->ancestorChain($item)
            ->reject(fn (Folder $folder) => $folder->is_root)
            ->map->visibility
            ->push($item->visibility)
            ->filter();

        return FileVisibility::mostRestrictive($chain);
    }

    /**
     * What a visibility alone grants, to someone with no other claim.
     *
     * Only `public` grants anything, and only to a signed-in user: an open
     * register for the office is not an open register for the internet.
     * `confidential` grants nothing here by construction — it is reachable only
     * by its owner or by a share naming the item itself.
     */
    private function fromVisibility(?User $user, FileVisibility $visibility): AccessGrant
    {
        if ($user && $visibility === FileVisibility::PublicItem) {
            return AccessGrant::of(FileAbility::readAndTake(), AccessSource::PublicItem);
        }

        return AccessGrant::denied();
    }

    /**
     * Narrow a listing to what this person may see.
     *
     * **Every listing query must go through this.** A listing that fetches
     * broadly and filters in PHP afterwards is the leak: it gets the paginator
     * totals wrong, it leaks existence through those totals, and the first
     * `->map()` that forgets the filter discloses the rows themselves.
     *
     * Confidential items are matched only by a share on the item itself, which
     * is the same rule grant() applies — stated here in SQL because a listing
     * cannot resolve each row in turn.
     *
     * @param  Builder<File>|Builder<Folder>  $query
     * @return Builder<File>|Builder<Folder>
     */
    public function scopeVisible(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->can('files.manage')) {
            return $query;
        }

        $model = $query->getModel();
        $type = $model::class;
        $table = $model->getTable();
        $ancestors = $this->ancestorPathSql($type, $table);

        return $query->where(function (Builder $outer) use ($user, $type, $table, $ancestors): void {
            $outer->where("{$table}.user_id", $user->id);

            // Public — but only where nothing above it is stricter. Effective
            // visibility is the most restrictive value on the item and its
            // ancestors, and this is that rule in SQL.
            $outer->orWhere(fn (Builder $q) => $q
                ->where("{$table}.visibility", FileVisibility::PublicItem->value)
                ->whereNotExists(fn ($sub) => $sub
                    ->selectRaw('1')
                    ->from('folders as ancestor')
                    // Roots excluded, exactly as effectiveVisibility() excludes
                    // them. If these two disagree, a listing stops showing
                    // things the resolver allows — or worse, shows things it
                    // does not.
                    ->where('ancestor.is_root', false)
                    ->whereIn('ancestor.visibility', [
                        FileVisibility::Private->value,
                        FileVisibility::Confidential->value,
                    ])
                    ->whereRaw("locate(concat('/', ancestor.public_id, '/'), {$ancestors}) > 0")));

            // Shared with them directly, on this very row.
            $outer->orWhereExists(fn ($sub) => $this->sharedDirectly($sub, $user, $type, $table));

            // Shared with them through a folder above.
            $outer->orWhereExists(fn ($sub) => $this->sharedByAncestor($sub, $user, $table, $ancestors));
        });
    }

    /**
     * SQL for "the ancestor path of this row".
     *
     * A folder carries its own. A **file** does not: `files.storage_path` is
     * where its bytes are on disk, which has nothing to do with the tree. Its
     * ancestor path is its folder's path plus that folder's own id, because the
     * folder holding a file is itself one of the file's ancestors.
     *
     * Getting this wrong is not a visible error, it is a silent one: searching
     * a file's disk path for a folder id simply never matches, so every
     * ancestor rule — the visibility clamp and inherited shares alike —
     * evaluates as "no ancestors" and the listing quietly disagrees with the
     * resolver. That is what the differential test in FileListingTest exists to
     * catch.
     */
    private function ancestorPathSql(string $type, string $table): string
    {
        if ($type === Folder::class) {
            return "{$table}.path";
        }

        return "(select concat(holder.path, holder.public_id, '/') from folders as holder where holder.id = {$table}.folder_id)";
    }

    /**
     * EXISTS: an active share on this very row reaching this user.
     *
     * EXISTS rather than a join, here and below, because a person can be
     * reached by their division *and* their section *and* a role at once. A
     * join would return the row once per matching share and quietly corrupt
     * every paginator total.
     */
    private function sharedDirectly($query, User $user, string $type, string $table)
    {
        return $query
            ->selectRaw('1')
            ->from('item_shares')
            ->whereColumn('item_shares.shareable_id', "{$table}.id")
            ->where('item_shares.shareable_type', $type)
            ->whereNull('item_shares.revoked_at')
            ->where(fn ($q) => $q->whereNull('item_shares.expires_at')->orWhere('item_shares.expires_at', '>', now()))
            ->where(fn ($q) => $this->granteeMatches($q, $user));
    }

    /**
     * EXISTS: an active folder share reaching this user, on a folder whose
     * public id appears in this row's ancestor path.
     *
     * Confidential rows are excluded: a confidential item is reachable only by
     * a share naming it, never by inheritance.
     */
    private function sharedByAncestor($query, User $user, string $table, string $ancestors)
    {
        return $query
            ->selectRaw('1')
            ->from('item_shares')
            ->join('folders as shared_folder', 'shared_folder.id', '=', 'item_shares.shareable_id')
            ->where('item_shares.shareable_type', Folder::class)
            ->whereNull('item_shares.revoked_at')
            ->where(fn ($q) => $q->whereNull('item_shares.expires_at')->orWhere('item_shares.expires_at', '>', now()))
            ->whereRaw("{$table}.visibility <> ?", [FileVisibility::Confidential->value])
            ->whereRaw("locate(concat('/', shared_folder.public_id, '/'), {$ancestors}) > 0")
            ->where(fn ($q) => $this->granteeMatches($q, $user));
    }

    private function granteeMatches($query, User $user)
    {
        $query->where(fn ($q) => $q->where('item_shares.grantee_type', 'user')
            ->where('item_shares.user_id', $user->id));

        if ($user->division_id !== null) {
            $query->orWhere(fn ($q) => $q->where('item_shares.grantee_type', 'division')
                ->where('item_shares.division_id', $user->division_id));
        }

        if ($user->section_id !== null) {
            $query->orWhere(fn ($q) => $q->where('item_shares.grantee_type', 'section')
                ->where('item_shares.section_id', $user->section_id));
        }

        $roleIds = $user->roles->pluck('id')->all();

        if ($roleIds !== []) {
            $query->orWhere(fn ($q) => $q->where('item_shares.grantee_type', 'role')
                ->whereIn('item_shares.role_id', $roleIds));
        }

        return $query;
    }
}
