import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineComponent, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import ActionMenu from '../../components/ActionMenu';
import AdminShell from '../../components/AdminShell';
import Badge from '../../components/Badge';
import Button from '../../components/Button';
import Card from '../../components/Card';
import ConfirmActionModal from '../../components/ConfirmActionModal';
import ConfirmationCodeField from '../../components/ConfirmationCodeField';
import IndexControls from '../../components/IndexControls';
import GoogleDriveMark from '../../components/GoogleDriveMark';
import Pagination from '../../components/Pagination';
import RowActions from '../../components/RowActions';
import ToggleSwitch from '../../components/ToggleSwitch';
import { pushToast } from '../../components/ToastStack';
import useConfirmSubmit from '../../composables/useConfirmSubmit';
import useUrlTab from '../../composables/useUrlTab';
import { listen } from '../../echo';

const WEEKDAYS = [
    { value: 1, label: 'Mon' },
    { value: 2, label: 'Tue' },
    { value: 3, label: 'Wed' },
    { value: 4, label: 'Thu' },
    { value: 5, label: 'Fri' },
    { value: 6, label: 'Sat' },
    // Sunday is 0 in Carbon, and last in a week people read Monday-first.
    { value: 0, label: 'Sun' },
];

const SUGGESTED_TIMES = ['00:00', '02:00', '08:00', '12:00', '18:00', '22:00'];

const TARGET_LABELS = { database: 'Database', files: 'Uploaded files' };

/**
 * Backups.
 *
 * Six sections, and the order is the order somebody reads them in: what is
 * missing, when backups happen, taking one now, what is happening right now,
 * and what is already on the disk.
 *
 * ## Two things about the live half are load-bearing
 *
 * **The page is correct with the websocket down.** Active runs render from the
 * `runs` prop, and while anything on screen is still moving the page polls the
 * three props that describe movement. The broadcast is an optimisation on top of
 * that, not the mechanism — which is what makes this work on an install with no
 * `reverb:start`, on a dropped socket, and on a page opened after the finishing
 * event was already sent.
 *
 * **A Drive state change reloads rather than splices.** The run payload carries
 * `drive_status` for its own card, but the folder badge (`copied of total`) is
 * computed on the server across a whole date, so updating it from one run's
 * event would make the badge disagree with the files under it. That is the
 * drift the application's signal-not-row rule exists to prevent, and this is the
 * half of it that still applies here.
 */
export default defineComponent({
    name: 'Backups',
    components: {
        ActionMenu, AdminShell, Badge, Button, Card,
        ConfirmActionModal, ConfirmationCodeField, GoogleDriveMark, Head, Link,
        IndexControls, Pagination, RowActions, ToggleSwitch,
    },
    props: {
        can: { type: Object, required: true },
        driveChecked: { type: Object, default: null },
        driveConfigured: { type: Boolean, default: false },
        driveFolders: { type: Object, default: () => ({}) },
        driveStates: { type: Object, default: () => ({}) },
        filters: { type: Object, required: true },
        frequencies: { type: Array, required: true },
        items: { type: Object, required: true },
        maxTimes: { type: Number, required: true },
        prerequisites: { type: Object, required: true },
        runs: { type: Array, default: () => [] },
        setting: { type: Object, required: true },
        summary: { type: Object, required: true },
        targets: { type: Array, required: true },
    },
    setup(props) {
        /*
         * Three destinations, and the default is History.
         *
         * The three were stacked, which made the page one long scroll whose
         * middle — a schedule most offices set once — sat between the state of
         * the thing and the archives somebody came to download. They are
         * genuinely different errands: *when backups happen*, *take one now*,
         * and *what is already here*.
         *
         * History is the default rather than the first tab because opening this
         * page is overwhelmingly "is there a backup, and can I have it"; the
         * other two are things somebody arrives intending to do. The order the
         * tabs are *listed* in is the order they are set up in, which is a
         * different question from which one opens.
         */
        const tab = useUrlTab('tab', ['schedule', 'manual', 'history'], 'history');

        // ---- what is missing ------------------------------------------------

        /*
         * Only what is actually wrong. `ok === null` is "nothing has reported
         * in", which is the ordinary state of a fresh deploy and of any install
         * running the array cache — reporting it as a fault is how a strip
         * becomes something people scroll past.
         */
        const problems = computed(
            () => Object.values(props.prerequisites).filter((check) => check.ok === false),
        );

        // ---- the schedule ---------------------------------------------------

        const form = reactive({
            is_enabled: props.setting.is_enabled,
            frequency: props.setting.frequency,
            targets: [...props.setting.targets],
            weekdays: [...props.setting.weekdays],
            month_days: [...props.setting.month_days],
            times: [...props.setting.times],
            keep_for_days: props.setting.keep_for_days,
            errors: {},
        });

        const toggleIn = (list, value) => {
            const at = list.indexOf(value);
            at === -1 ? list.push(value) : list.splice(at, 1);
        };

        const addTime = () => {
            if (form.times.length >= props.maxTimes) return;

            const next = SUGGESTED_TIMES.find((time) => !form.times.includes(time));
            form.times.push(next ?? '12:00');
        };

        const scheduleSummary = computed(() => {
            if (!form.is_enabled) return 'Automatic backups are off. You can still back up on demand.';
            if (form.targets.length === 0) return 'Choose at least one thing to back up.';

            const what = form.targets.map((target) => TARGET_LABELS[target].toLowerCase()).join(' and ');
            const when = form.times.length > 0 ? form.times.join(', ') : 'midnight';

            if (form.frequency === 'weekly') {
                const days = WEEKDAYS.filter((day) => form.weekdays.includes(day.value)).map((day) => day.label);

                return days.length === 0
                    ? 'Choose at least one day of the week.'
                    : `Backing up the ${what} every ${days.join(', ')} at ${when}.`;
            }

            if (form.frequency === 'monthly') {
                const days = [...form.month_days].sort((a, b) => a - b);

                return days.length === 0
                    ? 'Choose at least one day of the month.'
                    : `Backing up the ${what} on day ${days.join(', ')} of each month at ${when}.`;
            }

            return `Backing up the ${what} every day at ${when}.`;
        });

        const retentionSummary = computed(() => (Number(form.keep_for_days) > 0
            ? `Archives older than ${form.keep_for_days} days are removed overnight. The newest backup of each kind is always kept, whatever its age.`
            : 'Nothing is ever removed automatically. Archives build up until somebody deletes them.'));

        /*
         * `useConfirmSubmit` owns `open` and `processing` and hands in its own
         * `onFinish`, so this must pass the options through rather than closing
         * the dialog itself — a second closer is how a dialog ends up shutting
         * before the request it is reporting on has answered.
         */
        const saveSchedule = (options = {}) => {
            router.put('/backups', {
                is_enabled: form.is_enabled,
                frequency: form.frequency,
                targets: form.targets,
                weekdays: form.weekdays,
                month_days: form.month_days,
                times: form.times,
                keep_for_days: Number(form.keep_for_days),
            }, {
                preserveScroll: true,
                onError: (errors) => { form.errors = errors; },
                onSuccess: () => { form.errors = {}; },
                ...options,
            });
        };

        const { confirm, request, cancel, proceed } = useConfirmSubmit(saveSchedule);

        // ---- backup now -----------------------------------------------------

        const now = reactive({
            open: false,
            processing: false,
            targets: [...props.targets],
            copyToDrive: props.driveConfigured,
        });

        /*
         * The dialog states the choice rather than carrying it. The picker
         * lives on the Manual tab now, so a modal repeating it would be a
         * second place to change the same thing — and a confirmation whose
         * controls are still editable is not a confirmation.
         */
        const nowSummary = computed(() => {
            const what = now.targets.map((target) => TARGET_LABELS[target].toLowerCase()).join(' and ');
            const offsite = props.driveConfigured && now.copyToDrive
                ? ' Each will also be copied to Google Drive.'
                : '';

            return `Archiving the ${what}, separately, so you get a file per kind.`
                + ` You will be notified when they are ready.${offsite}`;
        });

        const runNow = () => {
            now.processing = true;

            router.post('/backups', {
                targets: now.targets,
                copy_to_drive: now.copyToDrive,
            }, {
                preserveScroll: true,
                onFinish: () => {
                    now.processing = false;
                    now.open = false;
                },
            });
        };

        // ---- the archive listing --------------------------------------------

        const filters = reactive({ ...props.filters });

        /*
         * Which view we are in comes from what the **server** last returned, not
         * from the local filter object: the two differ for the moment between a
         * click and the response, and reading the local one makes the heading and
         * the rows disagree mid-visit.
         */
        const inFolder = computed(() => props.filters.folder !== '');

        const visit = (overrides = {}) => {
            router.get('/backups', { ...filters, ...overrides }, {
                preserveScroll: true,
                preserveState: true,
                replace: true,
            });
        };

        let searchTimer = null;

        watch(() => filters.search, () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => visit({ page: 1 }), 350);
        });

        watch(() => filters.entries, () => visit({ page: 1 }));

        const openFolder = (date) => {
            filters.folder = date;
            visit({ folder: date, page: 1 });
        };

        const leaveFolder = () => {
            filters.folder = '';
            visit({ folder: '', page: 1 });
        };

        // ---- live progress --------------------------------------------------

        const live = ref([...props.runs]);
        const dismissed = ref(new Set());

        watch(() => props.runs, (runs) => { live.value = [...runs]; });

        const active = computed(() => live.value.filter((run) => !dismissed.value.has(run.id)));

        const anythingMoving = computed(() => active.value.some(
            (run) => ['queued', 'processing'].includes(run.status)
                || ['queued', 'uploading'].includes(run.drive_status),
        ));

        /*
         * Polling, and it is the mechanism rather than the fallback. It only
         * runs while something on screen is still moving, and it reloads the
         * three props that describe movement rather than the whole page — so an
         * idle Backups page costs nothing and a busy one costs one small request
         * every five seconds.
         */
        let poll = null;

        const startPolling = () => {
            if (poll !== null) return;

            poll = setInterval(() => {
                router.reload({ only: ['runs', 'driveStates', 'driveFolders'] });
            }, 5000);
        };

        const stopPolling = () => {
            clearInterval(poll);
            poll = null;
        };

        watch(anythingMoving, (moving) => (moving ? startPolling() : stopPolling()), { immediate: true });

        let unsubscribe = () => {};

        onMounted(() => {
            unsubscribe = listen('backups', 'backup.progressed', (run) => {
                const at = live.value.findIndex((known) => known.id === run.id);
                at === -1 ? live.value.push(run) : live.value.splice(at, 1, run);

                /*
                 * A finished archive, and a Drive state that moved, are both
                 * things the *server* describes better than this payload can —
                 * the listing comes off the disk and the folder badge is counted
                 * across a date. So the event says "look again" for those, which
                 * is the application's ordinary signal-not-row rule, and carries
                 * the payload only for the percentage.
                 */
                if (run.status === 'completed' || run.status === 'failed') {
                    router.reload({ only: ['items', 'runs', 'driveStates', 'driveFolders'] });
                } else if (run.drive_status) {
                    router.reload({ only: ['driveStates', 'driveFolders'] });
                }
            });
        });

        onBeforeUnmount(() => {
            unsubscribe();
            stopPolling();
            clearTimeout(searchTimer);
        });

        const dismiss = (id) => dismissed.value = new Set([...dismissed.value, id]);

        const runLabel = (run) => {
            if (run.status === 'queued') return 'Waiting in the queue…';
            if (run.status === 'failed') return 'This backup failed. See the activity trail for why.';
            if (run.status === 'completed') return run.filename ?? 'Finished.';

            return `Backing up the ${TARGET_LABELS[run.target].toLowerCase()}…`;
        };

        // ---- the Drive pill -------------------------------------------------

        /*
         * Precedence, and every step of it earns its place. A run still in flight
         * is the freshest thing we know. A deferred check against Drive itself
         * beats the recorded state, because that is what caught a copy deleted in
         * Drive. The recorded state is the fallback, and "not copied" is the
         * honest answer for an archive no run ever claimed.
         */
        const driveStateOf = (filename) => {
            const recorded = props.driveStates[filename] ?? null;

            if (['queued', 'uploading'].includes(recorded)) return recorded;

            if (props.driveChecked === null) {
                return recorded === null && props.driveConfigured ? 'checking' : recorded;
            }

            if (filename in props.driveChecked) {
                return props.driveChecked[filename] ? 'completed' : (recorded === 'failed' ? 'failed' : null);
            }

            return recorded;
        };

        const DRIVE_PILLS = {
            checking: { tone: 'slate', icon: 'fa-solid fa-circle-notch fa-spin', label: 'Checking' },
            queued: { tone: 'amber', icon: 'fa-solid fa-clock', label: 'Waiting' },
            uploading: { tone: 'sky', icon: 'fa-solid fa-cloud-arrow-up', label: 'Copying' },
            /*
             * The only state drawn as the Drive logo rather than as an icon.
             *
             * The other five describe a *transfer* — waiting, copying, failed
             * — and belong in the badge's own colour, where the colour is the
             * thing being read. This one says the archive is on Drive, which
             * is a statement about Drive, and the mark people recognise says
             * it faster than the word underneath it.
             */
            completed: { tone: 'emerald', mark: 'drive', label: 'On Drive' },
            failed: { tone: 'rose', icon: 'fa-solid fa-triangle-exclamation', label: 'Copy failed' },
            skipped: { tone: 'slate', icon: 'fa-solid fa-minus', label: 'Not copied' },
        };

        const drivePill = (filename) => DRIVE_PILLS[driveStateOf(filename)] ?? null;

        // ---- copying to Drive -----------------------------------------------

        const syncToDrive = (date, filename = null) => {
            const folder = props.driveFolders[date] ?? null;

            if (folder !== null && folder.in_flight > 0 && filename === null) {
                pushToast({
                    message: 'Google Drive is already copying files from this day. Nothing new was queued.',
                    title: 'Already on its way',
                    tone: 'success',
                });

                return;
            }

            router.post('/backups/sync-to-drive', { date, filename }, { preserveScroll: true });
        };

        // ---- deleting -------------------------------------------------------

        const remove = reactive({
            open: false,
            processing: false,
            file: null,
            code: '',
            valid: false,
        });

        const askToDelete = (file) => {
            remove.file = file;
            remove.code = '';
            remove.valid = false;
            remove.open = true;
        };

        const confirmDelete = () => {
            remove.processing = true;

            router.post('/backups/delete', {
                type: remove.file.type,
                date: remove.file.date,
                filename: remove.file.filename,
                confirmation: remove.code,
            }, {
                preserveScroll: true,
                onFinish: () => {
                    remove.processing = false;
                    remove.open = false;
                },
            });
        };

        const deleteMessage = computed(() => (remove.file === null
            ? ''
            : `${remove.file.filename} will be erased from this server and cannot be recovered. `
                + 'Any copy already on Google Drive is left alone, and the record that this backup '
                + 'was taken stays in the activity trail.'));

        // ---- rows -----------------------------------------------------------

        const fileActions = (file) => {
            const actions = [];

            if (props.can.download) {
                actions.push({
                    key: 'download',
                    label: `Download ${file.filename}`,
                    icon: 'fa-solid fa-download',
                    // A plain link: a file response cannot be followed by an
                    // Inertia visit.
                    href: `/backups/download/${file.type}/${file.date}/${file.filename}`,
                    external: true,
                });
            }

            if (props.can.create && props.driveConfigured) {
                actions.push({
                    key: 'drive',
                    label: 'Copy to Google Drive',
                    icon: 'fa-brands fa-google-drive',
                });
            }

            if (props.can.delete) {
                actions.push({
                    key: 'delete',
                    label: 'Delete this backup',
                    icon: 'fa-solid fa-trash',
                    tone: 'danger',
                });
            }

            return actions;
        };

        const onFileAction = (file, action) => {
            if (action.key === 'drive') syncToDrive(file.date, file.filename);
            if (action.key === 'delete') askToDelete(file);
        };

        const folderActions = (folder) => {
            const actions = [{ key: 'open', label: 'Open this day', icon: 'fa-solid fa-folder-open' }];

            if (props.can.create && props.driveConfigured) {
                actions.push({ key: 'drive', label: 'Copy this day to Google Drive', icon: 'fa-brands fa-google-drive' });
            }

            return actions;
        };

        const onFolderAction = (folder, item) => {
            if (item.key === 'open') openFolder(folder.date);
            if (item.key === 'drive') syncToDrive(folder.date);
        };

        // ---- formatting -----------------------------------------------------

        const bytes = (value) => {
            if (!value) return '0 B';

            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            const power = Math.min(Math.floor(Math.log(value) / Math.log(1024)), units.length - 1);

            return `${(value / 1024 ** power).toFixed(power === 0 ? 0 : 1)} ${units[power]}`;
        };

        const timeOf = (stamp) => (stamp ?? '').slice(11, 16);

        /*
         * "3 days ago" rather than a timestamp, because the question the top of
         * this page answers is *how long since*, and a reader works that out
         * from a date by subtracting — which is the arithmetic a status line
         * exists to have already done. The exact moment stays in the `title`.
         */
        const RELATIVE = [
            [60, 'second', 1],
            [3600, 'minute', 60],
            [86400, 'hour', 3600],
            [2592000, 'day', 86400],
            [31536000, 'month', 2592000],
            [Infinity, 'year', 31536000],
        ];

        const sinceOrUntil = (stamp) => {
            if (!stamp) return null;

            // The server sends a wall-clock string; the browser is in the same
            // place as the office, so it is read as local rather than as UTC.
            const at = new Date(String(stamp).replace(' ', 'T'));

            if (Number.isNaN(at.getTime())) return null;

            const seconds = (at.getTime() - Date.now()) / 1000;
            const magnitude = Math.abs(seconds);

            if (magnitude < 45) return seconds < 0 ? 'just now' : 'any moment';

            const [, unit, divisor] = RELATIVE.find(([ceiling]) => magnitude < ceiling);
            const count = Math.round(magnitude / divisor);
            const plural = count === 1 ? '' : 's';

            return seconds < 0 ? `${count} ${unit}${plural} ago` : `in ${count} ${unit}${plural}`;
        };

        /*
         * The headline, and it deliberately reads the *archives* rather than the
         * runs: a run row says an attempt was made, and the only thing worth
         * reassuring anybody about is a file that exists and can be downloaded.
         */
        const health = computed(() => {
            if (problems.value.length > 0) {
                return {
                    tone: 'amber',
                    icon: 'fa-solid fa-triangle-exclamation',
                    headline: 'This server cannot take a backup yet',
                    detail: 'Nothing is being archived until the items below are dealt with.',
                };
            }

            if (props.summary.count === 0) {
                return {
                    tone: 'amber',
                    icon: 'fa-solid fa-circle-exclamation',
                    headline: 'Nothing has been backed up yet',
                    detail: 'Press Back up now, or turn the schedule on below.',
                };
            }

            // Half a backup is the failure worth naming: the two archives are
            // only useful together, so one of them alone is not "backed up".
            if (props.summary.database_at === null || props.summary.files_at === null) {
                return {
                    tone: 'amber',
                    icon: 'fa-solid fa-circle-half-stroke',
                    headline: 'Only half of this office is backed up',
                    detail: props.summary.database_at === null
                        ? 'There is no database archive — the files cannot be restored without one.'
                        : 'There are no uploaded files archived — a restored database would open nothing.',
                };
            }

            return {
                tone: 'emerald',
                icon: 'fa-solid fa-shield-halved',
                headline: `Last backed up ${sinceOrUntil(props.summary.last_at)}`,
                detail: props.summary.enabled
                    ? `The schedule runs again ${sinceOrUntil(props.summary.next_at) ?? 'on its next saved day'}.`
                    : 'Automatic backups are off, so this is only as recent as the last one somebody took.',
            };
        });

        const HEALTH_TONES = {
            amber: 'border-amber-300 bg-amber-50 text-amber-900',
            emerald: 'border-emerald-200 bg-emerald-50 text-emerald-900',
        };

        const page = (url) => router.get(url, {}, { preserveScroll: true, preserveState: true });

        return {
            WEEKDAYS, SUGGESTED_TIMES, TARGET_LABELS,
            HEALTH_TONES, active, addTime, askToDelete, bytes, cancel, confirm, confirmDelete,
            deleteMessage, dismiss, drivePill, fileActions, filters,
            folderActions, form, inFolder, leaveFolder, now, onFileAction,
            nowSummary, onFolderAction, openFolder, page, problems, proceed, remove, request,
            health, retentionSummary, runLabel, runNow, scheduleSummary, sinceOrUntil, tab,
            syncToDrive, timeOf, toggleIn, visit,
        };
    },
    template: `
    <Head title="Backups" />
    <AdminShell active="backups" title="Backups">
        <div class="space-y-6">

            <!--
                The state of the thing, before any control for changing it. A
                backups page is read far more often than it is used, and what it
                is read for is one question — is this office actually backed up?
                The schedule panel cannot answer that: a schedule says what is
                *meant* to happen.
            -->
            <Card data-tour="backups-health">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Settings</p>
                        <h2 class="mt-1 text-lg font-semibold uppercase tracking-wide text-slate-900">Backups</h2>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="can.create" type="button" @click="tab = 'manual'">
                            <i class="fa-solid fa-play mr-1.5" aria-hidden="true"></i>Back up now
                        </Button>
                        <Button v-if="can.cloud" variant="secondary" href="/cloud-backup">
                            <i class="fa-brands fa-google-drive mr-1.5" aria-hidden="true"></i>Cloud Backup
                        </Button>
                    </div>
                </div>

                <div class="mt-5 flex flex-wrap items-center gap-3 border p-4" :class="HEALTH_TONES[health.tone]">
                    <i class="text-xl" :class="health.icon" aria-hidden="true"></i>
                    <div class="min-w-0">
                        <p class="font-semibold" :title="summary.last_at ?? ''">{{ health.headline }}</p>
                        <p class="mt-0.5 text-sm opacity-90">{{ health.detail }}</p>
                    </div>
                </div>

                <!--
                    Only what is actually wrong, and amber rather than rose: a
                    missing package is a configuration answer and not a fault,
                    and a strip that cries wolf is one nobody reads.
                -->
                <ul v-if="problems.length > 0" class="mt-3 space-y-2 border border-amber-200 bg-amber-50/60 p-4 text-sm text-amber-900">
                    <li v-for="check in problems" :key="check.label" class="flex gap-2">
                        <i class="fa-solid fa-circle-exclamation mt-0.5 shrink-0 text-amber-600" aria-hidden="true"></i>
                        <span><span class="font-semibold">{{ check.label }}:</span> {{ check.detail }}</span>
                    </li>
                </ul>

                <dl class="mt-5 grid gap-px border border-slate-200 bg-slate-200 sm:grid-cols-2 xl:grid-cols-4">
                    <div class="bg-white p-4">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Database</dt>
                        <dd class="mt-1 text-base font-semibold text-slate-900" :title="summary.database_at ?? ''">
                            {{ sinceOrUntil(summary.database_at) ?? 'Never' }}
                        </dd>
                    </div>
                    <div class="bg-white p-4">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Uploaded files</dt>
                        <dd class="mt-1 text-base font-semibold text-slate-900" :title="summary.files_at ?? ''">
                            {{ sinceOrUntil(summary.files_at) ?? 'Never' }}
                        </dd>
                    </div>
                    <div class="bg-white p-4">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Next scheduled</dt>
                        <dd class="mt-1 text-base font-semibold text-slate-900" :title="summary.next_at ?? ''">
                            {{ summary.enabled ? (sinceOrUntil(summary.next_at) ?? 'No day chosen') : 'Turned off' }}
                        </dd>
                    </div>
                    <div class="bg-white p-4">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Kept on this server</dt>
                        <dd class="mt-1 text-base font-semibold text-slate-900">
                            {{ summary.count }} archive{{ summary.count === 1 ? '' : 's' }}
                            <span class="font-normal text-slate-500">· {{ bytes(summary.size) }}</span>
                        </dd>
                    </div>
                </dl>

                <p class="mt-4 max-w-3xl text-sm text-slate-600">
                    A backup is two archives — a dump of the database and a copy of every uploaded
                    file — and they are only useful together. Restoring one without the other gives
                    you a register whose documents will not open, or documents nothing can find.
                </p>
            </Card>

            <Card v-if="active.length > 0" data-tour="backups-progress">
                <h3 class="text-lg font-semibold uppercase tracking-wide text-slate-900">Happening now</h3>
                <ul class="mt-4 space-y-3">
                    <li v-for="run in active" :key="run.id" class="rounded-xl border border-slate-200 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900">
                                    {{ TARGET_LABELS[run.target] }}
                                    <span class="font-normal text-slate-500">· {{ run.type === 'manual' ? 'asked for' : 'scheduled' }}</span>
                                </p>
                                <p class="text-xs" :class="run.failed ? 'text-rose-600' : 'text-slate-600'">{{ runLabel(run) }}</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <Badge v-if="drivePill(run.filename)" :tone="drivePill(run.filename).tone">
                                    <i :class="drivePill(run.filename).icon" aria-hidden="true"></i>
                                    {{ drivePill(run.filename).label }}
                                </Badge>
                                <button type="button" class="rounded-lg border border-slate-300 px-2 py-1 text-xs text-slate-500 hover:bg-slate-50"
                                    title="Hide this" aria-label="Hide this" @click="dismiss(run.id)">
                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                        <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-100">
                            <div class="h-full rounded-full transition-all"
                                :class="run.failed ? 'bg-rose-500' : 'bg-[#00aeef]'"
                                :style="{ width: Math.max(run.progress, 2) + '%' }"></div>
                        </div>
                    </li>
                </ul>
            </Card>

            <!--
                Three destinations rather than one scroll. The status card and
                the live runs above stay outside them deliberately: both are
                *state*, and a scheduled backup's progress hidden behind a tab
                nobody is on is the one thing this page may not do.
            -->
            <!--
                A column of three on a phone and a row of three above it.

                A third of the width each, which is what the old flex-1 gave
                them, is narrower than "Schedule Backup" on a 320px screen — so
                every tab broke over two lines and the strip read as three
                stacked pairs of words with no edges between them. Stacked deliberately, each tab is one full-width
                row, which is what a segmented control degrades to when the
                segments no longer fit beside each other.
            -->
            <div class="grid gap-1 rounded-lg bg-slate-100 p-1 sm:grid-cols-3">
                <button
                    v-for="entry in [
                        { key: 'schedule', label: 'Schedule Backup', icon: 'fa-solid fa-calendar-days' },
                        { key: 'manual', label: 'Manual Backup', icon: 'fa-solid fa-play' },
                        { key: 'history', label: 'Backup History', icon: 'fa-solid fa-box-archive' },
                    ]"
                    :key="entry.key"
                    type="button"
                    :data-tour="'backups-tab-' + entry.key"
                    class="min-w-0 truncate rounded-md px-3 py-2 text-xs font-bold uppercase tracking-wide transition sm:px-4"
                    :class="tab === entry.key ? 'bg-white text-[#07559e] shadow-sm' : 'text-slate-500 hover:text-slate-700'"
                    @click="tab = entry.key">
                    <i :class="entry.icon" class="mr-2" aria-hidden="true"></i>{{ entry.label }}
                </button>
            </div>

            <Card v-show="tab === 'manual'" data-tour="backups-now">
                <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">On demand</p>
                <h3 class="mt-1 text-lg font-semibold uppercase tracking-wide text-slate-900">Back up now</h3>
                <p class="mt-1 max-w-3xl text-sm text-slate-600">
                    Each thing you choose is archived separately, so you get a file per kind rather
                    than one bundle — they are different sizes and are restored by different
                    commands. You will be notified when each is ready.
                </p>

                <template v-if="can.create">
                    <fieldset class="mt-5">
                        <legend class="text-sm font-semibold text-slate-700">What to back up</legend>
                        <div class="mt-2 grid gap-3 sm:grid-cols-2">
                            <label v-for="target in targets" :key="target"
                                class="flex cursor-pointer items-start gap-3 border p-3 transition"
                                :class="now.targets.includes(target) ? 'border-[#00aeef] bg-sky-50' : 'border-slate-200 hover:bg-slate-50'">
                                <input type="checkbox" class="mt-1" :checked="now.targets.includes(target)"
                                    @change="toggleIn(now.targets, target)" />
                                <span>
                                    <span class="block text-sm font-semibold text-slate-900">{{ TARGET_LABELS[target] }}</span>
                                    <span class="block text-xs text-slate-600">
                                        {{ target === 'database' ? 'Every row: documents, accounts, the audit trail.' : 'Every uploaded file, version, thumbnail and QR label.' }}
                                    </span>
                                </span>
                            </label>
                        </div>
                    </fieldset>

                    <label v-if="driveConfigured" class="mt-4 flex cursor-pointer items-start gap-3 border border-slate-200 p-3">
                        <input v-model="now.copyToDrive" type="checkbox" class="mt-1" />
                        <span>
                            <span class="block text-sm font-semibold text-slate-900">Also copy to Google Drive</span>
                            <span class="block text-xs text-slate-600">
                                A backup on the same server is not an off-site backup. It survives a bad
                                migration and a mistaken delete, not the disk or the building.
                            </span>
                        </span>
                    </label>
                    <p v-else-if="can.cloud" class="mt-4 border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600">
                        <i class="fa-brands fa-google-drive mr-1.5" aria-hidden="true"></i>
                        No Google account is connected, so this stays on the server.
                        <Link href="/cloud-backup" class="font-semibold text-[#07559e] hover:underline">Set one up</Link>.
                    </p>

                    <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-slate-200 pt-5">
                        <Button type="button" :disabled="now.targets.length === 0 || now.processing" @click="now.open = true">
                            <i class="fa-solid fa-play mr-1.5" aria-hidden="true"></i>Start backup
                        </Button>
                        <p class="text-xs text-slate-500">
                            <span v-if="now.targets.length === 0">Choose at least one thing to back up.</span>
                            <span v-else>
                                {{ now.targets.length }} archive{{ now.targets.length === 1 ? '' : 's' }} will be
                                queued{{ driveConfigured && now.copyToDrive ? ' and copied off-site' : '' }}.
                            </span>
                        </p>
                    </div>
                </template>

                <p v-else class="mt-5 border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">
                    You can read this page, but starting a backup is a separate permission —
                    it spends disk and processor time on the server now. Ask an administrator
                    for <strong>backups.create</strong>.
                </p>
            </Card>

            <Card v-show="tab === 'history'" data-tour="backups-history">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">On this server</p>
                    <h3 class="mt-1 text-lg font-semibold uppercase tracking-wide text-slate-900">
                        {{ inFolder ? filters.folder : 'Stored backups' }}
                    </h3>
                    <p v-if="inFolder" class="mt-1">
                        <button type="button" class="text-sm font-semibold text-[#07559e] hover:underline" @click="leaveFolder">
                            <i class="fa-solid fa-arrow-left mr-1" aria-hidden="true"></i>All backups
                        </button>
                    </p>
                    <p v-else class="mt-1 text-sm text-slate-600">
                        One card per day. Open a day to download, copy or delete what is in it.
                    </p>
                </div>

                <!--
                    mt-7, which is the gap every index page in this application
                    puts between its heading block and its controls. Without it
                    the title, the sentence, the search box and the filter
                    labels read as one block of text with a box in the middle.
                -->
                <div class="mt-7">
                    <IndexControls
                        v-model:entries="filters.entries"
                        v-model:search="filters.search"
                        search-placeholder="Search by filename">
                        <template #filters>
                            <!--
                                The labels are deliberately unstyled: the filter
                                slot in IndexControls owns how a filter label
                                looks, so every index's filters read the same.
                                Classes here would be one screen disagreeing
                                with the rest.
                            -->
                            <label>
                                <span>Asked for or scheduled</span>
                                <select v-model="filters.type" class="rounded-lg border border-slate-300 px-3" @change="visit({ page: 1 })">
                                    <option value="">Either</option>
                                    <option value="manual">Asked for</option>
                                    <option value="auto">Scheduled</option>
                                </select>
                            </label>
                            <label>
                                <span>What it holds</span>
                                <select v-model="filters.target" class="rounded-lg border border-slate-300 px-3" @change="visit({ page: 1 })">
                                    <option value="">Either</option>
                                    <option value="database">Database</option>
                                    <option value="files">Uploaded files</option>
                                </select>
                            </label>
                            <label>
                                <span>Taken on</span>
                                <input v-model="filters.date" type="date" class="rounded-lg border border-slate-300 px-3" @change="visit({ page: 1 })" />
                            </label>
                        </template>
                    </IndexControls>
                </div>

                <div v-if="!inFolder" class="mt-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <article v-for="folder in items.data" :key="folder.date"
                        class="rounded-xl border border-slate-200 p-4 transition hover:bg-sky-50/50">
                        <div class="flex items-start justify-between gap-2">
                            <button type="button" class="min-w-0 text-left" @click="openFolder(folder.date)">
                                <p class="truncate text-sm font-bold text-slate-900">{{ folder.date }}</p>
                                <p class="mt-1 text-xs text-slate-600">
                                    {{ folder.count }} archive{{ folder.count === 1 ? '' : 's' }} · {{ bytes(folder.size) }}
                                </p>
                            </button>
                            <ActionMenu :items="folderActions(folder)" :title="folder.date"
                                @select="onFolderAction(folder, $event)" />
                        </div>
                        <!--
                            A count and the symbol the rest of this page already
                            uses for that target, rather than the word.

                            These three repeat on every card in the list, so
                            what is read down the column is the symbol and the
                            number — and spelled out they were wrong twice over
                            besides: "1 files" does not agree with itself, and
                            "1 database" and "1 files" describe the *kind* of
                            archive in two different grammatical registers. The
                            icons are the ones the archive rows below use for
                            the same two targets, so a badge and the row it
                            summarises cannot come to disagree.

                            The sentence survives as the title and the
                            accessible name, which is the only form in which
                            most people will meet it — the same trade the
                            register's own row chips make.
                        -->
                        <div class="mt-3 flex flex-wrap gap-1">
                            <Badge
                                v-if="folder.database_count > 0"
                                tone="sky"
                                class="gap-1.5"
                                :title="folder.database_count + ' database archive' + (folder.database_count === 1 ? '' : 's')">
                                <i class="fa-solid fa-database" aria-hidden="true"></i>{{ folder.database_count }}
                                <span class="sr-only">database archive{{ folder.database_count === 1 ? '' : 's' }}</span>
                            </Badge>
                            <Badge
                                v-if="folder.files_count > 0"
                                tone="slate"
                                class="gap-1.5"
                                :title="folder.files_count + ' storage archive' + (folder.files_count === 1 ? '' : 's')">
                                <i class="fa-solid fa-box-archive" aria-hidden="true"></i>{{ folder.files_count }}
                                <span class="sr-only">storage archive{{ folder.files_count === 1 ? '' : 's' }}</span>
                            </Badge>
                            <Badge
                                v-if="folder.auto_count > 0"
                                tone="slate"
                                class="gap-1.5"
                                :title="folder.auto_count + ' taken on the schedule'">
                                <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>{{ folder.auto_count }}
                                <span class="sr-only">taken on the schedule</span>
                            </Badge>
                            <Badge v-if="driveConfigured && driveFolders[folder.date]"
                                class="gap-1.5"
                                :tone="driveFolders[folder.date].in_flight > 0 ? 'sky' : (driveFolders[folder.date].copied === driveFolders[folder.date].total ? 'emerald' : 'amber')">
                                <GoogleDriveMark />
                                <span v-if="driveFolders[folder.date].in_flight > 0">Copying {{ driveFolders[folder.date].in_flight }}</span>
                                <span v-else>{{ driveFolders[folder.date].copied }} of {{ driveFolders[folder.date].total }} on Drive</span>
                            </Badge>
                        </div>
                    </article>
                    <p v-if="items.data.length === 0" class="rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500 sm:col-span-2 xl:col-span-3">
                        No backups have been taken yet. Press <strong>Back up now</strong>, or turn the schedule on.
                    </p>
                </div>

                <div v-else class="mt-6 overflow-x-auto">
                    <table class="min-w-[52rem] w-full text-left text-sm">
                        <thead class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" class="py-3 pr-4">Archive</th>
                                <th scope="col" class="py-3 pr-4">Holds</th>
                                <th scope="col" class="py-3 pr-4">Taken</th>
                                <th scope="col" class="py-3 pr-4">Size</th>
                                <th scope="col" class="py-3 pr-4">Off-site</th>
                                <th scope="col" class="py-3 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="file in items.data" :key="file.filename" class="hover:bg-sky-50/50">
                                <td class="py-3 pr-4 font-medium text-slate-900">
                                    <i class="mr-2" :class="file.target === 'database' ? 'fa-solid fa-database text-[#07559e]' : 'fa-solid fa-box-archive text-slate-400'" aria-hidden="true"></i>
                                    {{ file.filename }}
                                </td>
                                <td class="py-3 pr-4 text-slate-600">{{ TARGET_LABELS[file.target] }}</td>
                                <td class="py-3 pr-4 text-slate-600">
                                    {{ timeOf(file.created_at) }}
                                    <span class="text-xs text-slate-400">· {{ file.type === 'manual' ? 'asked for' : 'scheduled' }}</span>
                                </td>
                                <td class="py-3 pr-4 text-slate-600">{{ bytes(file.size) }}</td>
                                <td class="py-3 pr-4">
                                    <Badge v-if="drivePill(file.filename)" :tone="drivePill(file.filename).tone" class="gap-1.5">
                                        <GoogleDriveMark v-if="drivePill(file.filename).mark === 'drive'" />
                                        <i v-else :class="drivePill(file.filename).icon" aria-hidden="true"></i>
                                        {{ drivePill(file.filename).label }}
                                    </Badge>
                                    <span v-else class="text-xs text-slate-400">—</span>
                                </td>
                                <td class="py-3 text-right">
                                    <RowActions :actions="fileActions(file)" :label="'Actions for ' + file.filename"
                                        @select="onFileAction(file, $event)" />
                                </td>
                            </tr>
                            <tr v-if="items.data.length === 0">
                                <td colspan="6" class="py-8 text-center text-sm text-slate-500">
                                    Nothing in this day matches those filters.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <Pagination :pagination="items" @page="page" />
            </Card>

            <Card v-show="tab === 'schedule' && can.write">
                <form data-tour="backups-schedule" @submit.prevent="request">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Automatic backups</p>
                            <h3 class="mt-1 text-lg font-semibold uppercase tracking-wide text-slate-900">When backups happen</h3>
                            <p class="mt-1 max-w-2xl text-sm text-slate-600">{{ scheduleSummary }}</p>
                        </div>
                        <ToggleSwitch v-model="form.is_enabled" label="Run automatically" />
                    </div>

                    <!--
                        A single vertical flow, not two columns.
                        Paired columns meant the day chips — seven for a weekly
                        schedule, thirty-one for a monthly one — grew the right
                        cell while the left stayed one control tall, so every
                        row ended in a band of nothing. Each question gets the
                        full width and exactly the height its answer needs, and
                        the only things paired are the two that are genuinely
                        the same size.
                    -->
                    <div class="mt-5 space-y-5">
                        <fieldset>
                            <legend class="text-sm font-semibold text-slate-700">What to back up</legend>
                            <div class="mt-2 grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                                <label v-for="target in targets" :key="target"
                                    class="flex cursor-pointer items-center gap-2.5 border px-3 py-2 transition"
                                    :class="form.targets.includes(target) ? 'border-[#00aeef] bg-sky-50' : 'border-slate-200 hover:bg-slate-50'">
                                    <input type="checkbox" class="shrink-0" :checked="form.targets.includes(target)"
                                        @change="toggleIn(form.targets, target)" />
                                    <span class="min-w-0">
                                        <span class="block text-sm font-semibold text-slate-900">{{ TARGET_LABELS[target] }}</span>
                                        <span class="block text-xs leading-tight text-slate-600">
                                            {{ target === 'database' ? 'Every row in the application.' : 'Every file, version and label.' }}
                                        </span>
                                    </span>
                                </label>
                            </div>
                            <p v-if="form.errors.targets" class="error">{{ form.errors.targets }}</p>
                        </fieldset>

                        <!--
                            The frequency and the days it implies are one
                            question, so they sit on one line and the chips
                            simply follow: choosing Weekly must not move the
                            controls under it down a row.
                        -->
                        <fieldset>
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                                <legend class="contents">
                                    <span class="text-sm font-semibold text-slate-700">How often</span>
                                </legend>
                                <div class="flex rounded-lg bg-slate-100 p-1">
                                    <button v-for="frequency in frequencies" :key="frequency" type="button"
                                        class="rounded-md px-4 py-1.5 text-sm font-semibold capitalize transition"
                                        :class="form.frequency === frequency ? 'bg-white text-[#07559e] shadow-sm' : 'text-slate-500 hover:text-slate-700'"
                                        @click="form.frequency = frequency">{{ frequency }}</button>
                                </div>
                            </div>

                            <!--
                                The days go on their own line rather than
                                trailing the segmented control. Seven of them
                                fit beside it and thirty-one do not, so inline
                                they wrapped — which left the preposition
                                introducing them stranded at the end of the line
                                above. Dropping the word costs nothing: a row of
                                dates under "Monthly" is not ambiguous.
                            -->
                            <div v-if="form.frequency === 'weekly'" class="mt-3 flex flex-wrap gap-1.5">
                                <button v-for="day in WEEKDAYS" :key="day.value" type="button"
                                    class="h-9 w-12 rounded-md border text-xs font-semibold transition"
                                    :class="form.weekdays.includes(day.value) ? 'border-[#00aeef] bg-sky-100 text-[#07559e]' : 'border-slate-300 text-slate-600 hover:bg-slate-50'"
                                    @click="toggleIn(form.weekdays, day.value)">{{ day.label }}</button>
                            </div>

                            <div v-if="form.frequency === 'monthly'" class="mt-3 flex flex-wrap gap-1.5">
                                <button v-for="day in 31" :key="day" type="button"
                                    class="h-9 w-9 rounded-md border text-xs font-semibold transition"
                                    :class="form.month_days.includes(day) ? 'border-[#00aeef] bg-sky-100 text-[#07559e]' : 'border-slate-300 text-slate-600 hover:bg-slate-50'"
                                    @click="toggleIn(form.month_days, day)">{{ day }}</button>
                            </div>

                            <p v-if="form.frequency === 'monthly'" class="mt-2 text-xs text-slate-500">
                                A date past the end of a shorter month runs on its last day instead.
                            </p>
                            <p v-if="form.errors.frequency" class="error">{{ form.errors.frequency }}</p>
                            <p v-if="form.errors.weekdays" class="error">{{ form.errors.weekdays }}</p>
                            <p v-if="form.errors.month_days" class="error">{{ form.errors.month_days }}</p>
                        </fieldset>

                        <!--
                            Both labels sit *above* their controls here, where
                            the two above sit beside them. Inline worked while
                            each answer was one control wide; a third time wraps
                            under the label and reads as a stray input belonging
                            to nothing.

                            And they are rows rather than columns, like
                            everything else in this form. Paired, the retention
                            field began at the middle of the card — indented
                            from every other control, against nothing, reading
                            as though it belonged to something to its left. A
                            form is a column of questions; one of them starting
                            halfway across is just a question that is hard to
                            find.
                        -->
                        <fieldset>
                            <legend class="text-sm font-semibold text-slate-700">At what times</legend>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <!--
                                    The remove button is *inside* the field
                                    rather than beside it, so three times
                                    read as three controls and not as six
                                    things in a row. The border lives on the
                                    wrapper and the focus ring with it, which
                                    is what keeps the pair looking like one
                                    input when the time inside has focus.
                                -->
                                <div v-for="(time, index) in form.times" :key="index"
                                    class="flex h-[3.125rem] items-center rounded-xl border bg-white pr-1 transition focus-within:border-[#00aeef] focus-within:ring-4 focus-within:ring-sky-100"
                                    :class="form.errors['times.' + index] ? 'border-rose-500' : 'border-slate-300'">
                                    <input v-model="form.times[index]" type="time"
                                        class="h-full border-0 bg-transparent px-3 outline-none" />
                                    <button v-if="form.times.length > 1" type="button"
                                        class="flex h-7 w-7 items-center justify-center rounded-md text-slate-400 transition hover:bg-slate-100 hover:text-rose-600"
                                        title="Remove this time" aria-label="Remove this time"
                                        @click="form.times.splice(index, 1)">
                                        <i class="fa-solid fa-xmark text-xs" aria-hidden="true"></i>
                                    </button>
                                </div>

                                <!--
                                    Disabled at the ceiling rather than
                                    removed: a button that vanishes leaves a
                                    row that looks cut off, and says nothing
                                    about why no more may be added.
                                -->
                                <button type="button" :disabled="form.times.length >= maxTimes"
                                    class="h-[3.125rem] rounded-xl border border-dashed px-4 text-sm font-semibold transition"
                                    :class="form.times.length >= maxTimes
                                        ? 'cursor-not-allowed border-slate-200 text-slate-300'
                                        : 'border-slate-300 text-slate-500 hover:border-slate-400 hover:bg-slate-50'"
                                    @click="addTime">
                                    <i class="fa-solid fa-plus mr-1" aria-hidden="true"></i>Add a time
                                </button>
                            </div>
                            <p class="mt-2 text-xs text-slate-500">
                                Up to {{ maxTimes }} a day. Backups minutes apart archive the same data twice.
                            </p>
                            <p v-if="form.errors.times" class="error">{{ form.errors.times }}</p>
                        </fieldset>

                        <div>
                            <label for="keep-for-days" class="required-label text-sm font-semibold text-slate-700">Keep archives for</label>
                            <div class="mt-2 flex items-center gap-2">
                                <input id="keep-for-days" v-model="form.keep_for_days" type="number" min="0" max="730"
                                    class="field !mt-0 !w-28"
                                    :class="{ 'border-rose-500': form.errors.keep_for_days }" />
                                <span class="text-sm text-slate-600">days</span>
                            </div>
                            <p class="mt-2 max-w-md text-xs text-slate-500">{{ retentionSummary }} Zero keeps everything.</p>
                            <p v-if="form.errors.keep_for_days" class="error">{{ form.errors.keep_for_days }}</p>
                        </div>
                    </div>

                    <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-4">
                        <p v-if="setting.updated_by" class="text-xs text-slate-500">Last changed by {{ setting.updated_by }}.</p>
                        <span v-else></span>
                        <Button type="submit" :disabled="confirm.processing">Save schedule</Button>
                    </div>
                </form>
            </Card>
        </div>

        <ConfirmActionModal
            :open="confirm.open"
            :processing="confirm.processing"
            title="Save backup schedule?"
            :message="scheduleSummary"
            confirm-label="Save schedule"
            icon="fa-solid fa-calendar-days"
            @close="cancel"
            @confirm="proceed" />

        <ConfirmActionModal
            :open="now.open"
            :processing="now.processing"
            :confirm-disabled="now.targets.length === 0"
            title="Back up now?"
            :message="nowSummary"
            confirm-label="Start backup"
            icon="fa-solid fa-database"
            @close="now.open = false"
            @confirm="runNow" />

        <ConfirmActionModal
            :open="remove.open"
            :processing="remove.processing"
            :confirm-disabled="!remove.valid"
            title="Delete this backup?"
            :message="deleteMessage"
            confirm-label="Delete permanently"
            icon="fa-solid fa-trash"
            @close="remove.open = false"
            @confirm="confirmDelete">
            <ConfirmationCodeField
                v-model="remove.code"
                :active="remove.open"
                endpoint="/backups/confirm-code"
                purpose="backup"
                @update:valid="(valid) => remove.valid = valid" />
        </ConfirmActionModal>
    </AdminShell>
`,
});
