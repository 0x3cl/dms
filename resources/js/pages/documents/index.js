import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineComponent, reactive, ref, watch } from 'vue';
import AdminShell from '../../components/AdminShell';
import Card from '../../components/Card';
import ConfirmActionModal from '../../components/ConfirmActionModal';
import ConfirmDeleteModal from '../../components/ConfirmDeleteModal';
import ConfirmationCodeField from '../../components/ConfirmationCodeField';
import DocumentFilterModal from '../../components/DocumentFilterModal';
import FileTypeBadge from '../../components/FileTypeBadge';
import IndexControls from '../../components/IndexControls';
import Pagination from '../../components/Pagination';
import TrackDocumentCard from '../../components/TrackDocumentCard';
import UserAvatar from '../../components/UserAvatar';
import VisibilityBadge from '../../components/VisibilityBadge';
import RowActions from '../../components/RowActions';
import { pushToast } from '../../components/ToastStack';
import { formatTimestamp } from '../../utils/format-date';
import { rememberRegister } from '../../registerReturn';
import PersonName from '../../components/PersonName';

/**
 * The Documents page — one screen for what used to be two sidebar entries.
 *
 * "My Documents" and "All Documents" listed the same table through different
 * filters, so they are three tabs over one paginated query here: All, Uploaded
 * by me, Shared with me. The tab lives in the query string, so a filtered list
 * can be linked and survives a back navigation.
 *
 * The All tab is a different *grant* rather than a different view — "every
 * document in the office" is not "the documents I am party to" — so it is
 * rendered only when the server says `can.all`. The server resolves the tab
 * too, and degrades to "Uploaded by me" rather than refusing, so a stale link
 * cannot 403 somebody off the page.
 *
 * Tracking is a modal rather than two more sidebar entries. It offers the two
 * things a person actually has in front of them: a printed code, or the label
 * itself. The scanner is the shared QrScanner component, which owns the
 * camera's lifetime — an Inertia visit unmounts this page without reloading the
 * document, so nothing else would ever release the stream.
 */
export default defineComponent({
    name: 'DocumentsIndex',
    components: { AdminShell, Card, ConfirmActionModal, ConfirmationCodeField, ConfirmDeleteModal, DocumentFilterModal, FileTypeBadge, Head, IndexControls, Link, Pagination, PersonName, RowActions, TrackDocumentCard, UserAvatar, VisibilityBadge },
    props: {
        documents: { type: Object, required: true },
        types: { type: Array, default: () => [] },
        groups: { type: Array, default: () => [] },
        /**
         * The kinds of file the register can be narrowed to, from
         * `FileCategory` — the same list the file manager's filter offers.
         */
        categories: { type: Array, default: () => [] },
        filters: { type: Object, required: true },
        counts: { type: Object, required: true },
        can: { type: Object, required: true },
    },
    setup(props) {
        const filters = reactive({ ...props.filters });
        let searchTimer;

        /*
         * Remember where the reader is, so Back comes back here.
         *
         * The *server's* answer is recorded rather than the local `filters`
         * object, because the server is what resolved the tab — a reader
         * without `documents-all.read` asking for All is shown "Uploaded by
         * me", and storing the ask would send them back to a tab they are
         * not on. It is written on arrival as well as on every change, so
         * the register's own URL is what a document opened from it returns to.
         */
        watch(() => props.filters, (current) => rememberRegister(current), { deep: true, immediate: true });

        /*
         * The filter dialog, and how many filters are narrowing the list.
         *
         * `tab`, `search` and `entries` are deliberately not counted: they
         * are the tabs, the search box and the page size, each of which is
         * already visible on screen saying what it is doing. The badge is
         * for the ones that are only visible once the dialog is opened.
         */
        const filtering = ref(false);
        const blankFilters = { group: '', type: '', category: '', visibility: '', from: '', to: '', sort: 'created', direction: 'desc' };
        const activeFilters = computed(() => Object.keys(blankFilters)
            .filter((key) => String(filters[key] ?? blankFilters[key]) !== String(blankFilters[key])).length);

        const applyFilters = (draft) => {
            Object.assign(filters, draft);
            filtering.value = false;
            load();
        };

        const load = () => router.get('/documents', filters, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
        const search = () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(load, 350);
        };
        const page = (url) => url && router.get(url, {}, { preserveScroll: true });
        const switchTab = (tab) => {
            filters.tab = tab;
            load();
        };

        const tabs = computed(() => [
            ...(props.can.all ? [{ key: 'all', label: 'All', count: props.counts.all }] : []),
            { key: 'mine', label: 'Uploaded by me', count: props.counts.mine },
            { key: 'shared', label: 'Shared with me', count: props.counts.shared },
            /*
             * What you withdrew, and the way back.
             *
             * Offered only when there is something in it. `documents` is
             * soft-deleted, so a withdrawn document was always still there —
             * but it appeared on no screen and had no restore, which made
             * Delete a one-way door whose only undo was a hand-written
             * UPDATE. A permanent fourth tab reading "(0)" on every register
             * in the office would be chrome about an absence; a tab that
             * appears when it has contents is the trash showing up exactly
             * when it is the thing somebody is looking for.
             */
            ...(props.counts.deleted ? [{ key: 'deleted', label: 'Deleted', count: props.counts.deleted }] : []),
        ]);

        /** Whether the tab on screen is the trash, which changes what a row offers. */
        const viewingDeleted = computed(() => props.filters.tab === 'deleted');

        // --------------------------------------------------------- selection
        /*
         * A batch, chosen by tracking code rather than by id.
         *
         * The code is what every bulk endpoint takes, because it is the
         * handle the office already uses and the one thing on the row a
         * person can read back off a printed label — and because an endpoint
         * keyed on ids invites a selection assembled somewhere other than
         * this table. The server narrows every batch to this account's own
         * documents whatever is sent, so the set here is a convenience and
         * never a grant.
         *
         * Cleared whenever the listing changes underneath it: a selection
         * carried across a filter, a tab or a page is a set the reader can no
         * longer see, and the first thing they do with it is withdraw
         * something they have forgotten choosing.
         */
        const selected = ref([]);
        const isSelected = (document) => selected.value.includes(document.code);
        const toggleRow = (document) => {
            selected.value = isSelected(document)
                ? selected.value.filter((code) => code !== document.code)
                : [...selected.value, document.code];
        };
        const pageCodes = computed(() => props.documents.data.map((document) => document.code));
        const allOnPageSelected = computed(() => pageCodes.value.length > 0
            && pageCodes.value.every((code) => selected.value.includes(code)));
        const togglePage = () => {
            selected.value = allOnPageSelected.value
                ? selected.value.filter((code) => !pageCodes.value.includes(code))
                : [...new Set([...selected.value, ...pageCodes.value])];
        };
        watch(() => [props.filters.tab, props.documents.current_page, props.filters.search], () => {
            selected.value = [];
        });

        /** Selecting is offered on the live tabs only: the trash has its own two answers. */
        const selecting = computed(() => !viewingDeleted.value);

        const labelSheet = () => {
            window.location.href = '/documents/labels?codes=' + encodeURIComponent(selected.value.join(','));
        };

        const bulkWithdrawing = ref(false);
        const bulkCode = ref('');
        const bulkCodeValid = ref(false);
        const bulkError = ref('');
        const confirmBulkWithdraw = () => {
            router.post('/documents/bulk-withdraw', { codes: selected.value, confirmation: bulkCode.value }, {
                preserveScroll: true,
                onSuccess: () => {
                    bulkWithdrawing.value = false;
                    selected.value = [];
                    bulkCode.value = '';
                    bulkCodeValid.value = false;
                },
                onError: (errors) => { bulkError.value = errors.confirmation ?? 'That code did not match.'; },
            });
        };

        // ----------------------------------------------------------- tracking
        /*
         * The chooser, the code form, the scanner and the URL-vs-bare-code
         * normalisation all moved into TrackDocumentCard, which the
         * /documents/track page renders too. This is only the modal's open
         * state now; closing it unmounts the card and with it QrScanner, which
         * releases the camera in onBeforeUnmount.
         */
        const tracking = ref(false);

        /**
         * The row a person asked to see in full.
         *
         * Uploader and Origin were columns, which is what forced this table to
         * a `min-w-[980px]` and pushed the Actions column — the part of a row
         * anybody clicks — off the right of a laptop screen.
         *
         * Origin still belongs here. The uploader came back, but *folded into
         * the Uploaded column* rather than standing beside it: a face and a
         * name over the date costs no width at all, where a fifth column cost
         * the Actions column its place on screen.
         */
        const inspecting = ref(null);

        const openTracking = () => { tracking.value = true; };
        const closeTracking = () => { tracking.value = false; };

        // ------------------------------------------------------------- delete
        /*
         * Withdrawing is confirmed against a code the server issued.
         *
         * It is reversible, which is normally the argument *against* a code —
         * but the people a withdrawal affects are not on this screen: a
         * printed label stops opening and every reader it was shared with
         * loses it, silently. The row action also sits a few pixels from Edit,
         * which is where a misclick lands. The server asserts the same code,
         * so this is a gate rather than a label on a button.
         */
        const deleting = ref(null);
        const deleteCode = ref('');
        const deleteCodeValid = ref(false);
        const deleteError = ref('');
        const processing = ref(false);
        const confirmDelete = () => {
            processing.value = true;
            deleteError.value = '';
            router.delete(`/documents/${deleting.value.id}`, {
                data: { confirmation: deleteCode.value },
                preserveScroll: true,
                onError: (errors) => {
                    // The code is spent whether or not it matched, so the
                    // dialog stays open with a fresh one rather than leaving
                    // the reader retyping a number that can no longer work.
                    deleteError.value = errors.confirmation ?? 'That could not be withdrawn.';
                    deleteCode.value = '';
                    deleteCodeValid.value = false;
                },
                onFinish: () => {
                    processing.value = false;
                },
                onSuccess: () => {
                    deleting.value = null;
                },
            });
        };

        /*
         * Restoring, confirmed like the delete it reverses.
         *
         * A confirmation for something harmless looks like friction, and it
         * is not: a restored document goes back on the register under its own
         * tracking code and becomes readable again by everybody it is shared
         * with, which is a change other people see. The dialog says that
         * rather than asking "are you sure".
         */
        /*
         * And the other way out of the trash.
         *
         * The same act the Trash offers, posted to the same route and
         * confirmed by the same server-issued code — `ConfirmDeleteModal`
         * mints it, holds it and refuses to enable the button until it is
         * typed back. The Deleted tab is where somebody working through the
         * register will look, and a trash you can only ever add to is a trash
         * that fills up.
         */
        const purging = ref(null);
        const purgeError = ref('');
        const confirmPurge = (code) => {
            processing.value = true;
            router.post(`/documents/${purging.value.id}/purge`, { confirmation: code }, {
                preserveScroll: true,
                onError: (errors) => {
                    purgeError.value = errors.confirmation ?? 'That could not be deleted.';
                },
                onSuccess: () => { purging.value = null; },
                onFinish: () => { processing.value = false; },
            });
        };

        const restoring = ref(null);
        const confirmRestore = () => {
            processing.value = true;
            router.post(`/documents/${restoring.value.id}/restore`, {}, {
                preserveScroll: true,
                onFinish: () => {
                    processing.value = false;
                    restoring.value = null;
                },
            });
        };

        /**
         * A row's actions, as data.
         *
         * Copy link is offered for every document the viewer can open, but
         * **what it copies depends on the classification.** A public or private
         * document has a tracking URL that opens without an account, so that is
         * what goes on the clipboard. A confidential one has no such URL by
         * definition — `DocumentVisibility::linkable()` is false for it — so
         * the action copies the tracking *code* instead and says so. Silently
         * copying an in-app URL and calling it a link is how somebody pastes it
         * to a colleague who cannot open it.
         */
        const rowActions = (document) => {
            const actions = [
                { key: 'open', label: 'Open', icon: 'fa-solid fa-eye', tone: 'primary', href: `/documents/view/${document.code}` },
                { key: 'details', label: 'View details', icon: 'fa-solid fa-circle-info' },
                { key: 'copy', label: document.linkable ? 'Copy link' : 'Copy tracking code', icon: 'fa-solid fa-copy' },
                { key: 'qr', label: 'View QR label', icon: 'fa-solid fa-qrcode' },
            ];

            /*
             * A withdrawn document offers the two answers a trashed thing
             * has: back onto the register, or gone for good.
             *
             * Open, Copy link and the label all point at routes that apply
             * the soft-delete scope and would answer 404 — an action that
             * cannot work is worse than a missing one, because the reader
             * concludes the document is broken rather than withdrawn. View
             * details stays, because the modal renders the row already in
             * hand and is the only way to read what is about to be restored.
             *
             * Delete permanently is the same act as the Trash's, posted to
             * the same route and confirmed by the same server-issued code.
             * It is here as well as there because the Deleted tab is where
             * somebody working through the register will look, and a trash
             * you can only ever add to is a trash that fills up.
             */
            if (viewingDeleted.value) {
                return [
                    { key: 'details', label: 'View details', icon: 'fa-solid fa-circle-info' },
                    { key: 'restore', label: 'Restore', icon: 'fa-solid fa-rotate-left', tone: 'primary' },
                    { key: 'purge', label: 'Delete permanently', icon: 'fa-solid fa-fire', tone: 'danger' },
                ];
            }

            if (props.filters.tab === 'mine') {
                actions.push(
                    { key: 'edit', label: 'Edit', icon: 'fa-solid fa-pen', href: `/documents/${document.id}/edit` },
                    { key: 'delete', label: 'Delete', icon: 'fa-solid fa-trash', tone: 'danger' },
                );
            }

            return actions;
        };

        /*
         * The QR label, fetched when it is asked for.
         *
         * Not a prop on the listing: a symbol is an SVG with the seal
         * embedded, and for the uploader it is a live credential — ten of
         * them on every navigation, nine never looked at, is the same
         * mistake FilePreview exists to avoid. The server also decides what
         * the symbol encodes, so nothing here chooses between a share link
         * and a tracking URL.
         */
        const label = ref(null);
        const labelLoading = ref(false);

        const openLabel = async (document) => {
            label.value = { code: document.code, svg: '', target: '', can_download: false, download_url: null };
            labelLoading.value = true;

            try {
                const answer = await fetch(`/documents/${document.id}/qr-label`, {
                    headers: { Accept: 'application/json' },
                });

                if (!answer.ok) throw new Error(String(answer.status));

                label.value = await answer.json();
            } catch {
                label.value = null;
                pushToast({ title: 'Could not load the label', message: 'The QR label for this document could not be fetched.', tone: 'warning' });
            } finally {
                labelLoading.value = false;
            }
        };

        /*
         * Download leaves Inertia alone: the response is a file, which an
         * XHR visit cannot follow.
         */
        const downloadLabel = () => {
            if (label.value?.download_url) {
                window.location = label.value.download_url;
            }

            label.value = null;
        };

        /*
         * The classification, as a stripe down the left of the row.
         *
         * The same three colours the badge uses, because the same word must
         * not be two colours in one application — and the same fallback: an
         * unrecognised level is drawn as the most restrictive one, since a
         * row that defaults to green on a value it does not know is a row
         * that will eventually paint a restricted document as open.
         *
         * It is an addition to the badge rather than a replacement for it.
         * Colour alone is not an answer for a reader who cannot tell these
         * three apart; the badge still says the word.
         */
        /*
         * The accent border, and the wash that comes in from it.
         *
         * One map rather than two, because they are one statement: the row's
         * left edge says what the level is, and the hover is that same colour
         * arriving across the row. Two maps is how a level ends up outlined
         * in amber and washed in green.
         */
        const accents = {
            public: 'border-l-emerald-500 row-wash row-wash-public',
            private: 'border-l-amber-400 row-wash row-wash-private',
            confidential: 'border-l-rose-500 row-wash row-wash-confidential',
        };
        const accent = (visibility) => accents[visibility] ?? accents.confidential;

        /*
         * The whole row opens the document.
         *
         * Guarded on what was actually clicked: the Actions cell is full of
         * controls that mean something else, and a row-level handler that
         * swallowed them would open the document behind the dialog somebody
         * just asked for. Anything inside a button, a link or an open menu
         * is that control's click and not the row's.
         */
        const openRow = (event, document) => {
            if (event.target.closest('button, a, input, [role="menu"], [role="dialog"]')) return;

            // A withdrawn document has no page to open: every read route
            // applies the soft-delete scope. The row is inert on that tab
            // rather than navigating somebody into a 404.
            if (viewingDeleted.value) return;

            router.visit(`/documents/view/${document.code}`);
        };

        const act = async (document, action) => {
            if (action.key === 'qr') {
                await openLabel(document);

                return;
            }

            if (action.key === 'delete') {
                deleting.value = document;

                return;
            }

            if (action.key === 'restore') {
                restoring.value = document;

                return;
            }

            if (action.key === 'purge') {
                purgeError.value = '';
                // The dialog's preview request is built from `public_id`; a
                // document has none, so the tracking code stands in. The
                // purge itself is posted against the document's id.
                purging.value = document;

                return;
            }

            if (action.key === 'details') {
                inspecting.value = document;

                return;
            }

            if (action.key !== 'copy') return;

            const text = document.linkable
                ? `${window.location.origin}/documents/view/${document.code}`
                : document.code;

            try {
                await navigator.clipboard.writeText(text);
                pushToast({
                    title: 'Copied',
                    message: document.linkable
                        ? 'The tracking link is on your clipboard.'
                        : 'This document is confidential, so it has no shareable link. Its tracking code is on your clipboard instead.',
                    tone: document.linkable ? 'success' : 'info',
                });
            } catch {
                pushToast({ title: 'Could not copy', message: text, tone: 'warning' });
            }
        };

        return {
            allOnPageSelected, bulkCode, bulkCodeValid, bulkError, bulkWithdrawing, confirmBulkWithdraw,
            isSelected, labelSheet, selected, selecting, togglePage, toggleRow,
            act, activeFilters, applyFilters, closeTracking, confirmDelete, confirmRestore, confirmPurge,
            deleting, deleteCode, deleteCodeValid, deleteError, restoring, purging, purgeError, viewingDeleted,
            filtering, filters, formatTimestamp, load,
            accent, downloadLabel, label, labelLoading, openRow,
            openTracking, page, processing, rowActions, search, switchTab, tabs, tracking,
            inspecting,
        };
    },
    template: `
    <Head title="Documents" />
    <AdminShell active="documents" title="Documents">
        <Card>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Documents</p>
                    <h2 class="mt-1 text-2xl font-bold uppercase tracking-wide text-slate-900">Document register</h2>
                    <p class="mt-1 text-slate-600">What you uploaded, what was shared with you, and — where your role allows it — everything the office has logged.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50" data-tour="documents-track" @click="openTracking">
                        <i class="fa-solid fa-magnifying-glass-location" aria-hidden="true"></i>Track document
                    </button>
                    <Link v-if="can.create" href="/documents/upload" class="inline-flex items-center gap-2 rounded-lg bg-[#00aeef] px-4 py-2.5 text-sm font-bold text-white transition hover:bg-[#009bd8]" data-tour="documents-upload">
                        <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>Upload
                    </Link>
                </div>
            </div>

            <div data-tour="documents-tabs" class="mt-6 flex gap-1 rounded-lg bg-slate-100 p-1">
                <button v-for="tab in tabs" :key="tab.key" type="button" class="flex-1 rounded-md px-4 py-2 text-xs font-bold uppercase tracking-wide transition" :class="filters.tab === tab.key ? 'bg-white text-[#07559e] shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="switchTab(tab.key)">
                    {{ tab.label }} ({{ tab.count }})
                </button>
            </div>

            <div class="mt-6">
                <IndexControls
                    v-model:entries="filters.entries"
                    v-model:search="filters.search"
                    search-placeholder="Search title or tracking code"
                    @search="search">
                    <!-- The same Filter button the file manager and the audit
                         trails carry, in the same place: a lone Type select
                         sitting under the search box was a second row of
                         chrome above the table, and it was the only index in
                         the application that filtered that way. -->
                    <template #actions>
                        <button type="button" class="relative inline-flex h-[42px] shrink-0 items-center gap-2 whitespace-nowrap rounded-lg border border-slate-300 px-4 text-sm font-bold text-slate-700 transition hover:bg-slate-50" data-tour="documents-filter" @click="filtering = true">
                            <i class="fa-solid fa-filter" aria-hidden="true"></i>Filter
                            <span v-if="activeFilters" class="ml-1 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-[#00aeef] px-1.5 text-xs font-bold text-white">{{ activeFilters }}</span>
                        </button>
                    </template>
                </IndexControls>
            </div>

            <div class="mt-6 overflow-x-auto">
                <!--
                    Fixed layout, and that is about the hover rather than the
                    look: the level badge widens when it is pointed at, and
                    with auto layout the browser re-measures every column from
                    its contents, so one row's badge nudged the code, the type
                    and the uploader in *every* row. Fixed, the columns are
                    the widths below and a row absorbs its own change by
                    truncating its own title.

                    The min-width is what makes that safe on a phone. The
                    three fixed columns come to 36rem, so a viewport narrower
                    than that left the Title column a negative share: it
                    collapsed to nothing and its contents spilled under the
                    next cell's background, which is not a narrow table but a
                    broken one. With a floor the wrapper scrolls instead,
                    which is the honest answer — a register row is four facts
                    and none of them is the one to drop.
                -->
                <!--
                    What to do with the batch.

                    It appears only when something is chosen, and it states
                    the count rather than saying "selected items": a bar that
                    is permanently there is chrome, and one that will not say
                    how many it is about is the bar somebody withdraws
                    twenty documents from by accident.

                    Each action is gated on the grant that names it, and the
                    server checks every one again per document, because a
                    button a page merely hides is a rule only the page keeps.
                -->
                <div v-if="selecting && selected.length" data-tour="documents-bulk" class="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-sky-200 bg-sky-50 p-3">
                    <p class="text-sm font-bold text-[#07559e]">{{ selected.length }} chosen</p>
                    <span class="flex flex-wrap gap-2">
                        <button type="button" class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50" @click="labelSheet">
                            <i class="fa-solid fa-print" aria-hidden="true"></i>Print labels
                        </button>
                        <button v-if="can.delete" type="button" class="inline-flex items-center gap-2 rounded-lg border border-rose-300 bg-white px-3 py-1.5 text-sm font-semibold text-rose-700 transition hover:bg-rose-50" @click="bulkWithdrawing = true">
                            <i class="fa-solid fa-trash" aria-hidden="true"></i>Withdraw
                        </button>
                    </span>
                    <button type="button" class="ml-auto text-sm font-semibold text-slate-500 underline-offset-2 hover:underline" @click="selected = []">Clear</button>
                </div>

                <table class="w-full min-w-[56rem] table-fixed text-left">
                    <thead class="border-y border-slate-200 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <!-- The batch column. It is a column rather than
                                 a mode the reader turns on, because a mode is
                                 a second state to be in and the checkbox says
                                 everything the mode would. It is absent on
                                 the Deleted tab, where the two answers are
                                 already restore and erase. -->
                            <th v-if="selecting" class="w-[3rem] px-4 py-4">
                                <input type="checkbox" class="h-4 w-4 rounded border-slate-300" :checked="allOnPageSelected" :aria-label="allOnPageSelected ? 'Clear this page' : 'Select this page'" @change="togglePage" />
                            </th>
                            <th class="px-4 py-4">Title</th>
                            <!-- The code and the type in one column: the
                                 code names the document and the type says
                                 what kind it is, which is one answer read
                                 together, and two columns of short strings
                                 spent the register's width saying it twice
                                 over. Centred, because a chip and a label of
                                 two different lengths read as a stack rather
                                 than as a ragged edge. -->
                            <th class="w-[15rem] px-4 py-4 text-center">Tracking code</th>
                            <!-- One column, because the two facts are one
                                 answer: a date on its own says when but not by
                                 whom, and that was the question the removed
                                 Uploader column was answering badly in a
                                 column of its own. -->
                            <th class="w-[15rem] px-4 py-4">Uploaded by</th>
                            <th class="w-[6rem] px-4 py-4 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <!-- The row is the open affordance; the eye in Actions
                             stays, because a row that only opens on click is a
                             target nothing announces. -->
                        <tr
                            v-for="document in documents.data"
                            :key="document.id"
                            class="group/level border-b border-b-slate-100 border-l-[3px]"
                            :class="[accent(document.visibility), viewingDeleted ? 'opacity-70' : 'cursor-pointer']"
                            @click="openRow($event, document)">
                            <!-- @click.stop: the row itself opens the
                                 document, and a checkbox that also opened it
                                 would make choosing a batch impossible. -->
                            <td v-if="selecting" class="px-4 py-4" @click.stop>
                                <input type="checkbox" class="h-4 w-4 rounded border-slate-300" :checked="isSelected(document)" :aria-label="'Select ' + document.title" @change="toggleRow(document)" />
                            </td>
                            <td class="px-4 py-4">
                                <!--
                                    Capped and ellipsised, not wrapped.

                                    A title is free text and the office files
                                    paragraphs: the table's cells do not wrap,
                                    so one long title stretched this column
                                    until the tracking code, the type and the
                                    actions were pushed off the right of the
                                    screen — on every row of the register, for
                                    the sake of one of them. The cap is a
                                    maximum rather than a width, so short
                                    titles still sit in a narrow column, and
                                    the full string is a tooltip and the first
                                    thing on the document's own page. 300px is
                                    the same cap the dashboard's lists use, so
                                    a title reads the same length wherever it
                                    appears in a list.
                                -->
                                <!--
                                    The level leads the title, as a mark and
                                    not a word. It is the same fact on every
                                    row, so down a column it is the colour and
                                    the symbol doing the reading long before
                                    the word is — and the word cost a second
                                    line under every title to say one thing.
                                    In front of the title rather than after
                                    it, because it qualifies what follows and
                                    the titles then start on one edge, which
                                    is what makes the column scannable.
                                -->
                                <!-- Centred against the pair, not against the
                                     title: the circle marks the whole entry,
                                     and sitting it on the first line made it
                                     read as a mark on the title with the code
                                     and the type hanging below it. -->
                                <div class="flex items-center gap-3">
                                    <VisibilityBadge :visibility="document.visibility" icon-only reveal-on-hover />
                                    <div class="min-w-0">
                                        <span class="block max-w-full truncate font-medium text-slate-800" :title="document.title">{{ document.title }}</span>
                                        <!--
                                            What the document has accumulated,
                                            under its own title: the version
                                            the file is on, what has been said
                                            about it, who it is addressed to,
                                            how often it has been opened, and
                                            how long its trail is. The code and the type have
                                            columns of their own, so repeating
                                            them here would be the same fact
                                            twice on one row.

                                            Marks and not words, for the
                                            reason the Actions column is: the
                                            three repeat on every row, so a
                                            sentence per row is read once and
                                            then skipped. Each carries the
                                            sentence as a tooltip and as its
                                            accessible name.

                                            The comments and the trail are
                                            always stated, zero included: they
                                            are the same two facts about every
                                            document, so a missing chip reads
                                            as a row that was not measured
                                            rather than as a nought, and the
                                            three numbers only line up down
                                            the column if they are always
                                            there. The version is the
                                            exception and is shown only once
                                            there is more than one, because
                                            "v1" is not a history — it is what
                                            every file is.
                                        -->
                                        <!-- Capped at the title's own width.
                                             The strip is the only thing in
                                             this cell with no bound on it, so
                                             a wide chip pushed it past the
                                             cell edge and under the tracking
                                             code's background — the cell
                                             clips nothing, and the next
                                             column simply paints over it. -->
                                        <span class="mt-1 flex max-w-full flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                                            <!-- What the file actually is,
                                                 leading the strip so it lines
                                                 up down the column. A document
                                                 whose file has been purged has
                                                 none, and the strip simply
                                                 starts at the next chip. -->
                                            <FileTypeBadge
                                                v-if="document.file"
                                                :extension="document.file.extension"
                                                :mime-type="document.file.mime_type"
                                                :version="document.file.version" />
                                            <span
                                                v-if="(document.file?.version ?? 1) > 1"
                                                class="inline-flex items-center gap-1"
                                                :title="'Version ' + document.file.version + ' — this file has been replaced'">
                                                <i class="fa-solid fa-code-branch" aria-hidden="true"></i>
                                                <span>v{{ document.file.version }}</span>
                                            </span>
                                            <span
                                                class="inline-flex items-center gap-1"
                                                :title="(document.comments_count ?? 0) + ' comment' + ((document.comments_count ?? 0) === 1 ? '' : 's')">
                                                <i class="fa-solid fa-comment" aria-hidden="true"></i>
                                                <span>{{ document.comments_count ?? 0 }}</span>
                                            </span>
                                            <span
                                                class="inline-flex items-center gap-1"
                                                :title="(document.recipients_count ?? 0) + ' person' + ((document.recipients_count ?? 0) === 1 ? '' : 's') + ' tagged on this document'">
                                                <i class="fa-solid fa-user-group" aria-hidden="true"></i>
                                                <span>{{ document.recipients_count ?? 0 }}</span>
                                            </span>
                                            <span
                                                class="inline-flex items-center gap-1"
                                                :title="'Opened ' + (document.views_count ?? 0) + ' time' + ((document.views_count ?? 0) === 1 ? '' : 's')">
                                                <i class="fa-solid fa-eye" aria-hidden="true"></i>
                                                <span>{{ document.views_count ?? 0 }}</span>
                                            </span>
                                            <span
                                                class="inline-flex items-center gap-1"
                                                :title="(document.logs_count ?? 0) + ' entr' + ((document.logs_count ?? 0) === 1 ? 'y' : 'ies') + ' on the audit trail'">
                                                <i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>
                                                <span>{{ document.logs_count ?? 0 }}</span>
                                            </span>
                                        </span>
                                    </div>
                                </div>
                                <div
                                    v-if="(viewingDeleted && document.deleted_at) || (filters.tab === 'all' && document.shared_with_me)"
                                    class="mt-2 flex flex-wrap items-center gap-1.5 pl-10">
                                    <!-- When it was withdrawn, on the tab where
                                         that is the only thing distinguishing
                                         one row from another. The level stays
                                         beside it: a restored document comes
                                         back at the level it left. -->
                                    <span v-if="viewingDeleted && document.deleted_at" class="rounded-full bg-slate-100 px-2 py-1 text-[11px] font-bold uppercase tracking-wide text-slate-500">
                                        Withdrawn {{ formatTimestamp(document.deleted_at) }}
                                    </span>
                                    <!--
                                        Beside the level, not instead of it:
                                        they answer different questions. The
                                        level is what the document is; this is
                                        what it is to *you*.

                                        Only on All, where it tells you
                                        something — on the other two tabs the
                                        tab has already said it, and a badge on
                                        every row is noise. The server only
                                        computes it there for the same reason.
                                    -->
                                    <!-- The symbol alone, for the reason the
                                         level beside it is a symbol: two
                                         labelled pills on one line read as
                                         two classifications. The
                                         sentence is still there for a
                                         pointer and for a screen reader,
                                         which is the only form in which most
                                         people will meet it. -->
                                    <!-- The 1.75rem square is not a round
                                         number picked by eye: it is exactly
                                         the height Badge resolves to (py-1
                                         over leading-5), so the circle and
                                         the pill beside it sit on one line
                                         with matching caps rather than one
                                         riding a pixel high. Dropping the
                                         line-height is what centres the
                                         glyph — a font's line box is taller
                                         than the mark inside it, so without
                                         that the icon sits low in a box that
                                         looks correct.

                                         Padding rather than a fixed width:
                                         equal padding on both sides is what
                                         *keeps* the mark centred, where a
                                         square and a glyph of some other
                                         width leaves the gaps uneven and no
                                         single number fixes it for every
                                         icon. -->
                                    <span
                                        v-if="filters.tab === 'all' && document.shared_with_me"
                                        class="inline-flex h-7 shrink-0 items-center justify-center rounded-lg bg-sky-100 px-2.5 text-[13px] leading-none text-[#07559e]"
                                        title="Shared with you — you were tagged as a recipient of this document">
                                        <i class="fa-solid fa-user-check" aria-hidden="true"></i>
                                        <span class="sr-only">Shared with you</span>
                                    </span>
                                </div>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <!-- The code as a chip and not as running
                                     text: it is an identifier somebody reads
                                     character by character and quotes back,
                                     so it is set apart from the prose around
                                     it the way the application sets apart
                                     everything else it issued. The type is
                                     the label under it, in the register's own
                                     small-caps. -->
                                <span
                                    class="inline-block max-w-full truncate rounded-md border border-slate-200 bg-slate-50 px-2 py-1 font-mono text-[11px] font-semibold tracking-tight text-slate-700"
                                    :title="document.code">{{ document.code }}</span>
                                <span
                                    class="mt-1 block truncate text-[11px] font-bold uppercase tracking-wide text-slate-500"
                                    :title="document.type">{{ document.type }}</span>
                            </td>
                            <td class="px-4 py-4">
                                <!--
                                    The face comes from the live account and the
                                    name from the row's own snapshot, which is
                                    the same split the audit trail makes: a
                                    document filed by an account since closed
                                    still says who filed it, and avatar.js
                                    derives a stable face from that name alone
                                    when there is no account left to read.
                                -->
                                <div class="flex items-center gap-3">
                                    <UserAvatar :name="document.uploader_name" :image="document.uploader?.profile_image" :seed="document.uploader?.avatar_seed" />
                                    <div class="min-w-0">
                                        <!-- The name is the row's own snapshot, so a
                                             document filed by a closed account keeps
                                             saying who filed it; the "you" marker
                                             beside it is matched on the live
                                             account's id, which is the only thing
                                             that means the same in both. -->
                                        <!-- Marked only on All. On "Uploaded by
                                             me" and on Deleted every row is
                                             yours, so the tab has already said
                                             it and a marker on each row is
                                             noise. -->
                                        <PersonName
                                            :id="document.uploader?.id"
                                            :closed="Boolean(document.uploader?.deleted_at)"
                                            :name="document.uploader_name"
                                            :mark="filters.tab === 'all'"
                                            class="block text-sm font-semibold text-slate-800" />
                                        <span class="mt-0.5 block whitespace-nowrap text-xs text-slate-500">{{ formatTimestamp(document.created_at) }}</span>
                                    </div>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-4 text-right">
                                <RowActions
                                    :label="'Actions for ' + document.title"
                                    :actions="rowActions(document)"
                                    @select="act(document, $event)" />
                            </td>
                        </tr>
                        <tr v-if="documents.data.length === 0">
                            <td :colspan="selecting ? 5 : 4" class="px-4 py-12 text-center text-slate-500">
                                <span v-if="filters.tab === 'shared'">Nothing has been shared with you yet.</span>
                                <span v-else-if="filters.tab === 'deleted'">Nothing withdrawn. Documents you delete wait here until you restore them.</span>
                                <span v-else-if="filters.tab === 'mine'">You have not uploaded any documents yet.</span>
                                <span v-else>No documents match the selected filters.</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <Pagination :pagination="documents" @page="page" />
        </Card>

        <!--
            Tracking, through the same card the /documents/track page renders.

            It used to be its own two-method chooser here and a single text
            input there — two designs for one question, which meant the third
            method (uploading a picture of a label) would have had to be built
            twice and the office would meet whichever they happened to open.
            QrScanner is mounted only while a scanning method is chosen, so the
            camera is opened on request and released when the modal closes.
        -->
        <ConfirmActionModal
            :open="tracking"
            title="Track a document"
            :cancel-label="null"
            confirm-label="Close"
            icon="fa-solid fa-magnifying-glass-location"
            wide
            @close="closeTracking"
            @confirm="closeTracking">
            <div class="text-left">
                <TrackDocumentCard v-if="tracking" :heading="false" @found="closeTracking" />
            </div>
        </ConfirmActionModal>

        <!--
            Everything the table no longer shows.

            A register row identifies a document; this says where it came from.
            Origin is the uploader's office **as it stands now** — unlike a
            trail entry, which snapshots it — because this is a live record,
            not a fact about a moment.
        -->
        <!--
            The QR label, as a dialog on the row.

            What the symbol encodes is the server's answer, not this page's:
            the uploader is shown the share link's label — which is what makes
            it a credential and why Download is offered only to them — and
            everybody else a symbol for the tracking URL, which opens nothing
            without an account.
        -->
        <ConfirmActionModal
            :open="Boolean(label)"
            :title="label ? 'QR label · ' + label.code : 'QR label'"
            :message="label && label.can_download
                ? 'Print this and stick it on the physical folder. Scanning it opens this document through its share link.'
                : 'Scanning this opens the document for anyone signed in who may read it.'"
            :cancel-label="label && label.can_download ? 'Close' : null"
            :confirm-label="label && label.can_download ? 'Download PNG' : 'Close'"
            icon="fa-solid fa-qrcode"
            @close="label = null"
            @confirm="downloadLabel">
            <div v-if="label" class="text-center">
                <div v-if="labelLoading" class="py-10 text-sm text-slate-500">
                    <i class="fa-solid fa-circle-notch fa-spin mr-2" aria-hidden="true"></i>Drawing the label…
                </div>
                <template v-else>
                    <div class="mx-auto w-fit rounded-2xl border border-slate-200 bg-[#ffffff] p-4 [&>svg]:h-56 [&>svg]:w-56" v-html="label.svg"></div>
                    <p class="mt-4 font-mono text-sm font-bold text-slate-800">{{ label.code }}</p>
                    <!-- Spelled out rather than implied: somebody about to
                         print this onto a folder in a corridor should be able
                         to read what they are putting there. -->
                    <p class="mx-auto mt-3 max-w-md break-all rounded-xl bg-slate-50 px-3 py-2 font-mono text-[11px] text-slate-500">{{ label.target }}</p>
                </template>
            </div>
        </ConfirmActionModal>

        <ConfirmActionModal
            :open="Boolean(inspecting)"
            :title="inspecting ? inspecting.title : 'Document'"
            :cancel-label="null"
            confirm-label="Close"
            icon="fa-solid fa-file-lines"
            wide
            @close="inspecting = null"
            @confirm="inspecting = null">
            <div v-if="inspecting" class="text-left">
                <div class="flex flex-wrap items-center gap-3 rounded-xl bg-slate-50 px-4 py-3">
                    <span class="font-mono text-sm font-bold text-slate-800">{{ inspecting.code }}</span>
                    <VisibilityBadge :visibility="inspecting.visibility" />
                </div>

                <dl class="mt-5 grid gap-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Type</dt>
                        <dd class="mt-1 text-sm font-semibold text-slate-800">{{ inspecting.type || '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Uploaded</dt>
                        <dd class="mt-1 text-sm font-semibold text-slate-800">{{ formatTimestamp(inspecting.created_at) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Uploaded by</dt>
                        <dd class="mt-1 text-sm font-semibold text-slate-800">
                            <PersonName :id="inspecting.uploader?.id" :name="inspecting.uploader?.name ?? inspecting.uploader_name" :closed="Boolean(inspecting.uploader?.deleted_at)" />
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Origin</dt>
                        <dd class="mt-1 text-sm font-semibold text-slate-800">
                            {{ inspecting.uploader?.division?.name ?? '—' }}<span v-if="inspecting.uploader?.section?.name"> · {{ inspecting.uploader.section.name }}</span>
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">File</dt>
                        <dd class="mt-1 truncate text-sm font-semibold text-slate-800">{{ inspecting.file_name || '—' }}</dd>
                    </div>
                </dl>

                <div class="mt-6 flex flex-wrap gap-3">
                    <Link :href="'/documents/view/' + inspecting.code" class="inline-flex items-center gap-2 rounded-lg bg-[#00aeef] px-4 py-2.5 text-sm font-bold text-white transition hover:bg-[#009bd8]">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>Open document
                    </Link>
                </div>
            </div>
        </ConfirmActionModal>

        <!--
            What deleting actually does, now that it can be undone.

            This said "cannot be undone", which was true of the screens and
            false of the data: the row is soft-deleted and always was. Saying
            so is not a softening — a reader who believes a withdrawal is
            irreversible either hesitates over a reversible act, or discovers
            later that the thing they were told was gone is not, which is
            worse for a register than either.
        -->
        <ConfirmActionModal
            :open="deleting !== null"
            :processing="processing"
            title="Withdraw this document?"
            :message="(deleting?.title ?? 'This document') + ' comes off the register and stops opening for everybody it is shared with. Its file goes to the trash with it, its trail stays on record, and restoring it from the Deleted tab brings both back.'"
            confirm-label="Withdraw"
            :confirm-disabled="!deleteCodeValid"
            tone="danger"
            icon="fa-solid fa-trash"
            @close="deleting = null"
            @confirm="confirmDelete">
            <ConfirmationCodeField
                v-model="deleteCode"
                :active="deleting !== null"
                purpose="withdraw"
                :error="deleteError"
                @update:valid="deleteCodeValid = $event" />
        </ConfirmActionModal>

        <!--
            The batch withdrawal, confirmed exactly as the single one is.

            One code for the act rather than one per document: the code is
            the reader's deliberate "yes, this", and twenty dialogs is the
            work this removes. The sentence states the count, because the
            people a withdrawal reaches are not on screen and the number of
            them is the thing being decided.
        -->
        <ConfirmActionModal
            :open="bulkWithdrawing"
            :processing="processing"
            :title="'Withdraw ' + selected.length + ' document' + (selected.length === 1 ? '' : 's') + '?'"
            message="Each one comes off the register and stops opening for everybody it is shared with. Their files go to the trash with them, their trails stay on record, and the Deleted tab brings both back. Anything in the batch that is not yours is left alone."
            confirm-label="Withdraw them"
            :confirm-disabled="!bulkCodeValid"
            tone="danger"
            icon="fa-solid fa-trash"
            @close="bulkWithdrawing = false"
            @confirm="confirmBulkWithdraw">
            <ConfirmationCodeField
                v-model="bulkCode"
                :active="bulkWithdrawing"
                purpose="withdraw"
                :error="bulkError"
                @update:valid="bulkCodeValid = $event" />
        </ConfirmActionModal>

        <!--
            Confirmed like the delete it reverses, and for the same reason:
            the people it affects are not on screen. A restored document is
            readable again by everybody tagged on it, under the tracking code
            already printed on paper.
        -->
        <!--
            Erasing a withdrawn document, confirmed against the server.

            It is the same ConfirmDeleteModal the file trash uses, so
            the one act that cannot be undone looks and behaves identically
            wherever it is reached: the code is minted by the server, held in
            the session and spent on use, and the button stays disabled until
            it is typed back.
        -->
        <ConfirmDeleteModal
            :open="purging !== null"
            purpose="purge"
            trashed
            :items="purging ? [{ kind: 'document', public_id: purging.code, name: purging.title }] : []"
            :processing="processing"
            :error="purgeError"
            @close="purging = null"
            @confirm="confirmPurge" />

        <ConfirmActionModal
            :open="restoring !== null"
            :processing="processing"
            title="Restore this document?"
            :message="(restoring?.title ?? 'This document') + ' goes back on the register under ' + (restoring?.code ?? 'its tracking code') + ', and opens again for everybody it is shared with.'"
            confirm-label="Restore"
            icon="fa-solid fa-rotate-left"
            @close="restoring = null"
            @confirm="confirmRestore" />

        <DocumentFilterModal
            :open="filtering"
            :filters="filters"
            :types="types"
            :groups="groups"
            :categories="categories"
            @close="filtering = false"
            @apply="applyFilters" />
    </AdminShell>
`,
});
