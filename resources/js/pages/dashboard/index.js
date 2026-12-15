import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineComponent, ref } from 'vue';
import AdminShell from '../../components/AdminShell';
import Card from '../../components/Card';
import CountUp from '../../components/CountUp';
import FileTypeBadge from '../../components/FileTypeBadge';
import StorageDonut from '../../components/StorageDonut';
import UserAvatar from '../../components/UserAvatar';
import VisibilityBadge from '../../components/VisibilityBadge';
import { readableSize } from '../../utils/file-rows';
import { formatTimestamp } from '../../utils/format-date';

/**
 * The old dashboard was seven Bootstrap tab panes in one Blade file, three of
 * which were whole unpaginated tables (including every document in the
 * system). Those are their own screens now; what is left here is the summary
 * and the quick actions.
 */
export default defineComponent({
    name: 'Dashboard',
    components: { AdminShell, Card, CountUp, FileTypeBadge, Head, Link, StorageDonut, UserAvatar, VisibilityBadge },
    props: {
        stats: { type: Object, required: true },
        /*
         * Which of this page's doors this account may walk through, computed
         * on the server. Nothing here is a figure being withheld — every
         * number on this page is the viewer's own — so these only decide
         * whether a tile or a button is offered at all. A control over a route
         * that answers 403 is the sidebar's rule read backwards: it reads as
         * capability that is not there.
         */
        can: {
            type: Object,
            default: () => ({ readDocuments: true, fileDocument: true, readFiles: true }),
        },
        classification: { type: Array, default: () => [] },
        activity: { type: Object, default: () => ({ days: [], total: 0, peak: 1 }) },
        types: { type: Array, default: () => [] },
        kinds: { type: Array, default: () => [] },
        readers: { type: Array, default: () => [] },
        busiest: { type: Array, default: () => [] },
        requests: { type: Object, default: () => ({ pending: 0, granted: 0, denied: 0 }) },
        awaiting: { type: Array, default: () => [] },
        /** Null for a reader who does not hold `documents-all.read`. */
        office: { type: Object, default: null },
        recentUploads: { type: Array, default: () => [] },
        recentReceived: { type: Array, default: () => [] },
        recentActivity: { type: Array, default: () => [] },
    },
    setup(props) {
        const code = ref('');
        const track = () => {
            if (code.value.trim() === '') return;
            router.get('/documents/track', { code: code.value.trim() });
        };

        /*
         * Each tile is a figure somebody can act on, and the ones that are a
         * queue carry a link to the screen that empties it — a count of work
         * waiting with no way through to it is a reminder rather than an
         * instrument. `tone` is written out in full on every entry because
         * Tailwind reads this file as text: a class assembled from a variable
         * is never generated.
         */
        const tiles = computed(() => [
            {
                key: 'uploaded',
                label: 'Documents filed',
                value: props.stats.uploaded,
                note: 'By you, all time',
                icon: 'fa-solid fa-cloud-arrow-up',
                tone: 'bg-sky-100 text-[#07559e]',
                href: props.can.readDocuments ? '/documents?tab=mine' : null,
            },
            {
                key: 'tagged',
                label: 'Shared with you',
                value: props.stats.tagged,
                note: props.stats.received + ' acknowledged',
                icon: 'fa-solid fa-inbox',
                tone: 'bg-emerald-100 text-emerald-700',
                href: props.can.readDocuments ? '/documents?tab=shared' : null,
            },
            {
                key: 'storage',
                label: 'Storage used',
                text: readableSize(props.stats.storage_bytes),
                /*
                 * The figure is live storage, because `File` is soft-deleted
                 * and the sum reads through that scope. A trashed file is
                 * still on disk until files:purge unlinks it, so where there
                 * is any, the note says so — otherwise this tile and the trash
                 * tile beside it are two measurements of different things with
                 * nothing on screen saying which.
                 */
                note: props.stats.files
                    + (props.stats.files === 1 ? ' file' : ' files')
                    + (props.stats.trashed_bytes > 0
                        ? ' · ' + readableSize(props.stats.trashed_bytes) + ' in trash'
                        : ''),
                icon: 'fa-solid fa-hard-drive',
                tone: 'bg-violet-100 text-violet-700',
                href: props.can.readFiles ? '/files' : null,
            },
            {
                key: 'pending',
                label: 'Awaiting your answer',
                value: props.stats.pending_requests,
                note: 'Access requests',
                icon: 'fa-solid fa-hand',
                tone: 'bg-amber-100 text-amber-700',
                href: props.can.readDocuments ? '/documents?requests=incoming' : null,
            },
            {
                key: 'links',
                label: 'Live share links',
                value: props.stats.links,
                note: props.stats.downloads + (props.stats.downloads === 1 ? ' copy taken' : ' copies taken'),
                icon: 'fa-solid fa-link',
                tone: 'bg-indigo-100 text-indigo-700',
            },
            {
                key: 'trashed',
                label: 'In your trash',
                value: props.stats.trashed,
                note: 'Files, folders, withdrawals',
                icon: 'fa-solid fa-trash-can',
                tone: 'bg-rose-100 text-rose-700',
                href: props.can.readFiles ? '/files/trash' : null,
            },
        ]);

        // The classification bars are drawn against the largest level rather
        // than against the total: three bars summing to one width answer "what
        // share of my filing is confidential", and the question the card is
        // headed with is "how much of each", which a proportion of the peak
        // reads far better at small counts.
        const levelPeak = computed(
            () => Math.max(1, ...props.classification.map((one) => one.total)),
        );

        const LEVEL_TONES = {
            public: { bar: 'bg-emerald-500', icon: 'fa-solid fa-globe', text: 'text-emerald-700' },
            private: { bar: 'bg-amber-500', icon: 'fa-solid fa-user-lock', text: 'text-amber-700' },
            confidential: { bar: 'bg-rose-500', icon: 'fa-solid fa-shield-halved', text: 'text-rose-700' },
        };
        const FALLBACK_TONE = { bar: 'bg-slate-400', icon: 'fa-solid fa-file', text: 'text-slate-600' };

        const levels = computed(() => props.classification.map((one) => ({
            ...one,
            ...(LEVEL_TONES[one.level] ?? FALLBACK_TONE),
            width: Math.round((one.total / levelPeak.value) * 100),
        })));

        const filed = computed(
            () => props.classification.reduce((total, one) => total + one.total, 0),
        );

        // Same reasoning one card over: a day is drawn against the busiest day
        // of the fortnight, and a day with nothing on it keeps its column so
        // the gap is visible. The floor of 4% is there because a bar of one
        // pixel reads as the empty day beside it.
        const bars = computed(() => props.activity.days.map((day) => ({
            ...day,
            height: day.total === 0 ? 0 : Math.max(4, Math.round((day.total / props.activity.peak) * 100)),
        })));

        const typePeak = computed(() => Math.max(1, ...props.types.map((one) => one.total)));
        const typeRows = computed(() => props.types.map((one) => ({
            ...one,
            width: Math.round((one.total / typePeak.value) * 100),
        })));

        // Same drawing rule as the two cards above: a share of the largest
        // row, because a kind that is 2% of the total is a sliver nobody can
        // compare and the question is which kinds there are more of.
        const kindRows = computed(() => props.kinds.map((one) => ({
            ...one,
            size: readableSize(one.bytes),
        })));

        const busiestPeak = computed(() => Math.max(1, ...props.busiest.map((one) => one.opens)));
        const busiestRows = computed(() => props.busiest.map((one) => ({
            ...one,
            width: Math.max(4, Math.round((one.opens / busiestPeak.value) * 100)),
        })));

        // Pending leads, because it is the only one of the three that is
        // work. The other two are there because a count of what is waiting
        // says nothing about whether anybody has been answering.
        const requestRows = computed(() => [
            { key: 'pending', label: 'Waiting', value: props.requests.pending, tone: 'text-amber-700', dot: 'bg-amber-500' },
            { key: 'granted', label: 'Granted', value: props.requests.granted, tone: 'text-emerald-700', dot: 'bg-emerald-500' },
            { key: 'denied', label: 'Declined', value: props.requests.denied, tone: 'text-rose-700', dot: 'bg-rose-500' },
        ]);

        const readerPeak = computed(() => Math.max(1, ...props.readers.map((one) => one.opens)));
        const readerRows = computed(() => props.readers.map((one) => ({
            ...one,
            width: Math.max(4, Math.round((one.opens / readerPeak.value) * 100)),
        })));

        const officeTiles = computed(() => (props.office === null ? [] : [
            { key: 'documents', label: 'Documents filed', text: String(props.office.documents), note: props.office.documents_this_month + ' this month', icon: 'fa-solid fa-folder-open', tone: 'bg-sky-100 text-[#07559e]' },
            { key: 'people', label: 'Accounts', text: String(props.office.people), note: 'Including closed', icon: 'fa-solid fa-users', tone: 'bg-emerald-100 text-emerald-700' },
            { key: 'files', label: 'Files stored', text: String(props.office.files), note: 'Across every account', icon: 'fa-solid fa-copy', tone: 'bg-indigo-100 text-indigo-700' },
            { key: 'bytes', label: 'Total storage', text: readableSize(props.office.storage_bytes), note: 'On disk', icon: 'fa-solid fa-server', tone: 'bg-violet-100 text-violet-700' },
        ]));

        return { bars, busiestRows, can: props.can, code, filed, formatTimestamp, kindRows, levels, officeTiles, readableSize, readerRows, requestRows, tiles, track, typeRows };
    },
    template: `
    <Head title="Dashboard" />
    <AdminShell active="dashboard" title="Dashboard">
        <div class="space-y-5">
            <!-- Quick actions -->
            <div data-tour="dashboard-actions" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <Link v-if="can.fileDocument" href="/documents/upload" class="group flex items-center gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md sm:gap-4 sm:p-5">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-sky-100 text-lg text-[#07559e]"><i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-bold uppercase tracking-wide text-slate-800">Upload a document</span>
                        <span class="block text-xs text-slate-500">Get a tracking code and a QR Tracker.</span>
                    </span>
                    <i class="fa-solid fa-arrow-right text-slate-300 transition group-hover:translate-x-1 group-hover:text-[#00aeef]" aria-hidden="true"></i>
                </Link>
                <!-- The lookup, opened on the camera. There is no separate scan page:
                     one screen asks "which of three ways do you have to name this
                     document", and a route for the middle one was that list at a
                     second address. -->
                <Link href="/documents/track?method=scan" class="group flex items-center gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md sm:gap-4 sm:p-5">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-sky-100 text-lg text-[#07559e]"><i class="fa-solid fa-qrcode" aria-hidden="true"></i></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-bold uppercase tracking-wide text-slate-800">Scan a QR code</span>
                        <span class="block text-xs text-slate-500">Open a document from its printed label.</span>
                    </span>
                    <i class="fa-solid fa-arrow-right text-slate-300 transition group-hover:translate-x-1 group-hover:text-[#00aeef]" aria-hidden="true"></i>
                </Link>
                <form class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" @submit.prevent="track">
                    <label class="block text-xs font-bold uppercase tracking-wide text-slate-500">Track by code</label>
                    <div class="mt-2 flex gap-2">
                        <input v-model="code" placeholder="e.g. MEMO-20260101-0001" class="h-[42px] min-w-0 flex-1 rounded-lg border border-slate-300 px-3 text-sm outline-none focus:border-[#00aeef] focus:ring-4 focus:ring-sky-100" />
                        <button type="submit" class="inline-flex h-[42px] shrink-0 items-center gap-2 rounded-lg bg-[#00aeef] px-4 text-sm font-bold text-white transition hover:bg-[#009bd8]"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></button>
                    </div>
                </form>
            </div>

            <!-- The institute's totals, for a reader whose role already
                 opens the register's All tab. Counts and nothing else: "how
                 much is there" is what that grant implies, where a list of
                 titles here would be an unpaginated second copy of a screen
                 that exists. The server sends null to everybody else, so
                 this is a gate and not a hidden element. -->
            <div v-if="office" data-tour="dashboard-office" class="grid divide-y divide-slate-100 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm sm:grid-cols-2 sm:divide-x xl:grid-cols-4">
                <div v-for="tile in officeTiles" :key="tile.key" class="flex items-center gap-4 p-5">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-lg" :class="tile.tone"><i :class="tile.icon" aria-hidden="true"></i></span>
                    <span class="min-w-0">
                        <span class="block text-2xl font-bold tabular-nums text-slate-900">{{ tile.text }}</span>
                        <span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">{{ tile.label }}</span>
                        <span class="mt-0.5 block truncate text-xs text-slate-400">{{ tile.note }}</span>
                    </span>
                </div>
            </div>

            <!-- KPI strip. A tile with a destination is a card you can walk
                 through; the stretched link covers the tile rather than
                 wrapping it, so the figure is still selectable text. -->
            <!-- The rules between the tiles are the grid's own 1px gap
                 showing through a coloured background, not divide-x/divide-y.
                 Those draw a border on every child but the first in DOM order,
                 which in a two-column grid is a border on the item that starts
                 each row — a stray vertical line down the card's left edge at
                 exactly the widths where the strip stops being one column. -->
            <div data-tour="dashboard-tiles" class="grid gap-px overflow-hidden rounded-2xl border border-slate-200 bg-slate-100 shadow-sm sm:grid-cols-2 xl:grid-cols-3">
                <div v-for="tile in tiles" :key="tile.key" class="relative flex items-center gap-3 bg-white p-4 transition sm:gap-4 sm:p-5" :class="tile.href ? 'hover:bg-sky-50/50' : ''">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-lg" :class="tile.tone"><i :class="tile.icon" aria-hidden="true"></i></span>
                    <span class="min-w-0">
                        <span class="block text-2xl font-bold tabular-nums text-slate-900">
                            <CountUp v-if="tile.text === undefined" :value="tile.value" />
                            <template v-else>{{ tile.text }}</template>
                        </span>
                        <span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">{{ tile.label }}</span>
                        <span v-if="tile.note" class="mt-0.5 block truncate text-xs text-slate-400">{{ tile.note }}</span>
                    </span>
                    <Link v-if="tile.href" :href="tile.href" class="absolute inset-0" :aria-label="tile.label"></Link>
                    <i v-if="tile.href" class="fa-solid fa-arrow-right ml-auto text-slate-300" aria-hidden="true"></i>
                </div>
            </div>

            <div class="grid gap-5 xl:grid-cols-3">
                <!-- Classification. This is the figure the old four tiles could
                     not state: they counted public and private and left
                     confidential uncounted anywhere on the screen, which is
                     the one level somebody actually needs to be sure about. -->
                <Card data-tour="dashboard-classification">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Who can read them</p>
                        <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Classification</h2>
                    </div>
                    <ul class="mt-6 space-y-4">
                        <li v-for="level in levels" :key="level.level">
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="inline-flex min-w-0 items-center gap-2 font-semibold" :class="level.text">
                                    <i :class="level.icon" aria-hidden="true"></i>
                                    <span class="truncate">{{ level.label }}</span>
                                </span>
                                <span class="shrink-0 font-bold tabular-nums text-slate-900">{{ level.total }}</span>
                            </div>
                            <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100">
                                <div class="h-full rounded-full transition-all duration-500" :class="level.bar" :style="{ width: level.width + '%' }"></div>
                            </div>
                        </li>
                    </ul>
                    <p class="mt-6 text-xs text-slate-500">{{ filed }} document{{ filed === 1 ? '' : 's' }} filed by you. Bars are drawn against the busiest level, not the total.</p>
                </Card>

                <!-- Activity. A day with nothing on it keeps its column, so a
                     quiet week reads as a quiet week rather than being closed
                     up into the days either side of it. -->
                <Card data-tour="dashboard-activity" class="xl:col-span-2">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Last fortnight</p>
                            <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Your activity</h2>
                        </div>
                        <span class="text-sm font-bold tabular-nums text-slate-500">{{ activity.total }} entr{{ activity.total === 1 ? 'y' : 'ies' }}</span>
                    </div>
                    <div class="mt-6 flex h-32 items-end gap-1.5">
                        <div v-for="day in bars" :key="day.date" class="group/bar flex h-full flex-1 flex-col justify-end" :title="day.label + ' — ' + day.total + ' entr' + (day.total === 1 ? 'y' : 'ies')">
                            <div v-if="day.height > 0" class="rounded-t bg-[#00aeef] transition-all duration-500 group-hover/bar:bg-[#07559e]" :style="{ height: day.height + '%' }"></div>
                            <div v-else class="h-1 rounded-t bg-slate-100"></div>
                        </div>
                    </div>
                    <div class="mt-2 flex justify-between text-xs text-slate-400">
                        <span>{{ bars[0]?.label }}</span>
                        <span>{{ bars[bars.length - 1]?.label }}</span>
                    </div>
                    <p v-if="activity.total === 0" class="mt-4 text-sm text-slate-500">Nothing recorded in the last fortnight.</p>
                </Card>
            </div>

            <div class="grid gap-5 xl:grid-cols-3">
                <!-- What the storage figure is actually made of. A kind with
                     nothing in it is dropped, unlike the classification bars
                     above: there the empty row is the information, because
                     the reader is being told what the levels are; here it
                     would be eight lines of nought in a card about what
                     somebody has. -->
                <Card data-tour="dashboard-storage">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Your storage</p>
                        <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">What it holds</h2>
                    </div>
                    <StorageDonut :kinds="kinds" />
                    <!-- The list is the legend, and it is the detail as well.
                         A swatch on every row is what keeps identity off
                         colour alone — a reader matching wedges to a legend
                         by hue is the failure a ring of six produces for a
                         colour-blind reader — and the ring folds three rare
                         kinds into one wedge where this does not, so the
                         figures live here. -->
                    <ul class="mt-4 space-y-4">
                        <li v-for="row in kindRows" :key="row.kind">
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="inline-flex min-w-0 items-center gap-2 font-semibold text-slate-700">
                                    <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ background: 'var(--chart-' + row.slot + ')' }" aria-hidden="true"></span>
                                    <i :class="row.icon" class="text-slate-400" aria-hidden="true"></i>
                                    <span class="truncate">{{ row.label }}</span>
                                    <span class="shrink-0 text-xs font-semibold text-slate-400">{{ row.files }}</span>
                                </span>
                                <span class="shrink-0 font-bold tabular-nums text-slate-900">{{ row.size }}</span>
                            </div>
                        </li>
                        <li v-if="kindRows.length === 0" class="py-10 text-center text-sm text-slate-500">You have nothing in storage yet.</li>
                    </ul>
                </Card>

                <!-- Readership. "Filed 40 documents" says nothing about
                     whether anybody opened them, and the trail already knows:
                     the name and the face are snapshots on the row, so this
                     still reads after an account is closed. The reader
                     themselves is excluded by the server — opening your own
                     document is not readership, and left in it is almost
                     always the top row. -->
                <Card data-tour="dashboard-readers">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Readership</p>
                        <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Who opens yours</h2>
                    </div>
                    <ul class="mt-6 space-y-4">
                        <li v-for="reader in readerRows" :key="reader.name" class="flex items-center gap-3">
                            <UserAvatar :name="reader.name" :image="reader.profile_image" :seed="reader.avatar_seed" />
                            <span class="min-w-0 flex-1">
                                <span class="flex items-center justify-between gap-3 text-sm">
                                    <span class="truncate font-semibold text-slate-700" :title="reader.name">{{ reader.name }}</span>
                                    <span class="shrink-0 font-bold tabular-nums text-slate-900">{{ reader.opens }}</span>
                                </span>
                                <span class="mt-1.5 block h-2 overflow-hidden rounded-full bg-slate-100">
                                    <span class="block h-full rounded-full bg-emerald-500 transition-all duration-500" :style="{ width: reader.width + '%' }"></span>
                                </span>
                            </span>
                        </li>
                        <li v-if="readerRows.length === 0" class="py-10 text-center text-sm text-slate-500">Nobody else has opened your documents yet.</li>
                    </ul>
                </Card>

                <!-- Tagged on you and not yet acknowledged. The one list here
                     that is a queue rather than a record: logging a receipt
                     is the thing only the person can assert, so nothing else
                     will ever clear these. -->
                <Card data-tour="dashboard-awaiting">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Waiting on you</p>
                            <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Not acknowledged</h2>
                        </div>
                    </div>
                    <ul class="mt-6 divide-y divide-slate-100">
                        <li v-for="document in awaiting" :key="document.id" class="py-3">
                            <Link :href="'/documents/view/' + document.code" class="flex items-center justify-between gap-3 transition hover:text-[#07559e]">
                                <span class="min-w-0">
                                    <span class="block truncate font-semibold text-slate-800" :title="document.title">{{ document.title }}</span>
                                    <span class="block truncate text-xs text-slate-500">from {{ document.user?.name ?? document.uploader_name ?? 'Unknown' }}</span>
                                </span>
                                <FileTypeBadge v-if="document.file" :extension="document.file.extension" :mime-type="document.file.mime_type" :version="document.file.version" />
                            </Link>
                        </li>
                        <li v-if="awaiting.length === 0" class="py-10 text-center text-sm text-slate-500">Nothing is waiting on you.</li>
                    </ul>
                </Card>
            </div>

            <div class="grid gap-5 xl:grid-cols-2">
                <Card>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Your uploads</p>
                            <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Recently uploaded</h2>
                        </div>
                        <Link v-if="can.readDocuments" href="/documents" class="text-sm font-bold text-[#07559e] hover:text-[#043d78]">View all</Link>
                    </div>
                    <ul class="mt-6 divide-y divide-slate-100">
                        <li v-for="document in recentUploads" :key="document.id" class="py-3">
                            <!-- The row does not wrap and the title is capped
                                 at 300px: a free-text title long enough to fill
                                 the card pushed the badge onto a line of its
                                 own, which reads as a second row. The whole
                                 string is a tooltip and the document's own
                                 page. -->
                            <Link :href="'/documents/view/' + document.code" class="group/level flex items-center justify-between gap-3 transition hover:text-[#07559e]">
                                <span class="min-w-0">
                                    <span class="block max-w-[300px] truncate font-semibold text-slate-800" :title="document.title">{{ document.title }}</span>
                                    <span class="block max-w-[300px] truncate text-xs text-slate-500">{{ document.code }} · {{ formatTimestamp(document.created_at) }}</span>
                                </span>
                                <!-- The mark alone, as on the register: the
                                     level repeats down a short list where the
                                     colour is what is being read, and the
                                     word costs the width the title needs. The
                                     row is the hover, so pointing anywhere
                                     along it slides the word out. -->
                                <span class="flex shrink-0 items-center gap-2">
                                    <!-- What somebody is about to open, which
                                         the title and the level between them
                                         do not say: a "Certificate" is as
                                         readily a spreadsheet as a PDF. -->
                                    <FileTypeBadge v-if="document.file" :extension="document.file.extension" :mime-type="document.file.mime_type" :version="document.file.version" />
                                    <VisibilityBadge :visibility="document.visibility" icon-only reveal-on-hover />
                                </span>
                            </Link>
                        </li>
                        <li v-if="recentUploads.length === 0" class="py-10 text-center text-sm text-slate-500">You have not uploaded anything yet.</li>
                    </ul>
                </Card>

                <Card>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Handled by you</p>
                            <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Recently received</h2>
                        </div>
                        <Link v-if="can.readDocuments" href="/documents?tab=shared" class="text-sm font-bold text-[#07559e] hover:text-[#043d78]">View all</Link>
                    </div>
                    <ul class="mt-6 divide-y divide-slate-100">
                        <li v-for="document in recentReceived" :key="document.id" class="py-3">
                            <Link :href="'/documents/view/' + document.code" class="group/level flex items-center justify-between gap-3 transition hover:text-[#07559e]">
                                <span class="min-w-0">
                                    <span class="block max-w-[300px] truncate font-semibold text-slate-800" :title="document.title">{{ document.title }}</span>
                                    <span class="block max-w-[300px] truncate text-xs text-slate-500">{{ document.code }} · from {{ document.user?.name ?? document.uploader_name ?? 'Unknown' }}</span>
                                </span>
                                <!-- The mark alone, as on the register: the
                                     level repeats down a short list where the
                                     colour is what is being read, and the
                                     word costs the width the title needs. The
                                     row is the hover, so pointing anywhere
                                     along it slides the word out. -->
                                <span class="flex shrink-0 items-center gap-2">
                                    <!-- What somebody is about to open, which
                                         the title and the level between them
                                         do not say: a "Certificate" is as
                                         readily a spreadsheet as a PDF. -->
                                    <FileTypeBadge v-if="document.file" :extension="document.file.extension" :mime-type="document.file.mime_type" :version="document.file.version" />
                                    <VisibilityBadge :visibility="document.visibility" icon-only reveal-on-hover />
                                </span>
                            </Link>
                        </li>
                        <li v-if="recentReceived.length === 0" class="py-10 text-center text-sm text-slate-500">Nothing has come your way yet.</li>
                    </ul>
                </Card>
            </div>

            <div class="grid gap-5 xl:grid-cols-3">
                <!-- What this person files most. The label is the snapshot
                     documents.type carries, so a type renamed or retired
                     since still reads. -->
                <Card data-tour="dashboard-types">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Your filing</p>
                        <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Most used types</h2>
                    </div>
                    <ul class="mt-6 space-y-4">
                        <li v-for="row in typeRows" :key="row.type">
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="min-w-0 truncate font-semibold text-slate-700" :title="row.type">{{ row.type }}</span>
                                <span class="shrink-0 font-bold tabular-nums text-slate-900">{{ row.total }}</span>
                            </div>
                            <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100">
                                <div class="h-full rounded-full bg-[#07559e] transition-all duration-500" :style="{ width: row.width + '%' }"></div>
                            </div>
                        </li>
                        <li v-if="typeRows.length === 0" class="py-10 text-center text-sm text-slate-500">You have not filed anything yet.</li>
                    </ul>
                </Card>

                <!-- The companion to "Who opens yours", and the other half
                     of the same complaint: a register tells you what you
                     filed and nothing about whether any of it was read. -->
                <Card data-tour="dashboard-busiest">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Readership</p>
                        <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Most opened</h2>
                    </div>
                    <ul class="mt-6 space-y-4">
                        <li v-for="row in busiestRows" :key="row.code">
                            <Link :href="'/documents/view/' + row.code" class="block transition hover:text-[#07559e]">
                                <span class="flex items-center justify-between gap-3 text-sm">
                                    <span class="truncate font-semibold text-slate-700" :title="row.title">{{ row.title }}</span>
                                    <span class="shrink-0 font-bold tabular-nums text-slate-900">{{ row.opens }}</span>
                                </span>
                                <span class="mt-2 block h-2 overflow-hidden rounded-full bg-slate-100">
                                    <span class="block h-full rounded-full bg-sky-500 transition-all duration-500" :style="{ width: row.width + '%' }"></span>
                                </span>
                            </Link>
                        </li>
                        <li v-if="busiestRows.length === 0" class="py-10 text-center text-sm text-slate-500">None of your documents has been opened yet.</li>
                    </ul>
                </Card>

                <!-- Asking, answered. Pending is already a tile because it
                     is the one that is work; the other two are here because
                     a count of what is waiting says nothing about whether
                     anybody has been answering. -->
                <Card data-tour="dashboard-requests">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">On your documents</p>
                        <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Access requests</h2>
                    </div>
                    <dl class="mt-6 grid grid-cols-3 gap-3">
                        <div v-for="row in requestRows" :key="row.key" class="rounded-xl border border-slate-200 p-4 text-center">
                            <dt class="flex items-center justify-center gap-2 text-xs font-bold uppercase tracking-wide" :class="row.tone">
                                <span class="h-2 w-2 rounded-full" :class="row.dot" aria-hidden="true"></span>{{ row.label }}
                            </dt>
                            <dd class="mt-2 text-2xl font-bold tabular-nums text-slate-900">{{ row.value }}</dd>
                        </div>
                    </dl>
                    <Link v-if="can.readDocuments" href="/documents?requests=incoming" class="mt-6 inline-flex items-center gap-2 text-sm font-bold text-[#07559e] hover:text-[#043d78]">
                        <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>Open the requests panel
                    </Link>
                </Card>
            </div>

            <div class="grid gap-5 xl:grid-cols-3">
                <Card class="xl:col-span-3">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Audit trail</p>
                    <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">Your recent activity</h2>
                </div>
                <ol class="mt-6 space-y-4">
                    <li v-for="entry in recentActivity" :key="entry.id" class="flex gap-4">
                        <span class="mt-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-sky-100 text-xs text-[#07559e]"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i></span>
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-slate-800">{{ entry.action_label }}</span>
                            <span class="block max-w-[300px] truncate text-xs text-slate-500" :title="entry.document?.title ?? 'A document'">{{ entry.document?.title ?? 'A document' }} · {{ formatTimestamp(entry.occurred_at ?? entry.created_at) }}</span>
                            <span v-if="entry.remarks" class="mt-1 block whitespace-pre-line text-xs italic text-slate-500">{{ entry.remarks }}</span>
                        </span>
                    </li>
                    <li v-if="recentActivity.length === 0" class="py-10 text-center text-sm text-slate-500">No activity recorded yet.</li>
                </ol>
                </Card>
            </div>
        </div>
    </AdminShell>
`,
});
