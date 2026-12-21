/**
 * The account the demo is filmed as.
 *
 * `DatabaseSeeder` creates employee 826 holding SUPERADMIN, which is what makes
 * the whole set of tours available — `isTutorialAvailable()` filters a tour
 * against the signed-in account's permissions, so filming as anything narrower
 * would silently drop scenes rather than fail.
 */
export const ACCOUNT = {
    login: process.env.DEMO_LOGIN ?? '826',
    password: process.env.DEMO_PASSWORD ?? 'password',
};
