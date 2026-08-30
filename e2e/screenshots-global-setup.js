import { chromium, request as apiRequest } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { BASE_URL } from './support/base-url.js';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

// Dedicated global setup for `screenshots.spec.js` only - deliberately not
// `./global-setup.js`. That file logs in as the dedicated e2e user
// (`support/test-user.js`) to warm the pages the smoke suite visits; this
// gallery instead needs the seeded demo admin (`inertia@test.com`, see
// `screenshots.spec.js`) so `/admin/users` renders real seeded data, and it
// needs every route the gallery screenshots, not just login/dashboard/profile.
// Duplicating the small vite-readiness helpers below (rather than importing
// them from `./global-setup.js`, which doesn't export them) keeps this file
// self-contained and keeps `./global-setup.js` untouched for the smoke suite.
const ADMIN_USER = {
    email: 'inertia@test.com',
    password: '159951',
};

// See the identical constant in `./global-setup.js` for why this is so
// generous: a cold Vite dependency cache can take tens of seconds to a few
// minutes to pre-bundle a chunk on first request, and this warm-up eats that
// cost once so the actual screenshot test can use tight, predictable waits.
const WARM_TIMEOUT = 300000;

function readViteOrigin() {
    const hotFile = path.join(__dirname, '..', 'public', 'hot');
    const contents = readFileSync(hotFile, 'utf8').trim();
    return new URL(contents).origin;
}

async function waitForViteReady(viteOrigin) {
    const api = await apiRequest.newContext();
    const deadline = Date.now() + WARM_TIMEOUT;
    try {
        for (;;) {
            try {
                const res = await api.get(`${viteOrigin}/@vite/client`, { timeout: 5000 });
                if (res.ok()) return;
            } catch {
                // Vite/Docker not answering yet - keep polling until the deadline.
            }
            if (Date.now() > deadline) {
                throw new Error(`Vite dev server at ${viteOrigin} never became ready`);
            }
            await new Promise((resolve) => setTimeout(resolve, 1000));
        }
    } finally {
        await api.dispose();
    }
}

// Every route the gallery screenshots. Warming all of them here means the
// actual screenshot test (which reuses the same Vite dev server) hits an
// already-compiled chunk for each one instead of racing a cold compile
// against its own timeout.
const ROUTES_TO_WARM = [
    '/dashboard',
    '/sprints',
    '/ai-insights',
    '/talent-matrix',
    '/dropbox',
    '/inbox',
    '/admin/users',
    '/profile',
    '/workspaces',
];

export default async function globalSetup() {
    const viteOrigin = readViteOrigin();
    console.log(
        `[screenshots-global-setup] public/hot -> ${viteOrigin}; waiting for Vite to be reachable...`,
    );
    await waitForViteReady(viteOrigin);

    console.log(
        '[screenshots-global-setup] Logging in as the seeded admin and warming every route...',
    );
    const browser = await chromium.launch();
    const page = await browser.newPage();
    try {
        await page.goto(`${BASE_URL}/login`, { timeout: WARM_TIMEOUT });
        await page.locator('#email').waitFor({ state: 'visible', timeout: WARM_TIMEOUT });
        await page.locator('#email').fill(ADMIN_USER.email);
        await page.locator('#password').fill(ADMIN_USER.password);
        await page.getByRole('button', { name: 'Sign In' }).click();
        await page.waitForURL('**/dashboard', { timeout: WARM_TIMEOUT });

        const failedToWarm = [];
        for (const route of ROUTES_TO_WARM) {
            console.log(`[screenshots-global-setup] warming ${route}...`);
            try {
                // `domcontentloaded`, not the default `load`: `load` also
                // waits on every referenced image (Profile, for one, falls
                // back to a third-party ui-avatars.com placeholder when a
                // user has no avatar), and one slow/unreachable image would
                // stall this whole warm-up for a route whose JS chunk is
                // otherwise long since compiled. `networkidle` right after is
                // best-effort for the same reason - bounded so a single
                // lingering request can't do the same thing, since all this
                // loop needs is "the route's chunk is compiled server-side",
                // not "every resource finished".
                await page.goto(`${BASE_URL}${route}`, {
                    waitUntil: 'domcontentloaded',
                    timeout: WARM_TIMEOUT,
                });
                try {
                    await page.waitForLoadState('networkidle', { timeout: 15000 });
                } catch {
                    // Fine - the chunk itself already compiled
                    // (domcontentloaded resolved), which is all this warm-up
                    // needs.
                }
            } catch (err) {
                // One route failing to warm (e.g. a still-cold Vite chunk
                // fighting another process for compile time) shouldn't sink
                // the whole run - the actual screenshot test still tries
                // every route itself, with its own generous waits. Note it
                // and move on; `screenshots.spec.js`'s own timeout is what
                // decides whether that route ultimately succeeds.
                failedToWarm.push(route);
                console.warn(
                    `[screenshots-global-setup] ${route} did not warm in time: ${err.message}`,
                );
            }
        }
        if (failedToWarm.length > 0) {
            console.warn(
                `[screenshots-global-setup] routes that did not pre-warm (test will still attempt them): ${failedToWarm.join(', ')}`,
            );
        }

        console.log('[screenshots-global-setup] Vite is warm - running the screenshot test.');
    } finally {
        await browser.close();
    }
}
