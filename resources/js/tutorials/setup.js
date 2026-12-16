/**
 * Readiness: the screen that answers the question before every other screen.
 *
 * Offered on `when` rather than on a permission, which is the only tour here
 * that is. Setup carries no `{module}.{action}` grant — its route is gated on
 * `role:SUPERADMIN`, because everything it reports is a fact about the server
 * and the remedy for each line is a shell — so filtering it by permission would
 * either offer it to everybody or need a permission invented to hide it with.
 *
 * Three steps and no `fallback` on two of them, deliberately: the summary strip
 * and the first group card are rendered unconditionally, so a missing element
 * there is a markup change rather than a state this tour has to explain. The
 * step that *is* conditional is none of them — which is why this tour is short.
 */
const setup = {
    key: 'setup',
    label: 'Check this installation is ready',
    hint: 'Storage link, daemons, backups',
    module: 'Overview',
    icon: 'fa-solid fa-clipboard-check',
    paths: ['/setup'],
    permission: null,
    when: (auth) => auth?.role === 'SUPERADMIN',
    pages: [
        {
            href: '/setup',
            steps: [
                {
                    popover: {
                        title: 'What this page is for',
                        description: 'Everything listed here is a fact about the server that no migration or seeder can put right — a storage link, a filesystem permission, a PHP extension, a daemon, a cron entry, a connected Drive account. They all fail the same way: the application goes on reporting success while some other screen looks broken.',
                    },
                },
                {
                    element: '[data-tour="setup-summary"]',
                    popover: {
                        title: 'One verdict, in three states',
                        description: 'Green means every required check passes. A check can also read as unknown — a queue worker reports itself through the cache, so an install that keeps nothing between requests can only say that nothing has reported. Unknown is not a fault, and reporting it as one is how a warning becomes something people scroll past.',
                    },
                },
                {
                    element: '[data-tour="setup-group"]',
                    popover: {
                        title: 'Required, and optional',
                        description: 'An optional check is amber and says what is lost — an office with no Reverb and no off-site copy is a working office. A required one is rose and names the command to run. Each line carries its own remedy, because "something is wrong" is the question you already had.',
                    },
                },
                {
                    element: '[data-tour="setup-recheck"]',
                    popover: {
                        title: 'Nothing is cached',
                        description: 'Every check is read live, so re-running them is a reload of this page and there is no stale verdict to clear. `php artisan setup:doctor` asks the same questions from a shell and exits non-zero when something required is missing, which is what a deployment script should fail on.',
                    },
                },
            ],
        },
    ],
};

export default setup;
