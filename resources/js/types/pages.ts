/**
 * Per-page Inertia prop types — one per `Inertia::render(...)` call site.
 *
 * AUTHORITY: the controller (or route closure) that builds the props. Where a
 * controller passes a hand-built array instead of a model, the type describes
 * THAT array, not the model it was derived from. Where it passes a model, the
 * type reuses `models.ts` and narrows the relations the query eager-loaded.
 *
 * Every type here already includes the shared props via {@link PageProps}, so
 * a page component's props are fully described by a single type.
 *
 * Call sites: 16 in `app/` plus 2 route closures in `routes/web.php`
 * (`Welcome`, `Dashboard`).
 */

import type { PageProps } from './inertia';
import type {
    Badge,
    BadgeWithUserPivot,
    Card,
    Conversation,
    ISODateTime,
    Message,
    Skill,
    SkillWithCardPivot,
    SkillWithUserPivot,
    Sprint,
    SprintFile,
    User,
} from './models';

// ---------------------------------------------------------------------------
// Shared building blocks
// ---------------------------------------------------------------------------

/**
 * `session('status')` — a one-shot flash string, absent (null) on a normal
 * visit. Several auth pages pass it verbatim.
 */
export type FlashStatus = string | null;

/** A `Card` with the relations `SprintController::index()` eager-loads. */
export interface SprintTask extends Card {
    users: User[];
    required_skills: SkillWithCardPivot[];
}

/** A `Sprint` carrying the tasks above. */
export interface SprintWithTasks extends Sprint {
    tasks: SprintTask[];
}

// ---------------------------------------------------------------------------
// routes/web.php — public + dashboard shell
// ---------------------------------------------------------------------------

/** `Inertia::render('Welcome', ...)` — `routes/web.php`. */
export type WelcomePageProps = PageProps<{
    canLogin: boolean;
    /** `Application::VERSION`. */
    laravelVersion: string;
    /** `PHP_VERSION`. */
    phpVersion: string;
}>;

/**
 * `Inertia::render('Dashboard')` — `routes/web.php`.
 *
 * The route passes NO props: the page fetches its data from
 * `GET /api/v1/dashboard` after mount. See `api.ts`.
 */
export type DashboardPageProps = PageProps;

// ---------------------------------------------------------------------------
// Auth
// ---------------------------------------------------------------------------

/** `Auth/Login` — `AuthenticatedSessionController::create()`. */
export type AuthLoginPageProps = PageProps<{
    /** `Route::has('password.request')`. */
    canResetPassword: boolean;
    status: FlashStatus;
}>;

/** `Auth/ForgotPassword` — `PasswordResetLinkController::create()`. */
export type AuthForgotPasswordPageProps = PageProps<{
    status: FlashStatus;
}>;

/** `Auth/ResetPassword` — `NewPasswordController::create()`. */
export type AuthResetPasswordPageProps = PageProps<{
    /** Read straight off the query string, so it can be missing. */
    email: string | null;
    /** The signed reset token from the route segment. */
    token: string;
}>;

/** `Auth/VerifyEmail` — `EmailVerificationPromptController::__invoke()`. */
export type AuthVerifyEmailPageProps = PageProps<{
    status: FlashStatus;
}>;

/**
 * `Auth/ConfirmPassword` — `ConfirmablePasswordController::show()`.
 *
 * Rendered with no props of its own.
 */
export type AuthConfirmPasswordPageProps = PageProps;

// ---------------------------------------------------------------------------
// Profile
// ---------------------------------------------------------------------------

/** `Profile/Edit` — `ProfileController::edit()`. */
export type ProfileEditPageProps = PageProps<{
    /** True when `User` implements `MustVerifyEmail`. */
    mustVerifyEmail: boolean;
    status: FlashStatus;
    /** `DateTimeZone::listIdentifiers()` — every valid IANA id. */
    timezones: string[];
}>;

/**
 * The hand-built object `UserController::show()` sends. NOT a serialized
 * `User`: note `talentScore` (camelCase here, `talent_score` on the model) and
 * the `performance` / `growth` fields, which have no column or accessor behind
 * them and are always the computed fallbacks.
 */
export interface UserProfile {
    id: number;
    name: string;
    email: string;
    avatar: string | null;
    developer_title: string;
    /** `User::talent_score`, a STRING such as `"7.5"`. */
    talentScore: string;
    /** Completed / total assigned tasks as a percentage; 70 when unassigned. */
    performance: number;
    /** Always the literal `'+2'` today — `users.growth` does not exist. */
    growth: string;
    /** Name + raw icon path only; `image_url` is NOT included here. */
    badges: Array<{ name: string; icon: string | null }>;
    /** Non-expired skills only, with the `user_skill` pivot attached. */
    skills: SkillWithUserPivot[];
    recentActivities: ProfileActivity[];
}

/**
 * One row of `UserProfile.recentActivities`. `date` is a pre-rendered
 * `diffForHumans()` STRING built on the server, not a timestamp — it cannot be
 * re-formatted in the viewer's timezone.
 */
export interface ProfileActivity {
    action: string;
    date: string;
    description: string;
}

/** `Profile/Show` — `UserController::show()`. */
export type ProfileShowPageProps = PageProps<{
    userProfile: UserProfile;
}>;

// ---------------------------------------------------------------------------
// Sprints
// ---------------------------------------------------------------------------

/** `{ id, name }` only — `Skill::select(['id', 'name'])`. */
export type SkillOption = Pick<Skill, 'id' | 'name'>;

/** `Sprints/Index` — `SprintController::index()`. */
export type SprintsIndexPageProps = PageProps<{
    initialSprints: SprintWithTasks[];
    /**
     * `Badge::pluck('name')` — NAMES, not objects. The sprint form writes a
     * comma-separated string into `sprints.required_skill`.
     */
    availableBadges: string[];
    /** `Skill::pluck('name')` — names, same reason as above. */
    availableSkills: string[];
    /**
     * `Skill::select(['id', 'name'])` — a separate prop from
     * `availableSkills` because task curation writes to the `card_skill`
     * pivot and therefore needs skill IDs.
     */
    skillOptions: SkillOption[];
}>;

// ---------------------------------------------------------------------------
// Chat
// ---------------------------------------------------------------------------

/** One row of the inbox, built by hand in `ChatController::index()`. */
export interface ConversationSummary {
    id: number;
    /** The OTHER participant, reduced to three fields. */
    other_user: Pick<User, 'id' | 'name' | 'avatar'>;
    /** The last message body, or the literal `'No messages yet...'`. */
    last_message: string;
    /** Raw UTC stamp; formatting happens client-side. Null on an empty thread. */
    last_message_at: ISODateTime | null;
}

/** `Chat/Inbox` — `ChatController::index()`. */
export type ChatInboxPageProps = PageProps<{
    conversations: ConversationSummary[];
}>;

/** A `Message` with the `sender` relation loaded, as `Chat/Room` receives it. */
export interface MessageWithSender extends Message {
    sender: User;
}

/** `Chat/Room` — `ChatController::show()`. */
export type ChatRoomPageProps = PageProps<{
    /** The conversation row itself; no relations are loaded on it. */
    conversation: Conversation;
    messages: MessageWithSender[];
    /** The route-model-bound counterpart. */
    receiver: User;
    /**
     * `Auth::user()` — a full serialized `User`, unlike `auth.user` in the
     * shared props, which is a hand-built subset.
     */
    currentUser: User;
}>;

// ---------------------------------------------------------------------------
// Dropbox / Vault
// ---------------------------------------------------------------------------

/** A `SprintFile` with its uploader, as the vault list loads it. */
export interface SprintFileWithUploader extends SprintFile {
    uploader: User;
}

/**
 * A sprint in the vault list: files plus the two `withSum` aggregates.
 *
 * The aggregate columns are NOT cast by Eloquent (`withAggregate` only casts
 * `withExists`), so MySQL's `SUM()` arrives as a decimal STRING while SQLite
 * yields a number, and both are null when the sprint has no files at all.
 * `Dropbox/Index.jsx` already coerces with `Number(... ?? 0)`; the union
 * records why that is necessary rather than pretending it is a number.
 */
export interface VaultSprint extends Sprint {
    files: SprintFileWithUploader[];
    /** Total bytes stored in this sprint's vault. */
    vault_used_bytes: number | string | null;
    /** Bytes stored in it by the CURRENT user. */
    vault_user_bytes: number | string | null;
}

/** The `quota` prop — all three values are byte counts. */
export interface VaultQuota {
    /** `config('vault.quota.sprint_bytes')`. */
    sprint_bytes: number;
    /** `config('vault.quota.user_bytes')`. */
    user_bytes: number;
    /** Per-file ceiling, derived from the validation rule's KB limit. */
    max_file_bytes: number;
}

/** `Dropbox/Index` — `DropboxController::index()`. */
export type DropboxIndexPageProps = PageProps<{
    /** Only sprints the viewer has a task in — `SprintFilePolicy::accessibleSprints()`. */
    sprints: VaultSprint[];
    quota: VaultQuota;
}>;

// ---------------------------------------------------------------------------
// Admin
// ---------------------------------------------------------------------------

/** A user row in the admin table: badges and skills are always eager-loaded. */
export interface ManagedUser extends User {
    badges: BadgeWithUserPivot[];
    skills: SkillWithUserPivot[];
}

/**
 * The one-shot payload flashed by `UserManagementController::resetPassword()`
 * under the `admin.password_reset` key. Present for exactly one render.
 */
export interface AdminPasswordReset {
    user_id: number;
    name: string;
    email: string;
    /** The generated temporary password, in the clear. Shown once, never stored. */
    password: string;
}

/** `Admin/UserManagement` — `Admin\UserManagementController::index()`. */
export type AdminUserManagementPageProps = PageProps<{
    users: ManagedUser[];
    /** `Badge::all()` — full models, `image_url` included. */
    allBadges: Badge[];
    /** `Skill::all()` — full models, no pivot (not loaded through a relation). */
    allSkills: Skill[];
    passwordReset: AdminPasswordReset | null;
}>;

// ---------------------------------------------------------------------------
// AI Insights
// ---------------------------------------------------------------------------

/** A row of the talent matrix on `AiInsights`. */
export interface TalentRow {
    id: number;
    name: string;
    email: string;
    avatar: string | null;
    /**
     * Up to two skill NAMES, or the single-element fallback `['Generalist']`
     * when the user has none.
     */
    skills: string[];
    /** 0-100 index derived from completed-task complexity. */
    performance: number;
    /** Pre-formatted for display, e.g. `'+15%'`. */
    growth: string;
    /** The same number before formatting; can be negative. */
    growth_raw: number;
}

/** A row of the project-insight table on `AiInsights`. */
export interface ProjectInsightRow {
    /** The card's title (the key is `name`, not `title`). */
    name: string;
    complexity: number;
    /** One of: Unassigned Risk, General Task, High Synergy, Skill Balanced, Skill Gap Detected. */
    reason: string;
    /** 10-99. */
    confidence: number;
}

/** One required skill on a card in the `AiInsights` card picker. */
export interface AssignableCardSkill {
    id: number;
    name: string;
    /** Falls back to 1 when the pivot value cannot be read. */
    min_required_level: number;
}

/** An open task the recommendation loop can assign someone to. */
export interface AssignableCard {
    id: number;
    title: string;
    complexity_level: number;
    /** Null only if the sprint relation is missing; the query filters on it. */
    sprint_name: string | null;
    required_skills: AssignableCardSkill[];
    /** IDs already on the card, so the UI can mark them. */
    assigned_user_ids: number[];
}

/** `AiInsights` — `Api\AiInsightsController::index()`, the LIVE route. */
export type AiInsightsPageProps = PageProps<{
    dbTalent: TalentRow[];
    dbProjects: ProjectInsightRow[];
    /** Capped at 50 open cards in active/planned sprints. */
    assignableCards: AssignableCard[];
    /**
     * Mirrors `Gate::allows('assign-tasks')`. A display hint, not the
     * authorization decision — that lives in `SprintController::assignUserToTask`.
     */
    canAssign: boolean;
}>;

/**
 * `AiInsights` — the SECOND call site, `UserController::index()`.
 *
 * DEAD CODE: `routes/web.php` binds only `UserController@show`, so nothing
 * reaches this render. It is typed because it is a real call site and the
 * shape it sends differs from the live one (a leaner `dbTalent`, and none of
 * `dbProjects` / `assignableCards` / `canAssign`). Delete the type when the
 * method goes.
 */
export type AiInsightsLegacyPageProps = PageProps<{
    dbTalent: Array<{
        id: number;
        name: string;
        email: string;
        performance: number;
        /** Literally `'+2 Skill Gain'` — `users.growth` does not exist. */
        growth: string;
        growth_raw: number;
        /** Up to three BADGE names. */
        skills: string[];
    }>;
}>;

// ---------------------------------------------------------------------------
// Talent Matrix
// ---------------------------------------------------------------------------

/** One competency group (badges rolled up by category). */
export interface CompetencyRow {
    /** A 1-based counter, not a database id. */
    id: number;
    /** Display label, e.g. `'Frontend Development'` or `'Other Skills'`. */
    category: string;
    /** The badge names in this category, joined with `', '`. */
    skill: string;
    /** Completed cards carrying at least one badge from this category. */
    tasks: number;
}

/** Visual state of a learning-path entry. */
export type LearningPathType = 'in' | 'out' | 'warn';

/** One entry of the learning-path timeline. */
export interface LearningPathItem {
    /**
     * The badge id (unique per user thanks to the `badge_user` unique
     * constraint), or the sentinel `9999` for the "Waiting for new activity"
     * placeholder row.
     */
    id: number;
    /** The badge name, or `'System AI'` for the placeholder. */
    skill: string;
    /** Pre-rendered on the server; may contain a newline. */
    time: string;
    /** `' Active'`, `' Out of Date'`, `' Expiring Soon'` or `'Standby'`. */
    status: string;
    type: LearningPathType;
}

/** `TalentMatrix` — `Api\TalentMatrixController::index()`. */
export type TalentMatrixPageProps = PageProps<{
    /** `User::talent_score`, a STRING such as `"7.5"`. */
    talentScore: string;
    dbCompetencies: CompetencyRow[];
    /** Never empty: a placeholder row is pushed when there is nothing to show. */
    dbLearningPathNewest: LearningPathItem[];
    dbLearningPathYesterday: LearningPathItem[];
    /** The user's most recently earned ACTIVE badge, or null when they have none. */
    topBadge: BadgeWithUserPivot | null;
}>;

// ---------------------------------------------------------------------------
// Workspaces
// ---------------------------------------------------------------------------

/**
 * A stat card. `value` is genuinely mixed: two of the four entries are
 * strings with a unit baked in (`'120h'`, `'8 Users'`) and two are raw
 * numbers.
 */
export interface WorkspaceStat {
    title: string;
    value: string | number;
}

/** A sprint row in the workspace overview. */
export interface WorkspaceSprint {
    name: string;
    /** 0-100 complexity-balance index. Despite the old name, no AI is involved. */
    balance: number;
    /** Mean `complexity_level` of the sprint's cards, rounded; 0 when it has none. */
    complexity: number;
}

/** An author row, sorted by workload descending. */
export interface WorkspaceAuthor {
    name: string;
    /** Their first skill's name, or the literal `'Developer'`. */
    skill: string;
    /** Pre-formatted, e.g. `'42h estimated'`. */
    workload: string;
}

/** `Workspaces/Index` — `Api\WorkspaceController::index()`. */
export type WorkspacesIndexPageProps = PageProps<{
    dbStats: WorkspaceStat[];
    /** Active + planned sprints only. */
    dbSprints: WorkspaceSprint[];
    /** At most 6 users. */
    dbAuthors: WorkspaceAuthor[];
}>;
