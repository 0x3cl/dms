/**
 * Backups, and the off-site copy.
 *
 * A file of its own rather than two more entries in `settings.js`, whose
 * docblock is explicitly about "the two settings modules an office actually
 * maintains" — these two are not maintenance, they are the thing somebody is
 * glad of once.
 *
 * Four of the anchors here are rendered conditionally: the health strip only
 * when something is wrong, the active-runs strip only while something is
 * moving, and Connect and Test only once a client is saved. Each of those steps
 * therefore carries a `fallback`, because a missing element is dropped
 * silently — and a tour that skips the step explaining why no backup ever ran
 * is a tour that hides the answer.
 */
const backups = {
    key: 'backups',
    label: 'Back up the database and files',
    hint: 'Schedule, on demand, retention',
    module: 'Settings',
    icon: 'fa-solid fa-database',
    paths: ['/backups'],
    permission: 'backups.read',
    pages: [
        {
            href: '/backups',
            steps: [
                {
                    popover: {
                        title: 'Two archives, and they only work together',
                        description: 'The database holds every tracking code, audit row and recipient list; the uploads hold the bytes those rows point at. A database restored beside an empty storage tree is a register of documents that cannot be opened — so a backup of one is half a backup.',
                    },
                },
                {
                    element: '[data-tour="backups-health"]',
                    popover: {
                        title: 'What is stopping a backup',
                        description: 'This strip appears only when something is actually missing, and it names the fix rather than the fault. A backup needs three things on the server: the dump program, a running queue worker, and a writable backup folder.',
                    },
                    fallback: {
                        title: 'Nothing is stopping a backup',
                        description: 'A strip appears at the top of this page when something is missing — the dump program, the queue worker, or a writable folder. Nothing is, so there is nothing to show. `php artisan backups:doctor` asks the same three questions from a shell.',
                    },
                },
                {
                    element: '[data-tour="backups-tab-history"]',
                    popover: {
                        title: 'Three things you do here',
                        description: 'Set when backups happen, take one now, or look through what is already stored. The state above stays on screen whichever you are on, because a backup running right now is not something to hide behind a tab.',
                    },
                    fallback: {
                        title: 'Three things you do here',
                        description: 'Schedule Backup, Manual Backup and Backup History are three tabs on this page.',
                    },
                },
                {
                    element: '[data-tour="backups-schedule"]',
                    activate: '[data-tour="backups-tab-schedule"]',
                    popover: {
                        title: 'When backups happen on their own',
                        description: 'Daily, weekly or monthly, at up to three times a day, for either or both archives. If the server is off through a scheduled time, one backup is taken when it comes back — not one for every slot that was missed.',
                    },
                    fallback: {
                        title: 'The schedule',
                        description: 'Daily, weekly or monthly, at up to three times a day. It is off on a fresh install, deliberately: a schedule firing into a server with no queue worker would queue runs that never finish.',
                    },
                },
                {
                    element: '[data-tour="backups-schedule"]',
                    activate: '[data-tour="backups-tab-schedule"]',
                    popover: {
                        title: 'And how long they are kept',
                        description: 'Archives are large, so old ones are removed nightly once they are past the window. The newest archive of each kind is never removed, whatever its age — a retention window must not be able to leave this server with no backup at all. Set it to 0 to keep everything.',
                    },
                    fallback: {
                        title: 'How long they are kept',
                        description: 'The retention window removes archives past a number of days, nightly — but never the newest of each kind, whatever its age. Zero keeps everything.',
                    },
                },
                {
                    element: '[data-tour="backups-now"]',
                    activate: '[data-tour="backups-tab-manual"]',
                    popover: {
                        title: 'Or take one right now',
                        description: 'Pick what to archive and it is queued immediately. Each thing you tick becomes its own archive with its own progress, so asking for both gives you two files and two downloads.',
                    },
                    fallback: {
                        title: 'Taking one now',
                        description: 'Back up now queues a run immediately. Each target you tick becomes its own archive.',
                    },
                },
                {
                    element: '[data-tour="backups-progress"]',
                    popover: {
                        title: 'While it runs',
                        description: 'Progress is live. A database dump is measured against the size of the tables; a storage archive against the number of files. If a run sits at queued and never moves, no queue worker is running — which is what the strip at the top says out loud.',
                    },
                    fallback: {
                        title: 'While it runs',
                        description: 'A card appears here for each run in progress, with live percentage. If one sits at queued and never moves, no queue worker is running — the strip at the top of this page says so.',
                    },
                },
                {
                    element: '[data-tour="backups-history"]',
                    activate: '[data-tour="backups-tab-history"]',
                    popover: {
                        title: 'What is on the disk',
                        description: 'A folder per date, the archives inside it. This is read from the disk itself rather than from a list of runs, so what you see here is what is really there — and downloading one is the whole database in one file, which is why that is a permission of its own.',
                    },
                    fallback: {
                        title: 'What is on the disk',
                        description: 'Archives are listed here, in a folder per date, read from the disk itself. There are none yet — take one and it appears.',
                    },
                },
                {
                    popover: {
                        title: 'Deleting one cannot be undone',
                        description: 'So it asks for a code this server issues rather than a yes — the same gate as withdrawing a document, and for the same reason: the archive you are erasing may be the last copy somebody is relying on. It deletes from this server only; a copy already on Google Drive stays.',
                    },
                },
                {
                    popover: {
                        title: 'Restoring is done from a shell, on purpose',
                        description: 'There is no restore button, and there will not be: restoring over a live database is the one act with no undo at all, and it is not something to be one misclick away from. Every storage archive carries a manifest.json with the steps, and the module documentation has them too.',
                    },
                },
            ],
        },
    ],
};

const cloud = {
    key: 'cloud-backup',
    label: 'Copy backups off this server',
    hint: 'Google Drive, OAuth, folders',
    module: 'Settings',
    icon: 'fa-brands fa-google-drive',
    paths: ['/cloud-backup'],
    permission: 'cloud-backup.read',
    pages: [
        {
            href: '/cloud-backup',
            steps: [
                {
                    popover: {
                        title: 'A backup on the same server is half a backup',
                        description: 'It survives a bad migration and a mistaken delete. It does not survive the disk, the machine or the building. Connect a Google account and every new archive is copied there as well as kept here.',
                    },
                },
                {
                    element: '[data-tour="cloud-client"]',
                    popover: {
                        title: 'Step one: an OAuth client',
                        description: 'A personal Drive can only be written to by the account that owns it, so this application signs in as that account rather than as a service. Create a Web application client in the Google Cloud Console, register the redirect URI shown above, and paste the ID and secret here.',
                    },
                    fallback: {
                        title: 'Step one: an OAuth client',
                        description: 'The client ID and secret come from a Web application OAuth client in the Google Cloud Console. You need write access to this page to enter them.',
                    },
                },
                {
                    element: '[data-tour="cloud-client"]',
                    popover: {
                        title: 'The secret is never shown back',
                        description: 'Leave that field blank and the stored one is kept, so the folder can be corrected without pasting a credential again. Changing either half of the client asks for consent afresh — a new client cannot use the old one’s permission.',
                    },
                    fallback: {
                        title: 'The secret is never shown back',
                        description: 'Submitting the form with the secret blank keeps the stored one, so the folder can be changed without pasting the credential again.',
                    },
                },
                {
                    element: '[data-tour="cloud-connect"]',
                    popover: {
                        title: 'Step two: consent, once',
                        description: 'This sends you to Google to approve the access, and Google hands back a token this server keeps. The access asked for is drive.file — this application can see and change only the files it created itself, never the rest of the account’s Drive.',
                    },
                    fallback: {
                        title: 'Step two: consent, once',
                        description: 'Once a client is saved, a Connect Google account button appears here. It sends you to Google to approve the access, once.',
                    },
                },
                {
                    element: '[data-tour="cloud-test"]',
                    popover: {
                        title: 'Check it now rather than at 2am',
                        description: 'Test writes a small file to the folder and removes it, while you are still looking at the page. A copy that fails silently in the middle of the night is the failure this button exists to prevent.',
                    },
                    fallback: {
                        title: 'Check it now rather than at 2am',
                        description: 'Once an account is connected, Test connection writes a small file to the folder and removes it, so a bad setup is reported here rather than failing quietly overnight.',
                    },
                },
                {
                    popover: {
                        title: 'What it will not do',
                        description: 'Only archives taken after connecting are copied — use Copy to Drive on the Backups page for older ones. Deleting an archive on this server leaves the Drive copy alone, which is what makes it an off-site copy. And disconnecting forgets the token without revoking the grant at Google, which lives in that account’s own third-party access list.',
                    },
                },
            ],
        },
    ],
};

export default [backups, cloud];
