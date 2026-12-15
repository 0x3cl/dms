/**
 * What a file-manager row shows and what it offers.
 *
 * FileGrid and FileTable render the same `files` paginator page and the same
 * `folders` collection, and they used to carry their own copies of both of
 * these — byte formatting and a thirteen-line action list, duplicated verbatim.
 * That is exactly the pair of functions that drifts: a new action added to one
 * view and not the other is invisible until somebody switches views looking for
 * it.
 *
 * Both are pure functions of the server's own row payload. Per-row abilities
 * come from the `can` object the controller resolved, never from
 * `auth.permissions` in a template: a module permission says the capability
 * exists for this user, and only AccessResolver knows whether it applies to
 * this item.
 */

/** Bytes, in the shortest unit that keeps one decimal meaningful. */
export function readableSize(bytes) {
    if (!bytes) return '—';

    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = bytes;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit += 1;
    }

    return `${value.toFixed(unit === 0 ? 0 : 1)} ${units[unit]}`;
}

/**
 * The badge that says why a row is on the page.
 *
 * `access` is resolved server-side from the grant's own source, so "shared with
 * you" on a card is the same answer the resolver gave — not an inference from
 * ownership, which would call an administrator's view a gift.
 *
 * Owned rows get no badge in the default case: almost everything in My Files is
 * yours, and a badge on every card is a badge that says nothing.
 */
export function accessBadge(item) {
    const tones = {
        owner: { tone: 'sky', icon: 'fa-solid fa-user' },
        shared: { tone: 'emerald', icon: 'fa-solid fa-share-nodes' },
        public: { tone: 'amber', icon: 'fa-solid fa-globe' },
        administrative: { tone: 'slate', icon: 'fa-solid fa-user-shield' },
    };

    const style = tones[item.access];

    if (!style) return null;

    return {
        ...style,
        label: item.access_label,
        // "Shared with you" is only half the sentence — by whom is the half
        // that decides whether you trust it.
        hint: item.shared_by ? `Shared by ${item.shared_by}` : null,
        highlight: item.access === 'shared',
    };
}

/**
 * What a read across somebody's storage offers.
 *
 * Browse Buckets is `files.manage`, which is a **read** — the one clause
 * reached after the tracked-document rule, granting view and download and
 * nothing else. Its page implements exactly these four, and the menu was
 * built for My Files, so on a bucket the viewer happens to own — where the
 * grant is ownership and every ability is therefore true — it offered
 * Rename, Edit contents, Replace file, Move, Share a link, Change privacy
 * and Delete, and clicking any of them did nothing whatsoever. Not a
 * refusal, not an error: nothing, because the page's handler has no branch
 * for them.
 *
 * Stated as what Browse *keeps* rather than as what it drops, so an action
 * added to the menu later is absent there until somebody implements it.
 * That is the safe direction: a missing entry is a question, and an entry
 * that does nothing is a bug report.
 *
 * Managing your own files is still one screen away and is still My Files,
 * which is the screen named after it. Two places to rename a file is how one
 * of them quietly stops matching the other.
 */
const READ_ONLY_ACTIONS = ['preview', 'download', 'copy', 'versions'];

/**
 * The kebab menu for a row.
 *
 * `mode` is 'browse', 'read' or 'trash'. The trash offers two things and
 * nothing else: a trashed item cannot be renamed, moved, shared or previewed,
 * and offering any of those would mean either restoring it silently or
 * failing. 'read' is Browse Buckets — see above.
 */
export function rowActions(item, kind, mode = 'browse') {
    const can = item.can ?? {};
    const items = [];

    if (mode === 'trash') {
        if (can.restore) {
            items.push({
                key: 'restore',
                label: 'Restore',
                icon: 'fa-solid fa-rotate-left',
                hint: item.restores_home
                    ? 'Its original folder is gone — restores to your storage root'
                    : `Back to ${item.restores_to}`,
            });
        }

        if (can.purge) {
            items.push({
                key: 'purge',
                label: 'Delete permanently',
                icon: 'fa-solid fa-fire',
                tone: 'danger',
            });
        }

        return items;
    }

    if (kind === 'file' && can.view) items.push({ key: 'preview', label: 'Preview', icon: 'fa-solid fa-eye' });
    if (kind === 'file' && can.download) items.push({ key: 'download', label: 'Download', icon: 'fa-solid fa-download' });

    // "Copy", not "Copy to my storage": a copy now asks where it should land,
    // the same way a move does, so it is no longer only a way of taking
    // something out of somebody else's tree.
    if (can.copy) items.push({ key: 'copy', label: 'Copy', icon: 'fa-solid fa-copy', hint: 'Choose a destination folder' });

    // Extracting writes new files, so it is offered on an archive the viewer
    // can both read and write into.
    if (kind === 'file' && can.download && can.rename && /zip/.test(item.mime_type ?? '')) {
        items.push({ key: 'extract', label: 'Extract here', icon: 'fa-solid fa-box-open' });
    }

    if (can.rename) items.push({ key: 'rename', label: 'Rename', icon: 'fa-solid fa-pen' });

    /*
     * Replacing and reading the history sit beside Rename, because all three
     * alter or describe an item in place rather than moving it somewhere.
     *
     * `can.replace` is resolved by the server through `FileManager::mayReplace()`
     * and is deliberately **not** `can.rename`: a tracked document's bytes are
     * its uploader's to change, even for somebody holding a manage share on
     * the file, because a tracking code printed on a folder must not come to
     * name content the uploader never approved.
     *
     * The history is offered only once there is one. A file at version 1 has
     * nothing to show, and a menu entry that opens an empty panel is worse
     * than no entry.
     */
    /*
     * Editing the contents, above Replace, because it is the gentler of the
     * two and the one somebody usually means: Replace swaps the whole file for
     * another one, while this opens what is already there.
     *
     * `editor_url` and not a `can.edit` boolean: whether a format can be
     * edited without losing what the editor cannot hold is `DocumentEditor`'s
     * answer, resolved once on the server and read here and on the preview
     * descriptor alike — so a row cannot offer an edit the editor then refuses.
     */
    if (kind === 'file' && item.editor_url) {
        items.push({
            key: 'edit-contents',
            label: 'Edit contents',
            icon: 'fa-solid fa-file-pen',
            hint: 'Opens the document editor',
        });
    }

    if (kind === 'file' && can.replace) {
        items.push({ key: 'replace', label: 'Replace file', icon: 'fa-solid fa-arrow-up-from-bracket', hint: 'Saves the next version' });
    }

    if (kind === 'file' && can.view && (item.version ?? 1) > 1) {
        items.push({ key: 'versions', label: 'Version history', icon: 'fa-solid fa-clock-rotate-left' });
    }
    if (can.move) items.push({ key: 'move', label: 'Move', icon: 'fa-solid fa-arrow-right-arrow-left', hint: 'Choose a destination folder' });
    if (can.share) items.push({ key: 'share', label: 'Share a link', icon: 'fa-solid fa-link' });
    /*
     * Privacy is a file's own property and is never set on a folder.
     *
     * A folder's level is decided where the folder is made and inherited
     * downward, "most restrictive wins" — so changing it after the fact
     * reclassifies every file already inside it, including other people's
     * copies taken into a shared tree, with nothing on screen saying so. The
     * thing somebody actually means by it is this file, which is what the
     * entry now offers.
     */
    if (kind === 'file' && can.share) items.push({ key: 'privacy', label: 'Change privacy', icon: 'fa-solid fa-lock' });
    if (can.delete) items.push({ key: 'delete', label: 'Delete', icon: 'fa-solid fa-trash', tone: 'danger' });

    return mode === 'read' ? items.filter((one) => READ_ONLY_ACTIONS.includes(one.key)) : items;
}

/**
 * What a row is called, and what it is called underneath.
 *
 * A **deliberately filed** file is a document, and the document's title is
 * what somebody typed for it — "Request for Quotation", not
 * `OB Slip - Llemos @ 2026-11-19 00_12.pdf`, which is whatever a scanner or a
 * browser happened to name the bytes. So the title leads and the filename sits
 * under it in small type, where it is still there for somebody matching a row
 * against a file they have in hand.
 *
 * An **automatic** jacket is left alone, and that is the whole narrowing:
 * every uploaded file carries one now and its title *is* the filename, so
 * promoting it would print the same string twice on every row in the list.
 *
 * Returns null when the row is called what it is called.
 */
export function documentTitleOf(file) {
    const tracked = file?.tracked;

    if (!tracked || tracked.filed !== 'deliberate') return null;

    const title = (tracked.title ?? '').trim();
    const name = file.display_name || file.name || '';

    return title === '' || title === name ? null : title;
}

/** The heading for a file row: its document's title, or its own name. */
export function rowHeading(file) {
    return documentTitleOf(file) ?? (file?.display_name || file?.name || '');
}
