import { test as setup, expect } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import { dirname } from 'node:path';
import { STATE_FILE } from '../../../playwright.config.js';
import { ACCOUNT } from './account.js';

/**
 * Sign in once, and keep the session for every scene.
 *
 * It also stands in for a readiness check: this is the first thing that touches
 * the application, so a server that is not running, an unseeded database or a
 * frontend that was never built all fail here with one message rather than as a
 * blank screenshot in the middle of the film.
 */
setup('sign in', async ({ page, baseURL }) => {
    const response = await page.goto('/login', { waitUntil: 'domcontentloaded' }).catch(() => null);

    if (!response) {
        throw new Error(
            `Nothing is answering at ${baseURL}. Start the application first — `
            + '`composer run dev`, or `php artisan serve` with `npm run build` already done.',
        );
    }

    await expect(
        page.locator('input[autocomplete="username"]'),
        'The sign-in form did not render. Has the frontend been built (`npm run build`)?',
    ).toBeVisible({ timeout: 20_000 });

    await page.fill('input[autocomplete="username"]', ACCOUNT.login);
    await page.fill('input[type="password"]', ACCOUNT.password);
    await page.click('button[type="submit"]');

    await page.waitForURL(/\/dashboard/, { timeout: 20_000 }).catch(() => null);

    if (!/\/dashboard/.test(page.url())) {
        throw new Error(
            `Could not sign in as ${ACCOUNT.login}. Seed the database first: `
            + '`php artisan migrate --seed` creates employee 826 with the password "password".',
        );
    }

    await mkdir(dirname(STATE_FILE), { recursive: true });
    await page.context().storageState({ path: STATE_FILE });
});
