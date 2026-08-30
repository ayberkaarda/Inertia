/**
 * Response shapes for the GENUINE JSON endpoints.
 *
 * "Genuine" means: not an Inertia page. The rest of the app is Inertia, and a
 * page's `X-Inertia` body is described by `pages.ts`, not here.
 *
 * AUTHORITY: `app/Http/Resources/*.php` for the versioned `/api/v1/*` pair,
 * the controllers themselves for the small hand-rolled endpoints, and
 * `ai-engine/app/schemas/matching.py` for everything nested under a
 * recommendation.
 */

import type { Card, ISODateTime, Notification, Sprint, User } from './models';

/**
 * The `data` envelope Laravel's `JsonResource` adds.
 *
 * `JsonResource::$wrap` defaults to `'data'`, and both versioned endpoints
 * return a bare Resource from the controller, so the payload always sits one
 * level down. `tests/Feature/ApiContractTest.php` asserts that `['data']` are
 * the only top-level keys on both.
 */
export interface JsonResourceEnvelope<T> {
    data: T;
}

// ---------------------------------------------------------------------------
// GET /api/v1/dashboard  (App\Http\Resources\DashboardStatsResource)
// ---------------------------------------------------------------------------

/** One point of the year-to-date efficiency chart. */
export interface EfficiencyPoint {
    /** Short month name, e.g. `'Aug'`. */
    month: string;
    /** Sum of `complexity_level * 5` for cards created that month. */
    estimated: number;
    /** The same sum restricted to completed cards. */
    completed: number;
}

/**
 * A user row from a column-restricted query
 * (`User::all(['id', 'name', 'email', 'avatar'])`).
 *
 * The two `$appends` accessors survive the column subset — Eloquent applies
 * `$appends` in `attributesToArray()` regardless of which columns were
 * selected — so they are present here too.
 */
export type DashboardUserSummary = Pick<User, 'id' | 'name' | 'email' | 'avatar'> &
    Pick<User, 'developer_title' | 'talent_score'>;

/** `Sprint::get(['id', 'name', 'status'])` — no appends on this model. */
export type DashboardSprintSummary = Pick<Sprint, 'id' | 'name' | 'status'>;

/** The best-matching open card for the current user, plus its match rate. */
export interface SmartSuggestion {
    card: Card;
    /** 0-100, rounded. */
    match_rate: number;
}

/**
 * The dashboard payload — the 15 keys `DashboardStatsResource::toArray()`
 * pins. The nested model collections are passed through untouched, so their
 * serialization is governed by the models' own `$hidden` / `$appends`.
 */
export interface DashboardStats {
    /** 0-100. */
    skill_match_rate: number;
    /** Mean `complexity_level` across all cards, one decimal. */
    avg_complexity: number;
    /** Open cards with `complexity_level >= 8`. */
    bottleneck_alerts: number;
    /** 0-100. */
    global_synergy: number;
    /** Pre-formatted, e.g. `'7/10'`. Always a string. */
    skill_balance: string;
    efficiency_data: EfficiencyPoint[];
    /** Up to 3 open cards in active/planned sprints. */
    tasks: Card[];
    /** Null when there is no open card to suggest. */
    smart_suggestion: SmartSuggestion | null;
    /** Up to 3 active sprints, with `tasks.users` loaded. */
    active_sprints_list: Sprint[];
    /** Count of active + planned sprints. */
    active_sprints: number;
    dbTalent: DashboardUserSummary[];
    /** The viewer's 10 most recent notifications. */
    notifications: Notification[];
    /** Up to 50 cards with `required_skills` loaded, for client-side search. */
    search_tasks: Card[];
    /** Up to 50 users. */
    search_users: DashboardUserSummary[];
    /** Up to 20 sprints. */
    search_sprints: DashboardSprintSummary[];
}

/** `GET /api/v1/dashboard`. */
export type DashboardStatsResponse = JsonResourceEnvelope<DashboardStats>;

/**
 * `GET /dashboard-stats` and `GET /api/dashboard` — DEPRECATED.
 *
 * `DashboardController::legacyIndex()` returns the same array through a plain
 * `response()->json()`, so it is NOT wrapped in `data`. Both routes send
 * `Deprecation: true` headers pointing at `/api/v1/dashboard`.
 */
export type LegacyDashboardStatsResponse = DashboardStats;

// ---------------------------------------------------------------------------
// POST /api/v1/ai/recommendations  (App\Http\Resources\AiRecommendationResource)
// ---------------------------------------------------------------------------

/** Request body — see `AiInsightsController::validateRecommendationRequest()`. */
export interface AiRecommendationRequest {
    /** `required|string|min:5`. */
    task_description: string;
    /** `sometimes|nullable|integer|exists:cards,id`. */
    card_id?: number | null;
    /** `sometimes|nullable|integer|min:1|max:50`. */
    max_candidates?: number | null;
}

/** `ai-engine`'s `ScoreComponents`: the four terms, each in [0, 1]. */
export interface ScoreComponents {
    coverage: number;
    proficiency_fit: number;
    freshness: number;
    text_sim: number;
}

/** `ai-engine`'s `MatchedSkill` — one skill that actually earned score. */
export interface MatchedSkill {
    name: string;
    /** Null when the candidate holds the skill without a recorded level. */
    user_level: number | null;
    required_level: number;
    /** False when the candidate's skill has expired. */
    fresh: boolean;
}

/** `ai-engine`'s `Explanation` — why this candidate got this number. */
export interface RecommendationExplanation {
    /** The intersection with what the task asked for. */
    matched_skills: MatchedSkill[];
    /** Requested skills the candidate does not have. */
    missing_skills: string[];
    components: ScoreComponents;
}

/**
 * One scored candidate.
 *
 * Everything except `badges` comes straight from the engine's
 * `Recommendation` schema; `badges` is added by Laravel in
 * `AiInsightsController::recommend()` from the cached roster, and falls back
 * to `['🛡️ Rookie', '🌱 Fast Learner']` for a candidate with neither badges
 * nor skills.
 */
export interface AiRecommendation {
    user_id: number;
    name: string;
    /**
     * A 0-100 FIT INDEX, not a probability of success (see `docs/MATCHING.md`,
     * "Calibration"). A float — the engine does not round it.
     */
    match_score: number;
    /** Flat list of matched skill names; `explanation.matched_skills` has the detail. */
    matched_skills: string[];
    explanation: RecommendationExplanation;
    /** Added by Laravel. Absent when the candidate is not in the roster cache. */
    badges?: string[];
}

/** The payload inside the `data` envelope. */
export interface AiRecommendationPayload {
    recommendations: AiRecommendation[];
    /**
     * Correlation UUID of the impression row written to
     * `recommendation_events`. The UI sends it back with the assignment so the
     * selection can be joined to the list it came from. Null when the
     * bookkeeping write failed — that never blocks the real operation.
     */
    recommendation_id: string | null;

    /**
     * The engine also returns `task`, `engine`, `weights` and
     * `required_skills` on a non-empty result, and the Resource passes the
     * array through. They are omitted here on purpose: the Resource only
     * PINS the two keys above, and the no-candidate short circuit returns
     * `{"recommendations": []}` and nothing else. Read them only through a
     * narrowing check.
     */
}

/** `POST /api/v1/ai/recommendations`. */
export type AiRecommendationResponse = JsonResourceEnvelope<AiRecommendationPayload>;

/**
 * `POST /api/ai/recommendations` — DEPRECATED.
 *
 * The unversioned route returns the raw engine array with no `data` envelope,
 * and reports failures as `{"error": "..."}` instead of RFC 7807. Kept
 * byte-for-byte for cached bundles and stale tabs.
 */
export type LegacyAiRecommendationResponse = AiRecommendationPayload;

/** The old error body, only ever produced by the unversioned AI route. */
export interface LegacyApiError {
    error: string;
}

// ---------------------------------------------------------------------------
// Hand-rolled JSON endpoints (no Resource, no envelope)
// ---------------------------------------------------------------------------

/** `POST /user/avatar` — 200. */
export interface AvatarUploadResponse {
    message: string;
    /** Absolute URL to the stored file. */
    avatar_url: string;
}

/**
 * `POST /chat/{conversation}/message` — 200.
 *
 * A hand-built subset of the created `Message`, not the model: there is no
 * `updated_at`, and `read_at` is hard-coded to null.
 */
export interface SendMessageResponse {
    id: number;
    conversation_id: number;
    sender_id: number;
    body: string;
    read_at: null;
    created_at: ISODateTime;
    sender: User;
}

/**
 * `POST /chat/{conversation}/read` — 200.
 *
 * `updated` is the number of rows the UPDATE touched; it is 0 (and `read_at`
 * null) when there was nothing left to mark, in which case no broadcast is
 * sent either.
 */
export interface MarkAsReadResponse {
    success: true;
    updated: number;
    read_at: ISODateTime | null;
}

// ---------------------------------------------------------------------------
// Errors
// ---------------------------------------------------------------------------

/**
 * RFC 7807 `application/problem+json` — the error format for every
 * non-Inertia request under `/api/v1/*` (see `bootstrap/app.php`).
 */
export interface ProblemDetails {
    type: string;
    title: string;
    status: number;
    detail: string;
    /** The request path, e.g. `/api/v1/ai/recommendations`. */
    instance?: string;
    /** Present on 422: field name to its messages. */
    errors?: Record<string, string[]>;
}
