import { defineConfig } from '@playwright/test';
import baseConfig from './playwright.config.js';

// Runs only `e2e/screenshots.spec.js` (Faz 7 documentation screenshots).
// `playwright.config.js` excludes that file from the default suite via
// `testIgnore` - see the comment there - so it needs its own entry point
// rather than a plain `playwright test` invocation. Everything else
// (baseURL, viewport defaults) is inherited from the main config so this
// stays a single override, not a second source of truth.
//
// `globalSetup` and `timeout` ARE overridden: the shared `./e2e/global-setup.js`
// logs in as the dedicated e2e user and only warms login/dashboard/profile
// (what the smoke suite needs) - this run needs the seeded admin and every
// route the gallery screenshots, so it uses `./e2e/screenshots-global-setup.js`
// instead (see that file). `timeout` is generous (each screenshots.spec.js
// test does its own login, ~30-90s cold, plus one page navigation) so a
// route whose Vite chunk wasn't fully warmed above still has room to compile
// on its own within the test instead of losing the whole run.
export default defineConfig(baseConfig, {
    testIgnore: undefined,
    testMatch: '**/screenshots.spec.js',
    globalSetup: './e2e/screenshots-global-setup.js',
    timeout: 240000,
});
