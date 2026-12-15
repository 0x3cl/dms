import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineComponent, reactive, ref } from 'vue';
import AdminShell from '../../components/AdminShell';
import Badge from '../../components/Badge';
import Card from '../../components/Card';
import FileBreadcrumbs from '../../components/FileBreadcrumbs';
import FileGrid from '../../components/FileGrid';
import FilePreviewModal from '../../components/FilePreviewModal';
import FileVersionsModal from '../../components/FileVersionsModal';
import FileTable from '../../components/FileTable';
import IndexControls from '../../components/IndexControls';
import FolderPickerModal from '../../components/FolderPickerModal';
import Pagination from '../../components/Pagination';
import SearchableSelect from '../../components/SearchableSelect';
import UserAvatar from '../../components/UserAvatar';
import ViewToggle from '../../components/ViewToggle';
import usePreviewDescriptor from '../../composables/usePreviewDescriptor';

/**
 * All storage, for an administrator — their own account included.
 *
 * **It is one tree, rooted at the accounts.** `/accounts` lists the people as
 * folders; opening one walks that person's real storage with the same grid,
 * table, filters and breadcrumb every other file screen uses; the breadcrumb
 * carries an Accounts crumb above the owner's so the way back out is in the
 * same place at every depth. The alternative, which this replaced, was a flat
 * list of every file in the institute — which placed nothing in a tree, so a
 * row said a file existed and never where it sat or what sat beside it.
 *
 * **The viewer's own account is one of the cards, first and badged.** It was
 * left out, on the reasoning that this screen is the read across *other*
 * people's filing and My Files is where their own lives. The second half of
 * that is still true and the first half made the screen worse: somebody
 * looking for a file knows the file and not whose it is, so a list that
 * silently omitted exactly one account meant a search that found nothing
 * proved nothing. Their card is also the one listed unconditionally, holdings
 * or none, because an empty card is a true statement about your own storage
 * where it would be a disclosure about somebody else's.
 *
 * What stays with My Files is **acting**: creating, uploading, moving,
 * renaming, sharing and deleting. This screen reads — preview, download,
 * version history, take a copy — on their own tree exactly as on anyone's, so
 * the row actions do not change meaning when the account does.
 *
 * The account list is otherwise scoped: only users with at least one item this
 * person may actually see are offered, and each card's counts are that same
 * scope. So the page cannot be used to enumerate who has storage, let alone
 * what is in it.
 *
 * Gated on `files.manage`, which is the same permission AccessResolver resolves
 * the administrator's reach by, so the screen and the rule cannot be granted
 * apart.
 */
export default defineComponent({
    name: 'FilesBrowse',
    components: {
        AdminShell, Badge, Card, FileBreadcrumbs, FileGrid, FilePreviewModal, FileVersionsModal, FileTable, Link,
        FolderPickerModal, Head, IndexControls, Pagination, SearchableSelect, UserAvatar, ViewToggle,
    },
    props: {
        owners: { type: Array, required: true },
        owner: { type: Object, default: null },
        /** True at the root of the tree: the accounts, not one account's files. */
        everywhere: { type: Boolean, default: false },
        /** The account folders, when `everywhere`. */
        accounts: { type: Array, default: () => [] },
        files: { type: Object, default: null },
        folders: { type: Array, default: () => [] },
        folder: { type: Object, default: null },
        breadcrumbs: { type: Array, default: () => [] },
        filters: { type: Object, required: true },
        entriesOptions: { type: Array, required: true },
    },
    setup(props) {
        const filters = reactive({ ...props.filters });
        let searchTimer;

        const load = () => router.get('/files/browse', filters, {
            preserveScroll: true, preserveState: true, replace: true,
        });
        const search = () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(load, 350);
        };
        const page = (url) => url && router.get(url, {}, { preserveScroll: true });
        const setView = (view) => { filters.view = view; load(); };
        const chooseOwner = (publicId) => {
            filters.owner = publicId;
            // A folder from the previous owner's tree means nothing in this
            // one's, so it has to be cleared or the page 404s. The search
            // goes with it: at the root it narrowed the people, and inside
            // an account it narrows that account's files.
            filters.folder = '';
            filters.search = '';
            load();
        };

        const accountsHref = computed(() => `/files/browse?owner=all&view=${filters.view}`);
        const accountHref = (account) => `/files/browse?owner=${account.public_id}&view=${filters.view}`;

        const readableSize = (bytes) => {
            if (!bytes) return '0 B';

            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            let value = bytes;
            let unit = 0;

            while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit += 1; }

            return `${value.toFixed(unit === 0 ? 0 : 1)} ${units[unit]}`;
        };

        const holdingsOf = (account) => [
            account.folders ? `${account.folders} folder${account.folders === 1 ? '' : 's'}` : null,
            `${account.files} file${account.files === 1 ? '' : 's'}`,
            account.bytes ? readableSize(account.bytes) : null,
        ].filter(Boolean).join(' · ');

        /*
         * "All accounts" leads, because it is the root: it is where the
         * screen opens and what every breadcrumb climbs back to. It is
         * always offered, unlike the entry it replaced — the root of a tree
         * is not a convenience that stops existing when the tree has one
         * branch.
         */
        const ownerOptions = computed(() => [
            { value: 'all', label: 'All accounts', icon: 'fa-solid fa-users' },
            ...props.owners.map((owner) => ({
                value: owner.public_id,
                // Marked rather than renamed to "Me": the name is what
                // somebody types to search for it, and a row that answers to
                // only one of its two names is a row they cannot find.
                label: owner.you ? `${owner.name} (You)` : owner.name,
                icon: owner.you ? 'fa-solid fa-user' : 'fa-solid fa-hard-drive',
            })),
        ]);

        const folderHref = (publicId) => `/files/browse?owner=${filters.owner}&folder=${publicId}&view=${filters.view}`;
        const streamUrl = (file) => `/files/${file.owner_public_id}/${file.public_id}`;

        /*
         * Which viewer a file needs is a server decision — see
         * App\Services\Files\FilePreview — so the descriptor is fetched per
         * file rather than guessed from the mime type here. This page had its
         * own copy of that guess, which is exactly the duplication that let a
         * video show as "no preview" on one screen and play on another.
         */
        const previewIndex = ref(-1);
        const previewable = computed(() => (props.files?.data ?? []).filter((file) => file.can.view));
        const { describe, descriptor: previewFile, forget, loading: previewLoading, prefetch } = usePreviewDescriptor();

        const neighboursOf = (index) => [previewable.value[index - 1], previewable.value[index + 1]].filter(Boolean);

        const show = (index) => {
            previewIndex.value = index;
            describe(previewable.value[index], neighboursOf(index));
        };

        const openPreview = (file) => {
            const index = previewable.value.findIndex((candidate) => candidate.public_id === file.public_id);

            if (index < 0) return;

            show(index);
        };

        const prefetchPreview = (file) => {
            if (file?.can?.view) prefetch(file);
        };

        const closePreview = () => { previewIndex.value = -1; forget(); };

        const navigatePreview = (step) => {
            const next = previewIndex.value + step;

            if (next < 0 || next >= previewable.value.length) return;

            show(next);
        };

        // Taking a copy asks where it should go, the same picker My Files uses.
        // It used to land silently in the taker's root, which is fine exactly
        // once and useless after that.
        const copying = ref(null);
        const copyProcessing = ref(false);
        const copyError = ref('');
        const confirmCopy = (target) => {
            copyProcessing.value = true;
            router.post('/files/copy', {
                target,
                items: copying.value.items.map(({ kind, public_id: publicId }) => ({ kind, public_id: publicId })),
            }, {
                preserveScroll: true,
                onError: (errors) => { copyError.value = errors.target ?? errors.item ?? 'That could not be copied.'; },
                onSuccess: () => { copying.value = null; },
                onFinish: () => { copyProcessing.value = false; },
            });
        };

        /*
         * History only, no replacing. `files.manage` is a *read* across other
         * people's storage — it carries view and download and nothing else —
         * so `can.replace` is false on every row here and the action never
         * appears. The history is still worth reading: it is part of what an
         * administrator is looking at the file to understand.
         */
        const versioning = ref(null);

        const act = ({ item, kind, action }) => {
            if (action === 'preview') { openPreview(item); return; }
            if (action === 'versions') { versioning.value = item; return; }
            if (action === 'download') { window.location = streamUrl(item); return; }
            if (action === 'copy') {
                copyError.value = '';
                copying.value = { items: [{ kind, public_id: item.public_id, name: item.name }] };
            }
        };

        return {
            versioning,
            accountHref, accountsHref, act, chooseOwner, closePreview, confirmCopy, copyError,
            copyProcessing, copying, filters, folderHref, holdingsOf, load, navigatePreview,
            openPreview, ownerOptions, page, prefetchPreview, previewFile, previewIndex,
            previewLoading, previewable, search, setView,
        };
    },
    template: `
    <Head title="Browse Buckets" />
    <AdminShell active="files-browse" title="Browse Buckets">
        <Card>
            <div>
                <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Buckets</p>
                <h2 class="mt-1 text-2xl font-bold uppercase tracking-wide text-slate-900">All buckets</h2>
                <p class="mt-1 text-slate-600">Every account has a bucket, yours among them. Open one to walk it — only buckets holding something you may open appear here, and only those items are listed.</p>
            </div>

            <!-- A <span> and a <div>, never a <label>: SearchableSelect's
                 trigger is a <button>, which is a labelable element, so a
                 label makes it the labeled control and re-dispatches a
                 synthetic click to it for every click inside the label —
                 including a click on an option in the open panel, which then
                 toggles the panel shut instead of choosing. Every other
                 screen already wraps this component this way. -->
            <div data-tour="browse-owner" class="mt-7 max-w-md">
                <span class="text-sm font-semibold text-slate-700">Account</span>
                <div class="mt-2">
                    <SearchableSelect
                        :model-value="filters.owner"
                        :options="ownerOptions"
                        placeholder="Choose an account"
                        search-placeholder="Search accounts"
                        empty-text="Nobody has shared anything with you yet."
                        @update:model-value="chooseOwner" />
                </div>
            </div>

            <!-- Nothing at all: no account has storage this person may
                 see. The honest answer, and not the same thing as the root
                 being open with nobody on it. -->
            <div v-if="!owner && !everywhere" class="mt-7 rounded-2xl border border-dashed border-slate-300 px-6 py-16 text-center">
                <span class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-slate-100 text-xl text-slate-400" aria-hidden="true"><i class="fa-solid fa-folder-open"></i></span>
                <p class="mt-4 font-bold uppercase tracking-wide text-slate-700">That account is not listed</p>
                <p class="mt-1 text-sm text-slate-500">It holds nothing you are allowed to open, or it no longer exists.</p>
                <Link :href="accountsHref" class="mt-4 inline-flex items-center gap-2 text-sm font-semibold text-[#07559e] hover:underline"><i class="fa-solid fa-users" aria-hidden="true"></i>Back to accounts</Link>
            </div>

            <template v-else>
                <div class="mt-5">
                    <!-- One breadcrumb at every depth: Accounts, then the
                         person, then their folders. The way out of a tree
                         must not move as you go down it. -->
                    <FileBreadcrumbs
                        v-if="everywhere"
                        root-label="Accounts"
                        root-icon="fa-solid fa-users"
                        :root-href="accountsHref" />
                    <FileBreadcrumbs
                        v-else
                        :prefix="{ label: 'Accounts', href: accountsHref, icon: 'fa-solid fa-users' }"
                        :root-href="'/files/browse?owner=' + filters.owner"
                        :root-label="owner.name"
                        :crumbs="breadcrumbs" />
                </div>

                <!-- The root is people, so it is searched and not paged or
                     re-shaped: a page size and a grid/table toggle over a
                     dozen accounts are controls that answer nothing. -->
                <label v-if="everywhere" class="relative mt-5 block">
                    <span class="sr-only">Search accounts</span>
                    <i class="fa-solid fa-magnifying-glass pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-slate-400" aria-hidden="true"></i>
                    <input
                        v-model="filters.search"
                        class="h-[42px] w-full rounded-lg border border-slate-300 py-0 pl-11 pr-4 outline-none focus:border-[#00aeef] focus:ring-4 focus:ring-sky-100"
                        placeholder="Search accounts"
                        @input="search" />
                </label>

                <div v-else class="mt-5 flex flex-wrap items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <IndexControls
                            v-model:entries="filters.entries"
                            v-model:search="filters.search"
                            :entries-options="entriesOptions"
                            search-placeholder="Search this folder"
                            @search="search" />
                    </div>
                    <ViewToggle :model-value="filters.view" @update:model-value="setView" />
                </div>

                <!-- An account, as a folder. The card is the folder card's
                     skeleton — media, name, meta — with the person's own
                     face where a folder has an icon, because at this level
                     the thing being chosen is a person. -->
                <template v-if="everywhere">
                    <div v-if="accounts.length" class="mt-5 grid grid-cols-1 items-stretch gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        <article
                            v-for="account in accounts"
                            :key="account.public_id"
                            class="group relative flex h-full flex-col overflow-hidden rounded-2xl border bg-white shadow-sm transition hover:border-sky-300 hover:shadow-md"
                            :class="account.you ? 'border-emerald-300' : 'border-slate-200'">
                            <Link :href="accountHref(account)" class="flex h-32 items-center justify-center overflow-hidden bg-slate-50">
                                <UserAvatar :name="account.name" :seed="account.avatar_seed" :image="account.profile_image" size="lg" />
                            </Link>
                            <div class="flex flex-1 flex-col gap-3 p-4">
                                <Link :href="accountHref(account)" class="min-w-0 text-left">
                                    <p class="truncate font-bold text-slate-800 group-hover:text-[#07559e]" :title="account.name">{{ account.name }}</p>
                                    <p class="mt-1 truncate text-xs text-slate-500">{{ holdingsOf(account) }}</p>
                                </Link>
                                <div class="mt-auto flex min-h-7 flex-wrap items-center gap-1.5">
                                    <!-- "Your bucket" rather than a bare
                                         "You": the badge names what the card
                                         opens, and it replaces the Bucket
                                         badge rather than sitting beside it,
                                         because two badges saying the same
                                         noun is noise on the one card
                                         somebody already recognises. -->
                                    <Badge :tone="account.you ? 'emerald' : 'sky'">
                                        <i :class="account.you ? 'fa-solid fa-user mr-1.5' : 'fa-solid fa-folder-open mr-1.5'" aria-hidden="true"></i>
                                        {{ account.you ? 'Your bucket' : 'Bucket' }}
                                    </Badge>
                                    <Badge v-if="account.closed" tone="slate">Closed account</Badge>
                                </div>
                            </div>
                        </article>
                    </div>
                    <div v-else class="mt-5 rounded-2xl border border-dashed border-slate-300 px-6 py-16 text-center">
                        <p class="font-bold uppercase tracking-wide text-slate-700">No account matches that search</p>
                        <p class="mt-1 text-sm text-slate-500">Clear the search to see every account again.</p>
                    </div>
                </template>

                <!-- mode="read": this page is a read across somebody's
                     storage, and the kebab offers what it actually carries
                     out. See rowActions() for why that is stated as a
                     keep-list rather than as a drop-list. -->
                <template v-else>
                    <FileGrid
                        v-if="filters.view === 'grid'"
                        mode="read"
                        :folders="folders"
                        :files="files ? files.data : []"
                        :folder-href="folderHref"
                        :selectable="false"
                        @act="act"
                        @prefetch="prefetchPreview"
                        @preview="openPreview" />
                    <FileTable
                        v-else
                        mode="read"
                        :folders="folders"
                        :files="files ? files.data : []"
                        :folder-href="folderHref"
                        :selectable="false"
                        @act="act"
                        @prefetch="prefetchPreview"
                        @preview="openPreview" />

                    <Pagination v-if="files" :pagination="files" @page="page" />
                </template>
            </template>
        </Card>

        <FilePreviewModal
            :open="previewIndex >= 0"
            :file="previewFile"
            :loading="previewLoading"
            :has-previous="previewIndex > 0"
            :has-next="previewIndex >= 0 && previewIndex < previewable.length - 1"
            @close="closePreview"
            @navigate="navigatePreview" />

        <FileVersionsModal
            :open="versioning !== null"
            :item="versioning"
            @close="versioning = null"
            @reverted="load" />

        <FolderPickerModal
            :open="copying !== null"
            action="copy"
            :items="copying?.items ?? []"
            :processing="copyProcessing"
            :error="copyError"
            @close="copying = null"
            @confirm="confirmCopy" />
    </AdminShell>
`,
});
