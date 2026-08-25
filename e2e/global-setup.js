import { chromium, request as apiRequest } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { BASE_URL } from './support/base-url.js';
import { E2E_USER } from './support/test-user.js';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

// Generous on purpose: from a cold `node_modules/.vite` cache, Vite can take
// 20-40s+ to pre-bundle a heavy dependency (recharts, on the dashboard) the
// first time a page that imports it is requested. This warm-up eats that
// cost once, up front, so the actual tests can keep normal, tight timeouts
// instead of everyone needing a 40s allowance "just in case".
const WARM_TIMEOUT = 90000;

/**
 * Reads the Vite dev server's own advertised URL from `public/hot` (written
 * by `laravel-vite-plugin` on startup) instead of hardcoding a port - the
 * port isn't guaranteed to stay the same run to run (Vite bumps it if its
 * usual port is already taken on the host).
 */
function readViteOrigin() {
    const hotFile = path.join(__dirname, '..', 'public', 'hot');
    const contents = readFileSync(hotFile, 'utf8').trim();
    return new URL(contents).origin;
}

/**
 * Polls the Vite dev server directly until it responds, so a slow "npm ci"
 * inside the vite container (see docker-compose.yml) doesn't get confused
 * with an actual test failure once we move on to the real browser warm-up.
 */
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

export default async function globalSetup() {
    const viteOrigin = readViteOrigin();
    console.log(`[global-setup] public/hot -> ${viteOrigin}; waiting for Vite to be reachable...`);
    await waitForViteReady(viteOrigin);

    console.log(
        '[global-setup] Warming the pages/chunks the suite exercises (login, dashboard, profile)...',
    );
    const browser = await chromium.launch();
    const page = await browser.newPage();
    try {
        await page.goto(`${BASE_URL}/login`, { timeout: WARM_TIMEOUT });
        await page.locator('#email').waitFor({ state: 'visible', timeout: WARM_TIMEOUT });
        await page.locator('#email').fill(E2E_USER.email);
        await page.locator('#password').fill(E2E_USER.password);
        await page.getByRole('button', { name: 'Sign In' }).click();

        // Dashboard.jsx pulls in `recharts`, which is the single slowest
        // thing Vite has to pre-bundle in this app.
        await page.waitForURL('**/dashboard', { timeout: WARM_TIMEOUT });
        await page.getByText('Match Rate').waitFor({ state: 'visible', timeout: WARM_TIMEOUT });

        // Also warm Profile/Edit.jsx and its partials (headlessui, etc.),
        // since the client-side navigation test visits it too.
        await page.getByRole('link', { name: 'Profile' }).click();
        await page.waitForURL('**/profile', { timeout: WARM_TIMEOUT });
        await page.getByText('Avatar Upload').waitFor({ state: 'visible', timeout: WARM_TIMEOUT });

        // The "valid credentials" test does a *hard* `page.reload()` on
        // /dashboard (to prove the session cookie, not just client state,
        // is what's keeping the user in). A client-side Inertia visit to
        // /dashboard (the one above) never triggers a real fetch of the
        // layout's CSS background-image (`backgroundbg.webp`) - only an
        // actual full document load does. So without this, that reload is
        // the *first* time Vite is ever asked for that asset, and paying
        // for it there intermittently blew straight through the test's
        // timeout right after a cold Vite restart. Doing one real reload
        // here pays that cost during warm-up instead.
        await page.goto(`${BASE_URL}/dashboard`, { timeout: WARM_TIMEOUT });
        await page.getByText('Match Rate').waitFor({ state: 'visible', timeout: WARM_TIMEOUT });
        await page.waitForLoadState('networkidle', { timeout: WARM_TIMEOUT });

        console.log('[global-setup] Vite is warm - running the suite.');
    } finally {
        await browser.close();
    }
}
