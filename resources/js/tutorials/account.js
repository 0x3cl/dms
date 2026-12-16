/**
 * Your own account. Offered to everyone — nothing here is gated.
 */
export default {
    key: 'account',
    label: 'Your account, face and theme',
    hint: 'Details, avatar, password, closing it',
    module: 'Getting started',
    icon: 'fa-solid fa-circle-user',
    paths: ['/profile'],
    permission: null,
    pages: [
        {
            href: '/profile',
            steps: [
                {
                    popover: {
                        title: 'Your account',
                        description: 'Your details, your face, your password, and the theme.',
                    },
                },
                {
                    element: '[data-tour="account-tabs"]',
                    popover: {
                        title: 'Four tabs',
                        description: 'Profile, password, security, and closing the account. Your employee ID and the office you sit in are set by an administrator, so they are shown here rather than edited.',
                    },
                    fallback: {
                        title: 'Your account page',
                        description: 'Profile, password and account closure are on separate tabs here.',
                    },
                },
                {
                    element: '[data-tour="account-avatar"]',
                    popover: {
                        title: 'Your face in the trail',
                        description: 'Every account already has a distinct one, generated from your name — nothing to set up. Pick a different generated avatar or upload a photo, and it appears wherever you do: the audit trails, a notification, a list of staff. A photo and a generated avatar are exclusive, so choosing one clears the other.',
                    },
                    fallback: {
                        title: 'Your face in the trail',
                        description: 'The avatar control is on the Profile tab. Every account has a generated face already, so there is nothing you must set.',
                    },
                },
                {
                    popover: {
                        title: 'Signing in, and the email box',
                        description: 'You sign in with your employee ID or, if you have given one, your email address — one box takes either. The address is optional and exists so you can reset your own password; without it, a reset needs an administrator.',
                    },
                },
                {
                    popover: {
                        title: 'Email, and whether you want it',
                        description: 'A document shared with you, a request waiting on your answer and its outcome all ring the bell — and now also reach your inbox, which is the half that works when you are not in the application. The switch sits beside the address, and with no address it is off and says so rather than quietly doing nothing. A confidential document is named by its tracking code and never by its title: an email is a copy of that sentence on a mail server and a lock screen, neither of which this application controls.',
                    },
                },
                {
                    element: '[data-tour="account-two-factor"]',
                    activate: '[data-tour="account-tabs"] button:nth-child(3)',
                    popover: {
                        title: 'A second factor, if you want one',
                        description: 'An authenticator app, scanned from a symbol on this page. It is not switched on until you have typed a code it produced — so photographing the symbol and then losing interest leaves your account exactly as it was, rather than locked. Ten recovery codes come with it, shown once and never again, because they are stored hashed: keep them somewhere other than the phone.',
                    },
                    fallback: {
                        title: 'A second factor, if you want one',
                        description: 'Two-factor authentication is on the Security tab of this page.',
                    },
                },
                {
                    element: '[data-tour="account-sign-ins"]',
                    popover: {
                        title: 'Every attempt on your account',
                        description: 'Successes and failures, with the time and the address they came from. It is yours and nobody else\'s — this is a defence for you, not a report for an administrator — and a run of failures you do not recognise is the thing worth changing a password over.',
                    },
                    fallback: {
                        title: 'Every attempt on your account',
                        description: 'The Security tab lists recent sign-ins, successful and not.',
                    },
                },
                {
                    element: '[data-tour="theme-toggle"]',
                    popover: {
                        title: 'Light or dark',
                        description: 'Remembered on this device, and applied before the page paints so you never get a flash of the wrong one.',
                    },
                    fallback: {
                        title: 'Light or dark',
                        description: 'The theme toggle sits in the header, next to the notification bell.',
                    },
                },
                {
                    popover: {
                        title: 'If you ever close it',
                        description: 'Anything you still own has to be handed to a colleague first — otherwise your files would belong to an account nobody can sign into. Documents you uploaded stay in the office register either way, under your name and with their history intact: an audit trail is a record of what happened, so it does not change hands.',
                    },
                },
            ],
        },
    ],
};
