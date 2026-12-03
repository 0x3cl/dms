/**
 * The shell: where everything is.
 *
 * Offered to everyone (`permission: null`), because every signed-in user sees
 * this layout and nothing in it is gated. What the sidebar *lists* is gated,
 * which is the one thing this tour has to explain rather than demonstrate.
 */
const shell = {
    key: 'system',
    label: 'Find your way around',
    hint: 'The sidebar, the bell, your account',
    module: 'Getting started',
    icon: 'fa-solid fa-compass',
    paths: ['/dashboard'],
    permission: null,
    pages: [
        {
            href: '/dashboard',
            steps: [
                {
                    popover: {
                        title: 'Welcome, {name}',
                        description: 'This is DocTrack. A short tour of the furniture — about a minute. You can leave at any point with Escape.',
                    },
                },
                {
                    element: '[data-tour="sidebar"]',
                    activate: '[data-tour="open-sidebar"]',
                    popover: {
                        title: 'Everything lives here',
                        description: 'Grouped the way the work is: Documents, Storage, Reports, Directory, Settings. It lists only what your role lets you open, so if something is missing it is not hidden — you do not have access to it. Ask an administrator if you need it for your work.',
                    },
                    fallback: {
                        title: 'The sidebar',
                        description: 'On a wider screen the sidebar sits down the left and lists every module you can open, grouped by what it is for.',
                    },
                },
                {
                    element: '[data-tour="module-search"]',
                    activate: '[data-tour="open-sidebar"]',
                    popover: {
                        title: 'Or jump straight there',
                        description: 'Type a few letters of a module name and press Enter. It searches the same filtered list, so it can never send you to a page the sidebar is hiding from you.',
                    },
                    fallback: {
                        title: 'Jumping to a module',
                        description: 'The box at the top of the sidebar jumps straight to a module by name.',
                    },
                },
                {
                    element: '[data-tour="content"]',
                    popover: {
                        title: 'The page itself',
                        description: 'Your dashboard: three quick ways to start, your own counts, what you have uploaded, what has come your way, and your last few recorded actions.',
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
                    element: '[data-tour="dashboard-tiles"]',
                    popover: {
                        title: 'Your own counts',
                        description: 'What you have filed and what is in circulation — yours, not the office\u2019s. Every number here is something you can open from the lists underneath.',
                    },
                    fallback: {
                        title: 'Your own counts',
                        description: 'The strip of numbers under the quick actions counts your own documents.',
                    },
                },
                {
                    element: '[data-tour="notifications"]',
                    popover: {
                        title: 'Notifications',
                        description: 'A document shared with you, somebody asking to open one of yours, and the answer when you have asked for one. Each row carries the face of whoever caused it, badged by kind — blue is something arriving, amber is something waiting on you, green a yes, rose a no. Clicking one goes to where it can be dealt with.',
                    },
                },
                {
                    element: '[data-tour="access-requests"]',
                    popover: {
                        title: 'Access requests',
                        description: 'The clock-and-person icon. Requests to open your documents, with the ones you have sent on their own tab. The number on it is what is still waiting on you.',
                    },
                    fallback: {
                        title: 'Access requests',
                        description: 'Where somebody asks to open a document of yours, this icon appears in the header with a count on it.',
                    },
                },
                {
                    element: '[data-tour="tutorials"]',
                    popover: {
                        title: 'These tutorials',
                        description: 'The lightbulb. Tours for the page you are on are listed first, and you are only ever offered one for a page you can actually open.',
                    },
                },
                {
                    element: '[data-tour="realtime-lamp"]',
                    popover: {
                        title: 'Is it live?',
                        description: 'The DocTrack wordmark is also the connection lamp. Green means trails and notifications are updating by themselves; red means the live connection is down and you will need to reload to see new entries. Plain white means this installation runs without live updates at all — that is not a fault.',
                    },
                    fallback: {
                        title: 'Live updates',
                        description: 'Audit trails and notifications update without a reload where this installation is set up for it.',
                    },
                },
                {
                    element: '[data-tour="account"]',
                    popover: {
                        title: 'Your account',
                        description: 'Your details, your face, your password, the light and dark theme, and signing out.',
                    },
                },
            ],
        },
    ],
};

export default shell;
