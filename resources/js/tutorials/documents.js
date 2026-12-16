/**
 * The documents module: filing one, finding one, and reading one.
 *
 * Three tours, because they are three different jobs. Raising a tracked
 * document is a form; the register is a list with four tabs; the document's own
 * page is where the trail, the thread and the version history live, and it is
 * the screen people spend the most time on and understand the least.
 */
const upload = {
    key: 'upload-document',
    label: 'Upload and track a document',
    hint: 'Tracking code, QR Tracker, who can open it',
    module: 'Documents',
    icon: 'fa-solid fa-cloud-arrow-up',
    paths: ['/documents'],
    permission: 'documents.create',
    pages: [
        {
            href: '/documents',
            steps: [
                {
                    popover: {
                        title: 'Tracked documents',
                        description: 'A tracked document gets a code and a printable QR Tracker, and every view, download, comment and hand-off after that is recorded. This is the register of the ones you are party to.',
                    },
                },
                {
                    element: '[data-tour="documents-upload"]',
                    popover: {
                        title: 'Start here',
                        description: 'Upload takes you to the form. Let us go.',
                    },
                    fallback: {
                        title: 'Uploading',
                        description: 'Upload sits at the top of this page, beside Track document.',
                    },
                },
            ],
        },
        {
            href: '/documents/upload',
            steps: [
                {
                    element: '[data-tour="document-title"]',
                    popover: {
                        title: 'Title and type',
                        description: 'The type decides the prefix of the tracking code — a memo becomes MEMO-…, a special order SO-…. Each type keeps its own numbering, per day. Types are offered under group headings, which an administrator arranges.',
                    },
                    fallback: {
                        title: 'The upload form',
                        description: 'Title, type, the file, where it is saved, and who may open it.',
                    },
                },
                {
                    element: '[data-tour="document-file"]',
                    popover: {
                        title: 'The file',
                        description: 'Which formats and what size are allowed is set by your administrator, and the limits are shown beside the field. Every permitted type has its own size window, so a video is allowed to be larger than a scan.',
                    },
                },
                {
                    element: '[data-tour="document-folder"]',
                    popover: {
                        title: 'Where the file is kept',
                        description: 'The document is tracked either way — this only chooses where its file sits in your own storage. The default is the top of My Files, and you can make a folder from inside the picker. Nothing is filed into a folder you did not choose.',
                    },
                    fallback: {
                        title: 'Where the file is kept',
                        description: 'Where your role allows it, a Save to field puts the file in a folder of your own storage. Otherwise it goes to the top of My Files.',
                    },
                },
                {
                    element: '[data-tour="document-visibility"]',
                    popover: {
                        title: 'Who can open it',
                        description: 'Three levels. Public: anyone holding the tracking code, account or not. Private: you and the people you tag — and a link can still be sent to somebody with no account. Confidential: you and the people you tag, and no link can ever exist for it. The level is set once, here, because reclassifying is a question about readers who already hold the document.',
                    },
                },
                {
                    element: '[data-tour="document-recipients"]',
                    popover: {
                        title: 'Tagging people is optional',
                        description: 'Everyone you tag is notified and can open it. You can leave it empty at every level — filing something before you know who it is for is ordinary office work — and tag somebody later from the Edit form. For a confidential document with nobody tagged, only you can open it.',
                    },
                    fallback: {
                        title: 'Tagging people',
                        description: 'Choosing Private or Confidential adds a picker here for the people who may open it. It is optional, and you can add somebody later from Edit.',
                    },
                },
                {
                    element: '[data-tour="document-comments-toggle"]',
                    popover: {
                        title: 'Comments',
                        description: 'On by default. Anyone who can read the document can leave a note on it, and each note is kept against the file version it was written about. Turning it off later closes the thread and deletes nothing.',
                    },
                    fallback: {
                        title: 'Comments',
                        description: 'A switch on this form decides whether the document collects comments. It is on by default.',
                    },
                },
                {
                    element: '[data-tour="document-stamp"]',
                    popover: {
                        title: 'Stamping the code into the file',
                        description: 'Offered only where the bytes can carry a mark — an image, or a PDF, which gains a cover page with the symbol on it. It rewrites the file and cannot be undone, so it is a choice rather than a default. The code is on the document either way.',
                    },
                    fallback: {
                        title: 'Stamping the code into the file',
                        description: 'For an image or a PDF, the form offers to draw the tracking code into the file itself, so it travels with every printed copy.',
                    },
                },
                {
                    element: '[data-tour="document-submit"]',
                    popover: {
                        title: 'Then print the label',
                        description: 'After uploading you get the tracking code and a QR Tracker to print and stick on the physical folder. Treat a printed label as a key: on a public or private document it encodes a share link, so whoever photographs the folder can open what that link allows until you revoke it.',
                    },
                },
            ],
        },
    ],
};

const register = {
    key: 'document-register',
    label: 'Work with the register',
    hint: 'Tabs, search, filters, withdrawn documents',
    module: 'Documents',
    icon: 'fa-solid fa-folder-open',
    paths: ['/documents'],
    permission: 'documents.read',
    pages: [
        {
            href: '/documents',
            steps: [
                {
                    popover: {
                        title: 'One screen, four questions',
                        description: 'The register is a single list with tabs rather than a page per subset — so a view you have narrowed is a link you can send somebody.',
                    },
                },
                {
                    element: '[data-tour="documents-tabs"]',
                    popover: {
                        title: 'The tabs',
                        description: 'Uploaded by me and Shared with me are always here, each with its count. All — every document the office has logged — appears where your role allows it, and rows you are party to are badged so you can tell them from the ones your role merely lets you see. Deleted appears only once you have withdrawn something.',
                    },
                    fallback: {
                        title: 'The tabs',
                        description: 'Uploaded by me, Shared with me, and — where your role allows it — All. A Deleted tab appears once you have withdrawn something.',
                    },
                },
                {
                    element: '[data-tour="index-search"]',
                    popover: {
                        title: 'Find one',
                        description: 'Search by title, by tracking code, or by the name of the file underneath — whichever identifier you happen to have.',
                    },
                },
                {
                    element: '[data-tour="documents-bulk"]',
                    popover: {
                        title: 'Several at once',
                        description: 'Tick the rows and the bar appears: print a sheet of QR labels for the lot, or withdraw them together. A batch asks for the four-digit code once, for the whole act — the code is there because the people a withdrawal reaches are not in the room, and that is one decision however many documents it covers. Each document is still judged on its own, so a batch holding one that is not yours withdraws the rest and says how many it could not take.',
                    },
                    fallback: {
                        title: 'Several at once',
                        description: 'Tick the checkbox on any row and a bar appears above the table with Print labels and Withdraw in it.',
                    },
                },
                {
                    element: '[data-tour="documents-track"]',
                    popover: {
                        title: 'Or go in from the paper',
                        description: 'Track document opens the lookup without leaving this screen: type the code off a folder, scan the label, or upload a photo of it.',
                    },
                    fallback: {
                        title: 'Or go in from the paper',
                        description: 'Track document opens the code-and-camera lookup from here.',
                    },
                },
                {
                    popover: {
                        title: 'And the search reads the documents',
                        description: 'Not only titles and tracking codes: the words inside the file are read when it is uploaded, so a phrase you remember finds the document even when you have forgotten what it was called. A scanned document is read by OCR, and a result found that way says so — it is a transcription nobody has checked.',
                    },
                },
                {
                    element: '[data-tour="documents-filter"]',
                    popover: {
                        title: 'Narrow it down',
                        description: 'Document type and the rest of the filters sit in this dialog. The number on the button is how many are in force.',
                    },
                    fallback: {
                        title: 'Narrow it down',
                        description: 'The Filter button opens a dialog with the type and the other filters in it.',
                    },
                },
                {
                    element: '[data-tour="pagination"]',
                    popover: {
                        title: 'Your place is kept',
                        description: 'The tab, the page, the search and the filters all live in the address bar — so you can bookmark a view, or send someone the exact list you are looking at. Opening a document and coming back returns you to it.',
                    },
                    fallback: {
                        title: 'Your place is kept',
                        description: 'The tab, page, search and filters live in the address bar, so a view is a link and coming back from a document returns you to it.',
                    },
                },
                {
                    popover: {
                        title: 'Withdrawing is reversible',
                        description: 'Deleting a document withdraws it: it leaves the register and takes its file with it, and both come back together from the Deleted tab or from Trash. Erasing it for good is a separate choice, confirmed against a code the server issues. The history survives either way.',
                    },
                },
            ],
        },
    ],
};

const page = {
    key: 'document-page',
    label: 'Read a document and its history',
    hint: 'Trail, comments, versions, QR, link',
    module: 'Documents',
    icon: 'fa-solid fa-file-circle-check',
    paths: ['/documents/view'],
    permission: 'documents.read',
    pages: [
        {
            // No href: this tour is about whichever document is open. Started
            // from anywhere else, the second step says so and stops.
            steps: [
                {
                    popover: {
                        title: 'A document and its record',
                        description: 'The details at the top, the file itself below, and everything that has happened to it behind three buttons. This tour runs on an open document.',
                    },
                },
                {
                    element: '[data-tour="document-actions"]',
                    popover: {
                        title: 'What you can do with it',
                        description: 'Which of these you see depends on the document: Download only where you are allowed a copy, Edit and Share by link only if you filed it.',
                    },
                    fallback: {
                        title: 'Open a document first',
                        description: 'This tour walks through a document page. Open one from the register — or scan its label — and start the tour again from the lightbulb.',
                    },
                },
                {
                    element: '[data-tour="document-preview"]',
                    popover: {
                        title: 'The file, in the page',
                        description: 'No button in front of it: Word, Excel, PDFs, images, video and audio are drawn here without a download and without leaving the building. A format nothing can render says so plainly and offers the file instead.',
                    },
                },
                {
                    element: '[data-tour="document-versions"]',
                    popover: {
                        title: 'Versions',
                        description: 'Replacing the file keeps everything else — the tracking code, the printed label, the share link, the recipients and the whole trail — and files the old copy here. The badge under the filename says whether the bytes on screen are the current ones, and goes rose when you are reading a superseded copy.',
                    },
                    fallback: {
                        title: 'Versions',
                        description: 'Where the file has been replaced, a Versions button lists every copy and lets you read or revert to one.',
                    },
                },
                {
                    element: '[data-tour="document-comments-button"]',
                    popover: {
                        title: 'Comments',
                        description: 'Anyone who can read the document can leave a note, and a note belongs to the version it was written about — so advice about an old draft does not silently reappear as advice about the current file. The panel says how many the rest of the history holds.',
                    },
                    fallback: {
                        title: 'Comments',
                        description: 'Where the uploader has left comments on, a Comments button opens the thread for the version on screen.',
                    },
                },
                {
                    element: '[data-tour="document-trail"]',
                    popover: {
                        title: 'The audit trail',
                        description: 'Every view, download, receipt, hand-off, replacement and change of viewer, newest first — with who did it and which office they sat in at the time, not where they sit now. Search it, filter it by action, office or date, and where the file has versions, read it one version at a time from the tab bar.',
                    },
                    fallback: {
                        title: 'The audit trail',
                        description: 'The Audit Trail button opens the document travel history: who opened it, who took a copy, who acknowledged it, and when.',
                    },
                },
                {
                    element: '[data-tour="document-log"]',
                    popover: {
                        title: 'Say it reached you',
                        description: 'Log action is how you record something only you can know — that the folder arrived, that it was endorsed onward, with a remark. A download records itself, so it is never something you have to claim. You can log the same thing again: a document that comes back from signature really did arrive twice.',
                    },
                    fallback: {
                        title: 'Say it reached you',
                        description: 'Log action records a receipt or a hand-off in your own words. Views and downloads are recorded for you.',
                    },
                },
                {
                    element: '[data-tour="document-qr"]',
                    popover: {
                        title: 'The QR Tracker',
                        description: 'The label to print and stick on the physical folder. Only the uploader can download the image, because on a public or private document it encodes a share link — which means a photograph of the folder is a working key until the link is revoked. A confidential document gets a label that needs a sign-in instead.',
                    },
                    fallback: {
                        title: 'The QR Tracker',
                        description: 'The QR Tracker button shows the printable label for this document.',
                    },
                },
                {
                    element: '[data-tour="document-share"]',
                    popover: {
                        title: 'The link',
                        description: 'One link per document, which you edit rather than replace — so narrowing it from download to view does not cut off everyone you already sent it to. It can expire, be capped to a number of opens, and be revoked. If the URL has travelled further than you meant, regenerate it: same settings, new address, and every copy of the old one stops working.',
                    },
                    fallback: {
                        title: 'The link',
                        description: 'If you filed this document, Share by link mints the one link it may have — view or download, optionally expiring and capped. A confidential document never gets one.',
                    },
                },
                {
                    element: '[data-tour="document-relations"]',
                    popover: {
                        title: 'What this document stands to',
                        description: 'A reply, a document this supersedes, an attachment, or simply something related — linked by tracking code, and read from either end: the memo says "replied to by" where the reply says "replies to". Open a superseded document and a banner at the top names what replaced it, so nobody acts on the old one unknowingly. Somebody who cannot open the far document is told its code and nothing else.',
                    },
                    fallback: {
                        title: 'What this document stands to',
                        description: 'Related documents are listed below the actions on a document you uploaded, with a box for linking another by its tracking code.',
                    },
                },
                {
                    element: '[data-tour="document-tagged"]',
                    popover: {
                        title: 'Who is tagged',
                        description: 'Everyone who can open a private or confidential document, with the people you have removed listed underneath where you filed it. The × takes somebody off, which is recorded on the trail — and they are told they were removed rather than that they were never on the list. Add somebody from Edit.',
                    },
                    fallback: {
                        title: 'Who is tagged',
                        description: 'A private or confidential document lists the people who may open it here. Add from Edit; remove with the × on a chip.',
                    },
                },
            ],
        },
    ],
};

export default [upload, register, page];
