/**
 * The shared Inertia page-prop contract.
 *
 * AUTHORITY: `app/Http/Middleware/HandleInertiaRequests.php` plus whatever
 * `Inertia\Middleware::share()` contributes. Between them, exactly two props
 * are shared with every page:
 *
 *   - `errors` — from the parent middleware, wrapped in `Inertia::always()`,
 *     so it survives partial reloads and is present on every page.
 *   - `auth`  — this app's own block: a hand-built subset of the current user,
 *     NOT a serialized `App\Models\User`.
 *
 * There is deliberately no `flash` entry here. Several controllers redirect
 * with `->with('message' | 'error' | 'success', ...)`, but the middleware
 * never shares the session flash bag, so those values do not reach the client
 * as props. Do not add a `flash` field to this type before the middleware
 * actually shares one.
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
        };
    }
}
