# E2E tests (Playwright)

Smoke/regression tests for the Faz 1.5 major upgrades (Laravel 12->13, Inertia
2->3, React 18->19, Tailwind 3->4, Vite 7->8). They exercise the Inertia
request/response cycle, form submission, session handling and client-side
navigation against the real running stack - not just "does the page load".

## Prerequisites

- The Docker stack must already be up and reachable from the host:
  - App: `http://localhost:8000`
  - Vite dev server: `http://localhost:5173`
- Run `docker compose up -d` first if it isn't running yet.
- Playwright runs on the **host** (not inside a container) because it needs a
  real browser. `playwright.config.js` intentionally has no `webServer`
  entry - it points at the stack that's already up instead of trying to
  start its own.

## One-time setup: test user

The database is migrated but otherwise empty (no users). The tests log in as
a dedicated user that must exist before running the suite.

**Do not run `php artisan db:seed`** - `DatabaseSeeder` truncates the `cards`
and `card_user` tables, which would destroy other data in this environment.

Create the user directly via Tinker instead. This is idempotent (safe to
re-run) and sets `email_verified_at` explicitly, since `email_verified_at` is
not mass-assignable on the `User` model:

```sh
docker compose exec -T app php artisan tinker --execute="
\$u = \App\Models\User::firstOrCreate(
    ['email' => 'e2e@example.test'],
    ['name' => 'E2E Test User', 'password' => bcrypt('e2e-password-123'), 'role' => 'developer']
);
if (is_null(\$u->email_verified_at)) {
    \$u->forceFill(['email_verified_at' => now()])->save();
}
echo 'id='.\$u->id.' verified='.(\$u->email_verified_at ?: 'NULL').PHP_EOL;
"
```

Credentials live in `e2e/support/test-user.js` (`e2e@example.test` /
`e2e-password-123`) - keep the command above and that file in sync if you
ever change them. The `/dashboard` route requires both the `auth` and
`verified` middleware, which is why `email_verified_at` must be set.

## Running

```sh
npm run e2e        # headless run
npm run e2e:ui     # interactive UI mode
```
