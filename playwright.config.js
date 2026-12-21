import { defineConfig } from '@playwright/test';

/**
 * The feature demo, driven by Playwright.
 *
 * This is not a test suite and deliberately asserts almost nothing — `tests/`
 * is where correctness lives. What this produces is a *presentation*: a film
 * and a numbered set of stills of DocTrack's features, narrated by the same
 * words the in-app tutorials use.
 *
 * It is generated from `resources/js/tutorials/` rather than from a script
 * somebody wrote beside them, which is the whole point: a tour step reworded
 * there is reworded here, and a feature that gains a tour gains a scene. A
 * second hand-written list of what this application does is exactly how a demo
 * comes to show a screen that no longer exists.
 *
 * See `documentation/e2e/README.md`.
 */
const BASE_URL = process.env.DEMO_BASE_URL ?? 'http://127.0.0.1:8000';

/** Where the signed-in session is kept between the setup project and the demo. */
export const STATE_FILE = './documentation/e2e/demo/output/.auth/state.json';

export default defineConfig({
    testDir: './documentation/e2e/demo',
    outputDir: './documentation/e2e/demo/output/.artifacts',
    // A demo runs in order, in one browser: the scenes build on each other's
    // state and two of them racing would film each other's dialogs.
    workers: 1,
    fullyParallel: false,
    // Nothing here is retried. A retry re-films the same scene, which leaves
    // two videos of one feature and no way to tell which is the good one.
    retries: 0,
    // Playwright keeps its own copy of every video under `outputDir`, and the
    // film is saved out of it under the scene's name — so keeping both doubles
    // a quarter of a gigabyte for nothing. A failed scene keeps its artifacts,
    // which is when they are worth having.
    preserveOutput: 'failures-only',
    // A list on the terminal and nothing else. Playwright's HTML report copies
    // every video into itself, which is a second 220 MB of the same film — and
    // the report this run exists to produce is `output/index.html`, built from
    // the transcript by `build-sheet.js`.
    reporter: [['list']],
    timeout: 10 * 60 * 1000,
    expect: { timeout: 15_000 },
    use: {
        baseURL: BASE_URL,
        // 1280x720: a projector's shape, and the width the sidebar is drawn at
        // rather than collapsed behind a button.
        viewport: { width: 1280, height: 720 },
        video: { mode: 'on', size: { width: 1280, height: 720 } },
        screenshot: 'off',
        trace: 'off',
        actionTimeout: 20_000,
        // The narration is paced for a human reader, so the browser is driven
        // at something near human speed too.
        launchOptions: { slowMo: Number(process.env.DEMO_SLOW_MO ?? 120) },
    },
    projects: [
        // Signing in once and reusing the session: a scene is about the feature
        // it is named after, and nine seconds of the login form in front of each
        // one is nine seconds of something already shown.
        { name: 'sign-in', testMatch: /auth\.setup\.js/ },
        {
            name: 'demo',
            dependencies: ['sign-in'],
            testIgnore: /auth\.setup\.js/,
            use: { storageState: STATE_FILE },
        },
    ],
});
