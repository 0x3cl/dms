/**
 * For administrators: what a role is, and what it is not.
 */
export default {
    key: 'roles',
    label: 'Set up roles and permissions',
    hint: 'What a role can and cannot grant',
    module: 'Settings',
    icon: 'fa-solid fa-user-shield',
    paths: ['/roles'],
    permission: 'roles.write',
    pages: [
        {
            href: '/roles',
            steps: [
                {
                    popover: {
                        title: 'Roles decide what people can reach',
                        description: 'Every account holds exactly one role, and a role is a set of permissions. Changing a role takes effect for every holder on their next request.',
                    },
                },
                {
                    element: '[data-tour="add-button"]',
                    popover: {
                        title: 'A new role',
                        description: 'Start from nothing and tick what the job actually needs. SUPERADMIN cannot be edited or deleted — it is the role that can hand out every other grant.',
                    },
                },
                {
                    element: '[data-tour="roles-table"]',
                    popover: {
                        title: 'A permission is not a licence over other people’s work',
                        description: 'Granting delete in Documents lets somebody withdraw their own uploads — not anyone else’s. Who may act on a particular record is decided per record, every time. Ticking anything also grants Read, because a role that may change what it cannot open is not a usable grant.',
                    },
                    fallback: {
                        title: 'A permission is not a licence over other people’s work',
                        description: 'Granting delete in Documents lets somebody withdraw their own uploads, not anyone else’s. Who may act on a record is decided per record.',
                    },
                },
                {
                    element: '[data-tour="roles-table"]',
                    popover: {
                        title: 'The two grants worth pausing over',
                        description: 'All Documents lists every document the office has logged, by title, type, code and uploader — a disclosure in itself, even though the files stay behind their own rule. And Manage in Storage is the administrator’s read across other people’s files, which is not something an editing checkbox should carry.',
                    },
                    fallback: {
                        title: 'The two grants worth pausing over',
                        description: 'All Documents lists every document the office has logged. Manage in Storage is the read across other people’s files. Neither is implied by an editing grant.',
                    },
                },
                {
                    popover: {
                        title: 'And the sidebar follows the role',
                        description: 'Somebody only ever sees the modules their role reaches, and the same filter governs the sidebar’s own search — so a hidden entry is never a page they can still open by typing its name.',
                    },
                },
            ],
        },
    ],
};
