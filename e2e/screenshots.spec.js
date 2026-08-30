import { test, expect } from '@playwright/test';

// Documentation screenshots for the READMEs (Faz 7). This is NOT part of the
// smoke/regression suite in `e2e/inertia-auth.spec.js` - it doesn't assert
// behaviour, it just walks the app and saves what it looks like - so
// `playwright.config.js` excludes it from the default run via `testIgnore`
// and it's invoked explicitly (see the `screenshots` script in
// package.json).
//
// Logs in as the seeded demo admin (`inertia@test.com`), not the dedicated
// e2e user in `support/test-user.js` / `support/login.js`: the gallery needs
// to show real seeded data (sprints, cards, users) and an admin-only page
// (`/admin/users`), which the bare e2e user doesn't have.
const ADMIN_USER = {
    email: 'inertia@test.com',
    password: '159951',
};

const SCREENSHOT_DIR = 'docs/screenshots';

// Cold-Vite-compile margin, same rationale as `WARM_TIMEOUT` in
// `screenshots-global-setup.js` - kept generous here too since global setup
// is best-effort (a route that didn't finish warming there still has to
// succeed on its own here).
const READY_TIMEOUT = 120000;

test.use({
    viewport: { width: 1440, height: 900 },
    deviceScaleFactor: 2,
});

/**
 * Navigates to `path` and waits for `readyText` (page-specific content, not
 * layout chrome) to be visible, then screenshots either the viewport or the
 * full scrollable page (`fullPage`), and saves it under
 * `docs/screenshots/`.
 *
 * Navigation uses `domcontentloaded`, not the default `load`: `load` also
 * waits on every referenced image, and Profile's avatar falls back to a
 * third-party ui-avatars.com placeholder when a user has none, which has
 * been observed to stall `load` well past any reasonable timeout. The
 * `networkidle` wait afterwards is the same story - best-effort and bounded,
 * not a hard requirement, since `readyText` is the real signal that the page
 * has rendered.
 */
async function shoot(page, path, filename, readyText, { fullPage = false } = {}) {
    await page.goto(path, { waitUntil: 'domcontentloaded', timeout: READY_TIMEOUT });
    await page.getByText(readyText).first().waitFor({ state: 'visible', timeout: READY_TIMEOUT });
    try {
        await page.waitForLoadState('networkidle', { timeout: 15000 });
    } catch {
        // Fine - readyText above already confirmed the page rendered.
    }
    await page.screenshot({ path: `${SCREENSHOT_DIR}/${filename}`, fullPage });
}

// Signed-out pages live in their own describe block, deliberately WITHOUT the
// authenticated block's `beforeEach` below - a top-level `beforeEach` applies
// to every test in the file regardless of which `describe` it sits in, so
// mixing a "must be signed out" test into the authenticated block made it
// log in first, and `/login` then redirected the already-authenticated
// session straight to `/dashboard` (the exact bug this comment is here to
// stop from recurring).
test.describe('documentation screenshots (signed out)', () => {
    test('login page', async ({ page }) => {
        await page.goto('/login', { waitUntil: 'domcontentloaded', timeout: READY_TIMEOUT });
        await page.locator('#email').waitFor({ state: 'visible', timeout: READY_TIMEOUT });
        try {
            await page.waitForLoadState('networkidle', { timeout: 15000 });
        } catch {
            // Fine - the form being visible is the real signal.
        }
        await page.screenshot({ path: `${SCREENSHOT_DIR}/login.png` });
    });
});

// Each authenticated page gets its OWN test (rather than one test walking
// all of them) on purpose: with a single shared test, one slow/cold route
// eats the whole test's timeout budget and every page after it in the list
// is lost too - that's exactly what happened when this was one
// "authenticated pages" test. Separate tests give each page its own timeout
// and let the rest keep going if one fails. `beforeEach` pays the login cost
// again per test, which is fine here - this isn't a CI-gating suite, it runs
// once on demand.
test.describe('documentation screenshots (authenticated)', () => {
    test.beforeEach(async ({ page }) => {
        await page.goto('/login', { waitUntil: 'domcontentloaded', timeout: READY_TIMEOUT });
        await page.locator('#email').fill(ADMIN_USER.email);
        await page.locator('#password').fill(ADMIN_USER.password);
        await page.getByRole('button', { name: 'Sign In' }).click();
        await expect(page).toHaveURL(/\/dashboard$/, { timeout: READY_TIMEOUT });
    });

    test('dashboard', async ({ page }) => {
        await shoot(page, '/dashboard', 'dashboard.png', 'Match Rate');
    });

    test('sprint board (active sprint only)', async ({ page }) => {
        // The sprint board renders every sprint as its own card
        // (`initialSprints.map`, no picker/filter UI). The seed data
        // currently carries two: the active one we actually want to show
        // (sp10, "Sprint 12 — Realtime & Vault Sertlestirme") and a
        // `[DEMO]` seed-data sprint alongside it, sitting next to it in the
        // same grid row (`xl:grid-cols-2`). The `[DEMO]` sprint is seed
        // noise, not a product feature, so it's hidden from the DOM before
        // capturing (not cropped/clipped) rather than shown alongside the
        // real one - the grid reflows around the one remaining card.
        //
        // NOT `fullPage: true` here: a full-page capture of this route
        // leaves a tall dead zone below the sidebar (which is a fixed
        // height, not page height) and a wide empty gap on the right (the
        // grid only had one card left in it after the hide above) - a
        // plain viewport screenshot, same as every other page in this
        // gallery, avoids both. The sprint title, badges, ACTIVE pill and
        // all three column headers with their counts already sit within
        // the first 900px, and each column's first 1-2 cards render fully
        // below that, so nothing needs scrolling into view first.
        await page.goto('/sprints', { waitUntil: 'domcontentloaded', timeout: READY_TIMEOUT });
        await page
            .getByText('Sprint Task Board')
            .first()
            .waitFor({ state: 'visible', timeout: READY_TIMEOUT });
        try {
            await page.waitForLoadState('networkidle', { timeout: 15000 });
        } catch {
            // Fine.
        }
        const activeSprintCard = page
            .locator(
                'xpath=//h3[contains(text(), "Realtime & Vault")]/ancestor::div[contains(@class, "min-h-[420px]")]',
            )
            .first();
        await activeSprintCard.waitFor({ state: 'visible', timeout: READY_TIMEOUT });
        const otherSprintCards = page.locator(
            'xpath=//div[contains(@class, "min-h-[420px]")][not(.//h3[contains(text(), "Realtime & Vault")])]',
        );
        await otherSprintCards.evaluateAll((nodes) =>
            nodes.forEach((el) => {
                el.style.display = 'none';
            }),
        );
        await page.screenshot({ path: `${SCREENSHOT_DIR}/sprint-board.png` });
    });

    test('ai insights', async ({ page }) => {
        await shoot(page, '/ai-insights', 'ai-insights.png', 'Predictive Matcher');
    });

    test('talent matrix', async ({ page }) => {
        await shoot(page, '/talent-matrix', 'talent-matrix.png', 'Talent Score');
    });

    test('sprint dropbox (vault)', async ({ page }) => {
        await shoot(page, '/dropbox', 'vault.png', 'Accessible Dropboxes');
    });

    test('chat inbox', async ({ page }) => {
        await shoot(page, '/inbox', 'chat-inbox.png', 'Chat History');
    });

    // Conversation partner id 320 (Deniz Yılmaz) - the admin's richest seeded
    // conversation (7 messages) as of the showcase chat data being seeded.
    // A message-bubble room reads better than the bare inbox list for a
    // README screenshot, so both are captured; whichever one actually goes
    // into the gallery is a judgment call made when reviewing the PNGs, not
    // here.
    test('chat room', async ({ page }) => {
        await shoot(page, '/chat/320', 'chat-room.png', 'Deniz Yılmaz');
    });

    test('admin users', async ({ page }) => {
        await shoot(page, '/admin/users', 'admin-users.png', 'Register User');
    });

    test('profile', async ({ page }) => {
        await shoot(page, '/profile', 'profile.png', 'Avatar Upload');
    });

    test('workspaces', async ({ page }) => {
        await shoot(page, '/workspaces', 'workspaces.png', 'Active Sprints');
    });
});
