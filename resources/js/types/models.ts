/**
 * Serialized shapes of the Eloquent models — what React actually receives.
 *
 * These are NOT mirrors of the PHP classes. They describe the JSON that
 * `Model::toArray()` produces after Laravel has applied `$hidden`, `$appends`
 * and `$casts`:
 *
 *   - `$hidden` columns are absent (e.g. `User.password`, `SprintFile.file_path`).
 *   - `$appends` accessors are always present (e.g. `User.developer_title`).
 *   - Date casts serialize to ISO 8601 strings, never to a JS `Date`.
 *   - Relations are serialized under their SNAKE_CASE name, because
 *     `Model::$snakeAttributes` is true: `requiredSkills` arrives as
 *     `required_skills`, `userOne` as `user_one`.
 *   - Relations are only present when the controller eager-loaded them, so
 *     every relation field is optional here. A page that needs one to exist
 *     should narrow it in `pages.ts` rather than making it required globally.
 *
 * Sources: `app/Models/*.php` for the casts/appends/hidden, and
 * `database/migrations/*` for column types and nullability.
 */

/** Full timestamp, e.g. `"2026-08-26T10:30:00.000000Z"`. */
export type ISODateTime = string;

/**
 * Date-only value, e.g. `"2026-08-26"`.
 *
 * Produced by the `date:Y-m-d` cast on `Sprint.start_date` / `Sprint.end_date`;
 * those two are the only date-only columns in the schema.
 */
export type ISODate = string;

/** `created_at` / `updated_at` as they appear on a model with `$timestamps`. */
export interface Timestamps {
    created_at: ISODateTime | null;
    updated_at: ISODateTime | null;
}

/**
 * Pivot payload that `withTimestamps()` adds to every many-to-many relation
 * in this app. The two foreign keys are always serialized alongside it.
 */
export interface PivotTimestamps {
    created_at: ISODateTime | null;
    updated_at: ISODateTime | null;
}

// ---------------------------------------------------------------------------
// User
// ---------------------------------------------------------------------------

/**
 * `users.role` is a plain string column with a `'user'` default, and the admin
 * form validates it as `in:user,admin,observer`. The union follows that
 * validation rule; it is not enforced at the database level.
 */
export type UserRole = 'admin' | 'user' | 'observer';

export interface User extends Timestamps {
    id: number;
    name: string;
    email: string;
    /** Nullable since `add_avatar_to_users_table`; a storage-relative path. */
    avatar: string | null;
    role: UserRole;
    /** IANA identifier, or null when the user has expressed no preference. */
    timezone: string | null;
    email_verified_at: ISODateTime | null;

    /**
     * `$appends`. Derived from the user's ACTIVE badges — see
     * `User::getDeveloperTitleAttribute()`. Always a string.
     */
    developer_title: string;

    /**
     * `$appends`. A STRING, not a number: `User::getTalentScoreAttribute()`
     * returns `number_format($score, 1)` (or the literal `'1.0'` when the user
     * has no badges at all). Compare with care.
     */
    talent_score: string;

    // Relations (present only when eager-loaded).
    skills?: SkillWithUserPivot[];
    badges?: BadgeWithUserPivot[];
    /** `tasks()` and `cards()` are the same `card_user` relation under two names. */
    tasks?: Card[];
    cards?: Card[];
    notifications?: Notification[];
}

// ---------------------------------------------------------------------------
// Skill
// ---------------------------------------------------------------------------

/** `skills.category` is an `enum('hard','soft')`. */
export type SkillCategory = 'hard' | 'soft';

export interface Skill extends Timestamps {
    id: number;
    name: string;
    category: SkillCategory;
    /** Added (nullable) by `add_domain_to_skills_table`. */
    domain: string | null;
}

/** `user_skill` pivot: `User::skills()` / `Skill::users()`. */
export interface UserSkillPivot extends PivotTimestamps {
    user_id: number;
    skill_id: number;
    /** 1-10. NOT NULL in `create_user_skill_table`. */
    proficiency_level: number;
    expires_at: ISODateTime | null;
    /** Defaults to 0 in `add_tasks_completed_to_user_skill_table`. */
    tasks_completed: number;
}

/** `card_skill` pivot: `Card::requiredSkills()` / `Skill::cards()`. */
export interface CardSkillPivot extends PivotTimestamps {
    card_id: number;
    skill_id: number;
    /** NOT NULL in `create_card_skill_table`. */
    min_required_level: number;
}

export interface SkillWithUserPivot extends Skill {
    pivot: UserSkillPivot;
}

export interface SkillWithCardPivot extends Skill {
    pivot: CardSkillPivot;
}

// ---------------------------------------------------------------------------
// Badge
// ---------------------------------------------------------------------------

/** `badges.category` is an `enum('frontend','backend','devops','general')`. */
export type BadgeCategory = 'frontend' | 'backend' | 'devops' | 'general';

export interface Badge extends Timestamps {
    id: number;
    name: string;
    category: BadgeCategory;
    /** Storage-relative icon path, or null. */
    icon: string | null;
    /**
     * `$appends`. Always an absolute URL: falls back to
     * `assets/images/default-badge.png` when `icon` is null.
     */
    image_url: string;
}

/** `badge_user` pivot: `User::badges()`. */
export interface BadgeUserPivot extends PivotTimestamps {
    user_id: number;
    badge_id: number;
    last_earned_at: ISODateTime | null;
    expires_at: ISODateTime | null;
}

export interface BadgeWithUserPivot extends Badge {
    pivot: BadgeUserPivot;
}

// ---------------------------------------------------------------------------
// Sprint
// ---------------------------------------------------------------------------

/** `sprints.status` is an `enum('planned','active','completed','expired')`. */
export type SprintStatus = 'planned' | 'active' | 'completed' | 'expired';

export interface Sprint extends Timestamps {
    id: number;
    name: string;
    /** Creator. Nullable + `nullOnDelete` since `add_creator_and_start_date_to_sprints_table`. */
    user_id: number | null;
    status: SprintStatus;
    start_date: ISODate | null;
    end_date: ISODate | null;
    /** A comma-separated list of skill NAMES, not a foreign key. */
    required_skill: string | null;

    // Relations (present only when eager-loaded).
    creator?: User;
    tasks?: Card[];
    files?: SprintFile[];
}

// ---------------------------------------------------------------------------
// Card (a sprint task)
// ---------------------------------------------------------------------------

/** `cards.status` is an `enum('todo','in_progress','done')` defaulting to `'todo'`. */
export type CardStatus = 'todo' | 'in_progress' | 'done';

export interface Card extends Timestamps {
    id: number;
    /** Creator. Nullable + `nullOnDelete` since `add_user_id_to_cards_table`. */
    user_id: number | null;
    title: string;
    description: string | null;
    position: number;
    /** 1-10, defaults to 1. */
    complexity_level: number;
    estimated_hours: number | null;
    actual_hours: number | null;
    /** Optimistic-locking counter, defaults to 1. */
    version: number;
    sprint_id: number | null;
    /** Kept in lockstep with `status` by `Card::booted()`. */
    is_completed: boolean;
    status: CardStatus;
    /** Set when `status` becomes `'done'`, cleared otherwise. */
    completed_at: ISODateTime | null;

    // Relations (present only when eager-loaded). Note the snake_case key for
    // `requiredSkills()` — see the file header.
    creator?: User;
    users?: User[];
    required_skills?: SkillWithCardPivot[];
    sprint?: Sprint;
    badges?: Badge[];
}

// ---------------------------------------------------------------------------
// Chat
// ---------------------------------------------------------------------------

export interface Conversation extends Timestamps {
    id: number;
    user_one_id: number;
    user_two_id: number;

    // Relations. `userOne()` / `userTwo()` serialize as snake_case.
    user_one?: User;
    user_two?: User;
    messages?: Message[];
}

export interface Message extends Timestamps {
    id: number;
    conversation_id: number;
    sender_id: number;
    /**
     * Cast `encrypted`: stored ciphertext, but always plaintext by the time it
     * is serialized.
     */
    body: string;
    /** Null until the recipient marks the conversation as read. */
    read_at: ISODateTime | null;

    sender?: User;
}

// ---------------------------------------------------------------------------
// Notification
// ---------------------------------------------------------------------------

export interface Notification extends Timestamps {
    id: number;
    user_id: number;
    /** Free-form label, defaults to `'system'` (also seen: `task`, `message`). */
    type: string;
    /**
     * Plain text for most types. For `type === 'message'` the chat controller
     * stores a JSON-encoded `{ text, link }` object in this column, so a
     * consumer that renders notifications has to handle both.
     */
    message: string;
    /** Null means unread. */
    read_at: ISODateTime | null;
}

// ---------------------------------------------------------------------------
// Vault (sprint files + audit trail)
// ---------------------------------------------------------------------------

export interface SprintFile extends Timestamps {
    id: number;
    sprint_id: number;
    /** Uploader. */
    user_id: number;
    file_name: string;
    file_type: string | null;
    /** Bytes. `unsignedBigInteger`, cast to `integer`. */
    file_size: number | null;

    // NOTE: `file_path` is in `$hidden` and never reaches the client. Files are
    // fetched through the download route, never by path.

    uploader?: User;
    sprint?: Sprint;
}

/** `vault_audit_logs.action` — see `VaultAuditLog::ACTIONS`. */
export type VaultAuditAction = 'upload' | 'download' | 'delete';

/**
 * Append-only audit row. `UPDATED_AT = null` on the model, so there is no
 * `updated_at` key at all — hence it does not extend `Timestamps`.
 *
 * Unlike `SprintFile`, this model declares no `$hidden`, so `file_path` IS
 * serialized here. That is deliberate: the audit trail records what was
 * touched, and the log is only ever read by an admin surface.
 */
export interface VaultAuditLog {
    id: number;
    action: VaultAuditAction;
    /** Null after the actor's account is deleted (`nullOnDelete`). */
    user_id: number | null;
    /** Snapshot of the actor's name, kept for rows whose user is gone. */
    user_name: string | null;
    sprint_id: number | null;
    sprint_file_id: number | null;
    file_name: string;
    file_path: string | null;
    file_size: number | null;
    /** IPv4 or IPv6, up to 45 chars. */
    ip_address: string | null;
    user_agent: string | null;
    created_at: ISODateTime | null;
}

// ---------------------------------------------------------------------------
// Recommendation telemetry
// ---------------------------------------------------------------------------

/** `recommendation_events.event_type` — see `RecommendationEvent::EVENT_TYPES`. */
export type RecommendationEventType = 'impression' | 'selection';

/**
 * One entry of `RecommendationEvent.candidates`, as written by
 * `RecommendationEventLogger::snapshot()`.
 */
export interface RecommendationCandidateSnapshot {
    /** 1-based position in the shown list. */
    rank: number;
    user_id: number | null;
    name: string | null;
    /** Rounded to an integer when written, null when the engine sent no score. */
    match_score: number | null;
    /**
     * The four terms of the engine's convex combination, copied verbatim from
     * `explanation.components`. Null when the engine sent no explanation.
     */
    components: RecommendationScoreComponents | null;
}

/** `ai-engine`'s `ScoreComponents`: four terms, each in [0, 1]. */
export interface RecommendationScoreComponents {
    coverage: number;
    proficiency_fit: number;
    freshness: number;
    text_sim: number;
}

/**
 * Append-only telemetry row. Like `VaultAuditLog`, `UPDATED_AT = null`, so
 * there is no `updated_at` key.
 */
export interface RecommendationEvent {
    id: number;
    event_type: RecommendationEventType;
    /** Correlation UUID joining a selection back to its impression. */
    recommendation_id: string | null;
    card_id: number | null;
    /** Snapshot of the card title, kept for rows whose card is gone. */
    card_title: string | null;
    actor_id: number | null;
    task_description: string | null;
    candidate_count: number | null;
    candidates: RecommendationCandidateSnapshot[] | null;
    selected_user_id: number | null;
    selected_user_name: string | null;
    selected_rank: number | null;
    selected_score: number | null;
    created_at: ISODateTime | null;
}
