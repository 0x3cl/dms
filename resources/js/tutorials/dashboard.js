/**
 * The dashboard, read card by card.
 *
 * It is its own tour rather than four more steps in `system`, because the two
 * answer different questions. `system` is about the furniture — where the
 * sidebar is, what the bell does — and is the first thing a new account is
 * offered; this one is about *reading a page*, and the page has grown from
 * four counts into a dozen measurements of somebody's own filing. Folding it
 * back into the shell tour would make the shortest tour in the set the
 * longest one, which is the wrong trade for the step somebody takes on their
 * first morning.
 *
 * `permission: null`, because `/dashboard` is behind `auth` and nothing more:
 * every signed-in account lands here. The one gated card carries a `fallback`
 * instead — see the office step.
 */
const dashboard = {
    key: 'dashboard',
    label: 'Read your dashboard',
    hint: 'What every card on it is counting',
    module: 'Getting started',
    icon: 'fa-solid fa-gauge-high',
    paths: ['/dashboard'],
    permission: null,
    pages: [
        {
            href: '/dashboard',
            steps: [
                {
                    popover: {
                        title: 'Your own measurements',
                        description: 'Almost everything here is about *you* — what you filed, who read it, what is waiting on you. Nothing on this page is a list of other people’s documents, so a number that looks low usually means the office is busy somewhere you are not.',
                    },
                },
                {
                    element: '[data-tour="dashboard-actions"]',
                    popover: {
                        title: 'Three ways to start',
                        description: 'Upload a document, scan a label with the camera, or type a tracking code straight into the box. The three things people arrive wanting to do, without going through a module first.',
                    },
                    fallback: {
                        title: 'Three ways to start',
                        description: 'The cards at the top of the dashboard upload a document, open the camera, or take a tracking code.',
                    },
                },
                {
                    element: '[data-tour="dashboard-office"]',
                    popover: {
                        title: 'The institute’s totals',
                        description: 'How much there is altogether: documents filed, how many of those arrived this month, accounts, files and storage. You are shown this because your role already opens the register’s All tab — it is the same grant, stated as figures rather than as a list.',
                    },
                    fallback: {
                        title: 'The institute’s totals',
                        description: 'A strip of office-wide figures appears at the top for roles that can read every document. Yours does not, so the page starts with your own counts instead — that is a boundary, not a missing card.',
                    },
                },
                {
                    element: '[data-tour="dashboard-tiles"]',
                    popover: {
                        title: 'Six figures, four of them doors',
                        description: 'What you have filed, what has been shared with you, what your storage comes to, what is waiting on your answer, how many live links you have handed out, and what is in your trash. A tile with an arrow opens the screen that acts on it — the access-request tile goes straight to the panel where you answer them.',
                    },
                    fallback: {
                        title: 'Your own counts',
                        description: 'The strip of figures under the quick actions counts your own filing, your storage and anything waiting on you.',
                    },
                },
                {
                    element: '[data-tour="dashboard-classification"]',
                    popover: {
                        title: 'Who can read what you filed',
                        description: 'Public, private and confidential, with a bar each. A level you have never used is still listed, at nought — a breakdown that quietly dropped its empty rows would read as a complete picture of a narrower set, and confidential is exactly the one you want to be sure about.',
                    },
                },
                {
                    element: '[data-tour="dashboard-activity"]',
                    popover: {
                        title: 'The last fortnight',
                        description: 'One column per day, from your own audit entries — uploads, views, downloads, acknowledgements. A day on which nothing happened keeps its column rather than being closed up, so a quiet week reads as a quiet week. Point at a column for its date and count.',
                    },
                },
                {
                    element: '[data-tour="dashboard-storage"]',
                    popover: {
                        title: 'What your storage holds',
                        description: 'The ring is the split; the list under it is the detail. Every row carries its own colour, so you never have to match a wedge to a legend by eye — and point at a wedge to read its share in the middle. Three rare kinds share the last wedge, which is why the list is longer than the ring.',
                    },
                },
                {
                    element: '[data-tour="dashboard-readers"]',
                    popover: {
                        title: 'Who opens yours',
                        description: 'Taken from the audit trail, so it is who actually opened or downloaded your documents rather than who you shared them with. You are left out of it — opening your own document is not readership, and counted in it you would be the top row every time.',
                    },
                },
                {
                    element: '[data-tour="dashboard-busiest"]',
                    popover: {
                        title: 'And which of them',
                        description: 'The other half of the same question: a register tells you what you filed and nothing about whether any of it was read. Each row opens the document.',
                    },
                },
                {
                    element: '[data-tour="dashboard-awaiting"]',
                    popover: {
                        title: 'Not acknowledged',
                        description: 'Documents tagged to you that you have not logged a receipt for. This is the one list here that is a queue: only you can say a document reached you, so nothing else will ever clear it. Open one and use Log action.',
                    },
                },
                {
                    element: '[data-tour="dashboard-requests"]',
                    popover: {
                        title: 'Asking, answered',
                        description: 'Requests to open your documents, by how they ended. Waiting is also a tile at the top, because it is the only one of the three that is work; granted and declined are here because a count of what is pending says nothing about whether anybody has been answering.',
                    },
                },
                {
                    element: '[data-tour="dashboard-types"]',
                    popover: {
                        title: 'What you file most',
                        description: 'Your top document types. These are the office’s own vocabulary, kept as they were when you filed — a type renamed or retired since still reads here, because the name is stored on the document rather than looked up.',
                    },
                },
                {
                    popover: {
                        title: 'And the lists below',
                        description: 'Recently uploaded, recently received and your last few recorded actions. Each row opens the document it is about, and View all goes to the register on the right tab.',
                    },
                },
            ],
        },
    ],
};

export default dashboard;
