/**
 * What a scene needs on screen before its narration makes sense.
 *
 * A tour step points at an element, and some of those elements only exist once
 * something has been done: the register's bulk bar is drawn only while a row is
 * ticked, and the document-page tour has no `href` at all because it runs on
 * whichever document is open.
 *
 * The in-app runner does not need any of this — a person starts a tour from the
 * screen they are already on, having already ticked the row they were thinking
 * about. A film has nobody to do that, so each prelude does the one thing the
 * person would have done, and nothing else: a prelude that set up a whole scene
 * would be a second, hand-written demo sitting beside the tours, which is the
 * arrangement this is built to avoid.
 *
 * A prelude runs before **every** page of its tour, with the page's index and
 * href, and is written to be safe to run again: the control it has to touch is
 * often on the tour's second screen, and a prelude that only ever ran first
 * would be looking for it on the wrong one.
 *
 * A prelude that cannot do its job returns quietly. The step it was for then
 * falls back to the tour's own `fallback` text, which is already written for
 * exactly this case.
 */
import { fileURLToPath } from 'node:url';

/**
 * The file the upload scene attaches.
 *
 * The institute's own seal, which is already in the repository: a demo that
 * needed a fixture of its own would be a binary nobody maintains, and this one
 * is an image, which is what the stamp control is offered for.
 */
const SAMPLE_FILE = fileURLToPath(new URL('../../../public/ptri.png', import.meta.url));

export const preludes = {
    /** The bulk bar appears once a row is ticked. */
    'document-register': async (page) => {
        const box = page.locator('tbody input[type="checkbox"]').first();

        if (await box.count()) {
            await box.check({ timeout: 5_000 }).catch(() => null);
        }
    },

    /**
     * The recipient picker is drawn only once a level that tags people is
     * chosen, which is what the step after it is about — so the scene chooses
     * Private, exactly as somebody filling the form in would.
     */
    'upload-document': async (page) => {
        // A title and a real file, because two of this tour's steps point at
        // controls the form only draws once it has them: the stamp option is
        // offered for an image or a PDF and for nothing else. Filling the form
        // in is also simply what the scene is about — an upload form filmed
        // empty is a form nobody has used.
        const title = page.locator('[data-tour="document-title"]');

        if (await title.count()) {
            await title.fill('Memorandum — textile testing schedule', { timeout: 5_000 }).catch(() => null);
        }

        const file = page.locator('[data-tour="document-file"]');

        if (await file.count()) {
            await file.setInputFiles(SAMPLE_FILE).catch(() => null);
        }

        const level = page
            .locator('[data-tour="document-visibility"] label')
            .filter({ hasText: /private/i })
            .first();

        if (await level.count()) {
            await level.click({ timeout: 5_000 }).catch(() => null);
        }
    },

    /**
     * This tour runs on an open document, so open one — and prefer one that is
     * restricted to named people, because the last two steps are about the
     * tagged list and a public document has none.
     */
    'document-page': async (page) => {
        if (/\/documents\/view\//.test(page.url())) {
            return;
        }

        await page.goto('/documents', { waitUntil: 'domcontentloaded' });

        const restricted = page.locator('tbody tr').filter({ hasText: /private|confidential/i }).first();
        const row = (await restricted.count()) ? restricted : page.locator('tbody tr').first();

        if (!(await row.count())) {
            return;
        }

        await row.click({ timeout: 5_000 }).catch(() => null);
        await page.waitForURL(/\/documents\/view\//, { timeout: 10_000 }).catch(() => null);
    },

    /** The trail and the thread are behind buttons, and the trail is the point. */
    'activity-trail': async (page) => {
        await page.waitForLoadState('networkidle').catch(() => null);
    },
};

export const preludeFor = (key) => preludes[key] ?? null;
