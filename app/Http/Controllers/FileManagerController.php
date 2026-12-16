<?php

namespace App\Http\Controllers;

use App\Enums\DocumentFiling;
use App\Enums\DocumentVisibility;
use App\Enums\FileAbility;
use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\File;
use App\Models\Folder;
use App\Models\ItemShare;
use App\Models\User;
use App\Services\Access\AccessGrant;
use App\Services\Access\AccessResolver;
use App\Services\Access\AccessSource;
use App\Services\Files\DocumentEditor;
use App\Services\Files\FileManager;
use App\Services\Files\StorageQuota;
use App\Services\Files\UploadPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Browsing storage: your own — which now includes what has been shared with you
 * — other people's, and your trash.
 *
 * Every listing goes through `AccessResolver::scopeVisible()`. Fetching broadly
 * and filtering in PHP afterwards is the leak: the paginator totals come out
 * wrong, and those totals disclose existence even when the row is never
 * rendered.
 *
 * **Shared with Me is a filter here, not a screen.** It used to be its own page
 * on its own permission, which meant a file shared with you lived somewhere you
 * had to go and look rather than in your files. The merge is one rule: at the
 * top of your own storage, the items other people have shared *with you by
 * name, division, section or role* are listed beside your own, and from there
 * they navigate like anything else. Deeper folders list only their contents,
 * because a shared entry point repeated at every level is noise.
 *
 * Each row says which of the two it is — `access`, resolved from the grant's
 * own source, not guessed from ownership — so the badge on the card is the same
 * answer the resolver gave.
 */
class FileManagerController extends Controller
{
    /** Shared by both views, so switching never changes what is on the page. */
    private const ENTRY_OPTIONS = [12, 24, 48];

    private const SORTS = ['name', 'size', 'updated', 'created', 'deleted'];

    private const ACCESS_FILTERS = ['all', 'mine', 'shared'];

    private const KIND_FILTERS = ['all', 'file', 'folder'];

    /**
     * The owner picker's "every account" entry.
     *
     * A sentinel in the same parameter rather than a second one, because
     * "whose storage am I looking at" has one answer and `?owner=all&owner=x`
     * is a question with two. It cannot collide with a real account: a
     * `public_id` is 26 characters.
     */
    public const EVERY_OWNER = 'all';

    /**
     * Share rows already looked up while building a page of payloads.
     *
     * A grant carries the id of the share it came from, and the card wants the
     * name of whoever gave it. Memoised because a folder shared with a division
     * is one row behind every file inside it, so twenty cards are one query
     * rather than twenty.
     *
     * @var array<int, ItemShare|null>
     */
    private array $shareMemo = [];

    public function __construct(
        private readonly AccessResolver $access,
        private readonly FileManager $manager,
        /*
         * The editor, for the one field on a row that is not about access or
         * about bytes: whether this file can be edited in place.
         */
        private readonly DocumentEditor $editor,
        private readonly StorageQuota $quota,
    ) {}

    /** The signed-in user's own tree, plus what has been shared with them. */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $folder = $this->locateFolder($request, $user);

        return Inertia::render('files/index', [
            ...$this->listing($request, $folder, $user),
            'folder' => $this->folderPayload($folder, $user),
            'breadcrumbs' => $this->breadcrumbs($folder),
            'visibilities' => $this->visibilityOptions(),
            'categories' => FileCategory::options(),
            /*
             * What the upload dialog may offer, from the administrator's policy
             * rather than from a literal in the template. The dialog had no
             * `accept` at all, so the browser offered every file on the machine
             * and the policy's refusal arrived only after the upload.
             */
            'limits' => app(UploadPolicy::class)->limits(),
            /*
             * What this account is using against its allowance. Shipped with
             * the page rather than fetched, because it is drawn above the
             * listing on arrival and a bar that appears a moment late reads as
             * a number that changed.
             *
             * It is the **viewer's** own usage even while they are reading
             * somebody else's storage: the figure answers "how much room do I
             * have left", which is a fact about them and not about the folder.
             */
            'storage' => $this->quota->summaryFor($user),
            /*
             * For the recipient picker on the New folder dialog — the same
             * shape documents/form.js gets, so the component is the same one.
             *
             * **Optional**, so it is resolved only when the page asks for it.
             * My Files is the screen people sit on, and shipping the whole
             * directory with every folder navigation is a cost paid constantly
             * for a dialog opened rarely — the same reason the share drawer
             * fetches its own state instead of taking page props.
             */
            'people' => Inertia::optional(fn () => $this->directory($user)),
            /*
             * The document fields the upload dialog offers when "Track this
             * document" is on. Lazy for the same reason `people` is: shipping
             * every type and every access level with each folder navigation is
             * a cost paid constantly for a dialog opened rarely.
             */
            // The same grouped arrangement the upload form offers — one list,
            // one grouping, built once on the server.
            'documentTypes' => Inertia::optional(fn () => DocumentType::grouped()),
            'documentVisibilities' => Inertia::optional(fn () => array_map(
                fn (DocumentVisibility $level): array => [
                    'value' => $level->value,
                    'label' => $level->label(),
                    'description' => $level->description(),
                    'linkable' => $level->linkable(),
                    'taggable' => $level->taggable(),
                ],
                DocumentVisibility::cases(),
            )),
            // Whether to offer the control at all. The route gates
            // `files.create`; issuing a tracking code is a different grant.
            'canTrackDocuments' => $user->can('documents.create'),
            'can' => [
                'create' => $user->can('files.create'),
                'upload' => $user->can('files.create'),
                'edit' => $user->can('files.edit'),
                'delete' => $user->can('files.delete'),
                'share' => $user->can('files.share'),
                'download' => $user->can('files.download'),
            ],
        ]);
    }

    /**
     * Every storage this person may open, their own included.
     *
     * **It was other people's storage, and leaving one account out of a screen
     * named after all of them was the thing that made it hard to use.** An
     * administrator looking for a file knows the file, not whose it is — so a
     * list that silently omitted exactly one account meant a search that found
     * nothing proved nothing, and the one account missing was the one whose
     * tree they could most readily recognise. Nor is "mine" a separate kind of
     * thing here: the resolver answers an owner's own file through the
     * ownership clause and everybody else's through the clauses after it, and
     * the account root is a list of trees, not a list of other people.
     *
     * My Files does not stop being the place their own storage *lives*. It is
     * where a person creates, moves, renames and deletes; this screen reads,
     * and reads across everything at once. Two screens over one tree is the
     * ordinary case, not a duplication — the question each answers differs.
     *
     * The account list is itself scoped: only users with at least one item this
     * person may see are offered, so the page cannot be used to enumerate who
     * has storage, let alone what is in it. The viewer's own card is the one
     * exception and is always listed, because an account cannot learn anything
     * about itself by being told it exists.
     *
     * Gated on `files.manage` — the administrator's reach — which is the same
     * permission AccessResolver resolves that reach by, so the screen and the
     * rule cannot be granted apart.
     */
    public function browse(Request $request): Response
    {
        $user = $request->user();
        $ownerPublicId = $request->string('owner')->toString();

        $owners = $this->browsableOwners($user);

        /*
         * No account named is the **root**, not an empty screen.
         *
         * `/accounts` — the list of people, each as a folder — is where this
         * screen starts, so arriving with no query string lands somewhere
         * navigable rather than on a prompt to use a control above it. The
         * sentinel is still accepted so that a link back from inside an
         * account's tree says plainly where it goes.
         */
        $everywhere = ($ownerPublicId === '' || $ownerPublicId === self::EVERY_OWNER)
            && $owners->isNotEmpty();
        $owner = ! $everywhere && $ownerPublicId !== ''
            ? $owners->firstWhere('public_id', $ownerPublicId)
            : null;

        $folder = null;
        $accounts = [];
        $listing = [
            'files' => null,
            'folders' => collect(),
            'filters' => $this->filters($request),
            'entriesOptions' => self::ENTRY_OPTIONS,
            'owners' => collect(),
        ];

        if ($everywhere) {
            $accounts = $this->accountFolders($request, $user);
        } elseif ($owner) {
            // `withTrashed()`, because a closed account's storage is still
            // there and this screen is the only way left to reach it.
            $target = User::withTrashed()->where('public_id', $owner['public_id'])->firstOrFail();
            $folder = $this->locateFolder($request, $target);
            $listing = $this->listing($request, $folder, $user);
        }

        return Inertia::render('files/browse', [
            ...$listing,
            'owners' => $owners->values(),
            'owner' => $owner,
            'everywhere' => $everywhere,
            'accounts' => $accounts,
            'breadcrumbs' => $folder ? $this->breadcrumbs($folder) : [],
            'folder' => $folder ? $this->folderPayload($folder, $user) : null,
        ]);
    }

    /**
     * The user's own trash, which is navigable.
     *
     * Deleting a folder soft-deletes its whole subtree, so a flat list of every
     * trashed row showed a deleted folder's hundred files as a hundred separate
     * entries with no way to tell they were one act. The top level now lists
     * only items whose container is *not* itself trashed — the things that were
     * actually deleted — and a trashed folder can be opened to see what went
     * with it.
     *
     * Everything stays deleted while it is browsed: these listings are
     * `onlyTrashed()`, so nothing here is reachable by its ordinary route and
     * nothing is quietly restored by looking at it.
     */
    public function trash(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $entries = $this->entries($request);
        $search = $request->string('search')->toString();
        // The trash's own default: what you threw away last is what you came
        // looking for, which is not true of a folder you are browsing.
        $sort = $request->string('sort')->toString() === '' ? 'deleted' : $this->sort($request);
        $direction = $request->string('direction')->toString() === '' && $sort === 'deleted'
            ? 'desc'
            : $this->direction($request);
        $folder = $this->locateTrashedFolder($request, $user);

        // The folder somebody was browsing has been restored out from under
        // them; `locateTrashedFolder()` says where to send them instead.
        if ($folder instanceof RedirectResponse) {
            return $folder;
        }

        $files = File::onlyTrashed()
            ->where('user_id', $user->id)
            // `withTrashed()`, because the document on a trashed file is
            // trashed too — the two go together — so the default relation
            // would hide exactly the row this one is paired with.
            ->with(['document' => fn ($query) => $query->withTrashed()])
            ->matching($search)
            ->when(
                $folder,
                fn (Builder $query) => $query->where('folder_id', $folder->id),
                fn (Builder $query) => $query
                    ->whereNotIn(
                        'folder_id',
                        Folder::onlyTrashed()->where('user_id', $user->id)->select('id')
                    )
                    // And not one that went down with its folder in a delete
                    // the folder has since been restored out of: it belongs
                    // under that folder, not loose at the top of the trash.
                    ->whereNotExists(fn ($sub) => $sub
                        ->selectRaw('1')
                        ->from('folders')
                        ->whereColumn('folders.id', 'files.folder_id')
                        ->whereColumn('folders.deleted_batch', 'files.deleted_batch'))
                    /*
                     * And not the bytes under a document withdrawn by the
                     * same delete.
                     *
                     * Deleting either half trashes both, so without this one
                     * delete is two cards on one screen — "sdsd" and the PDF
                     * underneath it — which reads as two things deleted and
                     * two things to put back. It is one. The **document** is
                     * the row, because a deliberately filed document is what
                     * somebody filed and what they will look for; restoring
                     * it brings the file with it, and the row says so.
                     *
                     * Both modules still see the delete — the Trash lists it
                     * as a document and the register's Deleted tab lists it
                     * as a document — which is what "visible from both sides"
                     * means. It does not mean the same delete counted twice
                     * on one screen.
                     *
                     * Only a *deliberate* filing. Every uploaded file carries
                     * an automatic jacket now, so the unnarrowed test would
                     * replace the whole file trash with a list of document
                     * titles; there the file is the row and the jacket goes
                     * quietly with it.
                     */
                    ->whereNotExists(fn ($sub) => $sub
                        ->selectRaw('1')
                        ->from('documents')
                        ->whereColumn('documents.file_id', 'files.id')
                        ->whereColumn('documents.deleted_batch', 'files.deleted_batch')
                        ->whereNotNull('documents.deleted_at')
                        ->where('documents.filed', DocumentFiling::Deliberate->value)),
            );

        $remnants = $this->partlyRestoredFolders($user);

        $folders = Folder::onlyTrashed()
            ->where('user_id', $user->id)
            ->where('is_root', false)
            ->matching($search)
            ->when(
                $folder,
                fn (Builder $query) => $query->where('parent_id', $folder->id),
                // The top of the trash: only folders whose own parent is still
                // there. A subtree appears once, at the folder that was
                // deleted, rather than once per level.
                fn (Builder $query) => $query
                    ->whereNotIn(
                        'parent_id',
                        Folder::onlyTrashed()->where('user_id', $user->id)->select('id')
                    )
                    ->whereNotExists(fn ($sub) => $sub
                        ->selectRaw('1')
                        ->from('folders as parents')
                        ->whereColumn('parents.id', 'folders.parent_id')
                        ->whereColumn('parents.deleted_batch', 'folders.deleted_batch')),
            );

        /*
         * Withdrawn documents, in the trash with everything else.
         *
         * The register's own Deleted tab is where somebody working through
         * the register will look, but "I deleted something and want it back"
         * is answered by the Trash — so a soft-deleted thing that appears
         * nowhere here is a thing people hunt for on the one screen named
         * after the question. Both read `Document::withdrawnBy()`, which is
         * the single statement of what somebody has withdrawn.
         *
         * **Top level only**, and never while browsing inside a deleted
         * folder: a document is not in a folder — its *file* is, and that
         * file was not deleted by withdrawing the document. Listing it under
         * a folder would claim a containment that does not exist.
         *
         * Unpaginated beside a paginated file list, for the same reason the
         * folders are: this is one person's withdrawn documents, it is short
         * by construction, and a second paginator on one screen is two page
         * numbers in one query string.
         */
        $documents = $folder === null
            ? Document::query()
                ->withdrawnBy($user->id)
                /*
                 * Deliberate filings only.
                 *
                 * One delete is one row. The document is it: its file is
                 * withheld from the list above, because a card for the
                 * register entry and a card for the bytes underneath it read
                 * as two deletes and two things to put back. Restoring this
                 * row brings the file with it, and erasing it unlinks the
                 * bytes, so the pair never comes apart.
                 *
                 * An automatic jacket is the one thing kept out. Every
                 * uploaded file now carries one, so listing those would put a
                 * document row beside every file in the trash and say nothing
                 * by it; the jacket goes quietly with its file, and the
                 * register's own Deleted tab is where it is accounted for.
                 */
                ->where('filed', DocumentFiling::Deliberate->value)
                ->matching($search)
                ->orderByDesc('deleted_at')
                ->limit(50)
                ->get()
                ->map(fn (Document $document): array => [
                    'id' => $document->id,
                    'title' => $document->title,
                    'code' => $document->code,
                    'type' => $document->type,
                    'visibility' => $document->visibility->value,
                    'deleted_at' => $document->deleted_at?->toIso8601String(),
                    'file_name' => $document->file_name,
                    /*
                     * The file's type, so the row draws the icon of the thing
                     * that was actually deleted.
                     *
                     * It showed a grey broken-file glyph, which is a picture
                     * of "something is missing" — and nothing is: the file is
                     * in the trash with this row and comes back with it. The
                     * PDF somebody deleted should look like the PDF they
                     * deleted.
                     *
                     * `withTrashed()`, because the file went to the trash
                     * with the document and the default relation would hide
                     * exactly the row being described.
                     */
                    'file_mime' => $document->file()->withTrashed()->value('mime_type'),
                    /*
                     * Per row, like every other `can` in this module, rather
                     * than once for the screen: the rows are rendered by the
                     * same grid and table the files are, which read each
                     * row's own permission. The grant is the documents
                     * module's — restoring is the mirror of deleting.
                     */
                    'can_restore' => $user->can('documents.delete'),
                ])
                ->all()
            : [];

        return Inertia::render('files/trash', [
            'files' => $this->applySort($files, $sort, $direction)
                ->paginate($entries)
                ->withQueryString()
                ->through(fn (File $file) => $this->trashedFilePayload($file, $user)),
            'folders' => $folders->orderBy('name')->get()
                ->concat($this->remnantFolders($user, $search, $folder, $remnants))
                ->sortBy('name')
                ->values()
                ->map(fn (Folder $child) => $this->trashedFolderPayload($child, $user)),
            'folder' => $folder ? [
                'public_id' => $folder->public_id,
                'name' => $folder->name,
                'is_root' => false,
                'is_mine' => $folder->user_id === $user->id,
                'partly_restored' => ! $folder->trashed(),
            ] : null,
            'breadcrumbs' => $folder ? $this->trashedBreadcrumbs($folder) : [],
            'filters' => [...$this->filters($request), 'sort' => $sort, 'direction' => $direction],
            'entriesOptions' => self::ENTRY_OPTIONS,
            'documents' => $documents,
            'can' => [
                'restore' => $user->can('files.edit'),
                'purge' => $user->can('files.delete'),
                // Restoring a document is the document module's grant, not
                // the file module's: this screen lists them, it does not own
                // them. A person with storage but no document rights sees
                // nothing here, because the list is their own withdrawals.
                'restoreDocuments' => $user->can('documents.delete'),
            ],
        ]);
    }

    /**
     * The accounts themselves, as folders — the root of this screen.
     *
     * Browse Storage answers "what is in this person's storage", one person
     * at a time, which is the right question when you already know whose
     * filing you are looking at. What it had no answer for was the step
     * before that one, so the screen opened on a prompt to use a control
     * above it.
     *
     * The first version of this answered it with every file in the institute
     * in one flat list, and that was the wrong shape twice over. It placed
     * nothing in a tree, so a row told you a file existed and not where it
     * sat or what sat beside it; and it was a second kind of listing on a
     * screen whose whole vocabulary is folders, files and a breadcrumb. An
     * account **is** a container of exactly that sort. So the root lists
     * people as folders, opening one walks that person's real tree with the
     * machinery that already exists, and the breadcrumb says where you are
     * all the way up.
     *
     * Two things about it are the same rules as everywhere else here. The
     * counts are `scopeVisible()`, so a card states what this viewer may
     * actually open rather than what the account holds — a count is a
     * disclosure about a folder, which is why `files.delete-preview`
     * resolves its subjects too. And **the viewer's own account is one of the
     * cards**, listed first and badged: the root is a list of trees this
     * person may walk, and theirs is one of them. It is also the one card
     * listed unconditionally, holdings or none, because an empty card is a
     * true statement about your own storage where it would be a disclosure
     * about somebody else's.
     *
     * Search narrows the people, because at this level the people are the
     * list. Inside an account it narrows that account's files, unchanged.
     *
     * @return list<array<string, mixed>>
     */
    private function accountFolders(Request $request, User $user): array
    {
        $search = trim($request->string('search')->toString());

        $files = $this->access->scopeVisible(File::query(), $user)
            ->whereNotNull('user_id')
            ->selectRaw('user_id, count(*) as items, coalesce(sum(size_bytes), 0) as bytes')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        /*
         * Roots excluded. Every account has one, it is named `root-{id}`,
         * nobody sees it, and counting it would report "1 folder" against an
         * account whose storage is a flat list of files.
         */
        $folders = $this->access->scopeVisible(Folder::query(), $user)
            ->whereNotNull('user_id')
            ->where('is_root', false)
            ->selectRaw('user_id, count(*) as items')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        // Their own account joins the set whether or not it holds anything
        // this scope counted: the root is where somebody goes to walk a tree,
        // and the one tree they can always walk is theirs.
        $ids = $files->keys()->merge($folders->keys())->push($user->id)->unique();

        // `withTrashed()` for the reason `browsableOwners()` states: a closed
        // account's storage is still there, and this is the one screen left
        // that can reach it.
        return User::withTrashed()
            ->whereKey($ids)
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
            ->get(['id', 'public_id', 'name', 'profile_image', 'avatar_seed', 'deleted_at'])
            ->map(fn (User $owner): array => [
                'public_id' => $owner->public_id,
                'name' => $owner->name,
                'you' => $owner->id === $user->id,
                'closed' => $owner->trashed(),
                'profile_image' => $owner->profile_image,
                'avatar_seed' => $owner->avatar_seed,
                'files' => (int) ($files[$owner->id]->items ?? 0),
                'folders' => (int) ($folders[$owner->id]->items ?? 0),
                'bytes' => (int) ($files[$owner->id]->bytes ?? 0),
            ])
            // Theirs first, then everybody else by name. Sorted here rather
            // than in SQL because `you` is a fact about the viewer, not a
            // column — and a card somebody is looking for their own filing in
            // should not be alphabetically adrift among thirty others.
            ->sortBy(fn (array $account): array => [$account['you'] ? 0 : 1, $account['name']])
            ->values()
            ->all();
    }

    /**
     * One folder's contents, as both views need it.
     *
     * Folders are returned whole rather than paginated: a folder list is short,
     * it is the navigation, and paginating it would hide the way out of a deep
     * tree behind a page link.
     *
     * @return array<string, mixed>
     */
    private function listing(Request $request, Folder $folder, User $user): array
    {
        $entries = $this->entries($request);
        $search = $request->string('search')->toString();
        $sort = $this->sort($request);
        $direction = $this->direction($request);
        $access = $this->accessFilter($request);
        $kind = $this->kindFilter($request);
        $category = $this->category($request);
        $ownerId = $this->ownerFilter($request);
        [$from, $to] = $this->dateRange($request);

        /*
         * Shared entry points, and only at the top of the person's own storage.
         *
         * `ItemShare` directly rather than scopeVisible: this is the narrower
         * question of what somebody *chose to give* this person, which is not
         * the same as everything they may see — that would also pull in every
         * public item in the agency and, for an administrator, everyone's
         * storage.
         */
        $atOwnRoot = $folder->is_root && $folder->user_id === $user->id;
        $sharedFileIds = $atOwnRoot ? $this->sharedIds($user, File::class) : collect();
        $sharedFolderIds = $atOwnRoot ? $this->sharedIds($user, Folder::class) : collect();

        $files = $this->access->scopeVisible(File::query(), $user)
            /*
             * Eager-loaded so the tracked badge costs one query, not one per
             * row — `File::isTracked()` runs an exists() each time it is asked.
             *
             * **Do not narrow this to a column list.** `AccessResolver::forFile()`
             * reads `$file->document` and then asks it for `visibility`,
             * `user_id` and its recipients; a partial select leaves those null
             * and the resolver fatals on the first tracked row. A column
             * subset here was a 500 on every listing that contained one.
             */
            ->with('document')
            ->where(fn (Builder $query) => $query
                ->where('folder_id', $folder->id)
                ->when($sharedFileIds->isNotEmpty(), fn (Builder $inner) => $inner->orWhereIn('id', $sharedFileIds)))
            ->matching($search)
            ->when($access === 'mine', fn (Builder $query) => $query->where('user_id', $user->id))
            ->when($access === 'shared', fn (Builder $query) => $query->where('user_id', '!=', $user->id))
            ->when($ownerId, fn (Builder $query) => $query->where('user_id', $ownerId))
            ->when($category, fn (Builder $query) => $category->scope($query))
            ->when($from, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('created_at', '<=', $to))
            ->with('owner:id,public_id,name')
            /*
             * Only while searching, and only then: a row that matched on its
             * contents has to be able to say so, or it reads as a result the
             * search returned for no reason. Eager-loaded rather than asked per
             * row, because a page of twenty would otherwise be twenty queries
             * for a line of text.
             */
            ->when($search !== '', fn (Builder $query) => $query->with('texts'));

        $folders = $this->access->scopeVisible(Folder::query(), $user)
            ->where(fn (Builder $query) => $query
                ->where('parent_id', $folder->id)
                ->when($sharedFolderIds->isNotEmpty(), fn (Builder $inner) => $inner->orWhereIn('id', $sharedFolderIds)))
            ->matching($search)
            ->when($access === 'mine', fn (Builder $query) => $query->where('user_id', $user->id))
            ->when($access === 'shared', fn (Builder $query) => $query->where('user_id', '!=', $user->id))
            ->when($ownerId, fn (Builder $query) => $query->where('user_id', $ownerId))
            // A folder has no extension and no size, so a file-type filter
            // cannot describe one: filtering by type means the person is
            // looking for files, and folders drop out rather than being
            // listed as if they matched.
            ->when($category || $kind === 'file', fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($kind === 'folder', fn (Builder $query) => $query)
            ->when($from, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('created_at', '<=', $to))
            ->with('owner:id,public_id,name');

        if ($kind === 'folder') {
            $files->whereRaw('1 = 0');
        }

        return [
            'files' => $this->applySort($files, $sort, $direction)
                ->paginate($entries)
                ->withQueryString()
                ->through(fn (File $file) => $this->filePayload($file, $user, $search)),
            'folders' => $folders->orderBy('name')->get()
                ->map(fn (Folder $child) => $this->folderCardPayload($child, $user)),
            'filters' => $this->filters($request),
            'entriesOptions' => self::ENTRY_OPTIONS,
            // Who the filter can narrow to: the people whose items are actually
            // reachable from this view. Offering every account would say who
            // has storage to anyone who opens a dropdown.
            'owners' => $this->listingOwners($user, $sharedFileIds, $sharedFolderIds),
        ];
    }

    /**
     * The ids of one kind of item shared with this person right now.
     *
     * @return Collection<int, int>
     */
    private function sharedIds(User $user, string $type): Collection
    {
        return ItemShare::query()
            ->active()
            ->reaching($user)
            ->where('shareable_type', $type)
            ->pluck('shareable_id');
    }

    /**
     * @param  Collection<int, int>  $sharedFileIds
     * @param  Collection<int, int>  $sharedFolderIds
     * @return Collection<int, array<string, mixed>>
     */
    private function listingOwners(User $user, Collection $sharedFileIds, Collection $sharedFolderIds): Collection
    {
        $ids = File::query()->whereKey($sharedFileIds)->distinct()->pluck('user_id')
            ->merge(Folder::query()->whereKey($sharedFolderIds)->distinct()->pluck('user_id'))
            ->push($user->id)
            ->filter()
            ->unique();

        // `withTrashed()` for the reason `browsableOwners()` states: an item
        // shared by somebody whose account has since been closed is still
        // shared, and a blank owner would be the only sign of it.
        return User::withTrashed()
            ->whereKey($ids)
            ->orderBy('name')
            ->get(['id', 'public_id', 'name', 'deleted_at'])
            ->map(fn (User $owner) => [
                'public_id' => $owner->public_id,
                'name' => $owner->id === $user->id ? 'Me' : $owner->displayName(),
            ])
            ->values();
    }

    private function applySort(Builder $query, string $sort, string $direction): Builder
    {
        return match ($sort) {
            'size' => $query->orderBy('size_bytes', $direction),
            'updated' => $query->orderBy('updated_at', $direction),
            'created' => $query->orderBy('created_at', $direction),
            // Only the trash sorts by this, and only the trash has rows where
            // it is not null.
            'deleted' => $query->orderBy('deleted_at', $direction),
            default => $query->orderBy('name', $direction),
        };
    }

    /**
     * The folder being viewed, or the owner's root.
     *
     * A folder the viewer may not see is a 404 rather than a silent fall back
     * to the owner's root, which would be a different and more revealing
     * answer. The check is unconditional now: on My Files the folder in view
     * may belong to somebody else, because that is what opening a shared folder
     * is, so ownership was never the right question here either.
     */
    private function locateFolder(Request $request, User $owner): Folder
    {
        $publicId = $request->string('folder')->toString();

        if ($publicId === '') {
            return $this->manager->rootFor($owner);
        }

        $folder = Folder::query()->where('public_id', $publicId)->first();

        abort_if($folder === null, 404);

        /*
         * On My Files the folder may belong to somebody else — that is what
         * opening a shared folder is — so the gate is the ability, not the
         * ownership. A folder the viewer cannot see is a 404 either way.
         */
        abort_unless(
            $this->access->allows($request->user(), $folder, FileAbility::View),
            404,
        );

        return $folder;
    }

    /**
     * A trashed folder being browsed inside the trash.
     *
     * Resolved against ownership rather than through the resolver: a
     * soft-deleted item is out of every listing, so a share on it cannot be the
     * claim — the same rule FileManager::restore() applies.
     */
    /**
     * The folders a delete took that have been restored while part of what
     * they held is still in the trash.
     *
     * Restoring one file out of a deleted folder revives the folder with it —
     * it has to, or the file would come back inside something no listing can
     * reach. What that left behind was a trash whose grouping lied: the folder
     * vanished from it and its remaining files surfaced loose at the top,
     * reading as "these are in your storage root" when they had never moved.
     *
     * So the folder stays in the trash for as long as it still holds anything
     * the same delete took, and its remaining contents stay inside it. It is
     * listed there as a container and nothing more: it is not deleted, so it
     * can be neither restored nor erased, and a row for it would be an offer
     * to do something to a folder that is already back.
     *
     * `deleted_batch` is what makes this a different thing from an ordinary
     * file deleted out of a live folder — that one *is* the thing deleted and
     * belongs at the top of the trash. A row left behind by a folder's delete
     * carries that delete's own stamp, which the restore deliberately does not
     * clear.
     *
     * @return Collection<int, Folder>
     */
    private function partlyRestoredFolders(User $user): Collection
    {
        return Folder::query()
            ->where('user_id', $user->id)
            ->where('is_root', false)
            ->whereNotNull('deleted_batch')
            ->get()
            ->filter(fn (Folder $folder) => $this->holdsBatchRemnants($folder));
    }

    /**
     * Is anything from this folder's own delete still in the trash, anywhere
     * beneath it?
     *
     * The whole subtree rather than the direct children, so a folder two
     * levels above the last trashed row is still the thing somebody opens to
     * find it — the chain between them was revived by the same restore.
     */
    private function holdsBatchRemnants(Folder $folder): bool
    {
        $subtree = Folder::withTrashed()->subtreeOf($folder)->select('id');

        return File::onlyTrashed()
            ->where('deleted_batch', $folder->deleted_batch)
            ->whereIn('folder_id', $subtree)
            ->exists()
            || Folder::onlyTrashed()
                ->where('deleted_batch', $folder->deleted_batch)
                ->whereIn('id', $subtree)
                ->exists();
    }

    /**
     * Which of those containers belong at the level being looked at.
     *
     * One nested inside another is listed inside it, exactly as a trashed
     * folder inside a trashed folder is — the top of the trash lists what a
     * delete took, once.
     *
     * @param  Collection<int, Folder>  $remnants
     * @return Collection<int, Folder>
     */
    private function remnantFolders(User $user, string $search, ?Folder $folder, Collection $remnants): Collection
    {
        $ids = $remnants->pluck('id')->all();

        return $remnants
            ->when(
                $search !== '',
                fn (Collection $rows) => $rows->filter(
                    fn (Folder $row) => str_contains(mb_strtolower($row->name), mb_strtolower($search))
                ),
            )
            ->filter(fn (Folder $row) => $folder
                ? $row->parent_id === $folder->id
                : ! in_array($row->parent_id, $ids, true) && ! Folder::onlyTrashed()
                    ->where('user_id', $user->id)
                    ->whereKey($row->parent_id)
                    ->exists());
    }

    private function locateTrashedFolder(Request $request, User $user): Folder|RedirectResponse|null
    {
        $publicId = $request->string('folder')->toString();

        if ($publicId === '') {
            return null;
        }

        $folder = Folder::withTrashed()->where('public_id', $publicId)->first();

        abort_if($folder === null, 404);
        abort_unless($folder->user_id === $user->id || $user->can('files.manage'), 404);

        /*
         * The folder is no longer deleted, which is the *ordinary* outcome of
         * using this screen rather than an odd one: restoring anything inside
         * a deleted folder revives the chain above it, so the view somebody is
         * standing in stops existing the moment they restore from it. Looked
         * up with `onlyTrashed()`, the redirect back after a successful
         * restore 404'd — telling somebody that what they had just put back
         * does not exist.
         *
         * So a live folder sends them to the top of the trash, where the rest
         * of what they deleted is. Not into the folder in My Files: a restore
         * from in here is usually one of several, and a bookmark or a back
         * button lands on the same URL with no restore behind it at all.
         * A folder that is not theirs still 404s, before this.
         */
        if (! $folder->trashed() && ! $this->holdsBatchRemnants($folder)) {
            return redirect()->route('files.trash');
        }

        return $folder;
    }

    /**
     * Accounts with at least one item this person may see, and their own.
     *
     * Their own unconditionally, for the reason `accountFolders()` gives: the
     * picker and the account root are two controls over one set, and an
     * account missing from one of them is the bug that set is there to avoid.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function browsableOwners(User $user): Collection
    {
        $ids = $this->access->scopeVisible(File::query(), $user)
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id')
            ->merge(
                $this->access->scopeVisible(Folder::query(), $user)
                    ->whereNotNull('user_id')
                    ->where('is_root', false)
                    ->distinct()
                    ->pluck('user_id')
            )
            ->push($user->id)
            ->unique();

        /*
         * `withTrashed()` is load-bearing here. An account can be closed with
         * its files left in place, and the owner row is then soft-deleted — so
         * scoping this to live accounts would drop that storage off the one
         * screen that can still reach it, which reads as the files having been
         * deleted with the account. They were not.
         */
        return User::withTrashed()
            ->whereKey($ids)
            ->get(['id', 'public_id', 'name', 'deleted_at'])
            ->map(fn (User $owner) => [
                'public_id' => $owner->public_id,
                'name' => $owner->displayName(),
                'you' => $owner->id === $user->id,
            ])
            ->sortBy(fn (array $owner): array => [$owner['you'] ? 0 : 1, $owner['name']])
            ->values();
    }

    /**
     * What a file looks like on the page.
     *
     * The abilities are resolved per row and sent as a `can` object, which is
     * this codebase's convention: a button's visibility comes from the server,
     * never from a template reading `auth.permissions`.
     *
     * @return array<string, mixed>
     */
    private function filePayload(File $file, User $user, string $search = ''): array
    {
        $grant = $this->access->grant($user, $file);

        /*
         * A tracked file is badged with its **document's** classification,
         * because that is the one that decides anything.
         *
         * `AccessResolver` answers a file carrying a tracking code by the
         * tracked-document rule and never reaches the file row's own
         * visibility — that is the whole point of the clause, so that the
         * obfuscated file URL cannot be a looser second door to a document.
         * But the badge was still drawn from the file row, which a tracked
         * upload leaves at the folder's `private`. So a document the office
         * had published read PRIVATE in My Files while anyone holding its
         * printed code could open it: the badge stated the opposite of the
         * rule in force, which is worse than no badge at all.
         *
         * The two enums carry the same three values and both answer
         * `label()` and `tone()`, so the row renders identically either way.
         */
        $visibility = $file->relationLoaded('document') && $file->document
            ? $file->document->visibility
            : $this->access->effectiveVisibility($file);

        return [
            'public_id' => $file->public_id,
            'owner_public_id' => $file->owner?->public_id,
            'name' => $file->name,
            'original_name' => $file->original_name,
            /*
             * What a row is *called*, which is the current version's name
             * and not the row's.
             *
             * `files.name` is the folder's label, frozen when the row was
             * created and never rewritten by a replacement — that is
             * deliberate, because it is half of the `(folder_id, name)`
             * unique index and renaming on replace would have to consult
             * `assertNameFree()`, which can refuse. The consequence was that
             * a `.docx` replaced by a PDF kept its old name while the icon,
             * the size and the bytes beside it were all the new version's:
             * one row describing two different files.
             *
             * Every other surface already answers with the version's own
             * name — a download arrives as it, the preview titles with it,
             * the version history lists it — so the listing was the last
             * place still showing the original. `downloadName()` is that one
             * answer, which is why it is read here rather than restated.
             */
            'display_name' => $file->downloadName(),
            'extension' => $file->extension,
            'mime_type' => $file->mime_type,
            'size' => $file->size_bytes,
            'owner_name' => $file->owner_name,
            'is_mine' => $file->user_id === $user->id,
            ...$this->accessPayload($grant, $file, $user),
            'visibility' => $visibility->value,
            'visibility_label' => $visibility->label(),
            'visibility_tone' => $visibility->tone(),
            'has_thumbnail' => $file->has_thumbnail,
            /*
             * The version, so a row can badge "v2" and the kebab menu can
             * offer a history only where there is one. One integer rather than
             * the history itself: the entries carry URLs that open bytes, and
             * forty rows must not mint them on every navigation.
             */
            'version' => $file->versionNumber(),
            /*
             * The tracking jacket, when there is one.
             *
             * `File::isTracked()` existed and nothing rendered it, so a
             * tracked document sat in My Files looking like any other file —
             * with no way to reach its trail, its QR Tracker or the people it
             * was shared with. Nothing here is a credential: the code is
             * printed on the label and the title is already on the row.
             *
             * Read off the eager-loaded relation, not `isTracked()`, which
             * runs a query per row.
             */
            'tracked' => $file->relationLoaded('document') && $file->document
                ? [
                    'code' => $file->document->code,
                    'title' => $file->document->title,
                    'url' => route('documents.view', ['code' => $file->document->code]),
                    /*
                     * How it was filed, and whether the bytes carry the code.
                     *
                     * `filed` so a row can be quiet about an automatic
                     * filing — the badge appears on nearly every row now, and
                     * a loud chip on all of them says nothing.
                     *
                     * `stamp` because it is the one thing a reader cannot
                     * work out by looking: whether printing this file carries
                     * its code or loses it. It is also what the upload dialog
                     * reads to find the PDFs it still has to draw into, since
                     * only the browser can draw into one.
                     */
                    'filed' => $file->document->filed->value,
                    'stamp' => $file->document->stamp->value,
                    /*
                     * The label, to its owner only, and only where there is
                     * one to name.
                     *
                     * `qr_code_path` is nullable and rows that predate labels
                     * carry null, which `route()` refuses outright rather
                     * than rendering an empty segment — a 500 on the whole
                     * listing for one old row. The owner check matches the
                     * download route's own: a label is a credential for a
                     * public document, so it is never offered to a reader.
                     */
                    /*
                     * Where this row's labels come from, to its owner only.
                     *
                     * The endpoint answers with both: the printable label's
                     * download URL, and the base64 symbol to stamp into the
                     * bytes. They encode different things deliberately — see
                     * `stamp_png` on DocumentController::qrLabel().
                     */
                    'label_url' => (int) $file->document->user_id === (int) $user->id
                        ? route('documents.qr-label', ['document' => $file->document->id])
                        : null,
                ]
                : null,
            'created_at' => $file->created_at,
            'updated_at' => $file->updated_at,
            /*
             * Why this row is in a search result, when the answer is not its
             * name. `source` travels with the passage because text read out of
             * a document and text guessed at by OCR are different claims, and a
             * screen that quoted them identically would overstate one.
             */
            'text_match' => $this->textMatch($file, $search),
            'can' => $this->permitted($user, [
                'view' => $grant->allows(FileAbility::View),
                'download' => $grant->allows(FileAbility::Download),
                'copy' => $grant->allows(FileAbility::Copy),
                'rename' => $grant->allows(FileAbility::Rename),
                'move' => $grant->allows(FileAbility::Move),
                'delete' => $grant->allows(FileAbility::Delete),
                'share' => $grant->allows(FileAbility::Share),
                /*
                 * Asked of FileManager rather than derived from `rename` here,
                 * so the button and the refusal cannot disagree: replacing a
                 * tracked document's bytes is the uploader's alone, even for
                 * somebody holding a manage share on the file. Reads the
                 * already-eager-loaded `document` relation, so it costs no
                 * query per row.
                 */
                'replace' => $this->manager->mayReplace($user, $file),
            ]),
            /*
             * Where the document editor is for this row, or null.
             *
             * A URL rather than a boolean beside `can`, because the kebab entry
             * is a navigation and not an `act` the page has to route — and
             * asked of `DocumentEditor`, which is where "can this format be
             * edited without losing what the editor cannot hold" is decided for
             * the preview descriptor too. Two answers to that question is how
             * one of them comes to offer a door the other refuses.
             *
             * It costs nothing on a row it does not apply to: the format and
             * the size are read off the row before the resolver is consulted,
             * so only a `.docx` or a text file reaches `mayReplace()` — which
             * this payload has already called for `can.replace` anyway.
             */
            'editor_url' => $this->editor->mayEdit($user, $file)
                ? route('files.editor', ['file' => $file->public_id])
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * The passage a contents search matched, or null.
     *
     * Null when the term is in the row's own name, because the row has already
     * explained itself and a second explanation underneath it is noise. Null
     * also when the text was loaded but holds no match, which is the ordinary
     * case for every other row on the page.
     *
     * @return array{excerpt: string, source: string}|null
     */
    private function textMatch(File $file, string $search): ?array
    {
        if ($search === '' || ! $file->relationLoaded('texts')) {
            return null;
        }

        if (stripos((string) $file->name, $search) !== false
            || stripos((string) $file->original_name, $search) !== false) {
            return null;
        }

        $text = $file->texts->firstWhere('version', $file->versionNumber())
            ?? $file->texts->first();

        if (! $text || $text->body === null || stripos($text->body, $search) === false) {
            return null;
        }

        $excerpt = $text->excerptFor($search);

        return $excerpt === null ? null : ['excerpt' => $excerpt, 'source' => (string) $text->source];
    }

    private function folderCardPayload(Folder $folder, User $user): array
    {
        $grant = $this->access->grant($user, $folder);
        $visibility = $this->access->effectiveVisibility($folder);

        return [
            'public_id' => $folder->public_id,
            'name' => $folder->name,
            'owner_name' => $folder->owner_name,
            'is_mine' => $folder->user_id === $user->id,
            ...$this->accessPayload($grant, $folder, $user),
            'visibility' => $visibility->value,
            'visibility_label' => $visibility->label(),
            'visibility_tone' => $visibility->tone(),
            'created_at' => $folder->created_at,
            'updated_at' => $folder->updated_at,
            'can' => $this->permitted($user, [
                'rename' => $grant->allows(FileAbility::Rename),
                'move' => $grant->allows(FileAbility::Move),
                'copy' => $grant->allows(FileAbility::Copy),
                'delete' => $grant->allows(FileAbility::Delete),
                'share' => $grant->allows(FileAbility::Share),
            ]),
        ];
    }

    /**
     * A row's abilities are both questions answered at once.
     *
     * `AccessResolver` answers the per-record one — may this person touch
     * *this* item — and the route answers the module one, `files.create`,
     * `files.edit`, `files.share`, `files.delete`. The kebab was built from
     * the first alone, which is the half that is always true of your own
     * file, so a role holding `files.read` and nothing else was offered
     * Copy, Rename, Move, Share a link, Change privacy, Replace and Delete
     * on everything it owned — seven entries whose routes all refuse. The
     * listing fails closed, so nothing leaked; what it produced was a menu
     * of doors that do not open, which is the thing a server-computed `can`
     * prop exists to prevent.
     *
     * Both halves are required, and this is not a second gate: the route
     * middleware is still the only thing enforcing the module permission and
     * `AccessResolver` is still the only thing deciding the record. This is
     * the page being told the truth about which of the two will refuse.
     *
     * `view` and `download` are deliberately not narrowed. Reaching the
     * listing at all is `files.read`, and the stream route carries no module
     * gate by construction — a public file is served to a reader with no
     * account — so conditioning either here would hide a door that does
     * open. `files.download` gates the *zip* of a selection, which is a
     * different act and is gated where it happens.
     *
     * @param  array<string, bool>  $abilities
     * @return array<string, bool>
     */
    private function permitted(User $user, array $abilities): array
    {
        $modules = [
            'copy' => 'files.create',
            'rename' => 'files.edit',
            'move' => 'files.edit',
            'replace' => 'files.edit',
            'share' => 'files.share',
            'delete' => 'files.delete',
        ];

        foreach ($modules as $ability => $permission) {
            if (array_key_exists($ability, $abilities) && $abilities[$ability]) {
                $abilities[$ability] = $user->can($permission);
            }
        }

        return $abilities;
    }

    /**
     * Why this row is on the page, in the words the badge uses.
     *
     * Taken from the grant's own `source` rather than inferred from ownership,
     * because they are not the same question: an administrator sees a file
     * through `files.manage` and a colleague sees the same file through a share
     * on the folder above it, and a badge that said "shared with you" for the
     * first would be telling somebody they were given something they were not.
     *
     * @return array<string, mixed>
     */
    private function accessPayload(AccessGrant $grant, File|Folder $item, User $user): array
    {
        $share = $grant->shareId !== null ? $this->share($grant->shareId) : null;

        return [
            'access' => match ($grant->source) {
                AccessSource::Owner, AccessSource::Uploader => 'owner',
                AccessSource::Share, AccessSource::InheritedShare => 'shared',
                AccessSource::PublicItem => 'public',
                AccessSource::ModuleManage => 'administrative',
                default => 'none',
            },
            'access_label' => match ($grant->source) {
                AccessSource::Owner, AccessSource::Uploader => 'Owned by you',
                AccessSource::Share => 'Shared with you',
                AccessSource::InheritedShare => 'Shared folder',
                AccessSource::PublicItem => 'Office-wide',
                AccessSource::ModuleManage => 'Administrator view',
                default => 'No access',
            },
            // Snapshotted on the share row, so "who gave me this" survives that
            // person leaving.
            'shared_by' => $share?->granted_by_name,
            'share_ability' => $share?->ability->value,
        ];
    }

    private function share(int $id): ?ItemShare
    {
        return $this->shareMemo[$id] ??= ItemShare::query()->find($id);
    }

    /**
     * A trashed file, with what it would take to put it back.
     *
     * `restores_to` is the honest part. An item's folder may itself be in the
     * trash, or may have been purged since, so the dialog has to be able to say
     * where the thing will actually land — "back into Reports", or "into your
     * storage root, because Reports is gone".
     *
     * @return array<string, mixed>
     */
    private function trashedFilePayload(File $file, User $user): array
    {
        return [
            'public_id' => $file->public_id,
            'owner_public_id' => $file->owner?->public_id,
            'name' => $file->name,
            // The same rule as the listing: a row is called what its current
            // version is called. The trash is where somebody is deciding
            // whether they want a thing back, so showing them the name of a
            // version it has not held for months is the worst place for it.
            'display_name' => $file->downloadName(),
            'extension' => $file->extension,
            'mime_type' => $file->mime_type,
            'size' => $file->size_bytes,
            'owner_name' => $file->owner_name,
            'is_mine' => $file->user_id === $user->id,
            'has_thumbnail' => false,
            'deleted_at' => $file->deleted_at,
            'created_at' => $file->created_at,
            'updated_at' => $file->updated_at,
            /*
             * The document this row is the other side of.
             *
             * A deliberately filed document is listed here too, and acting on
             * either row acts on both — so the row has to say which document
             * it is paired with, or erasing "a file" silently erases a
             * register entry somebody printed a code for. Narrowed to
             * deliberate filings for the same reason the document list is:
             * the automatic jacket on every upload is not something anybody
             * filed, and naming one on every row says nothing.
             */
            'tracked_code' => $file->relationLoaded('document')
                && $file->document
                && $file->document->filed->governsItsFile()
                ? $file->document->code
                : null,
            ...$this->restoreTarget(Folder::withTrashed()->find($file->folder_id)),
            'can' => $this->trashAbilities($file, $user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function trashedFolderPayload(Folder $folder, User $user): array
    {
        return [
            'public_id' => $folder->public_id,
            'name' => $folder->name,
            'owner_name' => $folder->owner_name,
            'is_mine' => $folder->user_id === $user->id,
            'deleted_at' => $folder->deleted_at,
            'created_at' => $folder->created_at,
            'updated_at' => $folder->updated_at,
            // What is still in the trash under it, so the card can say "4
            // folders, 31 files" before anything is restored or purged. Only
            // trashed rows are counted: everything under a deleted folder is
            // deleted, so this is unchanged for one of those, and a partly
            // restored container must not count what has already come back.
            'contains' => [
                'folders' => Folder::onlyTrashed()->subtreeOf($folder)->count() - ($folder->trashed() ? 1 : 0),
                'files' => File::onlyTrashed()
                    ->whereIn('folder_id', Folder::withTrashed()->subtreeOf($folder)->select('id'))
                    ->count(),
            ],
            // Back already, and listed here only because it still holds
            // something that is not. The card says so and offers nothing.
            'partly_restored' => ! $folder->trashed(),
            ...$this->restoreTarget(Folder::withTrashed()->find($folder->parent_id)),
            'can' => $this->trashAbilities($folder, $user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreTarget(?Folder $container): array
    {
        if (! $container) {
            return ['restores_to' => 'your storage root', 'restores_home' => true];
        }

        if ($container->is_root) {
            return ['restores_to' => 'your storage root', 'restores_home' => false];
        }

        return [
            'restores_to' => $container->name,
            // True when the original folder cannot be rebuilt, which is what
            // makes a restore land somewhere other than where it came from.
            'restores_home' => $this->chainIsBroken($container),
        ];
    }

    /**
     * Is this container's own ancestor chain missing a link?
     *
     * `withTrashed`, because a trashed chain is the normal case in here —
     * deleting a folder trashes everything below it. A *missing* row is the
     * problem: that is a purge that happened while the descendants sat in the
     * trash, and it is why a restore cannot always go home.
     */
    private function chainIsBroken(Folder $container): bool
    {
        $ids = $container->ancestorPublicIds();

        return Folder::withTrashed()->whereIn('public_id', $ids)->count() !== count($ids);
    }

    /**
     * @return array<string, bool>
     */
    private function trashAbilities(File|Folder $item, User $user): array
    {
        $mine = $item->user_id === $user->id || $user->can('files.manage');
        // A partly restored container is in this listing to be opened, not to
        // be acted on — `restore()` and `purge()` both refuse a live row, and
        // an offer the service refuses is worse than no offer.
        $trashed = $item->trashed();

        return [
            'restore' => $trashed && $mine && $user->can('files.edit'),
            'purge' => $trashed && $mine && $user->can('files.delete'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function folderPayload(Folder $folder, User $user): array
    {
        return [
            'public_id' => $folder->public_id,
            // A root is never shown by its stored name (`root-{id}`); the
            // owner's name is the crumb.
            'name' => $folder->is_root ? ($folder->owner_name ?? 'Storage') : $folder->name,
            'is_root' => $folder->is_root,
            'is_mine' => $folder->user_id === $user->id,
            'owner_name' => $folder->owner_name,
            'visibility' => $folder->visibility?->value,
            // Whether this folder can be written into at all, which is what
            // decides if New folder and Upload are offered inside somebody
            // else's shared folder.
            'can_write' => $this->access->allows($user, $folder, FileAbility::Rename),
        ];
    }

    /**
     * @return list<array{public_id: string, name: string}>
     */
    private function breadcrumbs(Folder $folder): array
    {
        return $folder->ancestors()
            ->push($folder)
            ->reject(fn (Folder $crumb) => $crumb->is_root)
            ->map(fn (Folder $crumb) => [
                'public_id' => $crumb->public_id,
                'name' => $crumb->name,
            ])
            ->values()
            ->all();
    }

    /**
     * Crumbs inside the trash.
     *
     * `withTrashed` throughout, and the chain stops at the first missing link:
     * a purged ancestor is not a crumb anybody can click, and pretending
     * otherwise would hand out a 404.
     *
     * @return list<array{public_id: string, name: string}>
     */
    private function trashedBreadcrumbs(Folder $folder): array
    {
        $ancestors = Folder::withTrashed()
            ->whereIn('public_id', $folder->ancestorPublicIds())
            ->orderBy('depth')
            ->get();

        return $ancestors
            ->push($folder)
            // A crumb is a folder the trash can open, which now includes one
            // restored out from under rows that are still deleted.
            ->reject(fn (Folder $crumb) => $crumb->is_root
                || (! $crumb->trashed() && ! $this->holdsBatchRemnants($crumb)))
            ->map(fn (Folder $crumb) => [
                'public_id' => $crumb->public_id,
                'name' => $crumb->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        [$from, $to] = $this->dateRange($request);

        return [
            'entries' => $this->entries($request),
            'search' => $request->string('search')->toString(),
            'sort' => $this->sort($request),
            'direction' => $this->direction($request),
            // In the query string, not in local state: it is what makes the
            // current page, search, sort and filters survive a view switch by
            // construction, and what makes a shared link reproduce what the
            // sender saw.
            'view' => $this->view($request),
            'folder' => $request->string('folder')->toString(),
            'owner' => $request->string('owner')->toString(),
            'owned_by' => $request->string('owned_by')->toString(),
            'access' => $this->accessFilter($request),
            'kind' => $this->kindFilter($request),
            'type' => $this->category($request)?->value ?? '',
            'from' => $from?->toDateString() ?? '',
            'to' => $to?->toDateString() ?? '',
        ];
    }

    private function view(Request $request): string
    {
        return $request->string('view')->toString() === 'table' ? 'table' : 'grid';
    }

    private function sort(Request $request): string
    {
        $sort = $request->string('sort')->toString();

        return in_array($sort, self::SORTS, true) ? $sort : 'name';
    }

    private function direction(Request $request): string
    {
        return $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc';
    }

    private function accessFilter(Request $request): string
    {
        $access = $request->string('access')->toString();

        return in_array($access, self::ACCESS_FILTERS, true) ? $access : 'all';
    }

    private function kindFilter(Request $request): string
    {
        $kind = $request->string('kind')->toString();

        return in_array($kind, self::KIND_FILTERS, true) ? $kind : 'all';
    }

    private function category(Request $request): ?FileCategory
    {
        return FileCategory::tryFrom($request->string('type')->toString());
    }

    /**
     * The owner filter, as a database id.
     *
     * Taken by `public_id` from the client and resolved here, so the dropdown
     * never carries a primary key and a hand-edited query string cannot filter
     * by one.
     *
     * `owned_by` rather than `owner`, because Browse Storage already uses
     * `owner` for *whose storage am I looking at* — one name for two questions
     * is how a filter starts quietly narrowing a page it was never applied to.
     */
    private function ownerFilter(Request $request): ?int
    {
        $publicId = $request->string('owned_by')->toString();

        if ($publicId === '') {
            return null;
        }

        return User::withTrashed()->where('public_id', $publicId)->value('id');
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function dateRange(Request $request): array
    {
        $parse = function (string $key, bool $endOfDay) use ($request): ?Carbon {
            $value = $request->string($key)->toString();

            if ($value === '') {
                return null;
            }

            try {
                $date = Carbon::parse($value);
            } catch (\Throwable) {
                // A hand-typed date is user input like any other: an
                // unparseable one is no filter, not a 500.
                return null;
            }

            return $endOfDay ? $date->endOfDay() : $date->startOfDay();
        };

        return [$parse('from', false), $parse('to', true)];
    }

    private function entries(Request $request): int
    {
        $entries = $request->integer('entries', 24);

        return in_array($entries, self::ENTRY_OPTIONS, true) ? $entries : 24;
    }

    /**
     * Everyone a folder can be tagged with.
     *
     * A face and an office beside each name, because "Dela Cruz" is not enough
     * to pick the right person out of a list of everybody in the agency.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function directory(User $user): Collection
    {
        return User::query()
            ->whereKeyNot($user->id)
            ->with(['division:id,name', 'section:id,name'])
            ->orderBy('name')
            ->get(['id', 'name', 'employee_id', 'profile_image', 'avatar_seed', 'division_id', 'section_id'])
            ->map(fn (User $person) => [
                'id' => $person->id,
                'name' => $person->name,
                'employee_id' => $person->employee_id,
                'profile_image' => $person->profile_image,
                'avatar_seed' => $person->avatar_seed,
                'division' => $person->division?->name,
                'section' => $person->section?->name,
            ]);
    }

    /**
     * @return list<array{value: string, label: string, description: string, tone: string}>
     */
    private function visibilityOptions(): array
    {
        return array_map(fn (FileVisibility $visibility): array => [
            'value' => $visibility->value,
            'label' => $visibility->label(),
            'description' => $visibility->description(),
            'tone' => $visibility->tone(),
        ], FileVisibility::cases());
    }
}
