/**
 * The shared Inertia page-prop contract.
 *
 * AUTHORITY: `app/Http/Middleware/HandleInertiaRequests.php` plus whatever
 * `Inertia\Middleware::share()` contributes. Between them, exactly three props
 * are shared with every page:
 *
 *   - `errors` — from the parent middleware, wrapped in `Inertia::always()`,
 *     so it survives partial reloads and is present on every page.
 *   - `auth`  — this app's own block: a hand-built subset of the current user,
 *     NOT a serialized `App\Models\User`.
 *   - `flash` — the session flash bag, read via `session()`. Several
 *     controllers redirect with `->with('message' | 'error' | 'success', ...)`;
 *     the middleware reads exactly those three keys back out and shares them
 *     every request, so a key is `null` whenever that redirect did not just
 *     happen. `Admin\UserManagementController::index()`'s own `passwordReset`
 *     prop is a separate, page-specific value and is NOT part of this bag.
 */

import type { Errors, ErrorBag } from '@inertiajs/core';

import type { Notification, UserRole } from './models';

/**
 * The authenticated user AS SHARED — a literal array built by
 * `HandleInertiaRequests::share()`, not `User::toArray()`.
 *
 * It carries fewer fields than {@link import('./models').User}: no
 * `email_verified_at`, no `created_at`/`updated_at`. Type a component against
 * this when it reads `usePage().props.auth.user`, and against `User` only when
 * a controller passed a real model.
 */
export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: UserRole;
    /** `$appends` accessor; see `User::getDeveloperTitleAttribute()`. */
    developer_title: string;
    /** `$appends` accessor; a STRING such as `"7.5"`. */
    talent_score: string;
    avatar: string | null;
    /**
     * IANA identifier, or null when the user has no preference — in which case
     * the client falls back to the browser timezone. See
     * `resources/js/utils/datetime.ts`.
     */
    timezone: string | null;
    /**
     * The 10 most recent notifications.
     *
     * Shared through a closure so it is only queried when a page response is
     * actually being built (the same middleware also runs on the real JSON
     * endpoints, which never read page props).
     */
    notifications: Notification[];
}

/** The `auth` prop. `user` is null for guest-visible pages. */
export interface AuthProps {
    user: AuthUser | null;
}

/**
 * The `flash` prop — session flash data, shared on every request by
 * `HandleInertiaRequests::share()`. Each key is `null` unless the previous
 * request's redirect set it (e.g. `back()->with('message', ...)`).
 *
 * The values are server-authored, already-worded strings and are rendered
 * verbatim — they are NOT translation keys and must not be passed through
 * i18next.
 */
export interface FlashProps {
    message: string | null;
    error: string | null;
    success: string | null;
}

/**
 * Validation errors as Inertia serializes them.
 *
 * `Errors` is `Record<string, string>` — one message per field, the FIRST one,
 * because `Middleware::$withAllErrors` is left at its default. `ErrorBag` is
 * the named-bag form used when a request carries an `X-Inertia-Error-Bag`
 * header. Inertia's own `Page` type intersects both, and so do we.
 */
export type PageErrors = Errors & ErrorBag;

/** Everything present on every page, regardless of which page it is. */
export interface SharedProps {
    auth: AuthProps;
    errors: PageErrors;
    flash: FlashProps;
}

/**
 * Combine a page's own props with the shared ones.
 *
 * @example
 * ```ts
 * type Props = PageProps<{ initialSprints: Sprint[] }>;
 * ```
 */
export type PageProps<T = Record<string, never>> = T & SharedProps;

/**
 * Teach `usePage()` about `auth` without a type argument at every call site.
 *
 * Inertia 3 exposes `InertiaConfig` specifically for this (see the doc comment
 * on `DefaultInertiaConfig` in `@inertiajs/core`). Only `sharedPageProps` is
 * overridden; `errors` is already part of Inertia's own `Page['props']`.
 */
declare module '@inertiajs/core' {
    interface InertiaConfig {
        sharedPageProps: {
            auth: AuthProps;
            flash: FlashProps;
        };
    }
}
