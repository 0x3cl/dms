import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/**
 * The idle session, watched from the page.
 *
 * `config/session.php` is what actually ends a session, and it slides its own
 * expiry forward on every request — so the enforcement needs nothing from the
 * browser at all. What the browser owes the reader is *notice*: a timeout
 * nobody was warned about is indistinguishable from a crash, and on this
 * application it lands on somebody halfway through tagging recipients.
 *
 * So this counts down to `auth.expires_at`, the server's own answer, and never
 * to an idea of "idle" of its own. An activity tracker watching the pointer and
 * the keyboard is a second definition of the same thing and it disagrees with
 * the first in both directions: the framework slides the expiry on requests a
 * page makes by itself — the Backups screen polls every five seconds while a
 * run is moving — so a tracker warns somebody whose session is in no danger,
 * and a page left open through a clock change or a laptop suspend promises a
 * minute to somebody whose session has already gone.
 *
 * It is deliberately not a composable per page. It is started once in app.js,
 * beside ToastStack and for the same reason: the thing it watches outlives
 * every individual visit.
 */

/** How long before expiry the dialog opens. */
const WARN_BEFORE = 60_000;

/**
 * How often the remaining time is recomputed. A second is what the countdown
 * is drawn in; anything finer is a repaint nobody can read.
 */
const TICK = 1_000;

/**
 * The key the tabs talk over. A reader with the register open in one tab and a
 * document in another is one person with one session, so a Stay signed in
 * clicked anywhere has to settle all of them — otherwise the quiet tabs go on
 * counting down to an expiry that has already moved and the first one to reach
 * zero signs the whole person out.
 */
const CHANNEL = 'dms.session';

const remaining = ref(null);
const warning = ref(false);

/**
 * Work that has to reach the server before the session ends.
 *
 * The editor's `router.on('before')` hook already flushes an unsaved draft on
 * any visit, and the sign-out *is* a visit — but both requests are then in
 * flight at once and the server is free to process the logout first, which
 * ends the session the autosave was going to be written under. The draft is
 * then lost in exactly the case the dialog promises it is kept.
 *
 * So a flush is registered rather than inferred, and the sign-out waits for it.
 * A set, because the registration belongs to whatever is open; nothing here
 * knows an editor exists.
 */
const flushes = new Set();

/**
 * Register work to finish before signing out. Returns the unregister, to be
 * called from the page's own unmount.
 */
export const flushBeforeSignOut = (flush) => {
    flushes.add(flush);

    return () => flushes.delete(flush);
};

let timer = null;
let started = false;

/** Milliseconds until the server says this session goes stale, or null. */
const expiresAt = () => {
    const value = usePage().props?.auth?.expires_at;

    return typeof value === 'number' ? value : null;
};

/**
 * Ask the server for nothing in particular, which is the whole point: any
 * authenticated request slides the session, and a reload of no props is the
 * cheapest one this application can make. Inertia's response then carries a
 * fresh `expires_at`, so the countdown corrects itself rather than being told
 * what to think.
 */
export const keepAlive = () => {
    warning.value = false;

    window.localStorage.setItem(CHANNEL, 'alive:' + Date.now());

    router.reload({ only: [] });
};

/**
 * Leave deliberately, which is what the countdown reaching zero means.
 *
 * A POST to /logout rather than waiting for the session to lapse on its own:
 * the session row is then gone rather than merely stale, the next tab's visit
 * is answered by the login page instead of a 419, and the cookie is cleared on
 * a machine somebody has walked away from — which is the case the window exists
 * for.
 */
export const signOut = async () => {
    stop();

    window.localStorage.setItem(CHANNEL, 'out:' + Date.now());

    /*
     * Settled rather than all: a flush that fails must not strand somebody on
     * a page whose session is already over. The draft is the thing being
     * protected and a failed save has already lost it — refusing to sign out
     * as well would only add a tab that no longer works.
     */
    await Promise.allSettled([...flushes].map((flush) => flush()));

    router.post('/logout', { expired: true }, { replace: true });
};

const tick = () => {
    const at = expiresAt();

    if (at === null) {
        // Signed out, or a page that shares no auth: there is nothing to count.
        remaining.value = null;
        warning.value = false;

        return;
    }

    const left = at - Date.now();

    remaining.value = left;

    if (left <= 0) {
        signOut();

        return;
    }

    warning.value = left <= WARN_BEFORE;
};

const stop = () => {
    window.clearInterval(timer);
    timer = null;
};

export const watchSession = () => {
    if (started) return;

    started = true;

    timer = window.setInterval(tick, TICK);
    tick();

    /*
     * A navigation is itself a request, so it has already slid the expiry —
     * reading the new prop immediately is what closes a dialog that opened a
     * moment before somebody clicked something.
     */
    router.on('finish', () => tick());

    /*
     * The other tabs. `storage` fires in every tab *but* the one that wrote,
     * which is exactly the audience: the tab that clicked Stay has already
     * reloaded and knows.
     */
    window.addEventListener('storage', (event) => {
        if (event.key !== CHANNEL || event.newValue === null) return;

        if (event.newValue.startsWith('out:')) {
            stop();
            window.location.assign('/login?expired=1');

            return;
        }

        warning.value = false;
        router.reload({ only: [] });
    });

    /*
     * A machine that was asleep wakes with a countdown minutes past zero, and
     * the interval that should have noticed never ran. Re-reading on wake is
     * what turns that into an honest "you were signed out" rather than a tab
     * that sits there claiming four minutes left.
     */
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') tick();
    });
};

/** Seconds left, floored at nought, for the dialog to draw. */
export const secondsLeft = computed(
    () => (remaining.value === null ? null : Math.max(0, Math.ceil(remaining.value / 1000))),
);

export const sessionWarning = warning;
