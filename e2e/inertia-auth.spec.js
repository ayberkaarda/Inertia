import { test, expect } from '@playwright/test';
import { E2E_USER } from './support/test-user.js';
import { loginAsE2EUser } from './support/login.js';

// These tests exist to catch regressions from the Faz 1.5 upgrade
// (Laravel 12->13, Inertia 2->3, React 18->19, Tailwind 3->4, Vite 7->8).
// They deliberately probe the Inertia request/response cycle, form
// submission, session handling and client-side navigation rather than just
// "does the page load".

test.describe('Inertia request/response cycle', () => {
    test('login page is served without SSR and React mounts it client-side', async ({
        page,
        request,
    }) => {
        // The server response only contains the Inertia data-page payload -
        // no rendered form markup. If this ever started containing the form
        // fields, it would mean SSR was silently turned on somewhere and the
        // "not static HTML" premise of this whole suite would be wrong.
        const raw = await request.get('/login');
        const rawBody = await raw.text();
        expect(rawBody).toContain('id="app"');
        expect(rawBody).toContain('data-page=');
        expect(rawBody).not.toContain('id="email"');

        await page.goto('/login');

        // Only visible once React has hydrated the empty #app div.
        await expect(page.locator('#email')).toBeVisible();
        await expect(page.locator('#password')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Sign In' })).toBeVisible();

        // Inertia's <Head title="Login Page" /> only takes effect after the
        // page component has actually rendered.
        await expect(page).toHaveTitle(/Login Page/);
    });

    test('invalid credentials round-trip through Inertia validation errors', async ({ page }) => {
        await page.goto('/login');

        await page.locator('#email').fill('nobody@example.test');
        await page.locator('#password').fill('definitely-wrong-password');
        await page.getByRole('button', { name: 'Sign In' }).click();

        // Server rejects with a 422 + session errors; Inertia re-renders the
        // same page component with `errors.email` populated instead of a
        // full page navigation to an error page.
        await expect(page.getByText('These credentials do not match our records.')).toBeVisible();
        await expect(page).toHaveURL(/\/login$/);

        // The password field is explicitly reset by the page's onFinish
        // handler after a failed submit.
        await expect(page.locator('#password')).toHaveValue('');
    });

    test('valid credentials establish a session and Inertia redirects to the dashboard', async ({
        page,
    }) => {
        await page.goto('/login');

        await page.locator('#email').fill(E2E_USER.email);
        await page.locator('#password').fill(E2E_USER.password);
        await page.getByRole('button', { name: 'Sign In' }).click();

        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByText('Match Rate')).toBeVisible();

        // Reloading a fresh request to a protected route must now succeed
        // (proves a real session cookie was set, not just client state).
        await page.reload();
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByText('Match Rate')).toBeVisible();
    });

    test('authenticated Link navigation is a client-side Inertia visit, not a full page reload', async ({
        page,
    }) => {
        await loginAsE2EUser(page);

        // A marker on `window` only survives if the document is never torn
        // down - a full page reload would wipe it out.
        await page.evaluate(() => {
            window.__e2eNoReloadMarker = true;
        });

        await page.getByRole('link', { name: 'Profile' }).click();

        await expect(page).toHaveURL(/\/profile$/);
        await expect(page.getByText('Avatar Upload')).toBeVisible();

        const markerSurvived = await page.evaluate(() => window.__e2eNoReloadMarker === true);
        expect(markerSurvived).toBe(true);
    });

    test('unauthenticated access to a protected route is redirected to login', async ({ page }) => {
        await page.goto('/dashboard');

        await expect(page).toHaveURL(/\/login$/);
        await expect(page.locator('#email')).toBeVisible();
    });
});
