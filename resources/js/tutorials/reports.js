/**
 * The two reports. They look alike and answer different questions, which is
 * the thing worth saying out loud: one is what happened to files, the other is
 * where copies of documents went.
 */
const activity = {
    key: 'activity-trail',
    label: 'Read the activity trail',
    hint: 'Every file and folder action, office by office',
    module: 'Reports',
    icon: 'fa-solid fa-list-check',
    paths: ['/activity-trails'],
    permission: 'activity-trails.read',
    pages: [
        {
            href: '/activity-trails',
            steps: [
                {
                    popover: {
                        title: 'What happened to files',
                        description: 'Every upload, preview, download, copy, move, rename, deletion, restore, extraction, replacement and share link — across the file manager, not one document at a time.',
                    },
                },
                {
                    element: '[data-tour="index-search"]',
                    popover: {
                        title: 'Search',
                        description: 'By person, employee ID or item. It reads the name recorded on the row rather than looking the account up now, so a departure or a rename does not make history unsearchable.',
                    },
                },
                {
                    element: '[data-tour="index-filters"]',
                    popover: {
                        title: 'Action and date',
                        description: 'Narrow to one kind of action, or to a window. The actions offered are the vocabulary the trail actually uses, so a filter can never match nothing by being out of date.',
                    },
                    fallback: {
                        title: 'Action and date',
                        description: 'The filters narrow the trail to one kind of action or a date range.',
                    },
                },
                {
                    popover: {
                        title: 'Open a row for the rest',
                        description: 'The office the person sat in at the time, the detail of what happened, and the IP address. Those are in the row rather than the table because they are what somebody opens a row to check, not what they scan a page for.',
                    },
                },
                {
                    popover: {
                        title: 'A failure is recorded too',
                        description: 'A move, copy, delete, restore or erase that went wrong writes its own entry saying so. A trail that only records successes is a trail that is silent exactly when something has gone wrong.',
                    },
                },
                {
                    popover: {
                        title: 'And it is live',
                        description: 'New entries announce themselves with a bar at the top of the table rather than appearing under your cursor — so your place in a filtered list is never rearranged while you are reading it.',
                    },
                },
            ],
        },
    ],
};

const downloads = {
    key: 'download-logs',
    label: 'See where copies went',
    hint: 'The download register, and the IP on it',
    module: 'Reports',
    icon: 'fa-solid fa-clock-rotate-left',
    paths: ['/admin/download-logs'],
    permission: 'download-logs.read',
    pages: [
        {
            href: '/admin/download-logs',
            steps: [
                {
                    popover: {
                        title: 'Every copy that left the server',
                        description: 'A narrower question than the activity trail: not what happened to a file, but whose hands a copy of a tracked document ended up in.',
                    },
                },
                {
                    element: '[data-tour="index-search"]',
                    popover: {
                        title: 'Search',
                        description: 'By document or by person. Both are recorded on the row, so a deleted document still shows what was taken from it and by whom.',
                    },
                },
                {
                    popover: {
                        title: 'Open a row for the address',
                        description: 'The division, the section and the IP address the copy went to. That last one is why this report has a permission of its own and is not shown on the document page: a document trail is read by everyone who can read the document, and where a copy went is not theirs to see.',
                    },
                },
            ],
        },
    ],
};

export default [activity, downloads];
