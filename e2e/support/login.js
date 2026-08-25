import { expect } from '@playwright/test';
import { E2E_USER } from './test-user.js';

/**
 * Logs the e2e test user in through the real Inertia login form (not a
 * cookie/session shortcut) and waits for the redirect to the dashboard.
 * Shared by tests that need an authenticated session as a starting point.
 */
export async function loginAsE2EUser(page) {
    await page.goto('/login');
    await page.locator('#email').fill(E2E_USER.email);
    await page.locator('#password').fill(E2E_USER.password);
    await page.getByRole('button', { name: 'Sign In' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
}
