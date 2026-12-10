/**
 * Where the document editor's Back goes, and where a saved version lands.
 *
 * The editor is opened from four places — a file row's kebab, the preview
 * modal, the document page's "Edit contents" button, and a bookmark — and the
 * server can only guess at the first three. It guessed the *document's* page
 * for a tracked file and the containing folder otherwise, which is a sensible
 * guess and the wrong one about half the time: somebody who opened the editor
 * from My Files was put on a document page they had not asked to see, and a
 * save dropped them there too.
 *
 * So the doors record where they were standing. `sessionStorage`, for the
 * reason `registerReturn.js` uses it: this is where you were a moment ago and
 * not a preference, so a tab opened tomorrow starts from the server's guess
 * and two tabs do not fight over one value.
 *
 * Keyed on the **editor's own URL** rather than on a file id, because that is
 * the one string every door already holds — the kebab, the modal's anchor and
 * the document page's button all have `editor_url` and nothing else in common.
 * Keying it at all is what stops a note left by opening file A from sending
 * somebody back there after they edit file B in the same session.
 *
 * It is only ever a *link target*. A missing, stale or unreadable value is
 * answered by the server's own `return_url`, and the commit endpoint
 * independently refuses anything that is not a path on this site — a return
 * target is a redirect, and a redirect taken from the page is an open redirect
 * unless the server says otherwise.
 */
const KEY = 'dms.files.editor.origin';

/**
 * Where the browser is now, as a path this application can navigate back to —
 * with one parameter deliberately dropped.
 *
 * **A return target may not pin a version.** The document page and the preview
 * both take `?version=N`, and the note is written *before* the edit, so a
 * reader who opened the editor from version 1 was sent back to version 1 after
 * saving version 2: the page showed the bytes they had just replaced, said
 * "version 1 — current", and read as a save that had silently done nothing.
 * That was reported as exactly that. Everything else in the query is a filter,
 * a tab or a scroll target and is worth keeping; this one names the version
 * that *was* current, which is the one thing the save has changed.
 */
const here = () => {
    const query = new URLSearchParams(window.location.search);

    query.delete('version');

    const rest = query.toString();

    return `${window.location.pathname}${rest === '' ? '' : `?${rest}`}`;
};

/** Called on the way in, by whichever control is opening the editor. */
export const rememberEditorOrigin = (editorUrl) => {
    if (! editorUrl) return;

    try {
        sessionStorage.setItem(KEY, JSON.stringify({ editor: String(editorUrl), from: here() }));
    } catch {
        /* Private browsing can refuse to write; the server's guess is a fine answer. */
    }
};

/**
 * Where to go back to, given the editor URL on screen and the server's guess.
 *
 * The note is only honoured for the editor it was written for, and only when
 * it is a path on this site — the same shape the server will accept.
 */
export const editorReturn = (editorUrl, fallback) => {
    let note = null;

    try {
        note = JSON.parse(sessionStorage.getItem(KEY) ?? 'null');
    } catch {
        note = null;
    }

    const from = note?.from ?? '';
    const matches = typeof note?.editor === 'string'
        && String(editorUrl ?? '').endsWith(note.editor.replace(/^https?:\/\/[^/]+/, ''));

    return matches && /^\/(?!\/)/.test(from) ? from : (fallback || '/files');
};
