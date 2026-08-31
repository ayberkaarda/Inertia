**English** | [Türkçe](README.tr.md)

# INERTIA

A sprint and task board for small teams, with skill tracking, a rule-based task/person matching service and real-time 1:1 chat — the whole stack running on Docker Compose.


[![CI](https://github.com/ayberkaarda/Inertia/actions/workflows/ci.yml/badge.svg)](https://github.com/ayberkaarda/Inertia/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg?style=flat-square)](LICENSE)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white)
![React](https://img.shields.io/badge/React-19-20232A?style=flat-square&logo=react&logoColor=61DAFB)
![Inertia.js](https://img.shields.io/badge/Inertia.js-3-9553E9?style=flat-square&logo=inertia&logoColor=white)
![Tailwind CSS](https://img.shields.io/badge/Tailwind-4-38B2AC?style=flat-square&logo=tailwindcss&logoColor=white)
![Vite](https://img.shields.io/badge/Vite-8-646CFF?style=flat-square&logo=vite&logoColor=white)
![Python](https://img.shields.io/badge/Python-3.13-3776AB?style=flat-square&logo=python&logoColor=white)
![FastAPI](https://img.shields.io/badge/FastAPI-009688?style=flat-square&logo=fastapi&logoColor=white)
![Docker Compose](https://img.shields.io/badge/Docker-Compose-2496ED?style=flat-square&logo=docker&logoColor=white)

## Screenshots

| | |
|:---:|:---:|
| <img src="./docs/screenshots/login.png" width="100%" alt="Login screen"><br>Sign-in screen — email/password auth guarding every route behind it. | <img src="./docs/screenshots/dashboard.png" width="100%" alt="Dashboard"><br>Dashboard — match rate, active sprints, the efficiency chart and the active sprint's task log. |
| <img src="./docs/screenshots/sprint-board.png" width="100%" alt="Sprint board"><br>Sprint board — the active sprint's To Do / In Progress / Done columns and task cards. | <img src="./docs/screenshots/ai-insights.png" width="100%" alt="AI Insights"><br>AI Insights — the rule-based task/person matcher and the talent optimization table (see [Honesty notes](#honesty-notes)). |
| <img src="./docs/screenshots/talent-matrix.png" width="100%" alt="Talent Matrix"><br>Talent Matrix — a user's skill profile, talent score and skill-decay ("Expiring Soon") history. | <img src="./docs/screenshots/vault.png" width="100%" alt="Sprint Dropbox"><br>Sprint Dropbox (Vault) — per-sprint file storage with a quota and per-file audit metadata. |
| <img src="./docs/screenshots/chat-room.png" width="100%" alt="Chat room"><br>Chat room — a 1:1 conversation, read receipts and the transport-security badge (see [Honesty notes](#honesty-notes)). | <img src="./docs/screenshots/admin-users.png" width="100%" alt="Admin panel"><br>Admin panel — user registration, skill and badge management. |
| <img src="./docs/screenshots/profile.png" width="100%" alt="Profile settings"><br>Profile settings — avatar, name/email and timezone. | <img src="./docs/screenshots/workspaces.png" width="100%" alt="Workspaces"><br>Workspaces — capacity, skill density and per-person workload across sprints. |

## What it is

Neural Link is a small-team workspace built around sprints. Laravel 13 and React 19 + Inertia.js 3 run as a single monolith — no separate SPA build, no REST layer between them. Alongside it sit a FastAPI service that scores people against tasks, Laravel Reverb for WebSockets, Redis for cache, queue and session, and MySQL for data. Everything comes up with one `docker compose up`.

The parts that are actually interesting are the ones that do not fit on a feature list. Time-driven state — sprints expiring, unused skills decaying — is handled by scheduled, idempotent queue jobs rather than by whoever happens to load the dashboard. The file vault authorises access per sprint assignment instead of per role. Read receipts are triggered by the client only, so a prefetch or a link-preview bot cannot mark a message as read. Each of these was a bug before it was a design decision, and the reasoning is written down.

Before reading further, read **[Honesty notes](#honesty-notes)**. Two claims in this project are easy to misread — the "AI engine" is not a machine-learning model, and chat is not end-to-end encrypted — and both are stated plainly there rather than softened.

The project was moved from hobby/portfolio quality to production-grade engineering in phases, and that programme is finished: every phase is closed and `docs/ROADMAP.md` holds no remaining planned work. What is still open is not a next phase but a list of recorded findings — the **Bilinen engeller** (known blockers) table at the end of `docs/PROGRESS.md`, which is also where the current state and the reasoning behind each decision live. Audit findings are in `docs/AUDIT.md`, the layer-level architecture in `docs/ARCHITECTURE.md`, and architectural decisions — including the **rejected** ones — under `docs/adr/`.

## Features

**Sprint and task board.** Sprints carry `planned` / `active` / `completed` / `expired` states. Tasks get a complexity rating from 1 to 10 (`complexity_level`, validated in `StoreSprintTaskRequest`). Admin users can change sprint states; authorisation is concentrated in policies and gates rather than scattered through controllers.

**Time engines — scheduled, not request-driven.** The job that moves overdue sprints to `expired` runs every 15 minutes; the skill decay engine that weakens unused skills runs hourly. Both are idempotent queue jobs guarded with `withoutOverlapping` and `onOneServer` (`routes/console.php`). These updates used to happen inside whichever request hit the dashboard — so when nobody visited, nothing expired.

**Sprint Vault.** Access is rule-based: only a user assigned to a task in that sprint can reach its vault. When a sprint goes `expired` the vault closes to new uploads and the archive stays read-only. Files live on a **private** disk, downloads go through an authorised endpoint rate-limited to 30 requests per minute, and uploads, deletions and **downloads** are all written to a separate audit table. Quotas: 500 MB per sprint, 100 MB per user within a sprint, 10 MB per file (`config/vault.php`). **Note:** the name "Vault" is not an encryption claim — files are stored unencrypted; what is protected is access.

**Real-time chat (Reverb).** 1:1 direct messages. Read receipts behave the way WhatsApp's do: one tick until the other side sees it, two ticks over the WebSocket the moment they open the room. The read marker is fired by the **client only**, never by a page render — otherwise a prefetch, a background tab or a link-preview bot would count as "read". Timestamps travel as raw ISO 8601 and are rendered **on the client** in the user's own timezone (a profile field, falling back to the browser's).

**Skill matching and suggestions.** Scores a candidate pool for a given task and returns each score with its reasoning. What the engine is and is not is covered in [Honesty notes](#honesty-notes).

**Bilingual interface (TR + EN).** The whole interface goes through `react-i18next`, and a language switcher sits in the header (`resources/js/Components/LanguageSwitcher.jsx`, placed by `Layouts/Partials/HeaderBar.jsx`). The starting language is detected rather than configured: a previously stored choice in `localStorage` wins, then the browser's own setting (`navigator`), and everything else falls back to `en` — the English bundle is the one guaranteed to carry every key. The chosen language is written back to `localStorage`. Translations are split per feature into 13 namespaces (`common`, `layout`, `sprints`, `chat`, `vault` and so on) under `resources/js/i18n/locales/{en,tr}/`, one JSON file each, so two people translating different areas never touch the same file. The conventions, the key naming rules and how to add a language are in **`docs/I18N.md`**.

**Growth index.** Compares a user's completed work over the last 30 days against the 30 before that. **Known defect:** the calculation currently reads `cards.updated_at`, and that column is overwritten on every edit — so an old card whose title was fixed today can be counted as "completed today" (`app/Http/Controllers/Api/AiInsightsController.php`). The column it should read instead, `cards.completed_at` — stamped once, the first time a card enters `done` — now exists in the schema, but the calculation has not been moved onto it. The defect is tracked in **`docs/PROGRESS.md`, Bilinen engeller #39**, which carries the current line numbers.

## Quick start

The only requirement is **Docker** with Compose v2. You do not need PHP, Node or Python locally — and a local install would not be enough anyway: `vendor/` requires PHP ≥ 8.4, which the image provides.

### 1. Prerequisite: `AI_ENGINE_SECRET`

**`docker compose` will not start at all without this variable.** The compose file makes it mandatory with `${AI_ENGINE_SECRET:?AI_ENGINE_SECRET must be set}`; while it is undefined, even `docker compose config` refuses to render:

```
error while interpolating x-laravel-env.AI_ENGINE_SECRET: required variable AI_ENGINE_SECRET is missing a value: AI_ENGINE_SECRET must be set
```

This is deliberate. The secret is the shared key for the HMAC-SHA256 signature between Laravel and FastAPI. Left empty, Laravel would send no signature headers and the engine would answer 401 to every request — the feature would die silently. Instead, the stack does not start at all (see `docs/adr/0003-ai-servisi-hmac-guvenlik-modeli.md`).

In `.env.example` the key sits as an **empty placeholder** (`AI_ENGINE_SECRET=`); the real secret is never committed.

```bash
# 1) Create the .env file
cp .env.example .env

# 2) Generate a random secret and put it in .env (32 bytes, hex)
openssl rand -hex 32
# paste the output after AI_ENGINE_SECRET= in .env
```

If you do not have `openssl`, PHP inside Docker does the same job:

```bash
docker run --rm php:8.4-cli php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

The same value feeds both Laravel and `ai-engine`; Compose wires both from that single `.env` line, so there is nothing to keep in sync by hand.

### 2. Start the stack

```bash
docker compose up -d
```

The first run installs dependencies inside the containers and takes a few minutes. `vendor/` is provided by the **`app` service alone** (the other PHP services wait for it), while `node_modules` is installed by the `vite` service with `npm ci`. `node_modules` deliberately lives in an anonymous volume — otherwise the host's Windows-built copy would shadow the Linux-built native binaries (rollup/esbuild).

### 3. Run migrations

**Migrations do not run automatically — on purpose.** The MySQL container creates the `inertia` database **empty**; you install the schema. A container restart must never change the schema.

```bash
docker compose exec -T app php artisan key:generate
docker compose exec -T app php artisan migrate
docker compose exec -T app php artisan storage:link
```

> `php artisan key:generate` writes `APP_KEY` into `.env`. **Do not re-run it on an installation that already has one:** changing the key makes existing sessions and encrypted values undecryptable. To see the value it would generate without writing it, use `php artisan key:generate --show`.

### 4. Verify

```bash
curl http://localhost:8000/health     # Laravel: database / cache / queue / ai_engine
curl http://localhost:5000/healthz    # ai-engine: taxonomy + signing_secret_configured
```

`/health` reports its four checks separately. `database` and `cache` are critical — the session driver is Redis too, so a dead cache means "nobody can log in" — and a failure there returns `503`. `queue` and `ai_engine` are not critical: they return `200` with `status: "degraded"`.

The app is at **http://localhost:8000**.

## Services and ports

The stack runs MySQL, Redis, `app` (php-fpm), nginx, Vite, Reverb, a queue worker, a scheduler and the FastAPI `ai-engine`. The PHP services (`app`, `queue`, `scheduler`, `reverb`) share one environment block, so a web request, a queued job and a scheduled command all see the same world.

| Service | Host | Container | Note |
|---|---|---|---|
| nginx (app) | **8000** | 80 | What the browser connects to |
| Vite (dev server / HMR) | **5174** | 5174 | Host and container port deliberately **identical** |
| Reverb (WebSocket) | **8080** | 8080 | |
| ai-engine (FastAPI) | **5000** | 5000 | |
| MySQL | **3307** | 3306 | |
| Redis | **6380** | 6379 | |

**Why are the ports shifted?** The defaults are already taken on this development machine:

- **3306** belongs to the host's **XAMPP MySQL** — hence 3307.
- **6379** belongs to a local Redis — hence 6380.
- **5173** belongs to another local project (`C:\dev\SIGMA-CRM`) — hence 5174. On Windows `localhost` resolves to `::1` first, so on a collision the browser reaches **the other project's** dev server over the IPv6 path and gets a 404 for our `resources/js/app.jsx`. That is a miserable bug to diagnose.

Vite's host and container port being **the same** is also a hard requirement: `public/hot` records the port the dev server listens on *inside* the container, and the browser reads that value literally. A mapping like `5174:5173` would serve on 5174 while the hot file said 5173.

The full reasoning is in the comment block at the top of `docker-compose.yml` and in `docs/adr/0005-docker-ilk-faz.md`.

## Architecture

Service-level flow:

```mermaid
flowchart LR
    B["Browser<br/>React 19 + Inertia 3"]

    subgraph web ["Web layer"]
        N["nginx<br/>:8000"]
        P["php-fpm<br/>Laravel 13"]
        V["vite<br/>:5174 HMR"]
        R["reverb<br/>:8080 WebSocket"]
    end

    subgraph workers ["Background"]
        Q["queue<br/>queue:work"]
        S["scheduler<br/>schedule:work"]
    end

    subgraph data ["Data"]
        M[("MySQL<br/>:3307")]
        C[("Redis<br/>:6380")]
    end

    A["ai-engine<br/>FastAPI :5000"]

    B -->|"HTTP / Inertia"| N
    B -->|"modules + HMR"| V
    B -->|"WebSocket"| R
    N -->|"FastCGI :9000"| P
    P -->|"broadcast"| R
    P --> M
    P -->|"cache · session · queue"| C
    P -->|"HTTP + HMAC-SHA256"| A
    S -->|"Schedule::job"| C
    Q -->|"pulls jobs"| C
    Q --> M
    Q -->|"skill decay · sprint expiry · vault sweep · backup"| M
```

Reading notes:

- **The browser never talks to `ai-engine`.** Only php-fpm calls the engine, and every call is signed with HMAC-SHA256. That is why the CORS layer in the service was not narrowed but **deleted** — there is no such thing as a legitimate browser origin here.
- **The engine is an optional dependency.** The client has jittered retries and a circuit breaker; when the engine is down the app keeps rendering and suggestions are shown as unavailable.
- **The `scheduler` does not run work, it enqueues it** (`Schedule::job`); the `queue` service picks it up. The scheduled jobs are sprint expiry (every 15 min), skill decay (hourly), an orphaned vault-file sweep (daily 03:15, **dry run**) and a database backup (daily 02:30).
- **Redis does three jobs at once** — cache, queue and session. The client is `predis` (pure PHP; the `phpredis` extension is not installed). Reasoning: `docs/adr/0001-redis-queue-cache-session.md`.

> The diagram is deliberately kept at **service level**. The card state machine and the removal of the dead board layer have since landed (`database/migrations/2026_08_26_130000_add_status_and_completed_at_to_cards_table.php` and `..._140000_drop_dead_board_layer.php`), but no table or relationship schema is described here even so — a column list starts going stale the day it is written. The only trustworthy source for the schema is `database/migrations/`; the layer-level view sits in `docs/ARCHITECTURE.md`.

## Development

### Tests

There are four separate suites. All run inside Docker except E2E, which runs on the host.

```bash
# PHP — Pest / PHPUnit
docker compose exec -T app php artisan test

# JavaScript — Vitest + Testing Library
docker compose exec -T vite npm run test

# Python — pytest
docker compose exec -T ai-engine python -m pytest -q
```

(At the time of writing these were 447, 113 and 126 tests respectively, all green. The counts move as work lands.)

**E2E — Playwright.** Runs on the host, because it needs a real browser. `playwright.config.js` deliberately has no `webServer` entry: it starts no server of its own and attaches to the **stack you already have running**.

```bash
npx playwright test
```

(`package.json` also defines `npm run e2e` for the same thing, and `npm run e2e:ui` for interactive mode.)

Prerequisites:

1. The stack must be up (`docker compose up -d`), the app answering at `http://localhost:8000` and Vite answering on the port `public/hot` points at.
2. A **dedicated user** the tests log in as must exist in the database (`e2e/support/test-user.js` is the single source of those credentials). The command to create it, and which seeder is safe to run, are in **`e2e/README.md`**.

On the first run `globalSetup` warms the pages up front — Vite compiles modules on demand in dev mode, and on a cold cache that can take minutes. You pay that cost once, at the start.

### Quality checks

```bash
# PHP
docker compose exec -T app composer lint        # Pint (--test; writes nothing)
docker compose exec -T app composer analyse     # PHPStan/Larastan level 5 + baseline

# JavaScript
docker compose exec -T vite npm run typecheck     # tsc --noEmit
docker compose exec -T vite npm run lint          # ESLint
docker compose exec -T vite npm run format:check  # Prettier (check only)

# Python
docker compose exec -T ai-engine ruff check .
docker compose exec -T ai-engine ruff format --check .
docker compose exec -T ai-engine mypy app
```

All three JavaScript steps are CI gates, `typecheck` first (`.github/workflows/ci.yml`). The writing counterparts are defined in `composer.json` and `package.json`: `composer lint:fix` (Pint) and `npm run format` (Prettier).

### PHPStan's result cache can replay stale results

PHPStan keeps a **result cache**. That cache once hid a real error: after the Laravel 13 upgrade, Larastan could resolve model properties it previously could not, so baseline entries stopped matching — but **everything looked green locally**, because the cache was replaying pre-upgrade results. The failure surfaced only in CI, on a clean cache (commit `8f318f6`).

When local green and CI red disagree, do this first:

```bash
docker compose exec -T app ./vendor/bin/phpstan clear-result-cache
docker compose exec -T app composer analyse
```

`reportUnmatchedIgnoredErrors` stays enabled in `phpstan.neon` — that is exactly the signal that catches a stale baseline entry.

## Project layout

| Path | Contents |
|---|---|
| `app/Actions/`, `app/Services/` | Business logic. Controllers stay thin; each piece of work lives in a single-responsibility action or service (`AiEngine/`, `Dashboard/`, `Gamification/`, `Sprints/`, `Vault/`). |
| `app/Policies/`, `app/Providers/` | Authorisation. Model-bound rules in policies, model-free abilities in gates. |
| `app/Jobs/`, `routes/console.php` | The time engines: sprint expiry, skill decay, orphan file sweep, backup. All scheduled and idempotent. |
| `app/Events/` | Real-time events (`MessageSent`, `MessagesRead`, `SprintUpdated`). |
| `app/Logging/` | Structured JSON logging and end-to-end `request_id` correlation. |
| `resources/js/Pages/` | Inertia + React pages (`Sprints/`, `Chat/`, `Dropbox/`, `Admin/`, `Profile/`, `Workspaces/`). Five oversized page and layout files were split into focused components; the pieces live in a `Partials/` directory co-located with their page (`Pages/Sprints/Partials/`, `Pages/Admin/Partials/`, `Pages/Profile/Partials/`, `Layouts/Partials/`) or, where they are reusable, under `Components/AiInsights/` and `Components/Dashboard/`. The before/after table is in `docs/PROGRESS.md`. |
| `resources/js/types/` | Shared TypeScript types: serialised model shapes, Inertia page props and JSON endpoint responses. `tsconfig.json` is `strict` for `.ts`, while `allowJs` + `checkJs: false` leaves the `.jsx` files compiled but unchecked (`docs/TYPESCRIPT.md`). |
| `resources/js/i18n/` | The i18next configuration and the locale bundles — one JSON file per namespace under `locales/en/` and `locales/tr/` (`docs/I18N.md`). |
| `ai-engine/` | The FastAPI service: `app/core/`, `app/schemas/`, `app/services/`, `app/routers/`, `app/middleware/`, `data/skill_aliases.yaml`, `eval/`. |
| `e2e/` | Playwright smoke and regression tests (run on the host). |
| `docker/`, `Dockerfile`, `docker-compose.yml` | The stack definition. The Dockerfile has `dev` and `prod` targets. |
| `docs/` | Engineering documentation (listed below). |

## Honesty notes

This is the most important section of this README. Below are the two claims about this product that are easiest to misread. Both have been checked, and neither is softened.

### 1. The "AI engine" is not a machine-learning model

`ai-engine/` is a rule-based, **deterministic** scorer. The score is a weighted average of four components — skill coverage, proficiency match, freshness and TF-IDF text similarity — and the weights were not learned from data. They were chosen by hand, with stated reasons.

The number it produces is **not a probability; it is a fit index**. You cannot say "80 = an 80% chance of success", because there is not a single completed assignment record to calibrate against. The full formula, the justification for each weight and the evaluation results are in **`docs/MATCHING.md`**. Why no model was trained, and the threshold at which one would be, is in **`docs/adr/0002-kural-tabanli-skorlama-ml-degil.md`**.

### 2. Chat is not end-to-end encrypted

Messages are protected by TLS **in transit**, and `messages.body` is now encrypted **at rest** — `Message::casts()` applies Laravel's `encrypted` cast, so a database dump or a stray backup shows a MAC'd envelope rather than the text. The key is `APP_KEY`, so that protects only against someone holding the database without the application key.

It is **not** end-to-end encryption, and none of that claim is softened: the server sees every message in plaintext, because the server is what encrypts it, decrypts it and puts it on the broadcast in the clear. That is why the badge in the UI still reads **"TLS Secured"** rather than "Encrypted". The design for E2E encryption, its cost, and why it was not implemented are in **`docs/E2E-DESIGN.md`** and **`docs/adr/0004-uctan-uca-sifreleme-yok.md`**.

## Documentation

| File | Contents |
|---|---|
| `docs/PROGRESS.md` | Where things stand, which decisions were made, which blockers are open. **Read at the start of every session.** |
| `docs/ROADMAP.md` | No planned work left — the phase programme is closed. Kept as the record of how each phase was scoped and why, plus the **"Considered, not doing"** table. |
| `docs/AUDIT.md` | Engineering audit report: findings, evidence and phase mapping. |
| `docs/ARCHITECTURE.md` | One level below this README: layers, data flow and why each is shaped the way it is. |
| `docs/API.md` | The whole HTTP surface: routes, the authorisation model, JSON request/response shapes, the ai-engine HMAC contract, broadcast channels, error formats and rate limits. |
| `docs/MATCHING.md` | The matching service contract: signing protocol, scoring formula, weight justifications, evaluation results. |
| `docs/TYPESCRIPT.md` | What is typed today, what deliberately is not, and the migration plan for the rest. |
| `docs/I18N.md` | i18n conventions: namespaces, key naming and how to add a language. |
| `docs/E2E-DESIGN.md` | End-to-end encryption design, its cost, and the recommendation **not** to implement it. |
| `docs/adr/` | Architecture decision records — accepted **and rejected**. |
| `e2e/README.md` | Playwright prerequisites and creating the test user. |

## Contributing

- **Commit format: [Conventional Commits](https://www.conventionalcommits.org/).** `feat:`, `fix:`, `refactor:`, `test:`, `chore:`, `docs:`, `style:`, `ci:`. The commit body explains **why** something changed, not what — the phase commits in this repo are the model to follow.
- **Comments in code are English.** Class and method docblocks, inline notes, test names — all English.
- **Documentation is Turkish.** The documents under `docs/`, the ADRs and the Turkish half of this README are written in Turkish. Exception: `docs/MATCHING.md` is English, because it is a **service contract**.
- **User-facing UI strings** follow the existing language structure.
- If a backwards-incompatible change is needed, ask first or flag it explicitly.
- **If you make an architectural decision, write it into `docs/adr/`** — especially if you **rejected** an idea. A rejection whose reasoning is lost comes back six months later as a "new idea".

## License

MIT — see [`LICENSE`](LICENSE).
