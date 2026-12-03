import { computed, defineComponent, ref, watch } from 'vue';
import ConfirmActionModal from './ConfirmActionModal.js';

/**
 * A delete confirmation that first asks what else is using the record.
 *
 * The office's complaint was that a refusal arrived *after* the decision:
 * you pressed Delete on a division, and only then learned it still held
 * fourteen people — in a sentence that did not say fourteen, or people. So
 * this asks the server when the dialog opens and answers before the button
 * is pressed, which is the same shape `ConfirmDeleteModal` already uses for
 * `/files/delete-preview`.
 *
 * Three things about it are deliberate.
 *
 * **It wraps `ConfirmActionModal` rather than extending it.** That card is
 * what every dialog in this application is built on; putting a fetch and a
 * dependency panel inside it would hand the feature to a dozen callers that
 * never asked for it. Its `details` prop was the tempting shortcut and does
 * not fit: it renders label/value pairs and cannot carry the example names
 * or a per-row consequence, and its neutral grey frame reads as metadata
 * where a refusal needs to read as a refusal.
 *
 * **Blocking and advisory are different answers, not one.** A division
 * holding sections cannot be deleted; a document type holding documents can,
 * and what it needs is the consequence stated — the documents keep their
 * type. Confirm is disabled for the first and enabled for the second,
 * because a type nobody can retire once one document is filed under it is
 * worse than the delete it is protecting against.
 *
 * **A failed check never blocks the work.** The authority is the server's
 * own `destroy()`, which asks the same inspector; this endpoint exists so
 * the page can explain. If it cannot be reached, Confirm stays enabled and
 * the dialog says the server will refuse if the record is still in use.
 * Enforcing from here would make a network blip look like a policy.
 */
export default defineComponent({
    name: 'ConfirmDependencyModal',
    components: { ConfirmActionModal },
    props: {
        open: { type: Boolean, default: false },
        /** Where to ask. An empty string means "do not ask" — the clean case. */
        endpoint: { type: String, default: '' },
        /** The record, for the title and the fallback wording. */
        subject: { type: Object, default: null },
        title: { type: String, required: true },
        /** What the page says when nothing is using the record. */
        message: { type: String, default: '' },
        confirmLabel: { type: String, default: 'Delete' },
        /** What this record is called in a sentence, if the fetch fails. */
        noun: { type: String, default: 'record' },
        processing: { type: Boolean, default: false },
        /**
         * Hold Confirm for a reason of the page's own — the close-account
         * dialog disables it until a choice is made. Never the way the
         * blocking rule is applied; that is this component's own business.
         */
        confirmDisabled: { type: Boolean, default: false },
    },
    /**
     * `loaded` carries the report to the page.
     *
     * The close-account dialog needs it *outside* the slot — its Confirm is
     * held until a choice is made, and `confirm-disabled` is a prop
     * evaluated by the parent. Reading it off the slot would mean assigning
     * during render, which is a side effect in a template.
     */
    emits: ['close', 'confirm', 'loaded'],
    setup(props, { emit }) {
        const report = ref(null);
        const loading = ref(false);
        const failed = ref(false);

        const ask = async () => {
            report.value = null;
            failed.value = false;

            if (! props.endpoint) return;

            loading.value = true;

            try {
                const response = await fetch(props.endpoint, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });

                if (! response.ok) throw new Error(String(response.status));

                report.value = await response.json();
                emit('loaded', report.value);
            } catch {
                failed.value = true;
            } finally {
                loading.value = false;
            }
        };

        watch(() => props.open, (open) => {
            if (open) ask();
            else { report.value = null; failed.value = false; loading.value = false; emit('loaded', null); }
        }, { immediate: true });

        const entries = computed(() => report.value?.dependencies ?? []);
        const blocking = computed(() => entries.value.filter((e) => e.blocking));
        const advisory = computed(() => entries.value.filter((e) => ! e.blocking));
        const blocked = computed(() => Boolean(report.value?.blocked));

        // Disabled while the answer is unknown: confirming first would fire
        // a delete the server then refuses, and the reader would meet the
        // blocking "That did not go through" modal instead of this
        // breakdown — which is the experience this component exists to end.
        const disabled = computed(() => props.confirmDisabled || loading.value || blocked.value);

        const headline = computed(() => {
            if (loading.value) return 'Checking what else uses this…';
            if (blocked.value) return `This ${report.value?.subject?.noun ?? props.noun} cannot be deleted because it is still used by:`;
            return props.message;
        });

        return { report, loading, failed, entries, blocking, advisory, blocked, disabled, headline };
    },
    template: `
    <ConfirmActionModal
        :open="open"
        :processing="processing"
        :title="title"
        :message="headline"
        :confirm-label="confirmLabel"
        :confirm-disabled="disabled"
        tone="danger"
        icon="fa-solid fa-trash"
        @close="$emit('close')"
        @confirm="$emit('confirm')">

        <!-- What refuses the delete. Rose, because it is a refusal. -->
        <div v-if="blocking.length" class="mt-4 space-y-2 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-left">
            <div v-for="entry in blocking" :key="entry.label">
                <p class="text-sm font-bold text-rose-900">{{ entry.live }} {{ entry.label }}</p>
                <p v-if="entry.examples.length" class="text-xs text-rose-700">
                    {{ entry.examples.join(' · ') }}<span v-if="entry.count > entry.examples.length"> · and more</span>
                </p>
            </div>
            <p class="pt-1 text-xs text-rose-700">Reassign these first, then delete.</p>
        </div>

        <!-- What goes with the delete. Sky, because it is information: the
             delete is allowed and this is what it does. -->
        <div v-if="advisory.length" class="mt-4 space-y-2.5 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-left">
            <p class="text-xs font-bold uppercase tracking-wide text-sky-900">What happens to these</p>
            <div v-for="entry in advisory" :key="entry.label">
                <p class="text-sm font-bold text-sky-900">{{ entry.count }} {{ entry.label }}</p>
                <p v-if="entry.consequence" class="text-xs text-sky-800">{{ entry.consequence }}</p>
            </div>
        </div>

        <p v-if="failed" class="mt-4 text-left text-xs text-slate-500">
            Could not check what else uses this. The server will refuse the delete if it is still in use.
        </p>

        <!-- The page's own body: the close-account dialog hangs its choice
             here and reads the holdings off the report. -->
        <slot :report="report" :blocked="blocked"></slot>
    </ConfirmActionModal>
`,
});
