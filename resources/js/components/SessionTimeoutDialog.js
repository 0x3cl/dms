import { defineComponent, computed } from 'vue';
import { keepAlive, secondsLeft, sessionWarning, signOut } from '../session';

/**
 * The minute's notice before an idle session ends.
 *
 * Built on none of the shared modal components on purpose. Every one of those
 * is dismissed by Escape or by a click on the scrim, and the whole point of
 * this one is that walking away from it has a consequence — a dialog that
 * closes itself when brushed would leave somebody looking at a page whose
 * session dies silently behind it a minute later. There are exactly two ways
 * out and both are answers: stay, or go now.
 *
 * It is mounted in app.js rather than on a page, because the thing it watches
 * outlives every visit. See resources/js/session.js for why the countdown
 * reads the server's own expiry rather than watching the mouse.
 */
export default defineComponent({
    name: 'SessionTimeoutDialog',
    setup() {
        /*
         * m:ss rather than a bare count of seconds. "58" is read as a number
         * and "0:58" as a clock, and the reader is being asked how long they
         * have rather than how many of something there are.
         */
        const clock = computed(() => {
            const left = secondsLeft.value ?? 0;
            const seconds = left % 60;

            return Math.floor(left / 60) + ':' + String(seconds).padStart(2, '0');
        });

        return { clock, keepAlive, open: sessionWarning, secondsLeft, signOut };
    },
    template: `
    <transition
        enter-active-class="transition duration-150 ease-out"
        enter-from-class="opacity-0"
        leave-active-class="transition duration-150 ease-in"
        leave-to-class="opacity-0"
    >
        <div v-if="open" class="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-5" role="alertdialog" aria-modal="true" aria-labelledby="session-timeout-title">
            <section class="w-full max-w-md overflow-hidden rounded-3xl bg-white shadow-2xl">
                <div class="px-7 pt-7 sm:px-9 sm:pt-9">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-amber-100 text-2xl text-amber-700">
                        <i class="fa-solid fa-clock" aria-hidden="true"></i>
                    </div>
                    <h2 id="session-timeout-title" class="mt-5 text-2xl font-bold uppercase tracking-wide text-slate-900">Still there?</h2>
                    <p class="mt-2 leading-7 text-slate-600">
                        You will be signed out in
                        <!-- aria-live, because a countdown that only changes
                             visually is a deadline a screen-reader user is
                             never told about. Polite rather than assertive:
                             the heading has already interrupted them. -->
                        <strong class="tabular-nums text-slate-900" aria-live="polite">{{ clock }}</strong>
                        because this session has been idle.
                    </p>
                    <p class="mt-3 text-sm text-slate-500">Anything you have typed into a document editor is saved as a draft and will be waiting when you sign back in.</p>
                </div>
                <div class="mt-7 flex flex-col gap-3 bg-slate-50 px-7 py-5 sm:flex-row-reverse sm:px-9">
                    <button type="button" class="inline-flex h-11 flex-1 items-center justify-center gap-2 rounded-lg bg-[#00aeef] px-5 text-sm font-bold text-white transition hover:bg-[#009bd8]" @click="keepAlive">
                        <i class="fa-solid fa-rotate-right" aria-hidden="true"></i>
                        Stay signed in
                    </button>
                    <button type="button" class="inline-flex h-11 items-center justify-center gap-2 rounded-lg border border-slate-300 bg-white px-5 text-sm font-bold text-slate-700 transition hover:bg-slate-50" @click="signOut">
                        Sign out now
                    </button>
                </div>
            </section>
        </div>
    </transition>
`,
});
