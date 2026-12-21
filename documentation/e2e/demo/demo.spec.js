import { test } from '@playwright/test';
import { mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';
import { loadTours, slug } from './tours.js';
import { preludeFor } from './preludes.js';
import { ACCOUNT } from './account.js';

/**
 * The film.
 *
 * One scene per tour, walked in the same order, through the same URLs, pointing
 * at the same elements and reading the same words as the tutorial a person can
 * start from the lightbulb in the header. Nothing about what DocTrack does is
 * written here: this file knows how to *film* a tour and nothing about which
 * ones exist or what they say.
 */
const OUTPUT = fileURLToPath(new URL('./output/', import.meta.url));
const STILLS = join(OUTPUT, 'stills');
const SCRIPT = join(OUTPUT, 'script');
const FILM = join(OUTPUT, 'film');

const OVERLAY = fileURLToPath(new URL('./overlay.js', import.meta.url));

/**
 * How long a step is held on screen.
 *
 * Read-aloud pace rather than a fixed beat: a step of three sentences held as
 * long as a step of six words is a step nobody finished reading, and the
 * narration here is the tours' own prose, which varies by a factor of five.
 */
const SPEED = Number(process.env.DEMO_SPEED ?? 1);
const dwell = (text) => {
    const words = String(text ?? '').trim().split(/\s+/).filter(Boolean).length;

    return Math.round(Math.min(11_000, 1_900 + words * 220) * SPEED);
};

const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * How long the ring, the popover and the mascot take to arrive.
 *
 * Long enough for every transition in `overlay.css` to finish, because a still
 * taken mid-slide shows the *previous* step's element ringed beneath this
 * step's words — which is not a blurry screenshot but a wrong one.
 */
const SETTLE = Math.round(700 * Math.max(SPEED, 0.6));

/** Everything the film said, in order, for the script and the contact sheet. */
const transcript = [];

const record = (entry) => {
    transcript.push(entry);
};

/**
 * Start a scene's stills from empty.
 *
 * The frames are numbered by what actually happened, so a run in which a step
 * falls back leaves fewer of them. Without this, yesterday's longer run's
 * frames stay in the directory and the contact sheet shows a scene that is part
 * one run and part another.
 */
const freshDir = async (dir) => {
    await rm(dir, { recursive: true, force: true });
    await mkdir(dir, { recursive: true });
};

const shot = async (page, dir, index, name) => {
    const file = join(dir, `${String(index).padStart(2, '0')}-${slug(name)}.png`);

    await page.screenshot({ path: file });

    return file;
};

/**
 * Click whatever a step needs opened first.
 *
 * `activate()` in the in-app runner, with the marker moved over each control so
 * the audience sees where the click landed — an element that appears because a
 * drawer silently opened reads as the page rearranging itself.
 */
const activate = async (page, step) => {
    const selectors = (Array.isArray(step.activate) ? step.activate : [step.activate]).filter(Boolean);

    for (const selector of selectors) {
        const target = page.locator(selector).first();

        if (!(await target.count())) {
            continue;
        }

        await page.evaluate(
            ([sel]) => window.__demo?.pointAt(sel, { tap: true }),
            [selector],
        ).catch(() => null);
        await pause(360 * SPEED);
        await target.click({ timeout: 5_000 }).catch(() => null);
        await page.evaluate(() => window.__demo?.hideCursor()).catch(() => null);
        await pause(420 * SPEED);
    }
};

const tours = await loadTours();

test.describe.configure({ mode: 'serial' });

/**
 * The opening: the sign-in screen, filmed once.
 *
 * It runs with no stored session deliberately — the rest of the film is signed
 * in, and an audience that never sees the door does not know there is one.
 */
test.describe('Opening', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('00 · DocTrack', async ({ page }) => {
        const dir = join(STILLS, '00-opening');

        await freshDir(dir);
        await page.addInitScript({ path: OVERLAY });
        await page.goto('/login', { waitUntil: 'domcontentloaded' });
        await pause(900 * SPEED);

        await page.evaluate(() => window.__demo?.titleCard({
            kicker: 'DOST-PTRI',
            title: 'DocTrack',
            body: 'A document register with a tracking code, a printable QR Tracker and an audit trail anybody holding the document can follow — beside a file manager for everything that is not tracked.',
            pose: 'welcome',
        }));
        await shot(page, dir, 1, 'title');
        await pause(4_200 * SPEED);
        await page.evaluate(() => window.__demo?.hideTitleCard());
        await pause(600 * SPEED);

        await page.evaluate(() => window.__demo?.step({
            eyebrow: 'Signing in',
            title: 'One field, either identifier',
            description: '',
            body: 'The employee ID the office issues, or an email address where the account has one. The form posts a single field and the server decides which column from the shape of what was typed — asking somebody to classify their own identifier before they may type it is work the server can do.',
            index: 1,
            total: 2,
            position: 'first',
        }));
        await shot(page, dir, 2, 'sign-in');
        await pause(dwell('x '.repeat(55)));

        await page.evaluate(() => window.__demo?.clear());
        await page.fill('input[autocomplete="username"]', ACCOUNT.login);
        await page.fill('input[type="password"]', ACCOUNT.password);
        await pause(600 * SPEED);
        await page.click('button[type="submit"]');
        await page.waitForURL(/\/dashboard/, { timeout: 20_000 }).catch(() => null);
        await pause(1_400 * SPEED);
        await shot(page, dir, 3, 'arrived');

        record({
            number: '00',
            tour: 'opening',
            module: 'DocTrack',
            label: 'Opening',
            steps: [
                { title: 'DocTrack', body: 'Title card.' },
                { title: 'One field, either identifier', body: 'The employee ID, or an email address where the account has one.' },
            ],
        });
    });
});

/**
 * One test per tour.
 *
 * A test per scene rather than one long test, because a scene is the unit
 * somebody presenting actually wants: `--grep` films one feature, a scene that
 * fails leaves the rest of the film intact, and Playwright writes a video per
 * test, so the output is a named clip per module as well as a whole film.
 */
for (const [position, tour] of tours.entries()) {
    const number = String(position + 1).padStart(2, '0');

    test(`${number} · ${tour.module} · ${tour.label}`, async ({ page }, testInfo) => {
        const dir = join(STILLS, `${number}-${tour.key}`);
        const entry = { number, tour: tour.key, module: tour.module, label: tour.label, hint: tour.hint ?? '', source: tour.source, steps: [] };
        let shotIndex = 0;

        await freshDir(dir);
        await page.addInitScript({ path: OVERLAY });

        // The tour's first page, so the title card is drawn over the screen the
        // scene is about rather than over whatever the last scene left up.
        const opening = tour.pages.find((each) => each.href)?.href ?? '/dashboard';

        await page.goto(opening, { waitUntil: 'domcontentloaded' });
        await pause(900 * SPEED);

        await page.evaluate(([kicker, title, body]) => window.__demo?.titleCard({ kicker, title, body, pose: 'presenting' }), [
            tour.module,
            tour.label,
            tour.hint ?? '',
        ]);
        await shot(page, dir, ++shotIndex, 'card');
        await pause(2_800 * SPEED);
        await page.evaluate(() => window.__demo?.hideTitleCard());
        await pause(500 * SPEED);

        const total = tour.pages.reduce((sum, each) => sum + each.steps.length, 0);
        let counted = 0;
        let stopped = false;

        for (const [pageIndex, tourPage] of tour.pages.entries()) {
            if (stopped) {
                break;
            }

            if (tourPage.href && !page.url().endsWith(tourPage.href)) {
                await page.goto(tourPage.href, { waitUntil: 'domcontentloaded' });
                await pause(1_100 * SPEED);
            }

            // Before every page, not only the first: a tour's second page is a
            // different screen, and the control a prelude has to touch — the
            // upload form's privacy level, say — is on that one.
            const prelude = preludeFor(tour.key);

            if (prelude) {
                await prelude(page, { pageIndex, href: tourPage.href ?? null }).catch(() => null);
                await pause(700 * SPEED);
            }

            await page.evaluate(([module, index, count]) => window.__demo?.chip(module, index, count), [
                tour.module,
                counted,
                total,
            ]);

            for (const [stepIndex, step] of tourPage.steps.entries()) {
                counted += 1;

                const first = counted === 1;
                const last = counted === total;
                const position = first ? 'first' : last ? 'last' : 'middle';

                if (step.element) {
                    await activate(page, step);
                }

                const target = step.element ? page.locator(step.element).first() : null;
                const present = step.element
                    ? await page.evaluate(([sel]) => window.__demo?.present(sel) ?? false, [step.element]).catch(() => false)
                    : true;

                // The element is not on this screen. That is the ordinary case
                // the tours already answer: show the fallback and end the scene,
                // or drop the step. An empty trash has no row to point at.
                if (!present) {
                    if (!step.fallback) {
                        continue;
                    }

                    await page.evaluate(([eyebrow, title, body, index, count]) => window.__demo?.step({
                        eyebrow, title, body, index, total: count, position: 'middle',
                    }), [`${tour.module} · nothing to point at`, step.fallback.title, step.fallback.description, counted, total]);

                    entry.steps.push({ title: step.fallback.title, body: step.fallback.description, kind: 'fallback' });
                    await pause(SETTLE);
                    await shot(page, dir, ++shotIndex, step.fallback.title);
                    await pause(dwell(step.fallback.description));
                    stopped = true;

                    break;
                }

                if (target) {
                    await target.scrollIntoViewIfNeeded({ timeout: 5_000 }).catch(() => null);
                    await pause(420 * SPEED);
                }

                await page.evaluate(([selector, eyebrow, title, body, index, count, pose]) => window.__demo?.step({
                    selector, eyebrow, title, body, index, total: count, position: pose,
                }), [
                    step.element ?? null,
                    `${tour.module} · ${tour.label}`,
                    step.popover?.title ?? '',
                    step.popover?.description ?? '',
                    counted,
                    total,
                    position,
                ]);
                await page.evaluate(([module, index, count]) => window.__demo?.chip(module, index, count), [
                    tour.module,
                    counted,
                    total,
                ]);

                entry.steps.push({
                    title: step.popover?.title ?? '',
                    body: step.popover?.description ?? '',
                    element: step.element ?? null,
                    kind: step.element ? 'element' : 'card',
                });

                // The ring slides to its new element over a few hundred
                // milliseconds. A still taken before it lands shows the previous
                // step's element highlighted under this step's words.
                await pause(SETTLE);
                await shot(page, dir, ++shotIndex, step.popover?.title ?? `step-${stepIndex}`);
                await pause(Math.max(0, dwell(step.popover?.description) - SETTLE));
            }
        }

        // One clean still of the screen with the narration taken down: the
        // stills are presentation material, and a slide of the page itself is
        // worth more than a slide of the demo's own chrome.
        await page.evaluate(() => window.__demo?.clear());
        await pause(500 * SPEED);
        await shot(page, dir, ++shotIndex, 'screen');

        record(entry);

        // Keep the clip beside the stills under the scene's own name. Playwright
        // files a video under a generated directory per test, which is the one
        // thing a presenter cannot work with.
        const video = page.video();

        if (video) {
            await mkdir(FILM, { recursive: true });
            await page.close();
            await video.saveAs(join(FILM, `${number}-${slug(tour.key)}.webm`)).catch(() => null);
        }
    });
}

/**
 * The transcript is merged into whatever is already there, not written over it.
 *
 * A run filtered with `--grep` re-films one scene, and a transcript rewritten
 * from that run alone would leave the contact sheet describing one scene and
 * showing twenty-four — stills on disk for scenes whose words had just been
 * deleted. A scene that ran replaces its own entry and nothing else's.
 */
test.afterAll(async () => {
    await mkdir(SCRIPT, { recursive: true });

    const file = join(SCRIPT, 'transcript.json');
    const existing = await readFile(file, 'utf8').then(JSON.parse).catch(() => []);
    const merged = [...existing.filter((each) => !transcript.some((fresh) => fresh.tour === each.tour)), ...transcript]
        .sort((a, b) => String(a.number ?? '').localeCompare(String(b.number ?? '')));

    await writeFile(file, `${JSON.stringify(merged, null, 4)}\n`, 'utf8');
});
