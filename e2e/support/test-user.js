// Credentials for the dedicated e2e test user. The user itself is created
// out-of-band (see e2e/README.md) because the app's DatabaseSeeder must not
// be run against this environment. Keep this file as the single source of
// truth so tests and the setup docs stay in sync.
export const E2E_USER = {
    email: 'e2e@example.test',
    password: 'e2e-password-123',
};
