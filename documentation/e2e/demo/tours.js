import { readdir } from 'node:fs/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { join } from 'node:path';

/**
 * The tours, read from `resources/js/tutorials/`.
 *
 * `index.js` is deliberately **not** imported: it pulls in Vue and driver.js,
 * which cannot be loaded outside a browser bundle. Every other file in that
 * directory is plain data with no imports of its own — which is a property the
 * tours already had, and `loadTours()` asserts it by simply importing them.
 *
 * `mascot.js` is the one exception: it is the runner's drawing of the figure,
 * not a tour, so it is skipped by name.
 */
const TUTORIAL_DIR = fileURLToPath(new URL('../../../resources/js/tutorials/', import.meta.url));

const NOT_A_TOUR = new Set(['index.js', 'mascot.js']);

/**
 * The order the scenes are presented in.
 *
 * The registry's own order is the order the *menu* lists them in, grouped by
 * module, which is right for somebody looking for a walkthrough and wrong for
 * an audience watching one: a demo has to establish what a tracked document is
 * before it can show a trail, a link or a trash. Anything not named here keeps
 * its registry position, after these.
 */
const RUNNING_ORDER = [
    'system',
    'dashboard',
    'upload-document',
    'document-register',
    'document-page',
    'track-document',
    'sharing',
    'access-requests',
    'file-manager',
    'files-trash',
    'files-browse',
    'activity-trail',
    'download-logs',
    'document-types',
    'upload-rules',
    'users',
    'offices',
    'roles',
    'account',
    'backups',
    'cloud-backup',
    'setup',
];

/** Every tour in the application, in presentation order. */
export const loadTours = async () => {
    const files = (await readdir(TUTORIAL_DIR))
        .filter((name) => name.endsWith('.js') && !NOT_A_TOUR.has(name))
        .sort();

    const tours = [];

    for (const file of files) {
        const module = await import(pathToFileURL(join(TUTORIAL_DIR, file)).href);
        const exported = module.default;

        for (const tour of Array.isArray(exported) ? exported : [exported]) {
            tours.push({ ...tour, source: file });
        }
    }

    const position = (tour) => {
        const index = RUNNING_ORDER.indexOf(tour.key);

        return index === -1 ? RUNNING_ORDER.length + tours.indexOf(tour) : index;
    };

    return tours.sort((a, b) => position(a) - position(b));
};

/**
 * The steps of one page, with the two things the in-app runner resolves at
 * render time resolved here instead.
 *
 * A step with no `element` is a card in the middle of the screen; a step whose
 * element is missing either shows its `fallback` and ends the page, or is
 * dropped. That is `runPage()`'s rule in `resources/js/tutorials/index.js`, and
 * it is restated here rather than shared because the two runners have nothing
 * else in common — one drives driver.js in the page, this one drives a browser
 * from outside it. `ToursMatchRunnerTest` is what keeps them honest.
 */
export const stepKind = (step) => (step.element ? 'element' : 'card');

/** A filename-safe stem for a step, for the stills. */
export const slug = (text, fallback = 'step') => String(text ?? '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 48) || fallback;
