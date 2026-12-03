/**
 * The directory: the people, and the offices they sit in.
 *
 * `users.read` is a narrower grant than it looks — the screen it opens is
 * where roles are handed out and other people's passwords are set — so the
 * tour is offered to whoever holds it and nobody else.
 */
const users = {
    key: 'users',
    label: 'Manage user accounts',
    hint: 'Add an account, set a role, close one',
    module: 'Directory',
    icon: 'fa-solid fa-users',
    paths: ['/users'],
    permission: 'users.read',
    pages: [
        {
            href: '/users',
            steps: [
                {
                    popover: {
                        title: 'Everyone who can sign in',
                        description: 'One list. There is no separate staff directory to keep in step — a person and an account are the same record, so there is only ever one of each to edit.',
                    },
                },
                {
                    element: '[data-tour="add-button"]',
                    popover: {
                        title: 'Accounts are created here',
                        description: 'Nobody can sign themselves up, so this is the only door: the employee ID they will sign in with, their name, their office, and the role that decides what they reach. An email address is optional and only lets them reset their own password.',
                    },
                    fallback: {
                        title: 'Adding an account',
                        description: 'The Add user button creates an account — the employee ID, the name, the office and the role.',
                    },
                },
                {
                    element: '[data-tour="index-filters"]',
                    popover: {
                        title: 'Find somebody',
                        description: 'Search by name, employee ID or email, and narrow by section or role. Useful before handing out a role: it answers "who else already has this one".',
                    },
                    fallback: {
                        title: 'Find somebody',
                        description: 'Search by name, ID or email, and narrow the list by section or by role.',
                    },
                },
                {
                    popover: {
                        title: 'Closing an account is not deleting one',
                        description: 'They can no longer sign in, and everything they filed stays where it is with their name on it — an audit trail records what happened and does not change hands.',
                    },
                },
                {
                    popover: {
                        title: 'But say what happens to their files',
                        description: 'Hand them to a named colleague, or leave them where they are. Leaving them is a real choice with a real cost: nobody can sign in as that account, so its files are reachable only through Browse Storage, under the closed account’s name. The dialog asks because a blank picker is not a decision.',
                    },
                },
            ],
        },
    ],
};

const offices = {
    key: 'offices',
    label: 'Set up divisions and sections',
    hint: 'The office structure behind every audit row',
    module: 'Directory',
    icon: 'fa-solid fa-sitemap',
    paths: ['/divisions', '/sections'],
    permission: ['divisions.write', 'sections.write'],
    pages: [
        {
            href: '/divisions',
            steps: [
                {
                    popover: {
                        title: 'Divisions, and the sections inside them',
                        description: 'This is the structure every account is placed in, and every audit row records — so it is worth getting right before people start filing documents.',
                    },
                },
                {
                    element: '[data-tour="add-button"]',
                    popover: {
                        title: 'A code as well as a name',
                        description: 'The name is what people read; the short code is the stable handle that survives a rename. That is what makes it safe to match against another system, and why renaming a division does not disturb anything already recorded under it.',
                    },
                    fallback: {
                        title: 'A code as well as a name',
                        description: 'Each division carries a short code beside its name — the handle that survives a rename.',
                    },
                },
                {
                    popover: {
                        title: 'Renaming is safe; deleting is quieter than it looks',
                        description: 'An audit row keeps a copy of the office name as it was, so last year’s history does not change when this year’s org chart does. Deleting a division takes its sections with it — they have no meaning without it — while the people recorded in them keep their accounts and simply have no section.',
                    },
                },
            ],
        },
        {
            href: '/sections',
            steps: [
                {
                    popover: {
                        title: 'Sections belong to a division',
                        description: 'A section’s name and code have to be unique inside its own division and not across the institute — two divisions may each run a Records section, but one may not run two, which would quietly split that office’s staff and audit rows in half.',
                    },
                },
            ],
        },
    ],
};

export default [users, offices];
