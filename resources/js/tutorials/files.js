/**
 * Personal storage: folders, uploading, the row menu, previewing, versions —
 * and the two screens beside it, the trash and an administrator's read across
 * everybody's storage.
 */
const manager = {
    key: 'file-manager',
    label: 'Organise your files',
    hint: 'Folders, upload, preview, versions',
    module: 'Storage',
    icon: 'fa-solid fa-folder-tree',
    paths: ['/files'],
    permission: 'files.read',
    pages: [
        {
            href: '/files',
            steps: [
                {
                    popover: {
                        title: 'Your own storage, {name}',
                        description: 'Everything here is private until you change its privacy or share it. What other people have given you is listed at the top of this screen, badged so it reads apart from your own files — there is no separate "shared with me" page to remember.',
                    },
                },
                {
                    element: '[data-tour="files-new-folder"]',
                    popover: {
                        title: 'Folders',
                        description: 'A new folder takes the privacy of the folder it is created in, so a folder inside a confidential one starts confidential too. The dialog is also where you name the people it is for — everything you put inside follows.',
                    },
                    fallback: {
                        title: 'Creating folders',
                        description: 'The New folder button sits at the top right of this page.',
                    },
                },
                {
                    element: '[data-tour="files-upload"]',
                    popover: {
                        title: 'Uploading',
                        description: 'Several files at once, and what is allowed is set by your administrator. Choose a single file and the dialog asks for a title, a type and a privacy level — because every file uploaded here is filed as a tracked document either way, and those fields are the difference between your description of it and the system guessing from the filename. A batch is given a code each.',
                    },
                },
                {
                    element: '[data-tour="view-toggle"]',
                    popover: {
                        title: 'Grid or table',
                        description: 'Switch freely — your page, search, sort and filters all survive the switch, because they live in the address bar rather than being forgotten on the way.',
                    },
                },
                {
                    element: '[data-tour="index-search"]',
                    popover: {
                        title: 'Search and sort',
                        description: 'Search names in this folder, and tracking codes too: if all you have is the code off a folder, this box will find the file. In the table view, the column headings sort.',
                    },
                },
                {
                    element: '[data-tour="files-filter"]',
                    popover: {
                        title: 'Filter',
                        description: 'Sharing, files or folders, file type, owner, a date range, and the sort — all in one dialog rather than a row of selects that each reload the page. The number on the button is how many are in force.',
                    },
                    fallback: {
                        title: 'Filter',
                        description: 'The Filter button narrows this folder by sharing, kind, type, owner and date.',
                    },
                },
                {
                    element: '[data-tour="file-row"]',
                    popover: {
                        title: 'Opening a file',
                        description: 'Click a file to preview it full-screen without downloading it. Word, Excel, PDFs, images, video and audio are drawn here, on this server — nothing goes out to an outside service. PowerPoint and the old .doc and .xls formats are the exception and say so.',
                    },
                    fallback: {
                        title: 'Opening a file',
                        description: 'Once you have uploaded something, clicking it opens a full-screen preview — no download needed. Escape closes it, and the arrow keys move between files.',
                    },
                },
                {
                    element: '[data-tour="file-row"]',
                    popover: {
                        title: 'Everything else is in the row menu',
                        description: 'The kebab on a row: preview, download, copy or move to a folder you pick, rename, extract a zip, change privacy, share a link, delete. Only what you are allowed on that item is listed.',
                    },
                    fallback: {
                        title: 'The row menu',
                        description: 'Each file and folder carries a menu with copy, move, rename, share, privacy and delete on it — showing only what you may do to that item.',
                    },
                },
                {
                    element: '[data-tour="file-row"]',
                    popover: {
                        title: 'Replace, rather than upload again',
                        description: 'Replace file in the same menu saves the next version: the file keeps its name, its URL, its tracking code, its printed label, its share link and its whole history, and the copy it replaced stays readable under Version history. Uploading a second copy instead gives you two unrelated documents.',
                    },
                    fallback: {
                        title: 'Replace, rather than upload again',
                        description: 'Replace file in a row menu saves a new version in place, keeping the name, the link and the history. Version history lists every earlier copy.',
                    },
                },
                {
                    popover: {
                        title: 'Nothing is deleted outright',
                        description: 'Delete moves things to Trash, and deleting a folder takes everything in it as one act — so restoring the folder brings all of it back together. Erasing for good is a second, separate decision.',
                    },
                },
            ],
        },
    ],
};

const trash = {
    key: 'files-trash',
    label: 'Restore or erase something',
    hint: 'The trash, and what comes back with what',
    module: 'Storage',
    icon: 'fa-solid fa-trash-can',
    paths: ['/files/trash'],
    permission: 'files.delete',
    pages: [
        {
            href: '/files/trash',
            steps: [
                {
                    popover: {
                        title: 'Everything you have deleted',
                        description: 'Files, folders and withdrawn documents, in one list — this is the screen named after "I deleted something, where is it", so anything that can be brought back is here.',
                    },
                },
                {
                    element: '[data-tour="file-row"]',
                    popover: {
                        title: 'Two things you can do',
                        description: 'Restore, or delete permanently. Nothing else: a trashed item cannot be renamed, moved, shared or previewed. The Restore hint says where it is going back to.',
                    },
                    fallback: {
                        title: 'Two things you can do',
                        description: 'Each row offers Restore and Delete permanently, and nothing else. The trash is empty at the moment.',
                    },
                },
                {
                    popover: {
                        title: 'A restore puts the place back too',
                        description: 'If the folder an item lived in was deleted with it, restoring brings that chain back as well — otherwise the file would return somewhere no screen can reach. Where the original folder is genuinely gone it lands at the top of your storage, and where the name is taken it is numbered; either way the trail says which happened.',
                    },
                },
                {
                    popover: {
                        title: 'And it brings back exactly what went together',
                        description: 'Restoring a folder revives everything that one delete took, and nothing else. Something you threw away last week, inside a folder you deleted today, stays in the trash — you never asked for that back.',
                    },
                },
                {
                    popover: {
                        title: 'A document and its file move as one',
                        description: 'Withdrawing a tracked document takes its file with it, and deleting the file withdraws the document — so a document can never be left on the register with no file to open. Restoring either brings both back, under the tracking code already printed on paper.',
                    },
                },
                {
                    popover: {
                        title: 'Erasing is the one thing with no way back',
                        description: 'Delete permanently unlinks the bytes for good. The dialog shows a four-digit code the server issued and you type it in — not because four digits are a secret, but because confirming a dialog without reading it is a habit, and this interrupts it. Moving something to the trash asks for no code, since that can be undone.',
                    },
                },
            ],
        },
    ],
};

const browse = {
    key: 'files-browse',
    label: 'Read across all buckets',
    hint: 'For administrators — what it does and does not show',
    module: 'Storage',
    icon: 'fa-solid fa-magnifying-glass',
    paths: ['/files/browse'],
    permission: 'files.manage',
    pages: [
        {
            href: '/files/browse',
            steps: [
                {
                    popover: {
                        title: 'Every bucket you may open',
                        description: 'The administrator’s read across the file manager, your own account among the folders. It is one screen rather than a second file manager: you are looking at what an account holds, by the same rule that decides every other read. My Files is still where you create, move and delete — this screen reads.',
                    },
                },
                {
                    element: '[data-tour="browse-owner"]',
                    popover: {
                        title: 'Choose the account',
                        description: 'The screen opens on the accounts, each one a bucket: open it to walk that person’s files, and use the Accounts crumb to come back out. Yours is first and badged, because a search that quietly skipped one account would prove nothing when it found nothing. Closed accounts are folders here too, and labelled as closed — their owner cannot sign in any more, so this screen is the only way to reach what they still hold.',
                    },
                    fallback: {
                        title: 'Choose the account',
                        description: 'Open an account folder, or pick one at the top of the page — closed accounts included.',
                    },
                },
                {
                    popover: {
                        title: 'What is listed, and what is not',
                        description: 'Only what you are allowed to open. A card badged "Administrator view" is something you are reading on your role rather than because it was given to you — the badge comes from the reason access was granted, so it never claims somebody shared with you when they did not.',
                    },
                },
                {
                    popover: {
                        title: 'And every look is recorded',
                        description: 'Previewing or downloading from here writes to the activity trail under your name, with the office you sit in, exactly as it would in your own storage — which is also one of the folders. An administrator’s read is not a quiet one.',
                    },
                },
            ],
        },
    ],
};

/**
 * The duplicates screen.
 *
 * Its own tour rather than a page on the file-manager one, for the reason
 * every other sidebar entry has one: somebody who has never opened it has no
 * idea the checksum was being recorded all along, and the two things most
 * worth saying — that these are identical and not merely similar, and that
 * nothing is deleted from here — are exactly what the page cannot say twice.
 */
const duplicates = {
    key: 'duplicates',
    label: 'Find files filed twice',
    hint: 'Identical bytes, and what deleting the extras would recover',
    module: 'Storage',
    icon: 'fa-solid fa-clone',
    paths: ['/files/duplicates'],
    permission: 'files.read',
    pages: [
        {
            href: '/files/duplicates',
            steps: [
                {
                    popover: {
                        title: 'The same bytes, filed twice',
                        description: 'Matched on the sha256 every upload already carries, {name} — so these are identical files, not merely similarly named ones. Two copies of one report under two names look like two reports in any folder listing, which is the commonest way an office\'s storage quietly fills up.',
                    },
                },
                {
                    element: '[data-tour="duplicates-totals"]',
                    popover: {
                        title: 'What it would recover',
                        description: 'Groups are ordered by what deleting the extras would actually give back, so the first one on the page is the one worth looking at. A hundred copies of a 2 KB signature matter less than two copies of a 400 MB video.',
                    },
                    fallback: {
                        title: 'Nothing is filed twice',
                        description: 'This screen is empty, which is the answer you want. Come back after a few uploads.',
                    },
                },
                {
                    element: '[data-tour="duplicates-group"]',
                    popover: {
                        title: 'A group, not a file',
                        description: 'Each card is one set of identical bytes and the places they are filed, with the tracked ones showing their code. Nothing is deleted from this screen — which copy to keep is a judgement about the office, and deleting the wrong one is the mistake this page exists to prevent, not to make faster.',
                    },
                    fallback: {
                        title: 'A group, not a file',
                        description: 'Each card here is one set of identical bytes and everywhere they are filed.',
                    },
                },
                {
                    element: '[data-tour="duplicates-scope"]',
                    popover: {
                        title: 'Yours, or everybody\'s',
                        description: 'Only administrators see this switch. Without it the list is what you can already open — a checksum match across storage you have no access to would tell you a file of yours exists in a division you cannot read, which is a disclosure arrived at sideways.',
                    },
                    fallback: {
                        title: 'Whose files are listed',
                        description: 'The list is matches among the files you can already open. An administrator can widen it to everybody\'s storage.',
                    },
                },
                {
                    popover: {
                        title: 'And the notice comes to you',
                        description: 'You do not have to remember this page: uploading a file that is already in storage says so on the spot, which is the moment you can still do something about it.',
                    },
                },
            ],
        },
    ],
};

export default [manager, trash, browse, duplicates];
