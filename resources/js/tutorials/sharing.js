/**
 * Sharing, and what the three privacy levels actually mean.
 *
 * The most consequential tour in the set: the difference between private and
 * confidential is the difference between "nobody unless I say so" and "no URL
 * exists that opens this", and getting that wrong is a disclosure.
 */
export default {
    key: 'sharing',
    label: 'Share a file or folder',
    hint: 'Links, tagging, confidentiality',
    module: 'Storage',
    icon: 'fa-solid fa-share-nodes',
    paths: ['/files'],
    permission: 'files.share',
    pages: [
        {
            href: '/files',
            steps: [
                {
                    popover: {
                        title: 'Three levels of privacy',
                        description: 'Private is the default: you, and whoever you name. Public means anyone in the office can open it. Confidential is stricter than private — read on, because it is the one worth understanding.',
                    },
                },
                {
                    element: '[data-tour="file-row"]',
                    popover: {
                        title: 'Confidential is not just "very private"',
                        description: 'A confidential item is reachable only by somebody named on the item itself. Sharing the folder it sits in does not reach it, and no share link can ever be made for it. Use it when the folder may be shared but one thing inside must not travel with it.',
                    },
                    fallback: {
                        title: 'Confidential is not just "very private"',
                        description: 'A confidential item is reachable only by somebody named on the item itself. Sharing its folder does not reach it, and no share link can ever be made for it.',
                    },
                },
                {
                    element: '[data-tour="file-row"]',
                    popover: {
                        title: 'Privacy is set on a file, never on a folder',
                        description: 'Change privacy in the row menu is offered on files only. A folder’s level is decided where the folder is made and inherited downward, so changing it afterwards would reclassify everything already inside — other people’s copies included — with nothing on screen naming them.',
                    },
                    fallback: {
                        title: 'Privacy is set on a file, never on a folder',
                        description: 'Change privacy appears on files. A folder takes its level when it is created, and everything inside inherits it.',
                    },
                },
                {
                    element: '[data-tour="files-new-folder"]',
                    popover: {
                        title: 'Name people when you create the folder',
                        description: 'Tagging happens where you are already deciding who something is for: New folder has a recipient picker, and the document upload form has one too. The folder then shows who holds it, and everything you put inside follows.',
                    },
                    fallback: {
                        title: 'Name people when you create the folder',
                        description: 'Tagging recipients happens at creation — the New folder dialog and the document upload form both have a picker.',
                    },
                },
                {
                    popover: {
                        title: 'Folders pass access down, most restrictive wins',
                        description: 'Share a folder and everything inside it follows — except confidential items, and except that a file marked more private than its folder keeps the stricter level. Where a subfolder has a share of its own, the nearer one wins, so a narrow grant deep in the tree is not quietly widened by a broad one near the top.',
                    },
                },
                {
                    popover: {
                        title: 'One link per item, whose terms you edit',
                        description: 'Share a link in the row menu makes one, and an item has one at a time — so there is never a question of which link somebody was sent. It can be view-only, expire, be capped to a number of opens, and be revoked. Changing its terms keeps the same URL, so nobody you have already sent it to is cut off. It never allows renaming or deleting, and it reaches the current version of the file only.',
                    },
                },
                {
                    popover: {
                        title: 'If the URL has gone further than you meant',
                        description: 'Regenerate it: the same ability, expiry and cap on a brand-new address, and every copy of the old URL stops working at once. The open count starts again, because those opens were spent against a URL that no longer exists. Revoking is the other answer — it ends the link and leaves the item with none.',
                    },
                },
                {
                    popover: {
                        title: 'And a link is checked on every open',
                        description: 'Not just when you make it. Reclassify an item as confidential after sending a link, and the link stops working that moment rather than when somebody remembers to revoke it.',
                    },
                },
                {
                    popover: {
                        title: 'Who opened it is recorded',
                        description: 'Somebody with no account gives their name on the landing page before anything opens — there is no way past it, and the bytes are behind the same question the page is. Nothing is recorded and no view is spent until they answer. The name is not checked and is labelled as unverified wherever it appears, so it decides nothing; it is there so the trail can say who read the document rather than "Unknown".',
                    },
                },
            ],
        },
        {
            href: '/files',
            steps: [
                {
                    popover: {
                        title: 'The other direction',
                        description: 'What other people have given you sits at the top of My Files, badged — and the badge says who shared it, because "shared with you" is only half the sentence. Taking a copy makes it yours: if they revoke the share later, your copy stays.',
                    },
                },
                {
                    element: '[data-tour="files-filter"]',
                    popover: {
                        title: 'Or filter down to it',
                        description: 'Filter has a Sharing option: everything you can see, only what you own, or only what was shared with you.',
                    },
                    fallback: {
                        title: 'Or filter down to it',
                        description: 'The Filter button can narrow the list to only what was shared with you.',
                    },
                },
                {
                    popover: {
                        title: 'Taking access away',
                        description: 'Granting happens where the thing is made; revoking has to be possible wherever you can see it, so the share panel keeps its revoke button. On a tracked document, removing somebody is recorded on the trail and they are told they were removed — rather than that they were never on the list, which would describe your decision as an oversight.',
                    },
                },
            ],
        },
    ],
};
