import { defineConfig, devices } from '@playwright/test';
import { BASE_URL } from './e2e/support/base-url.js';

// These are smoke/regression tests for the Faz 1.5 major upgrades (Laravel
// 12->13, Inertia 2->3, React 18->19, Tailwind 3->4, Vite 7->8). They exercise
// the Inertia request/response cycle, form submission, session handling and
// client-side navigation against the real stack.
//
// No `webServer` here on purpose: the app + Vite dev server are already
// running in Docker (nginx on http://localhost:8000, Vite on whatever port
// `public/hot` names, reachable from the host). Playwright should not try to
// start or manage another server - it just points at the one that's already
// up.
export default defineConfig({
    testDir: './e2e',
    // `screenshots.spec.js` (Faz 7) doesn't assert anything - it logs in and
    // saves what pages look like for the READMEs' gallery. It doesn't belong
    // in the deterministic 5-test smoke suite or in CI, so it's excluded
    // from the default run here and invoked explicitly instead (see the
    // `screenshots` script in package.json, which points Playwright at
    // `playwright.screenshots.config.js` to run just this one file).
    testIgnore: '**/screenshots.spec.js',
    // Vite compiles each page module (and pre-bundles its npm dependencies,
    // e.g. recharts on the dashboard) on demand, the first time it's
    // requested - which can take tens of seconds from a cold cache. Rather
    // than padding every test's timeout for that, `globalSetup` pays that
    // cost once up front by visiting the pages this suite needs before any
    // test runs, so the tests below always hit an already-warm dev server.
    globalSetup: './e2e/global-setup.js',
    // All tests share that single dev-mode Vite server, which compiles
    // on-demand and single-threaded. Running workers in parallel would just
    // make them contend for that one compiler, so this suite runs serially
    // instead - it's 5 tests, the extra time is negligible and it buys
    // determinism.
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    retries: 0,
    reporter: 'list',
    expect: {
        timeout: 10000,
    },
    use: {
        baseURL: BASE_URL,
        trace: 'on-first-retry',
    },
    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
        },
    ],
});
