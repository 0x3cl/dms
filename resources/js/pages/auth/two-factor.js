import { Head, useForm } from '@inertiajs/vue3';
import { defineComponent } from 'vue';
import { organization } from '../../organization';

/**
 * The second step of a sign-in.
 *
 * One field, taking either a six-digit code or a recovery code, for the
 * reason the sign-in form takes one field for two identifiers: the server
 * can tell them apart by looking, and asking somebody to classify their own
 * credential before they may type it is work the application can do for
 * them.
 *
 * `inputmode="numeric"` without `type="number"` — a phone shows a keypad,
 * and a number input would refuse the recovery code this same box accepts.
 *
 * It draws its own narrow card rather than borrowing the sign-in page's
 * two-column layout: that page is an arrival, with the institute's name and
 * what the application is for, and this one is a single question asked of
 * somebody who has already answered all of that.
 */
export default defineComponent({
    name: 'TwoFactorChallenge',
    components: { Head },
    setup() {
        const form = useForm({ code: '' });

        return {
            form,
            org: organization,
            submit: () => form.post('/two-factor', { onFinish: () => form.reset('code') }),
        };
    },
    template: `
    <Head title="Two-step sign-in" />
    <main class="flex flex-1 items-center bg-slate-50 px-5 py-10">
        <section class="mx-auto w-full max-w-md rounded-2xl bg-white p-8 shadow-sm">
            <img :src="org.logo" :alt="org.logoAlt" class="h-12 w-12 object-contain" />
            <h1 class="mt-5 text-2xl font-bold uppercase tracking-wide text-slate-900">One more step</h1>
            <p class="mt-2 text-sm text-slate-600">
                Open your authenticator app and enter the six-digit code for {{ org.label }}. If your phone is not to hand, type one of your recovery codes instead.
            </p>
            <form class="mt-6 space-y-5" @submit.prevent="submit">
                <label class="block">
                    <span class="text-sm font-semibold text-slate-700">Code</span>
                    <input
                        v-model="form.code"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        autofocus
                        class="field text-center text-lg tracking-[.4em]"
                        :class="{ 'border-rose-500': form.errors.code }"
                        placeholder="000000" />
                    <p v-if="form.errors.code" class="error">{{ form.errors.code }}</p>
                </label>
                <button type="submit" :disabled="form.processing" class="w-full rounded-lg bg-[#00aeef] px-4 py-2.5 text-sm font-bold text-white transition hover:bg-[#009bd8] disabled:opacity-60">
                    {{ form.processing ? 'Checking…' : 'Sign in' }}
                </button>
            </form>
        </section>
    </main>
`,
});
