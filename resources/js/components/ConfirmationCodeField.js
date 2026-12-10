import { computed, defineComponent, ref, watch } from 'vue';
import { csrfHeaders } from '../csrf';

/**
 * The four-digit code a dialog makes somebody type before it will go ahead.
 *
 * **One component, because there is one rule.** The code is minted by the
 * server, held in the session, spent on use, and the endpoint underneath the
 * dialog refuses a request whose code does not match — see
 * `App\Services\Files\DeletionConfirmation`. A code the page invented and
 * checked itself would be a label on a button: the request still goes through
 * on its own, so a replayed form, a script or a stale tab bypasses the whole
 * control. This component therefore *asks* for a code and never makes one up,
 * and refuses rather than guesses when the request fails — a dialog showing a
 * code the server does not know confirms nothing and fails at the last step.
 *
 * It lives apart from `ConfirmDeleteModal` because three acts now carry a code —
 * erasing something permanently, withdrawing a document from the register, and
 * deleting a backup archive — and they are confirmed in three different
 * dialogs. Copying the fetch, the mismatch rule and the markup into each would
 * be three statements of one rule, which is how the second one quietly stops
 * matching the server.
 *
 * The parent owns the typed value (`v-model`) and is told separately whether
 * it matches (`@update:valid`), because what the parent does with "not yet
 * valid" is its own business: every caller so far disables its confirm button,
 * but the component does not assume it.
 */
export default defineComponent({
    name: 'ConfirmationCodeField',
    emits: ['update:modelValue', 'update:valid'],
    props: {
        /**
         * Whether the dialog holding this is open.
         *
         * A fresh code is issued on each open, so a dialog abandoned and
         * reopened cannot be confirmed with the number still on screen from
         * last time — the server replaces the stored code on every issue, so
         * an old one would fail anyway, and showing it would be a lie.
         */
        active: { type: Boolean, default: false },
        /** What the code is being issued for, e.g. 'purge' or 'withdraw'. */
        purpose: { type: String, required: true },
        /**
         * Where a code is minted.
         *
         * A prop rather than a constant, because the minting route is gated on
         * the permission of the act it confirms: `/files/confirm-code` carries
         * `files.delete`, so a backups administrator who does not also hold a
         * checkbox in the file manager would get no code at all — a security
         * control whose front end silently stops working, which is the one
         * failure this component exists to prevent.
         *
         * The default is the file manager's, which is where two of the three
         * purposes are confirmed.
         */
        endpoint: { type: String, default: '/files/confirm-code' },
        /** The typed value, owned by the parent. */
        modelValue: { type: String, default: '' },
        /** Shown under the field — the server's own refusal, when it comes. */
        error: { type: String, default: '' },
    },
    setup(props, { emit }) {
        const issued = ref('');
        const loading = ref(false);
        const failed = ref('');

        const typed = computed({
            get: () => props.modelValue,
            set: (value) => emit('update:modelValue', value.replace(/\D/g, '').slice(0, 4)),
        });

        const matches = computed(() => issued.value !== '' && props.modelValue === issued.value);
        const mismatch = computed(() => props.modelValue.length === 4 && ! matches.value);

        watch(matches, (value) => emit('update:valid', value), { immediate: true });

        const issue = async () => {
            loading.value = true;
            failed.value = '';
            issued.value = '';
            emit('update:modelValue', '');

            try {
                const response = await fetch(props.endpoint, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/x-www-form-urlencoded',
                        // See resources/js/csrf.js — the cookie, not the meta
                        // tag, which goes stale in a tab left open across a
                        // session regeneration.
                        ...csrfHeaders(),
                    },
                    credentials: 'same-origin',
                    body: new URLSearchParams({ purpose: props.purpose }),
                });

                if (! response.ok) throw new Error('code');

                issued.value = (await response.json()).code;
            } catch {
                failed.value = 'A confirmation code could not be issued. Close this and try again.';
            } finally {
                loading.value = false;
            }
        };

        watch(() => props.active, (active) => {
            if (active) issue();
        }, { immediate: true });

        return { failed, issued, loading, matches, mismatch, typed };
    },
    template: `
    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
        <div class="flex items-center justify-between gap-4">
            <div class="min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-[.12em] text-slate-500">Type this code to confirm</p>
                <p v-if="loading" class="mt-1 text-sm text-slate-500">Issuing a code…</p>
                <p v-else-if="failed" class="mt-1 text-sm font-semibold text-rose-600">{{ failed }}</p>
                <p v-else class="mt-0.5 font-mono text-xl font-bold tracking-[0.3em] text-slate-900" aria-label="Confirmation code">{{ issued }}</p>
            </div>
            <label class="shrink-0">
                <span class="sr-only">Confirmation code</span>
                <input
                    v-model="typed"
                    inputmode="numeric"
                    autocomplete="off"
                    maxlength="4"
                    placeholder="0000"
                    :disabled="loading || failed !== ''"
                    class="field !mt-0 w-28 text-center font-mono text-lg tracking-[0.25em]"
                    :class="{ 'border-rose-500': mismatch }" />
            </label>
        </div>
        <p v-if="mismatch" class="error mt-2">That does not match the code above.</p>
        <p v-if="error" class="error mt-2">{{ error }}</p>
    </div>
`,
});
