import { Head, router } from '@inertiajs/vue3';
import { computed, defineComponent, ref } from 'vue';
import AdminShell from '../../components/AdminShell';
import Button from '../../components/Button';
import Card from '../../components/Card';

/**
 * Is this installation ready?
 *
 * Every line on this page is a fact about the *server* that no migration,
 * seeder or test can put right — a symlink, a filesystem permission, a PHP
 * extension, a daemon, a cron entry, an OAuth consent, a compiled bundle — and
 * each one has the same failure shape: the application reports success and the
 * thing does not work. A missing `storage:link` leaves a register that looks
 * perfectly healthy and 404s every file; an absent Reverb made the *first*
 * preview of a file fail and the second one work.
 *
 * ## Three states, and two kinds of check
 *
 * `true`, `false`, `null` — the backups strip's own vocabulary, for its own
 * reason: a worker reports itself through the cache, so an install on the array
 * driver can only answer "nothing has reported", and painting that red is how a
 * strip becomes something people scroll past.
 *
 * Required and optional is a *different* axis, and keeping them apart is what
 * makes a green screen possible on an install that does not use every feature.
 * An optional failure is amber and says what is lost; a required one is rose
 * and says what to run. Neither is decided here — the server marks each check,
 * because a page deciding which failures matter is a page that can quietly
 * stop reporting one.
 *
 * ## Why it is one long read and not a dashboard
 *
 * The temptation is a grid of green ticks. But a tick answers "is it fine",
 * which is the question somebody already had, and the useful page answers the
 * next one: *what do I run to fix it*. So every check carries its remedy in
 * plain text beside it, and the passing ones are collapsed to a line each so
 * the failures are what the eye lands on.
 *
 * Refreshing is a reload, because the checks are read live on each render.
 * There is no cached verdict to go stale, which is also why there is no
 * timestamp: the answer is always "now".
 */

/** Row tones. An optional failure is amber, a required one rose. */
const TONES = {
    pass: { row: 'border-emerald-200 bg-emerald-50/50', icon: 'fa-solid fa-circle-check text-emerald-600', text: 'text-emerald-900' },
    fail: { row: 'border-rose-200 bg-rose-50/60', icon: 'fa-solid fa-circle-xmark text-rose-600', text: 'text-rose-900' },
    warn: { row: 'border-amber-200 bg-amber-50/60', icon: 'fa-solid fa-circle-exclamation text-amber-600', text: 'text-amber-900' },
    unknown: { row: 'border-slate-200 bg-slate-50', icon: 'fa-solid fa-circle-question text-slate-400', text: 'text-slate-700' },
};

export default defineComponent({
    name: 'SetupPage',
    components: { AdminShell, Button, Card, Head },
    props: {
        groups: { type: Array, required: true },
        summary: { type: Object, required: true },
        environment: { type: String, required: true },
    },
    setup(props) {
        /*
         * A passing check is a line; a failing one is a line and its remedy.
         * The toggle shows everything, for the one case this page is also for:
         * reading down the whole list before a deployment, where "nothing is
         * wrong" is a claim somebody wants to see the working for.
         */
        const expanded = ref(false);

        const toneOf = (check) => {
            if (check.ok === true) return TONES.pass;
            if (check.ok === null) return TONES.unknown;

            return check.required ? TONES.fail : TONES.warn;
        };

        /*
         * A group's own verdict, which is deliberately not "all green or red".
         * A heading that goes red because one optional copy is unconfigured
         * tells somebody their storage is broken.
         */
        const verdictOf = (group) => {
            const failed = group.checks.filter((check) => check.ok === false && check.required).length;
            const warned = group.checks.filter((check) => check.ok === false && !check.required).length;

            if (failed > 0) return { tone: TONES.fail, label: `${failed} to fix` };
            if (warned > 0) return { tone: TONES.warn, label: `${warned} unconfigured` };

            return { tone: TONES.pass, label: 'Ready' };
        };

        const headline = computed(() => (props.summary.healthy
            ? 'Everything this application requires is in place.'
            : `${props.summary.failed} required check${props.summary.failed === 1 ? '' : 's'} to fix before this installation can be relied on.`));

        const recheck = () => router.reload({ only: ['groups', 'summary'] });

        return { expanded, headline, recheck, toneOf, verdictOf };
    },
    template: `
    <AdminShell active="setup" title="Setup">
        <Head title="Setup" />

        <div class="space-y-6">
            <Card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <h1 class="text-xl font-bold uppercase tracking-wide text-slate-900">Setup</h1>
                        <p class="mt-2 max-w-3xl text-sm text-slate-600">
                            What this installation needs that no migration or seeder can provide: a storage link,
                            filesystem permissions, PHP extensions, a websocket daemon, a queue worker, a cron entry
                            and an off-site account. Each of these fails silently — the application goes on reporting
                            success while some other screen looks broken.
                        </p>
                    </div>
                    <div class="flex shrink-0 flex-wrap items-center gap-2">
                        <Button variant="secondary" @click="expanded = !expanded">
                            <i class="fa-solid fa-list mr-1.5" aria-hidden="true"></i>{{ expanded ? 'Show problems only' : 'Show every check' }}
                        </Button>
                        <Button data-tour="setup-recheck" @click="recheck">
                            <i class="fa-solid fa-rotate mr-1.5" aria-hidden="true"></i>Re-run checks
                        </Button>
                    </div>
                </div>

                <div data-tour="setup-summary" class="mt-5 flex flex-wrap items-center gap-3 border p-4"
                    :class="summary.healthy ? 'border-emerald-200 bg-emerald-50/60 text-emerald-900' : 'border-rose-200 bg-rose-50/60 text-rose-900'">
                    <i class="text-xl" :class="summary.healthy ? 'fa-solid fa-circle-check' : 'fa-solid fa-triangle-exclamation'" aria-hidden="true"></i>
                    <div class="min-w-0">
                        <p class="font-semibold">{{ headline }}</p>
                        <p class="mt-0.5 text-sm opacity-90">
                            {{ summary.passed }} of {{ summary.total }} passing · {{ summary.unknown }} cannot be told from here ·
                            {{ summary.optional }} optional · environment: {{ environment }}
                        </p>
                    </div>
                </div>

                <!--
                    What "cannot be told from here" means, said once rather than
                    on each row: a heartbeat is written to the cache, so an
                    install keeping nothing between requests can only report
                    that nothing has reported. The honest answer is the third
                    state, not a guess dressed as one.
                -->
                <p v-if="summary.unknown > 0" class="mt-3 text-sm text-slate-600">
                    A check reads as unknown when this server cannot answer it from here — a queue worker and the
                    scheduler report themselves through the cache, so an install using the array cache store keeps
                    nothing for them to report into. Run <span class="font-mono text-xs">php artisan setup:doctor</span>
                    on the server for the same list from a shell.
                </p>
            </Card>

            <Card v-for="(group, index) in groups" :key="group.key" :data-tour="index === 0 ? 'setup-group' : null">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-base font-bold uppercase tracking-wide text-slate-900">{{ group.label }}</h2>
                        <p class="mt-1 text-sm text-slate-600">{{ group.summary }}</p>
                    </div>
                    <span class="inline-flex shrink-0 items-center gap-2 border px-3 py-1 text-xs font-bold uppercase tracking-wide"
                        :class="[verdictOf(group).tone.row, verdictOf(group).tone.text]">
                        <i :class="verdictOf(group).tone.icon" aria-hidden="true"></i>{{ verdictOf(group).label }}
                    </span>
                </div>

                <ul class="mt-4 space-y-2">
                    <li v-for="check in group.checks" :key="check.key"
                        class="flex gap-3 border p-3"
                        :class="toneOf(check).row">
                        <i class="mt-0.5 shrink-0" :class="toneOf(check).icon" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <p class="text-sm font-semibold" :class="toneOf(check).text">
                                {{ check.label }}
                                <span v-if="!check.required" class="ml-1 font-normal text-slate-500">(optional)</span>
                            </p>
                            <!-- The remedy, which is the thing somebody came for.
                                 Always shown for anything not passing; behind the
                                 toggle for the rest, so the failures are what the
                                 eye lands on. -->
                            <p v-if="check.ok !== true || expanded" class="mt-1 break-words text-sm text-slate-600">{{ check.detail }}</p>
                        </div>
                    </li>
                </ul>
            </Card>
        </div>
    </AdminShell>
    `,
});
