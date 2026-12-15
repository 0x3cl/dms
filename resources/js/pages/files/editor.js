import { computed, defineComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import Button from '../../components/Button';
import ConfirmActionModal from '../../components/ConfirmActionModal';
import FeedbackModal from '../../components/FeedbackModal';
import RichTextEditor from '../../components/RichTextEditor';
import SheetEditor from '../../components/SheetEditor';
import { csrfHeaders } from '../../csrf';
import { editorReturn } from '../../editorReturn';
import { pushToast } from '../../components/ToastStack';
import { flushBeforeSignOut } from '../../session';

/**
 * The document editor, and the two different promises its buttons make.
 *
 * **Autosave keeps the work. Save this version ends the edit.** Nothing on this
 * page blurs that line: the autosave writes a draft row only this person can
 * see, which no trail records and from which no byte is ever served, while
 * `Save this version` goes through `FileManager::replace()` and produces an
 * ordinary version N+1 — the same thing the Replace dialog produces, because it
 * is the same act. The status line says which state the page is in at all
 * times, because an editor that *might* have saved is worse than one that
 * plainly has not.
 *
 * Three decisions about the autosave are worth knowing.
 *
 * **It is a `fetch`, never an Inertia visit.** It fires every couple of
 * seconds; a visit would re-render the page, re-run its props — re-reading the
 * document off the disk and converting it — and push an entry into the
 * browser's history for every pause in somebody's typing.
 *
 * **It is debounced and also floored.** Two seconds after the last keystroke,
 * and at most twenty seconds without one while the document is dirty: a
 * debounce alone never fires for somebody who types continuously for an hour,
 * which is exactly the person with the most to lose.
 *
 * **A workbook's is prompt, and that is the same rule rather than an
 * exception to it.** The debounce exists to stop a request per keystroke, and
 * only one of these two surfaces has keystrokes: an edit to a grid arrives
 * whole — a cell is committed with Enter, with Tab, or by clicking elsewhere
 * — so the person has already debounced it and the wait buys nothing. It
 * costs something real instead. Nothing in the browser evaluates a formula
 * (see `SheetEditor` for why there is one evaluator and why it is the one
 * that will write the file), so the answers come back on this response: two
 * seconds of debounce is two seconds of a sum somebody has just typed sitting
 * on screen without its answer, under a spinner saying so.
 *
 * **It is flushed on the way out.** `beforeunload` posts what is unsaved with
 * `keepalive`, so closing the tab mid-sentence keeps the sentence, and the
 * browser's own "leave this page?" prompt is still raised, because a flush is
 * not a guarantee.
 */

const AUTOSAVE_IDLE = 2000;
const SHEET_IDLE = 300;
const AUTOSAVE_FLOOR = 20000;

const clock = (value) => {
    if (! value) return '';

    const at = new Date(value);

    return Number.isNaN(at.getTime())
        ? ''
        : at.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
};

const readableSize = (bytes) => {
    if (! bytes && bytes !== 0) return '';

    const units = ['B', 'KB', 'MB', 'GB'];
    let size = bytes;
    let unit = 0;

    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit += 1;
    }

    return `${size >= 10 || unit === 0 ? Math.round(size) : size.toFixed(1)} ${units[unit]}`;
};

export default defineComponent({
    name: 'DocumentEditorPage',
    components: { Head, Link, Button, ConfirmActionModal, FeedbackModal, RichTextEditor, SheetEditor },
    props: {
        file: { type: Object, required: true },
        format: { type: String, default: null },
        formatLabel: { type: String, default: null },
        isExact: { type: Boolean, default: false },
        body: { type: String, default: '' },
        draft: { type: Object, default: null },
        can: { type: Object, default: () => ({ save: false }) },
        refusal: { type: String, default: null },
        limits: { type: Object, default: () => ({}) },
        returnUrl: { type: String, default: '/files' },
        typography: { type: Object, default: () => ({ families: [], sizes: [] }) },
        /** Which way up the paper is, and what it may be. */
        orientation: { type: String, default: 'portrait' },
        orientations: { type: Array, default: () => ['portrait', 'landscape'] },
        /**
         * Which sheet, and the sheets on offer with the pixels they are drawn
         * at — stated by the server, because the same numbers in twips are
         * what the writer puts in the file.
         */
        paper: { type: String, default: 'letter' },
        papers: {
            type: Array,
            default: () => ([{ value: 'letter', label: 'Letter', width: 816, height: 1056 }]),
        },
        /** The grid editor's own vocabulary; see the controller's `grid` prop. */
        grid: { type: Object, default: () => ({ families: [], sizes: [], formats: [] }) },
        /** True when the server's hold sent this reader back here. */
        held: { type: Boolean, default: false },
        /** Where they were going when it did, so the dialog can finish it. */
        heldFrom: { type: String, default: null },
    },
    setup(props) {
        /*
         * Where Back goes, and where a saved version lands.
         *
         * The server's `return_url` is a *guess* — the document's page for a
         * tracked file, the containing folder otherwise — and it has to be,
         * because the editor can be opened from a bookmark, a second tab or a
         * reload, none of which has a history to go back through. Where there
         * **is** a history, the note each door leaves is better than the
         * guess: somebody who opened this from My Files was previously put on
         * a document page they had not asked to see, and a save dropped them
         * there too. Resolved once, on arrival, rather than read per click,
         * so opening a second editor in another tab cannot move this one's
         * Back button under the reader.
         */
        const backTo = editorReturn(window.location.pathname, props.returnUrl);

        /*
         * The `error` flash, which `AdminShell` normally answers.
         *
         * This page is deliberately outside the shell, so the one mechanism it
         * loses by leaving has to be put back rather than quietly dropped: a
         * refusal nobody is shown is a refusal the reader acts as though never
         * happened. Only this half — a success is a toast raised by
         * `ToastStack`, which is mounted in `app.js` and reaches every page.
         */
        const page = usePage();
        const refused = ref('');

        watch(() => page.props.flash, (flash) => {
            if (flash?.error) refused.value = flash.error;
        }, { immediate: true });

        /*
         * A draft, where there is one, is what the editor opens on — not the
         * stored version.
         *
         * The other way round is the tempting one and it quietly loses work:
         * somebody who closed the tab yesterday comes back, sees the document
         * as it was *before* their afternoon, types one word and autosaves that
         * over their own draft. Opening on the draft and saying so, with the
         * stored version one click away, is the arrangement where nothing is
         * lost by doing the obvious thing.
         */
        const contents = ref(props.draft?.body ?? props.body ?? '');
        const onDraft = ref(props.draft !== null);

        const dirty = ref(false);
        const saving = ref(false);

        /*
         * The answers to a workbook's formulas, which arrive on the way back
         * from the autosave.
         *
         * The grid never evaluates anything — see `SheetEditor` for why there
         * is one evaluator and why it is on the server — so this is where its
         * numbers come from, and `calculating` is what lets the page say that
         * an answer is a moment out of date rather than wrong.
         */
        const values = ref({});

        /*
         * Setting up the page is an edit, so either control marks the document
         * dirty and rides with the autosave and the commit — both are
         * properties of the section rather than of the body, which is why they
         * travel beside the text rather than in it.
         */
        const way = ref(props.orientation);
        const sheet = ref(props.paper);

        watch([way, sheet], () => {
            dirty.value = true;
            schedule();
        });
        const savedAt = ref(props.draft?.saved_at ?? null);
        const failed = ref(false);

        /*
         * True only while an answer is actually outstanding.
         *
         * It was `dirty || saving`, which went wrong in the one state where
         * the page had something to say: a failed autosave leaves the
         * document dirty for as long as the connection is down, so the grid
         * went on claiming it was calculating about a request that had
         * already given up — while the status line two inches away said the
         * draft could not be saved. A spinner that never stops is read as
         * the application having hung, which is the opposite of what the
         * failure actually means, and it is the one reading that stops
         * somebody trusting the number underneath it.
         *
         * It still covers every edit rather than only the ones that change
         * an answer, because the page cannot tell a formula from a label —
         * that is exactly the knowledge it does not have. With the prompt
         * schedule above that is a flicker rather than a claim.
         */
        const calculating = computed(
            () => props.format === 'sheet' && ! failed.value && (dirty.value || saving.value),
        );

        let idleTimer = null;
        let floorTimer = null;

        const stale = computed(() => props.draft?.is_stale === true);

        const status = computed(() => {
            if (! props.can.save) return 'Read-only';
            if (saving.value) return 'Saving…';
            if (failed.value) return 'Draft could not be saved';
            if (dirty.value) return 'Unsaved changes';
            if (savedAt.value) return `Draft saved ${clock(savedAt.value)}`;

            return 'No changes yet';
        });

        const statusTone = computed(() => {
            if (! props.can.save) return 'text-slate-500';
            if (failed.value) return 'text-rose-600';
            if (dirty.value || saving.value) return 'text-amber-600';

            return 'text-emerald-600';
        });

        const clearTimers = () => {
            if (idleTimer) clearTimeout(idleTimer);
            if (floorTimer) clearTimeout(floorTimer);
            idleTimer = null;
            floorTimer = null;
        };

        /** One autosave. `keepalive` so the unload flush survives the tab closing. */
        const persist = async ({ keepalive = false } = {}) => {
            if (! props.can.save || ! dirty.value) return;

            clearTimers();
            saving.value = true;

            // Captured before the await: what is sent is what was dirty, so a
            // keystroke arriving mid-flight leaves the page dirty rather than
            // being marked saved by this response.
            const sent = contents.value;

            try {
                const response = await fetch('/files/editor/draft', {
                    method: 'POST',
                    keepalive,
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        ...csrfHeaders(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        public_id: props.file.public_id,
                        format: props.format,
                        body: sent,
                        orientation: way.value,
                        paper: sheet.value,
                    }),
                });

                if (! response.ok) throw new Error(`HTTP ${response.status}`);

                const payload = await response.json();

                savedAt.value = payload.saved_at;
                failed.value = false;
                onDraft.value = true;

                if (payload.values) values.value = payload.values;

                if (sent === contents.value) dirty.value = false;
            } catch {
                /*
                 * Reported on the status line rather than as a toast. An
                 * autosave fails on a dropped wifi connection and then succeeds
                 * two seconds later, and a toast per failure would bury the
                 * screen in notices about something that fixed itself. The line
                 * stays red for as long as it is true, which is the honest
                 * signal, and the retry below keeps trying.
                 */
                failed.value = true;
            } finally {
                saving.value = false;

                if (dirty.value) schedule();
            }
        };

        const schedule = () => {
            if (! props.can.save) return;

            clearTimers();
            idleTimer = setTimeout(() => persist(), props.format === 'sheet' ? SHEET_IDLE : AUTOSAVE_IDLE);
            floorTimer = setTimeout(() => persist(), AUTOSAVE_FLOOR);
        };

        watch(contents, () => {
            if (! props.can.save) return;

            dirty.value = true;
            schedule();
        });

        /** Go back to the stored version, throwing the draft away. */
        const discarding = ref(false);
        const discard = async () => {
            clearTimers();

            try {
                await fetch('/files/editor/draft', {
                    method: 'DELETE',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        ...csrfHeaders(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ public_id: props.file.public_id }),
                });

                contents.value = props.body ?? '';
                // Set after the assignment, which the watcher has just marked
                // dirty: the document now matches the stored version, so there
                // is nothing to save.
                dirty.value = false;
                onDraft.value = false;
                savedAt.value = null;
                failed.value = false;
                discarding.value = false;

                pushToast({
                    title: 'Unsaved changes discarded',
                    message: `The editor is back to the current version, version ${props.file.version}.`,
                    tone: 'success',
                });
            } catch {
                discarding.value = false;
                pushToast({
                    title: 'The draft could not be discarded',
                    message: 'Check your connection and try again.',
                    tone: 'error',
                });
            }
        };

        /*
         * The commit, which *is* an Inertia visit: it changes the file, so the
         * page it lands on has to be re-rendered from the server — the version
         * number, the stored contents and the empty draft all change.
         */
        const form = useForm({ note: '' });
        const committing = ref(false);

        const commit = () => {
            form.transform(() => ({
                public_id: props.file.public_id,
                format: props.format,
                body: contents.value,
                note: form.note,
                orientation: way.value,
                paper: sheet.value,
                /*
                 * Sent, rather than navigated to afterwards, so the success
                 * flash lands on the page the reader ends up on. A second
                 * client-side visit would consume the flash on the way past.
                 * The server refuses anything that is not a path on this
                 * site — a return target is a redirect, and a redirect taken
                 * from the page is an open redirect unless the server says
                 * otherwise.
                 */
                return_to: backTo,
            })).post('/files/editor/save', {
                preserveScroll: true,
                onSuccess: () => {
                    clearTimers();
                    dirty.value = false;
                    onDraft.value = false;
                    savedAt.value = null;
                    committing.value = false;
                    form.reset();
                },
                /*
                 * A refused commit stays on screen.
                 *
                 * This used to close the dialog, which put the one explanation
                 * of what went wrong — `form.errors.body`, rendered inside it
                 * — behind a dialog that was no longer there. So a refusal
                 * looked identical to a save that had worked and produced no
                 * version: nothing moved, nothing was said, and the document
                 * was still at the version it started at. That is what was
                 * reported, and a refusal nobody can see is the worst
                 * available answer to any of the three reasons there are for
                 * one — the ability was taken away mid-edit, the document was
                 * too large, or the bytes could not be written.
                 *
                 * The toast as well as the message in the dialog, because the
                 * dialog has to be scrolled to its field and the toast does
                 * not, and `ToastStack` is mounted outside the page.
                 */
                onError: (errors) => {
                    committing.value = true;

                    pushToast({
                        title: 'This version was not saved',
                        message: Object.values(errors ?? {})[0]
                            ?? 'The document is unchanged. Your draft is still here.',
                        tone: 'error',
                    });
                },
            });
        };

        /*
         * Leaving the *document* — a typed address, a reload, a closed tab.
         *
         * Nothing on the page can intercept those, so the browser's own
         * prompt is the only thing there is, and it is raised **only where
         * something would actually be lost**: keystrokes the autosave has
         * not written yet.
         *
         * It used to be raised for an open draft as well, on the reasoning
         * that somebody typing another address should not walk out of an
         * unfinished edit without being asked. That reasoning was about
         * *awareness* and the prompt was answering it with a warning about
         * *loss* — and the warning was false. A draft is written to the
         * server; a reload reopens the editor on it and says so, which is
         * the whole point of a draft. So the commonest thing anybody does to
         * a page they are working on, refreshing it, raised a dialog saying
         * their information might not be saved, about information that was.
         * A prompt that cries wolf on every refresh is one nobody reads on
         * the occasion it is telling the truth.
         *
         * Nothing is given up by narrowing it, because the awareness half
         * was never this prompt's job in the first place: `HoldTheOpenEditor`
         * redirects every navigation elsewhere in the application back here
         * while a draft is open, and `leavingTo` is the dialog that then
         * states both true things. This covers only what that middleware
         * cannot see — the tab closing — and there the draft survives.
         */
        const leaving = (event) => {
            if (! guarding.value || ! dirty.value) return;

            persist({ keepalive: true });

            // The flush is best-effort, so the browser's own prompt stays.
            event.preventDefault();
            event.returnValue = '';
        };

        /*
         * Leaving with work that is not a version yet.
         *
         * The draft is kept either way — that is the whole point of a draft —
         * so this is not the browser's "are you sure" and must not read like
         * one. What somebody actually needs to know on the way out is which
         * of two true things is the case: the document on the register is
         * still at version N, and what they typed is still here when they
         * come back. Said once, on the way out, with both answers on it.
         *
         * **Keeping is the default and discarding is the deliberate act.**
         * The reverse arrangement — a dialog whose obvious button throws the
         * work away — is how somebody loses an afternoon to muscle memory,
         * which is the same reasoning that decides where a confirmation code
         * is asked for and where it is not.
         */
        const leavingTo = ref(null);
        const guarding = ref(true);

        const unsaved = computed(() => dirty.value || onDraft.value);

        /*
         * The same dialog answers two arrivals, and only one of them needs
         * explaining. Somebody who clicked Back knows why they are being
         * asked; somebody the server redirected has just been moved off a
         * page they asked for, and a dialog that does not say so reads as
         * the application refusing to navigate.
         */
        const leavingMessage = computed(() => {
            const cost = `Leaving now throws away everything typed since version ${props.file.version}. `
                + `Nothing here is kept and the document stays at version ${props.file.version}. `
                + `Save this version first if you want to keep the work.`;

            return props.held
                ? `This document has changes you have not saved, so you were brought back to it. ${cost}`
                : cost;
        });

        /**
         * Let go of the server's hold.
         *
         * The page's own guards are courtesy; the hold in
         * `HoldTheOpenEditor` is the rule, and it has to be released
         * deliberately or the dialog's "leave and keep it" would redirect
         * straight back here — a dialog that cannot be answered.
         */
        const release = async () => {
            try {
                await fetch('/files/editor/release', {
                    method: 'POST',
                    headers: { Accept: 'application/json', ...csrfHeaders() },
                    credentials: 'same-origin',
                });
            } catch {
                /* The hold releases itself once the draft is gone, and a
                   reload is always a way out; a failure here is not worth
                   a notice. */
            }
        };

        /** Leave, with both guards down so the visit is not intercepted again. */
        const departTo = (target) => {
            // One flag lowers the click guard and the visit guard, and it is
            // never raised again, because the page is on its way out.
            guarding.value = false;
            leavingTo.value = null;

            router.visit(target || backTo);
        };

        /*
         * Leaving means leaving the work behind, and there is no third
         * answer.
         *
         * It briefly offered one — leave and keep the draft for later — and
         * that is the arrangement that makes the hold meaningless: a draft
         * somebody has walked away from holds the editor open against
         * everything they do next, and the way out of that is to come back
         * and deal with it rather than to collect another one. Two answers,
         * and both are final: finish it, or let it go.
         */
        const discardAndLeave = async () => {
            const target = leavingTo.value;

            // The hold releases itself once the draft is gone, but the
            // release is explicit anyway: relying on a side effect of
            // another endpoint is how the two drift apart.
            await discard();
            await release();
            departTo(target);
        };

        /*
         * An in-app navigation is the other way off this page, and
         * `beforeunload` never fires for one — Inertia replaces the component
         * without the document reloading. Without this, clicking a sidebar
         * entry mid-sentence lost everything since the last autosave.
         */
        let detach = null;

        /*
         * The guard, caught at the click rather than only at the visit.
         *
         * Inertia's `before` hook is the tidy place for this and it is not
         * enough on its own: it sees a visit the router starts, so a plain
         * anchor, a middle-click-turned-navigation or anything that routes
         * by another path leaves without ever reaching it — and a guard that
         * holds for some of the doors is worse than none, because somebody
         * learns to trust it. A capture-phase listener on the document runs
         * **before** the Link's own handler, so one rule covers every link on
         * the page whatever it is made of.
         *
         * Only a left click with no modifier. Ctrl-click and middle-click
         * open a new tab, which leaves this editor exactly where it is, and
         * intercepting those would be stopping something that costs nothing.
         */
        const interceptClick = (event) => {
            if (! guarding.value || ! unsaved.value) return;
            if (event.defaultPrevented || event.button !== 0) return;
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

            const anchor = event.target instanceof Element
                ? event.target.closest('a[href]')
                : null;

            if (! anchor) return;

            const href = anchor.getAttribute('href') ?? '';

            // Only somewhere else on this site. An external link, a download
            // and an in-page `#anchor` are each either harmless or not ours
            // to cancel, and `target="_blank"` keeps this page open anyway.
            if (! href.startsWith('/') || href.startsWith('//')) return;
            if (anchor.target === '_blank' || anchor.hasAttribute('download')) return;

            event.preventDefault();
            event.stopPropagation();

            leavingTo.value = href;
        };

        /*
         * The browser's own Back button, which neither guard above can see:
         * no click happens and Inertia restores a history entry without
         * firing `before`.
         *
         * So a duplicate entry is pushed the moment there is something
         * unsaved — same URL, same state, so nothing about the page changes
         * — and Back consumes *that* instead of leaving. The handler pushes
         * another and asks the same question the other two doors ask.
         *
         * This is the one guard that is best-effort rather than certain: a
         * long press on Back offers a list and jumping three entries down it
         * skips the seal. The draft is safe in every case — it is on the
         * server — so the cost of the gap is an unannounced exit, not lost
         * work.
         */
        const sealHistory = () => {
            if (! guarding.value || ! unsaved.value) return;

            window.history.pushState(window.history.state, '', window.location.href);
        };

        const returning = () => {
            if (! guarding.value || ! unsaved.value) return;

            sealHistory();
            leavingTo.value = backTo;
        };

        // Sealed when the work appears rather than on mount, because a
        // document opened and not yet touched has nothing to guard — and an
        // entry pushed for every editor anybody merely looked at would make
        // Back stop working on pages where it should not.
        watch(unsaved, (now) => {
            if (now) sealHistory();
        }, { immediate: true });

        let releaseFlush = null;

        onMounted(() => {
            /*
             * Sent back here by the hold. The dialog opens on arrival with
             * the page they were trying to reach already in hand, so the
             * redirect reads as a question rather than as the application
             * refusing to navigate.
             */
            if (props.held) leavingTo.value = props.heldFrom || backTo;

            /*
             * An idle session can end under an open editor, and up to twenty
             * seconds of typing can be waiting on the autosave floor when it
             * does. The hook below flushes on any visit — including the
             * sign-out, which is one — but both requests would then be in
             * flight at once and the server may process the logout first,
             * ending the session the draft was to be written under. Awaited
             * instead, so the dialog's promise that the draft is kept is true.
             */
            releaseFlush = flushBeforeSignOut(() => (dirty.value ? persist() : Promise.resolve()));

            window.addEventListener('beforeunload', leaving);
            window.addEventListener('popstate', returning);
            document.addEventListener('click', interceptClick, true);
            detach = router.on('before', (event) => {
                if (dirty.value) persist({ keepalive: true });

                if (! guarding.value || ! unsaved.value) return;

                /*
                 * Only a **GET**. The commit is a POST and the redirect it
                 * answers with is followed inside one visit, so neither
                 * reaches here — a guard that stopped them would be a guard
                 * against saving, which is the opposite of its job.
                 */
                const visit = event.detail?.visit;

                if (! visit || String(visit.method).toLowerCase() !== 'get') return;

                leavingTo.value = visit.url?.href ?? String(visit.url ?? '');

                // Cancels the visit. Inertia reads a literal `false` and
                // nothing else, which is why this is not `return !unsaved`.
                return false;
            });
        });

        onBeforeUnmount(() => {
            window.removeEventListener('beforeunload', leaving);
            window.removeEventListener('popstate', returning);
            document.removeEventListener('click', interceptClick, true);
            if (detach) detach();
            if (releaseFlush) releaseFlush();
            clearTimers();
        });

        /*
         * The fidelity notice, folded.
         *
         * It is the one notice that is true of *every* Word document, so it is
         * on screen for almost everybody who opens this page — and at full
         * length it is three lines of the writing surface. The headline alone
         * is the part that has to be read before the first keystroke; the list
         * of what Word holds and this does not is the part somebody reads once
         * and then wants out of the way.
         */
        const fidelity = ref(false);

        return {
            backTo, refused, fidelity, values, calculating,
            leavingTo, discardAndLeave, leavingMessage,
            contents, way, sheet, dirty, saving, savedAt, failed, status, statusTone, stale,
            onDraft, discarding, discard, form, committing, commit,
            readableSize, clock,
        };
    },
    template: `
    <Head :title="'Editing ' + file.name" />

    <!--
        The editor takes the window, and that is the point of it.

        Every other screen in this application is a page inside \`AdminShell\`:
        a sidebar, a header, a breadcrumb and a card, which is right for a
        table of rows somebody is scanning on the way somewhere else. Editing
        is not that. It is work measured in minutes, on a document that is
        816px wide before a margin, and the shell's chrome took something like
        a third of a laptop screen before a word could be typed — so the page
        somebody came here to write on was the smallest thing on it.

        So this is \`fixed inset-0\`, over the shell rather than inside it: a
        focused mode, the way a word processor is a window and not a tab in a
        file browser. Nothing is lost by it, because the one way out of an
        editor is the one way out of an edit — Back, or save the version — and
        both are in the strip at the top. The modals and the toasts sit above
        it on their own layers, which is why this one is \`z-30\`.
    -->
    <main class="fixed inset-0 z-30 flex flex-col bg-slate-100">
        <!--
            One strip, not a card of rows.

            Everything here is chrome around the document: what is being
            edited, what state the edit is in, and the two buttons that end
            it. It is the whole of the application's navigation on this
            screen, so the file's name is the heading and Back is the way out.
        -->
        <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-slate-200 bg-white px-4 py-2.5 shadow-sm">
            <div class="flex min-w-0 items-center gap-3">
                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-sky-100 text-[#07559e]" aria-hidden="true">
                    <i class="fa-solid fa-file-pen"></i>
                </span>
                <div class="min-w-0">
                    <h1 class="truncate text-sm font-bold text-slate-900">{{ file.name }}</h1>
                    <p class="flex flex-wrap items-center gap-x-2 text-xs text-slate-500">
                        <span>Version {{ file.version }}</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ formatLabel }}</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ readableSize(file.size) }}</span>
                        <template v-if="file.tracked">
                            <span aria-hidden="true">·</span>
                            <!-- An Inertia Link and not a bare anchor, which
                                 is the difference between the guard below
                                 catching this and the browser simply leaving:
                                 a full page load fires beforeunload and
                                 nothing this page can answer with. -->
                            <Link :href="file.tracked.url" class="font-semibold text-[#07559e] hover:underline">{{ file.tracked.code }}</Link>
                        </template>
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <!-- A dot and a word, because the line changes often and a
                     bare sentence shifting between "Saving…" and "Draft
                     saved 14:02" reads as the layout moving rather than as
                     a state changing. -->
                <span class="inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1.5 text-xs font-semibold" :class="statusTone">
                    <i class="fa-solid fa-circle text-[6px]" aria-hidden="true"></i>{{ status }}
                </span>
                <Button :href="backTo" variant="secondary">
                    <i class="fa-solid fa-arrow-left mr-2"></i>Back
                </Button>
                <Button
                    v-if="can.save && onDraft"
                    variant="secondary"
                    type="button"
                    @click="discarding = true">
                    <i class="fa-solid fa-eraser mr-2"></i>Discard changes
                </Button>
                <Button
                    v-if="can.save"
                    type="button"
                    :disabled="form.processing"
                    @click="committing = true">
                    <i class="fa-solid fa-floppy-disk mr-2"></i>Save this version
                </Button>
            </div>
        </div>

        <!--
            The notices, in a band rather than four stacked cards.

            Each is still its own sentence in its own colour, because they say
            different kinds of thing — a refusal, a state, a warning, a cost —
            but on the one screen in the application where vertical room *is*
            the feature, a column of banners is what pushes the document off
            it. So the band is compact and the longest of them folds.
        -->
        <div v-if="refusal || (onDraft && can.save) || stale || (can.save && ! isExact)" class="shrink-0 space-y-1.5 border-b border-slate-200 bg-white px-4 py-2">
            <!-- Why the editor is read-only, in words, rather than as a
                 row of disabled buttons the reader has to interpret. -->
            <p v-if="refusal" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                <i class="fa-solid fa-circle-info mr-1.5"></i>{{ refusal }}
            </p>

            <p v-if="onDraft && can.save" class="rounded-lg bg-sky-50 px-3 py-2 text-xs text-sky-900">
                <i class="fa-solid fa-pen-to-square mr-1.5"></i>
                You have unsaved changes. Nobody else can see them until you save them as version {{ file.version + 1 }}.
            </p>

            <!-- The file moved on underneath the draft. Stated, never
                 resolved: which of the two to keep is not something the
                 page can work out, and guessing loses somebody's work. -->
            <p v-if="stale" class="rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-900">
                <i class="fa-solid fa-triangle-exclamation mr-1.5"></i>
                This draft was started from version {{ draft.base_version }} and the file is now at version {{ file.version }} —
                somebody replaced it while you were away. Saving will put your draft on top as version {{ file.version + 1 }}.
                Discard your changes to start from the current version instead.
            </p>

            <!-- The fidelity cost, before the first keystroke and not after
                 the save. A .docx is rebuilt from what this editor can
                 hold; a text file is not rebuilt at all. -->
            <div v-if="can.save && ! isExact" class="rounded-lg bg-slate-100 px-3 py-2 text-xs text-slate-600">
                <p>
                    <i class="fa-solid fa-circle-exclamation mr-1.5"></i>
                    <span v-if="format === 'sheet'">Saving rebuilds this workbook from what the editor holds.</span>
                    <span v-else>Saving rebuilds this Word document from what the editor holds.</span>
                    <button type="button" class="font-semibold text-[#07559e] underline" @click="fidelity = ! fidelity">
                        {{ fidelity ? 'Hide the detail' : 'What is not carried over?' }}
                    </button>
                </p>
                <p v-if="fidelity && format === 'sheet'" class="mt-1.5">
                    Values, formulas, number formats, fonts, colours, alignment, merged cells, column widths and sheet names are
                    kept. Charts, pivot tables, conditional formatting, data validation, images, comments, defined names and print
                    setup are not — Excel can hold them and this editor cannot represent them, so a save writes a fresh workbook
                    without them. Inserting or deleting a row does not rewrite the formulas that point at it. Every earlier
                    version keeps everything, and you can always download one.
                </p>
                <p v-else-if="fidelity" class="mt-1.5">
                    Text, headings, lists, links, tables and pictures are kept. Headers and footers, page layout, fields and
                    revision marks are not — Word can hold them and this editor cannot represent them, so a save writes a fresh
                    document without them. Every earlier version keeps everything, and you can always download one.
                </p>
            </div>
        </div>

        <!-- Nothing editable where the editor will not open. The
             explanation above is the whole answer, and an empty surface
             beside it would read as a document that had lost its
             contents. Reading the file is what the preview is for. -->
        <!-- Plain text is a textarea, deliberately: a .txt or .md round
             trips exactly, and drawing it on a rich surface would invite
             formatting the file cannot hold. It gets the same canvas and
             the same sheet as a Word document, because the reader is
             doing the same thing on both — the sheet is monospaced and
             unmargined, which is what a text file is. -->
        <div v-if="can.save && format === 'text'" class="flex min-h-0 flex-1 flex-col overflow-hidden bg-white">
            <div class="flex items-center gap-2 border-b border-slate-200 bg-slate-100 px-4 py-2.5 text-xs font-semibold uppercase tracking-wide text-slate-600">
                <i class="fa-solid fa-code" aria-hidden="true"></i>{{ formatLabel }} · saved exactly as typed
            </div>
            <div class="doc-canvas min-h-0 flex-1 overflow-y-auto bg-slate-200 px-4 py-8">
                <div class="doc-sheet mx-auto w-full max-w-[816px] bg-white">
                    <textarea
                        v-model="contents"
                        spellcheck="false"
                        class="min-h-[1056px] w-full resize-none border-0 bg-transparent px-10 py-10 font-mono text-sm leading-relaxed text-slate-900 focus:outline-none focus:ring-0"
                        aria-label="Document contents"></textarea>
                </div>
            </div>
        </div>

        <!-- A workbook is a grid, and the grid takes the whole pane: there
             is no sheet of paper to draw it on, because a spreadsheet has no
             page until it is printed. -->
        <SheetEditor
            v-else-if="can.save && format === 'sheet'"
            v-model="contents"
            :vocabulary="grid"
            :values="values"
            :calculating="calculating" />

        <RichTextEditor
            v-else-if="can.save"
            v-model="contents"
            v-model:orientation="way"
            :orientations="orientations"
            v-model:paper="sheet"
            :papers="papers"
            :public-id="file.public_id"
            :families="typography.families"
            :sizes="typography.sizes" />

        <!-- Read-only, and the page still has to end somewhere: an empty grey
             field under the explanation above, rather than a surface that
             looks editable and is not. -->
        <div v-else class="min-h-0 flex-1 bg-slate-200"></div>

        <ConfirmActionModal
            :open="committing"
            title="Save this version"
            confirm-label="Save this version"
            icon="fa-solid fa-floppy-disk"
            :processing="form.processing"
            @close="committing = false"
            @confirm="commit">
            <!--
                The number the save is about to write, carrying the weight of
                the sentence.

                It is the one fact in this dialog somebody has to take away
                from it — the rest is reassurance that nothing else changes —
                and set in the same grey as that reassurance it reads at the
                same volume. Which number a save produces is the thing people
                come back to the version history looking for.
            -->
            <template #message>
                These contents become <strong class="font-bold text-slate-900">version {{ file.version + 1 }}</strong>
                of <strong class="font-bold text-slate-900">{{ file.name }}</strong>. The current version is kept
                in the history, and the file keeps its name, its link and anybody it is shared with.
            </template>

            <div class="space-y-4 text-left">
                <label class="block">
                    <span class="text-sm font-semibold text-slate-700">What changed? (optional)</span>
                    <textarea
                        v-model="form.note"
                        maxlength="255"
                        class="field h-[160px] resize-y"
                        placeholder="e.g. Corrected the annex, reworded paragraph 3"></textarea>
                    <p v-if="form.errors.note" class="error">{{ form.errors.note }}</p>
                    <p class="mt-1 text-xs text-slate-500">Shown in the version history and in the document's audit trail.</p>
                </label>
                <p v-if="form.errors.body" class="error">{{ form.errors.body }}</p>
                <!-- Said before the button, not discovered after it: the save
                     ends the edit and goes back where the reader came from. -->
                <p class="text-xs text-slate-500">
                    <i class="fa-solid fa-arrow-right-long mr-1.5" aria-hidden="true"></i>
                    Saving closes the editor and returns you to where you opened it from.
                </p>
            </div>
        </ConfirmActionModal>

        <!--
            Worded as what it does, which is not what it was called.

            "Discard this draft — the editor goes back to version N" reads as
            a *revert*: somebody about to throw away ten minutes of typing is
            told the document is going back to an earlier version, which is
            the one thing this must never be mistaken for. It discards only
            the **unsaved** changes and leaves the current version exactly
            where it is — no version is written, none is removed, and nobody
            else sees anything change, because nobody else could see the draft
            in the first place. The sentence now says that in that order.
        -->
        <ConfirmActionModal
            :open="discarding"
            title="Discard your unsaved changes"
            :message="'Everything you typed since version ' + file.version + ' is thrown away. The file stays at version ' + file.version + ', and nobody else is affected — only you could ever see this draft.'"
            confirm-label="Discard changes"
            icon="fa-solid fa-eraser"
            tone="danger"
            @close="discarding = false"
            @confirm="discard" />

        <!--
            Said on the way out, because neither half of it is obvious.

            Somebody leaving mid-edit has two questions and the page has
            never answered either: what happened to what I typed, and what
            is on the register now. Both are stated, and the buttons are the
            two real answers — keep it, which is what a draft is for, or
            throw it away deliberately. Keeping is the primary one: a dialog
            whose obvious button discards an afternoon's work is a dialog
            that eventually will.
        -->
        <ConfirmActionModal
            :open="leavingTo !== null"
            title="Leave without saving?"
            :message="leavingMessage"
            confirm-label="Leave without saving"
            cancel-label="Stay here"
            icon="fa-solid fa-triangle-exclamation"
            tone="danger"
            @close="leavingTo = null"
            @confirm="discardAndLeave" />

        <FeedbackModal
            :open="refused !== ''"
            title="That did not go through"
            :message="refused"
            tone="error"
            icon="fa-solid fa-circle-exclamation"
            @close="refused = ''" />
    </main>
`,
});
