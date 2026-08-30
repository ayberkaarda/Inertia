/**
 * Barrel for the typed surface.
 *
 * Consumers should import from here, not from the individual modules:
 *
 * ```ts
 * import type { User, SprintsIndexPageProps } from '@/types';
 * ```
 *
 * A `.jsx` page, which stays JavaScript for now, gets at the same types
 * through a JSDoc import:
 *
 * ```js
 * /** @type {import('@/types').SprintsIndexPageProps} *\/
 * ```
 *
 * See `docs/TYPESCRIPT.md`.
 */

export type * from './models';
export type * from './inertia';
export type * from './pages';
export type * from './api';
