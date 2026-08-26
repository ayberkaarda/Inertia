# Matching service contract

The AI engine (`ai-engine/`, FastAPI, reachable inside the compose network as
`http://ai-engine:5000`) ranks candidates against a task description. Its only
client is the Laravel backend, server to server.

This document is the **contract**: what goes on the wire, how a request is
authenticated, and what comes back. The score formula is documented too, at
[Scoring](#scoring) — Faz 3C rewrote it, and a formula nobody can read is a
formula nobody can argue with.

---

## Transport

| | |
|---|---|
| Base URL (in-cluster) | `http://ai-engine:5000` |
| Base URL (host) | `http://localhost:5000` |
| Content type | `application/json`, UTF-8 |
| Auth | HMAC-SHA256 request signature (below) |
| CORS | none, on purpose — no browser calls this service |

---

## Authentication

Every route except `/healthz`, `/docs`, `/docs/oauth2-redirect`, `/redoc` and
`/openapi.json` must be signed.

### Headers

| Header | Value |
|---|---|
| `X-Timestamp` | Unix time in **seconds**, integer, as a string. e.g. `"1756180000"` |
| `X-Signature` | `sha256=<hex>` — lowercase hex, 64 characters |
| `X-Request-Id` | Optional. Correlation id; echoed back on the response |

### Signature

```
signing_string = "{X-Timestamp}" + "." + raw_request_body
signature      = "sha256=" + lowercase_hex( HMAC_SHA256(AI_ENGINE_SECRET, signing_string) )
```

`raw_request_body` is the **exact bytes sent on the wire**. Sign the serialized
payload, not a re-encoded copy of it — JSON key order, whitespace and unicode
escaping all change the bytes and therefore the MAC. A request with no body
signs over the empty string.

PHP:

```php
$body      = json_encode($payload);          // serialize ONCE
$timestamp = (string) time();
$signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);

Http::withHeaders([
    'Content-Type' => 'application/json',
    'X-Timestamp'  => $timestamp,
    'X-Signature'  => $signature,
    'X-Request-Id' => $requestId,
])->withBody($body, 'application/json')->post($url);   // send THAT $body
```

### Rules

- The shared secret is the `AI_ENGINE_SECRET` environment variable on both
  sides. There is **no default and no development fallback** — if the engine
  has no secret it starts, logs an error, reports
  `"signing_secret_configured": false` on `/healthz`, and answers `401` to
  every signed route.
- Clock tolerance is `±300` seconds (`SIGNATURE_TOLERANCE_SECONDS`), applied in
  **both** directions: a far-future timestamp is rejected like a stale one.
- Comparison is timing-safe (`hmac.compare_digest`).
- A `401` body is always the same generic object. It never says which check
  failed; the reason is logged server-side only.

---

## `POST /api/recommend-user`

### Request

Two shapes are accepted. The **structured** one is current; the **legacy** flat
one is still honored so the client can migrate without a flag day. When both
`task` and `task_description` are present, `task.description` wins.

#### Structured (current)

```json
{
  "task": {
    "description": "React ve JavaScript ile frontend gelistirme",
    "complexity_level": null,
    "required_skills": [
      { "skill_id": 1, "name": "react", "min_required_level": null }
    ]
  },
  "users": [
    {
      "id": 1,
      "name": "Ada",
      "skills": [
        {
          "id": 5,
          "name": "react",
          "proficiency_level": 3,
          "expires_at": null,
          "tasks_completed": 2
        }
      ],
      "badges": [{ "name": "React", "expires_at": null }]
    }
  ],
  "max_candidates": null
}
```

#### Legacy (still accepted)

```json
{
  "task_description": "React ve JavaScript ile frontend gelistirme",
  "users": [{ "id": 1, "name": "Ada", "skills": ["react", "javascript"] }]
}
```

A user's `skills` may be a list of objects **or** a list of bare strings in
either shape; a bare string is read as `{"name": "<string>"}`.

#### Fields

| Field | Type | Required | Used by the engine |
|---|---|---|---|
| `task.description` / `task_description` | string, ≤ 20000 chars | one of the two | **yes** — requirement extraction when `required_skills` is empty, and the `text_sim` term always |
| `task.complexity_level` | int \| null | no | **yes** — the level a requirement asks for when `min_required_level` is absent |
| `task.required_skills[].skill_id` | int \| null | no | no — accepted and logged |
| `task.required_skills[].name` | string | yes if the entry exists | **yes** — the requirement set, canonicalised through the alias table |
| `task.required_skills[].min_required_level` | int \| null | no | **yes** — the denominator of `proficiency_fit` |
| `users[].id` | int | yes | yes |
| `users[].name` | string | yes | yes |
| `users[].skills[].id` | int \| null | no | no — accepted and logged |
| `users[].skills[].name` | string | yes | **yes** |
| `users[].skills[].proficiency_level` | int \| null | no | **yes** — `null` reads as "meets the requirement, level unrecorded" |
| `users[].skills[].expires_at` | ISO-8601 datetime \| null | no | **yes** — the `freshness` term |
| `users[].skills[].tasks_completed` | int \| null | no | no — accepted and logged |
| `users[].badges[].name` | string | yes if the entry exists | **yes** — counts as a skill with no recorded level |
| `users[].badges[].expires_at` | ISO-8601 datetime \| null | no | **yes** — same decay as a skill |
| `max_candidates` | int, 1–1000 \| null | no | no — the engine returns every candidate |

> **Faz 3C switched most of this table on.** Until 3C, everything except the
> description and the skill names was validated, written to the structured log
> and then dropped before scoring — accepted and inert. The client did not
> change; the engine started reading what the client was already sending.
>
> Two fields are still inert, on purpose. `tasks_completed` is a seniority
> signal rather than a fit signal and nothing measures whether it predicts
> anything. `max_candidates` is the caller's decision to make: the engine
> returns everyone and lets Laravel cut the list.

Badge names join the candidate's skill list. That preserves the old behavior,
where Laravel merged skills and badges into one `skills` array before posting.
A concept held twice — a `react` skill row and a `React` badge, or `reactjs`
and `react` — is **collapsed to the strongest single piece of evidence** rather
than counted twice as it was before 3C. Nobody is twice as good at React for
having written it down twice.

#### Limits

| Limit | Value |
|---|---|
| `users` | ≤ 1000 entries |
| `skills` / `badges` / `required_skills` per entry | ≤ 500 |
| task description | ≤ 20000 characters |
| signed request body | ≤ 8 MiB |

Unknown fields are ignored, not rejected, so the client can add one before the
engine knows about it.

### Response — `200`

```json
{
  "task": "React ve Tailwind CSS ile yonetim paneli",
  "engine": "Skill Coverage + Proficiency + Freshness + TF-IDF",
  "weights": {
    "coverage": 0.5,
    "proficiency_fit": 0.25,
    "freshness": 0.15,
    "text_sim": 0.1
  },
  "required_skills": ["react", "tailwind css"],
  "recommendations": [
    {
      "user_id": 1,
      "name": "Ada",
      "match_score": 93.1,
      "matched_skills": ["react", "tailwind css"],
      "explanation": {
        "matched_skills": [
          { "name": "react", "user_level": 4, "required_level": 3, "fresh": true },
          { "name": "tailwind css", "user_level": 2, "required_level": 3, "fresh": true }
        ],
        "missing_skills": [],
        "components": {
          "coverage": 1.0,
          "proficiency_fit": 0.8333,
          "freshness": 1.0,
          "text_sim": 0.7273
        }
      }
    }
  ]
}
```

- `match_score` is a float in `[0, 100]`, rounded to one decimal. It is a **fit
  index, not a probability** — see [Calibration](#calibration-what-the-number-is-not).
- `recommendations` is sorted by `match_score`, descending. The sort is stable,
  so tied candidates keep the order they were sent in.
- `matched_skills` is the **intersection** of what the task asked for and what
  the candidate holds, as canonical skill names. Before Faz 3C this field
  echoed the candidate's entire input list regardless of relevance, so a
  candidate scoring `0.0` still came back with every skill they own listed as
  "matched". If you are reading old client code that overwrites this field,
  that is why — and it should stop.
- `explanation.components` are the four terms of the score, each in `[0, 1]`.
  Multiplied by the envelope's `weights` and summed, they reproduce
  `match_score / 100` exactly; `tests/test_score_bounds.py` asserts that on
  every case it sweeps. An explanation you cannot recompute the number from is
  decoration.
- `explanation.matched_skills[].user_level` is `null` when the client sent no
  proficiency level (badges, or the legacy string payload). That is different
  from level 0 and is reported differently.
- `required_skills` is what the engine decided the task needs — echoed so that
  a caller can see whether extraction found what they expected.
- **`task`, `engine`, `weights` and `required_skills` are omitted entirely when
  `users` is empty.** That branch returns `{"recommendations": []}` and nothing
  else. This asymmetry is long-standing behavior that clients already depend
  on; treat all four keys as optional.

### Errors

| Status | When | Body |
|---|---|---|
| `401` | Missing, malformed, stale or incorrect signature — including a correct signature computed over different bytes, and any request at all while the server has no `AI_ENGINE_SECRET` | `{"detail": "Unauthorized"}` |
| `413` | Request body larger than 8 MiB | `{"detail": "Payload Too Large"}` |
| `422` | Schema violation: neither task field present, a limit exceeded, a wrong type | FastAPI validation detail |
| `500` | Unhandled server error | FastAPI default |

Because the signature gate runs as middleware, an **unsigned request to an
unknown path returns `401`, not `404`.** That is deliberate: it stops an
unauthenticated caller from enumerating which routes exist.

---

## `GET /healthz`

Unsigned, on purpose: it has to answer before the shared secret is known to be
correct, so that "process is up but misconfigured" is distinguishable from
"process is down". It exposes no candidate data.

```json
{
  "status": "ok",
  "engine": "Skill Coverage + Proficiency + Freshness + TF-IDF",
  "engine_version": "3c.0",
  "uptime_seconds": 1234.567,
  "taxonomy": {
    "loaded": true,
    "concepts": 90,
    "surface_forms": 170,
    "domains": 5,
    "path": "/app/data/skill_aliases.yaml"
  },
  "signing_secret_configured": false
}
```

`signing_secret_configured: false` means every signed route is returning `401`
and the deployment needs `AI_ENGINE_SECRET`.

The `taxonomy` block describes the **loaded vocabulary**, not the file on
disk. Until Faz 3D it reported `rows` — the line count of an 11-row CSV —
which was not a fact anyone could act on: it went up when a row was added and
said nothing about whether the matcher could recognise anything. The three
counts replace it because they degrade visibly:

| Field | What a wrong value tells you |
|---|---|
| `concepts` | canonical skills loaded; a collapse means the table half-parsed |
| `surface_forms` | spellings that resolve to a concept, canonicals included. This is the number that falls off a cliff when aliases fail to load, and the matcher then silently recognises only exact canonical names |
| `domains` | distinct field labels in use |

---

## Configuration

| Variable | Default | Meaning |
|---|---|---|
| `AI_ENGINE_SECRET` | *(none)* | Shared HMAC secret. Empty ⇒ all signed routes `401`. |
| `PORT` | `5000` | |
| `SKILL_ALIASES_PATH` | `ai-engine/data/skill_aliases.yaml` | **The** taxonomy: canonical skills, the surface forms that resolve to them, and their domains |
| `LOG_LEVEL` | `INFO` | |
| `SIGNATURE_TOLERANCE_SECONDS` | `300` | Clock skew allowance, both directions |

`TAXONOMY_PATH` **no longer exists** (Faz 3D). A deployment that still exports
it is not an error — `Settings` ignores unknown environment variables — but
the value is ignored, and no second file is loaded.

The service **refuses to start** when the alias table is missing, unparseable,
empty, contains one surface form claimed by two skills, or names a domain
member that is not a declared skill. It does not generate sample data to fill either gap: serving invented
scores while reporting healthy is worse than not starting, and a matcher whose
vocabulary failed to load recognises nothing while looking perfectly fine from
the outside.

## Observability

Logs are one JSON object per line, and every line carries `request_id`. The id
comes from the request's `X-Request-Id` when the caller sends a sane one
(printable ASCII, ≤ 200 chars) and is generated otherwise; either way it is
returned in the response's `X-Request-Id` header, including on a `401`.

---

## The caller side: roster, cache and pre-filter

Faz 3D. `app/Services/AiEngine/RosterCache.php`,
`app/Http/Controllers/Api/AiInsightsController.php`.

The engine does **not** read the product database. Laravel pushes the
candidate pool with every request. That stays: a second database connection
plus a schema dependency, or an event-sourced mirror, is a large amount of
machinery for a service whose entire job takes ten milliseconds.

What changed is that the pool is no longer rebuilt from scratch on every
call, and that it can be narrowed before it is sent.

### Caching the roster

The pattern is lifted from `app/Services/Dashboard/DashboardCache` — tagged
store, event-based invalidation, a layer that watches pivot writes, a TTL
only as a safety net. One thing is deliberately different: **the key carries
no user id.**

`DashboardCache` had to key per user; its body varies by caller, so a single
global key would have served the first caller's personal data to everyone —
a horizontal privilege escalation, not a performance win. The roster has no
such risk, and that is a checkable fact rather than an assumption. The pool
is built by

```php
User::with(['skills', 'badges'])->get()
```

with no `where`, no workspace scope and no `auth()->id()`. Whoever asks, the
rows are identical, and so is the body built from them (id, name, skills,
badges — none of it caller-dependent). So the key is:

```
ai:roster:v1
```

In Redis, under the tag namespace:

```
inertia-database-inertia-cache-8a69c74478950ba57a67546657db41f90c6bf2aa:ai:roster:v1
inertia-database-inertia-cache-tag:ai-roster:entries
```

**This reasoning is load-bearing and it is pinned by a test.** If the pool is
ever narrowed by workspace, role or visibility, the body becomes personal and
this key schema becomes an IDOR on the same day.
`test_the_roster_is_identical_regardless_of_who_asks` goes red at that point,
and the fix is to add the scope to the key — never to relax the test.

Invalidation has two layers, because no single Laravel hook sees both:

| Layer | Catches | Why it is needed |
|---|---|---|
| Model observers on `User`, `Skill`, `Badge` | the pool itself changing, and skill/badge **definitions** being renamed | a renamed skill goes into the body verbatim |
| `DB::listen` on writes to `user_skill`, `badge_user` | **granting** a skill or badge to someone, **and completing a task** | `belongsToMany` attach/sync/detach emits no model event at all — and this is the write that changes the roster most often. It also covers `ApplySkillDecayJob` and `SkillProgressionService::recordTaskCompletion()`, both of which write to `user_skill` through the raw query builder |

Card tables are deliberately **not** watched: no card data is in the roster.

Read that literally, and only literally. It means the `cards` table is not
listened to — **not** that card activity leaves the roster fresh. Completing a
task writes `badge_user` (`BadgeAwardService`) and `user_skill`
(`SkillProgressionService`), and both of those fields — `proficiency_level`,
`tasks_completed`, expiry stamps — are in the cached body. So a completion
*does* bust the roster, through the pivot write rather than the card write.
Measured: warm the key, run `CompleteTaskAction`, and `ai:roster:v1` is gone;
run an update that touches only `cards`, and it survives.
The task half of the payload (`required_skills`, `complexity_level`) is read
fresh on every request and never cached — which is exactly why `roster()` was
split out of `build()`. Caching the whole payload would have meant putting
the task text in the key, and a cache keyed by free-form prose is not a cache.

TTL is 300 s, against the dashboard's 60. A roster changes far more slowly
than a dashboard counter — skill grants are manual and rare — and the cost of
a missed invalidation here is one request's worth of a stale profile, not a
wrong number on a screen.

### Pre-filtering the pool

`max_candidates` was already in the contract and already ignored by the
engine (truncation is the caller's decision). Laravel now uses it, together
with the card's required skills, to stop sending the whole company on every
request. Three conditions must all hold:

1. the pool is larger than **150** candidates;
2. the card carries a **curated** skill list (`card_skill`). Free-form
   descriptions are not filtered — the taxonomy that turns prose into skills
   lives in the engine, and guessing at it in Laravel would mean two
   different matchers in two places;
3. enough candidates survive the filter (below).

**Why filtering does not change the answer.** A candidate holding none of the
required skills has `coverage`, `proficiency_fit` and `freshness` equal to
zero *by definition*; only `text_sim` remains, weighted `0.10`. Such a
candidate cannot exceed **10** out of 100, while anyone with a single match
collects at least `50/n` from coverage alone. The top of the ranking cannot
move.

**The exception, which is not filtered away.** If nobody holds any required
skill, the filter empties the pool and the engine returns
`{"recommendations": []}` — where the unfiltered call would have returned a
low-scoring but real list. "Nobody fits well, here are the closest" beats "no
answer". So when the survivors do not meet the requested `max_candidates`
(or, with none requested, when nobody survives at all), the **full pool is
sent instead**. The pre-filter is an optimisation, not a business rule.

**Why 150.** From the measurement below, not from taste. Scoring 102
candidates takes the engine ~9 ms; at that scale a pre-filter is a net loss —
it spends a query to save time that is under the measurement noise, and it
narrows the engine's view for nothing. The threshold sits where the *payload*
starts to matter rather than where the arithmetic does: 150 candidates × ~6
skills is already ~56 KB of request body, and body size is what grows. It
also sits well below the engine's hard ceiling of 1000 (`MAX_USERS`), so it
engages before the pool can approach the cap.

### Performance

100 synthetic users (102 total in the pool), 6 skills each, 30 iterations,
measured in the running dev stack through the real signed HTTP path. Seed
data was created inside a transaction and rolled back.

| Path | min | median | p95 | max |
|---|---|---|---|---|
| **Cold** — DB + payload + HTTP + scoring | 45.6 ms | **48.7 ms** | 56.3 ms | 84.8 ms |
| **Warm** — roster cached + HTTP + scoring | 9.1 ms | **9.8 ms** | 10.2 ms | 16.5 ms |
| Engine only — signed HTTP + scoring | 8.8 ms | 9.4 ms | 10.2 ms | 10.3 ms |
| DB + payload build only | 34.6 ms | 37.3 ms | 46.8 ms | 51.5 ms |

Request body: **55.8 KB**.

**Target was < 500 ms. Met, with roughly 10× headroom on the cold path.**

One number is reported separately because averaging it in would have measured
nothing but itself: the **very first call in a fresh PHP process takes ~804
ms**, which is class loading, opcache warm-up and TCP setup — a per-process
cost under `php artisan`, not a per-request cost under FPM, where the process
is already warm.

The breakdown is the interesting part. Scoring is **not** the bottleneck and
never was: the engine answers in ~9 ms, while assembling the payload from the
database costs ~37 ms. That is what the cache removes, and it is why the warm
path is ~5× faster than the cold one. It is also why the pre-filter threshold
is set where it is — shrinking the *input to the scorer* optimises the part
that already costs nothing.

### Deliberately not built

Each of these was considered in Faz 3D and rejected on scale, not on taste.
They are written down so the next person spends the thought once.

| Not built | Why not |
|---|---|
| **A second DB connection for the engine** | It would buy the engine direct reads and cost it a schema dependency on a database owned by another service, plus migrations that now have two consumers. The push model moves ~56 KB and costs ~9 ms end to end. There is nothing here to fix. |
| **Event-sourced roster sync** | Same reasoning, more machinery. The cache already collapses the repeated cost, and invalidation is two hooks. |
| **Celery / RQ / an async job queue** | The computation is milliseconds. FastAPI runs the sync handler in a threadpool, so it does not block the loop. A queue would add a broker, a worker, a result store and a polling contract in order to defer nine milliseconds. |
| **A batch endpoint** | There is exactly one caller and it asks about exactly one task. A batch shape would be an API designed for a hypothetical second caller, and it would have to be maintained from the day it shipped. It can be added on the day something needs it. |
| **Completing the domain table** | Measured, small, and out of scope for a phase that may not move golden records. See "The domain table, and the gap left in it on purpose". |

---

## Scoring

Faz 3C. `ai-engine/app/services/scoring.py`.

```
score = w1·coverage + w2·proficiency_fit + w3·freshness + w4·text_sim
        w1 + w2 + w3 + w4 = 1,   every component ∈ [0, 1]
match_score = round(score × 100, 1)
```

A weighted average of four ratios in `[0, 1]` is in `[0, 1]`. That is the whole
reason the old `min(100.0, ...)` clamp could be **deleted** rather than
re-tuned: there is nothing left that can run away. `× 100` is a unit — percent
— not a boost; `tests/test_score_bounds.py` sweeps 400 generated
(task, candidate) pairs and asserts the range holds without a clamp anywhere in
the arithmetic.

### The four components

| Component | Definition | Reads |
|---|---|---|
| `coverage` | matched requirements ÷ all requirements | the requirement set (below) |
| `proficiency_fit` | mean over **matched** skills of `min(1, user_level / required_level)` | `proficiency_level`, `min_required_level`, `complexity_level` |
| `freshness` | mean over **matched** skills of the expiry decay | `expires_at` |
| `text_sim` | TF-IDF cosine between task and profile, canonicalised | the description |

**The requirement set.** If the task carries `required_skills`, that list *is*
the requirement set — it was curated by whoever wrote the card, and mixing in
whatever technology the description happened to mention would dilute a
deliberate list with noise. If it is empty, the engine extracts what it can
from the description through the alias table. Either way the names are
canonicalised, and the result is echoed back as `required_skills`.

**`required_level`** is `min_required_level` when the card sets one, otherwise
the card's `complexity_level` (both scales are 1–5 and mean the same kind of
thing, so the map is the identity rather than an invented curve), otherwise
`3` — the middle of the scale, so an unspecified requirement neither waves
everyone through nor fails everyone. Shortfall is penalised; **surplus is
not**. `min(1, level/required)` saturates instead of curving back down, because
whether an over-qualified candidate should be marked down is a product question
("do you want your strongest engineer on a trivial ticket?") and answering it
inside a scoring function, unmeasured, is exactly how the previous set of magic
numbers got here.

**Freshness decay.** No expiry ⇒ `1.0`. Expired ⇒ `0.0`. In between, linear
from `0.0` at the expiry date to `1.0` one 90-day horizon before it, so a
certification lapsing next week outranks one that lapsed last week and is
outranked by one with a year left. 90 days is the horizon `ApplySkillDecayJob`
already works on. `now` is a parameter of the scorer, not a call to the clock
inside it, so tests and the eval harness can pin it.

### Matching: an alias table, not a substring test, not an embedding

`ai-engine/data/skill_aliases.yaml` — ~90 canonical concepts, ~170 surface
forms, loaded and validated at startup by `app/services/aliases.py`. Matching
is exact, on whole tokens or whole multi-word phrases:

- `js`, `ecmascript`, `java script` → `javascript`; `k8s` → `kubernetes`;
  `tailwindcss` → `tailwind css`.
- **Longest phrase wins and consumes its tokens**, so `tailwind css` is one
  concept and a Tailwind task does not credit everyone who knows CSS.
- `symbol_forms` protects the handful of names where the punctuation *is* the
  name: `c#` → `csharp`, `.net` → `dotnet`, `ci/cd` → `cicd`. Without it,
  `.net` normalises to the bare token `net`, an ordinary Turkish word.
- `text_ambiguous` (`go`, `rust`, `swift`, `dart`) marks forms that are read
  from **declared data only** — a skill row or a `required_skills` entry — and
  never scraped out of prose. "go to the dashboard" is not a Golang task.
- A skill the table has never heard of falls back to its own normalised form,
  so two people who both write `cobol` still match each other and still match a
  task that asks for it. Before 3C, a skill outside the taxonomy was worth
  exactly zero, which is how a COBOL specialist scored `0.0` on a COBOL task.
- Turkish apostrophe suffixes fall away for free, because apostrophes are
  punctuation: `Laravel'de` tokenises to `laravel de`. Suffixes written
  **without** the apostrophe (`Reactte`) are not handled — a known limit of a
  dictionary matcher against an agglutinative language, and one that is fixed
  by adding a line to the table rather than by bolting on a stemmer.

**Why not embeddings.** At ~90 concepts a sentence-transformer would add a
~90 MB model, a warm-up cost and a class of failure nobody can debug ("why did
it think Redis was 30% Kafka?") to answer a question a dictionary answers
exactly. When the table passes a few hundred concepts and starts missing forms
faster than they can be added, that trade changes. It has not yet.

### The tie-breaker, and why the IDF moved to startup

`text_sim` is a small-weight tie-breaker (`w4 = 0.10`). Both sides of the
cosine are written in the **same canonical vocabulary** as matching, so
`ReactJS` and `react` are one document and cannot score differently for how
they were typed. Each skill also contributes its taxonomy `category`, which is
what lets a `vue` profile pick up a little similarity to a task about
`frontend` without that ever becoming a skill match.

The IDF is fitted **once at startup** over the skill corpus. Before 3C, the
vectorizer was fitted **per request over the candidate pool**, which meant
document frequencies — and therefore every cosine — depended on who else was in
the request: the same person was worth `41.3` in one pool and `44.2` in
another with nothing about them changed. Scores are now a function of the
profile alone (`test_a_candidates_score_does_not_depend_on_the_pool`).

One property worth naming: cosine length-normalises, so between two candidates
who both meet the requirement, the one whose profile is *more concentrated* on
it scores slightly higher. As a tie-breaker that reads as "specialist over
generalist", which is defensible — but it is a real preference, not a neutral
one, and it is the deciding term whenever the other three tie.

### What was deleted

| Deleted | What it did | Measured effect (Faz 3B) |
|---|---|---|
| `× 1.5` on the cosine | scaled short-document cosines up "so they look less shy" | pure inflation; carried no information |
| `+ 25.0` per direct hit | awarded when a task word appeared **anywhere inside** the joined skill text | `"java"` matched `"javascript"`: a JS-only candidate scored **27.2** on a Java task where an equally unrelated MySQL candidate scored **2.2** |
| `weight × 2` per skill | added taxonomy weight for **every** skill on the profile, task-irrelevant ones included | adding `docker` to a profile moved a Kubernetes task's score **2.4 → 5.2**. Padding a profile paid |
| `min(100, ...)` | clamped the runaway sum | two or three matching skills saturated at `100.0`; the top of the range carried no information, and a candidate at the cap might have "scored" 100 or 400 |

Taxonomy `weight` no longer enters the score at all.

### Retiring the taxonomy CSV (Faz 3D)

Faz 3C left `extended_skill_task_assignment.csv` in place with one column
still reaching a score. Faz 3D started by **measuring whether that was still
true**, because the answer decides whether the file can simply be deleted.

**It was still load-bearing.** `weight` was dead — nothing read it but the
required-column check. `category` was not:

- it was appended to each skill's document in the TF-IDF corpus, so it put
  six extra terms (`frontend`, `backend`, `database`, `devops`, `data`,
  `science`) into the fitted IDF vocabulary — 180 terms with the file, 174
  without;
- it was appended to the profile document of anyone holding one of those
  eleven skills, so it moved `text_sim` directly.

Deleting the file outright moved **9 of 15 golden recommendation scores, by
up to 2.8 points**. So it was not deleted outright. The eleven `category`
rows were carried into `data/skill_aliases.yaml` as `domains`, byte for byte,
and the golden records did not move by a thousandth. Retiring a file and
changing the numbers it fed are two different changes; doing both at once
makes neither reviewable.

Two facts about the retired file are worth recording, because together they
are the argument for the change:

1. **It was never committed to the repository.** The service that "refuses to
   start without its dataset" could not start from a fresh clone. The file
   existed on one developer's disk.
2. **Its contents were not a dataset.** It was eleven rows of hand-written
   sample data, referred to in the UI as a "Kaggle Predictive Matcher". No
   Kaggle dataset was ever involved. That phrase is gone from the repository.

The 3A engine in `eval/frozen/` still takes a taxonomy `DataFrame`, so the
file is frozen at `eval/fixtures/taxonomy_3a.csv` next to the frozen engine —
reproducing 3A's numbers requires 3A's inputs. It is not configuration and
nothing at runtime reads it.

### The domain table, and the gap left in it on purpose

`domains` in the alias table is **partial**: 11 of 90 concepts carry one.
That is inherited, not designed, and it shows: `mysql` contributes a
`database` token to the tie-breaker and `postgresql` contributes nothing,
because a hand-written sample file happened to list one and not the other.

Completing it was measured rather than argued about. Assigning all 90
concepts to the eight domains the file's own section comments already imply:

| | Result |
|---|---|
| Golden scores changed | 9 of 15 |
| Largest change | **1.2 points out of 100** |
| Rankings changed | **none — every ordering identical** |
| IDF vocabulary | 180 → 182 terms |

It is a small, safe improvement and it is **not in this phase**. Faz 3D's
mandate is the data layer, and its brief forbids moving golden records
without an algorithm change. A phase that is allowed to move the numbers
should take it; `test_the_domains_carried_over_from_the_retired_csv_are_intact`
is the test that will make whoever does it notice what they are changing.

### Taxonomy: one source per axis

| Fact | Lives in | Why there |
|---|---|---|
| Canonical skill names | Laravel `skills` table | Product data. Users attach to them (`user_skill`), cards require them (`card_skill`), the admin screen edits them. |
| Synonyms (`ReactJS` → `react`) | `ai-engine/data/skill_aliases.yaml` | Behaves like code: versioned, reviewed, immutable at runtime. A synonym table is the matcher's dictionary, not product data — editable-in-production would let someone make `java` a synonym of `javascript` and silently break scoring. |
| Domain (`frontend`, `devops`, …) | Same YAML, mirrored to `skills.domain` | One vocabulary, used by the engine's tie-breaker and by reporting. |

`skills.category` and `skills.domain` are **two axes, not one**. `category`
is an enum, `'hard' | 'soft'` — the *kind* of skill. `domain` is the
engineering *field*. Docker is both `hard` and `devops`; Communication is
`soft` and has no domain at all, which is why the column is nullable. NULL
there means "has none", not "unknown". Folding domains into the `category`
enum would have forced a choice between the two and lost whichever lost.

### The weights, and how they were chosen

**Shipped: `coverage 0.50, proficiency_fit 0.25, freshness 0.15, text_sim 0.10`.**

The reasoning, first, because the measurement below turns out not to
discriminate between weight vectors on the data available:

- **Coverage is half.** Having the skills the task asks for is the thing being
  asked. Everything else is a qualifier on an answer coverage has already
  given.
- **Proficiency is half of what is left.** Depth matters, but a level is one
  self-reported integer; treating it as equal in weight to *having the skill at
  all* would over-read it.
- **Freshness is smaller than proficiency.** It is a decay applied to real
  evidence, and most skills have no `expires_at` at all — a term that is `1.0`
  for most of the corpus should not carry much weight.
- **Text similarity is the smallest thing that is not zero.** It is a
  tie-breaker between candidates the first three cannot separate. It is not
  zero because a pool where everyone ties is a pool nobody has ranked (see
  [Ties are counted against the ranker](#ties-are-counted-against-the-ranker)),
  and because it is the only term that survives when a task names no skill the
  table knows.

`python eval/tune_weights.py` grid-searches the simplex on a `0.05` lattice
with every weight held at or above `0.05`, ranking by MRR, then hit@3, then the
*lower* saturation. On the synthetic fixture:

```
969 weight vectors on a 0.05 lattice, floor 0.05
vectors tied on the best (hit@3, MRR): 969 of 969
shipped default -> hit@3 1.000  MRR 0.854  sat. 0.000
```

**All 969 vectors score identically.** That is a result about the fixture, not
about the weights: every candidate in it holds every skill above the flat
`min_required_level: 2` floor and nothing in it has an `expires_at`, so
`proficiency_fit` and `freshness` are *constant* across exactly the candidates
that need separating, and the ranking is decided by `text_sim` for any positive
`w4`. The grid search therefore proves one useful thing and no more: **the
shipped weights are not hiding a tuning failure — no lattice point does better
on this data.** The choice above stands on the reasoning, and it is written
down here so the next person can attack the reasoning rather than guess at the
numbers.

The floor of `0.05` is a constraint the search does not get to remove. Zero
freshness means an expired certification ranks level with a current one, which
a behavioural test forbids; zero `text_sim` means every candidate with the same
coverage is exactly tied.

### Calibration: what the number is **not**

`match_score` is a **fit index**. It is not a probability, and the UI must not
imply one.

Real probability calibration — isotonic regression, Platt scaling — needs
hundreds of labelled outcomes per bin, and this project has **zero completed
assignments** in the production database (see
[Data volume](#data-volume--read-this-before-quoting-any-number)). There is
nothing to calibrate against, so nothing here is calibrated, so no claim of the
form "80 means 80% likely to succeed" can be made. `80` means "80% of the way
up this engine's own scale": mostly covered, mostly deep enough, mostly
current.

`resources/js/Pages/AiInsights.jsx` says so on the screen, next to the scores.

### Known properties, stated rather than hidden

- **The conditional terms are conditional.** `proficiency_fit` and `freshness`
  average over the *matched* skills, so they answer "how good is what they do
  have", while `coverage` answers "how much of it do they have". A candidate
  matching one of five requirements perfectly gets full marks on both
  conditional terms, so **anyone who matches anything at all scores at least
  `w2 + w3` = 40** before coverage is counted. Ranking is unaffected — the
  score is still monotone in coverage — but the *scale* is compressed at the
  bottom. Averaging over the required set instead (unmatched counting as 0)
  would spread it, at the cost of making all three terms near-duplicates of
  each other. Worth revisiting with real data; not worth guessing at now.
- **A task naming no known skill scores everyone near zero.** With no
  requirements, coverage is `0` and nothing can match, so the score collapses
  to `w4 · text_sim` ≤ 10. That is deliberate: the honest output for "I do not
  recognise anything in this task" is a low, flat score, not a confident
  ranking. It does mean scores are **not comparable across tasks** of different
  recognisability.
- **Monotonicity has one theoretical hole.** Adding a required skill raises
  coverage by `w1/n` but can lower `text_sim` (cosine length normalisation).
  With `n ≤ 5` requirements the coverage step (≥ 10 points) dwarfs any possible
  text term (≤ 10 points total, and it moves by far less), and the sweep in
  `tests/test_score_bounds.py` finds no violation. At `n > 25` it would stop
  being safe.

### What the rewrite did to the numbers

The golden recordings in `ai-engine/tests/golden/` were re-cut. They are
byte-exact recordings of real responses; 3A's docstring said they would go red
in 3C and that re-recording then, and only then, was the right move. What
moved:

| Case | Candidate | 3A | 3C | Why |
|---|---|---|---|---|
| `mixed_pool` | Ada (`react`, `javascript`, `tailwind css`) | **100.0** | **97.7** | covers both required skills; no longer clamped |
| | Mixed (`python`, `mysql`, `vue`) | 18.3 | 1.5 | covered nothing. 18.3 was `weight×2` for owning skills, plus cosine noise |
| | Linus (`php`, `laravel`, `docker`, `redis`) | 10.0 | 0.0 | covered nothing, and nothing in the profile is even adjacent |
| | Cobol Dev, Grace | 0.0 | 0.0 | unchanged |
| `punctuation_and_ties` | Bir (5 of the 5 skills named) | **100.0** | **84.6** | covers 4 of 5 requirements — `ci/cd` is extracted and Bir does not have it. The 3A score could not express "almost" |
| | Uc, Dort (`laravel`, `php`) | 39.4 | 51.8 | covers 1 of 5, at level. Higher because the conditional terms are full marks — see the caveat above |
| | Iki (`react`) | 2.4 | 0.0 | covered nothing. 2.4 was the taxonomy-weight handout |
| `all_stop_words` | Stopwords Only | 0.0 | 0.0 | unchanged |
| `no_candidates` | — | `{"recommendations": []}` | unchanged | the empty-pool envelope is untouched |

One recording was **added**: `levels_and_expiry`, a structured request
exercising the three fields the engine could not read before — proficiency
level, minimum required level and expiry — plus an alias form and a partial
cover. Its five candidates land at `97.3 / 82.7 / 82.3 / 69.3 / 0.0`, which is
the shape the old engine could not produce: deep beats shallow beats rusted
beats half-covered beats unrelated, all on one scale.

**Saturation, honestly.** Across the four pre-existing recordings, scores
landing exactly on `100.0` went from 2 of 10 scored pairs to **0 of 10** (the
fifth recording is new and has no "before"), and `saturated_rate` on
the synthetic fixture went `0.021 → 0.000`. But the 90–100 histogram bucket
went *up*, `6.2% → 25%`, and that deserves saying plainly rather than hiding
behind the metric that improved: a candidate who covers everything the task
asks for, deeply and currently, now legitimately scores ~95. The difference is
that 95 is a *statement* — you can read the four components that produced it
and recompute it — where `100.0` was a *clamp*, and a clamp is the same number
whether the arithmetic underneath it was 100 or 400.

---

## Evaluation

Faz 3B, and used in anger by 3C. The question this section answers is not
"how does the engine score?" — that is [Scoring](#scoring) — but **"how would
we know if a change made it better?"** Everything below exists so that the
claim "3C improved matching" can be checked rather than believed. Read the
result at [3C against the baselines](#3c-against-the-baselines) with the same
suspicion you would apply to anyone grading their own work.

Read [Data volume](#data-volume--read-this-before-quoting-any-number) before
quoting a single figure from here.

### The pieces

| Where | What |
|---|---|
| `php artisan ai:export-eval-dataset` | Pulls a ground-truth set out of the live database |
| `ai-engine/eval/data/` | Where the export lands. **git-ignored** |
| `ai-engine/eval/fixtures/` | Synthetic, committed, clearly labelled as fake |
| `ai-engine/eval/run_eval.py` | Scores every ranker and prints the comparison |
| `ai-engine/eval/tune_weights.py` | Grid-searches the four scoring weights against the same harness |
| `ai-engine/eval/frozen/scoring_3a.py` | Byte-copy of the 3A engine. The bar 3C must clear |
| `ai-engine/tests/test_behaviour_*.py` | What the engine *ought* to do, and what it currently does not |

```
docker compose exec -T app php artisan ai:export-eval-dataset
docker compose exec -T ai-engine python eval/run_eval.py
```

The export is **deterministic**: same database, byte-identical file. No
generation timestamp is written and every collection is ordered by id, so a
diff between two exports is a diff in the data and nothing else.
`tests/Feature/EvalDatasetExportTest.php` asserts both properties.

The runner imports the engine **directly** (`app.services.scoring`). No HTTP,
no signing, no server — scoring is a pure function of (task, candidates, clock),
and evaluating it through a socket would add latency and a way to fail, and
nothing else. The clock is pinned to the fixture's assignment epoch so that a
run today and a run next month are comparable.

### Why the export is git-ignored

It carries real user names and complete skill profiles straight out of the
database; that is personal data, and a repository is the wrong place for it.
It is also reproducible on demand, and its contents track the data, so
committing it would fill history with diffs that look like code changes and
are not. The synthetic fixtures are committed for the opposite reasons: no
real person appears in them, and the test suite cannot run without them.

### Metrics, and why these

Every record has **exactly one** relevant candidate — the person the task was
actually given to. That single fact rules out most of the ranking-metric
catalogue.

| Metric | What it says | Why it, and not something else |
|---|---|---|
| **hit@3** | Is the real assignee among the top three? | The product question. The UI suggests a handful of people; this is whether the right one is in that handful. |
| **MRR** | How far down the list is the real assignee? | Keeps moving when a change reshuffles the top without crossing the k boundary, which hit@k cannot see. |
| `saturated_rate` | Share of scored pairs landing exactly on `100.0` | A diagnosis, not a grade — see below. |
| `top_tie_rate` | Share of records whose best score is shared | Same. |
| histogram | Score distribution in ten buckets | Shows *where* the engine piles candidates up. |

**Not NDCG.** It needs graded relevance ("user A was a 3/5 fit"), and we have
no such labels and no honest way to produce them. Fed binary relevance it
degenerates into a monotone function of the reciprocal rank — reporting the
same information as MRR while looking more rigorous than the data supports.

**Not precision@k.** With a single positive it is capped at `1/k`, so
precision@3 can never exceed `0.333` and a perfect ranker reads as a failing
one. It measures `k`, not the ranker. (recall@k with one positive *is* hit@k,
which is why it is called hit@k here.)

#### Ties are counted against the ranker

A candidate's rank is `(strictly better) + (tied, including themselves)`: the
**worst** position they could occupy. This matters more than it sounds. The
current engine saturates — a decent match reaches the `100.0` clamp almost at
once — so ties at the top are the normal case, not an edge case. If ties
resolved by input order, a true assignee who happened to be sent first would
count as rank 1, and the metric would be reporting the pool ordering as engine
skill. A ranker that gives everyone `100.0` has ranked nothing, and this rule
scores it accordingly.

#### Saturation was the thing 3C was expected to move

`saturated_rate` and `top_tie_rate` are not quality metrics. They measured the
known defect: the `*1.5*100` boost, plus `+25.0` per direct-hit word, plus
`weight*2` per taxonomy skill, pushed a decent match to the cap almost
immediately, so the top of the range carried no information. **A rewrite that
raises hit@3 while leaving saturation untouched has probably not fixed the
underlying problem** — it has found a way to be lucky inside a broken scale.

3C moved it: `0.021 → 0.000` on the fixture, `2 of 10 → 0 of 10` across the
pre-existing golden recordings. Read that together with the histogram, which moved the other
way (`6.2% → 25%` in the 90–100 bucket) — the full argument is in
[What the rewrite did to the numbers](#what-the-rewrite-did-to-the-numbers).
`saturated_rate` counts pairs landing *exactly* on `100.0`, so it is a
measurement of the clamp specifically, and the clamp is gone. It is not a
measurement of "scores are well spread", and quoting it as one would be
exactly the sleight of hand this section was written to prevent.

### The three baselines

All three are implemented; `run_eval.py` prints them on every run.

1. **`random`** — fixed-seed shuffle. The floor. Anything that cannot beat it
   is not a recommender. It is seeded per `card_id`, not once per run, so
   filtering the dataset cannot silently move the floor. It also guards
   against a flattering pool size: with three candidates, hit@3 is `1.0` for a
   coin flip and means nothing.
2. **`most_senior`** — whoever has the highest summed `proficiency_level`. The
   heuristic a human reaches for first, and it ignores the task text entirely.
   An engine that reads the task and still cannot beat this is not earning its
   complexity.
3. **`frozen_3a`** — the engine as it stands before 3C touches it, vendored as
   a code copy at `eval/frozen/scoring_3a.py`. **This is the bar.** A copy and
   not an import, on purpose: if the harness imported the live scorer for this
   row, 3C's rewrite would move the baseline along with it and the new engine
   would be graded against itself.

`current` is the fourth row and is not a baseline — it is the subject. It is
no longer identical to `frozen_3a`; `test_the_frozen_engine_no_longer_matches_the_live_one`
holds that they have diverged and that the vendored copy stays vendored. If
anyone "helpfully" resynchronises `eval/frozen/scoring_3a.py` with the live
engine, the table starts comparing 3C against itself and every claim in this
document becomes unfalsifiable.

**`current_desc_only` is a fifth row, and it is an honesty control.** It is the
same live engine with `required_skills` withheld, forced to read the
description the way 3A did. `current` is handed proficiency levels, expiry
stamps, complexity and the card's curated requirement list — all fields that
describe the world *before* the assignment, so feeding them to the engine that
can read them is the comparison rather than a thumb on the scale. But the
curated list is the one worth arguing about on a fixture whose author wrote
both the requirements and the assignee, so the gap between the two rows is
printed on every run and nobody has to take it on trust.

### Data leakage — the constraint that governs everything here

`App\Actions\Tasks\JoinTaskAction`: when a user joins a task, the skills that
task's sprint requires are **granted to them automatically**
(`SkillProgressionService::grantStarterSkills`). So a skill on a profile may
be a **consequence** of the assignment rather than a cause of it. The
causality runs backwards.

Measuring a recommender against such a profile is writing the answer on the
exam paper. The metrics come out flattering and mean nothing.

**Mitigation.** `user_skill` now stamps `created_at` (via `withTimestamps()`
on `User::skills()`). The exporter drops every skill acquired *after* the
assignment date, so the snapshot is the profile as it stood when the choice
was made.

#### Constraint 1 — NULL skill timestamps cannot be reconstructed

The stamp was added later and cannot be backfilled. For rows written before
it, `user_skill.created_at` is `NULL` and **leakage on that row is
undecidable**.

#### Constraint 2 — the assignment date, for rows written before it was stamped

Found while building this: `Card::users()` had **no `withTimestamps()`**, so
the application never wrote `card_user.created_at` at all and the column came
back `NULL` for every row the app produced. With no assignment date there is
nothing to compare a skill's acquisition date *to*, so the mitigation above
could not even run, and every record exported from real data was flagged
`leakage: "unknown"` whatever the skill timestamps said.

**That has since been fixed.** `Card::users()`, `User::tasks()` and
`User::cards()` all carry `withTimestamps()` now — verified by attaching
through the real relation inside a rolled-back transaction and reading the row
straight back out of `card_user`: `created_at` and `updated_at` are both
written, and the relation's pivot exposes them on read.

Like the `user_skill` fix before it, it stamps writes only from that point
forward. Rows written earlier stay `NULL` and stay `unknown`, and nothing can
backfill them. The difference is that this is now a property of *old* rows
rather than of every row: assignments made from here on can reach `clean`.

#### The decision: flag, do not drop

Undatable records are **kept and marked**, not silently discarded.

- The exporter writes `leakage: "clean" | "unknown"` per record, plus a
  `leakage_reasons` list (`assignment_date_missing`,
  `skill_created_at_missing`, `badge_created_at_missing`).
- `run_eval.py` **scores only `clean` records by default.** Including the rest
  requires `--include-leakage-unknown`, and every line of that run is stamped
  `CONTAMINATED`.

Dropping them at export time would have been simpler and worse: it deletes the
evidence of *why* the dataset is empty along with the rows. A reader of a
silently-filtered file sees "no data" and reasonably concludes nobody has done
any work yet. A reader of a flagged file sees the real story — that the pivot
tables cannot answer the question. The flag puts the constraint in the
artefact itself, where it cannot be forgotten.

One related judgement call, deliberately *not* treated as leakage: a candidate
whose own `users.created_at` is `NULL` stays in the pool and is noted in
`pool_caveats`. Keeping them can only add distractors, which pushes metrics
**down**. Erring conservative is fine; erring flattering is not.

### Data volume — read this before quoting any number

Re-measured against the live database while Faz 3C was being written:

| Table | Rows (3B) | Rows (3C) |
|---|---|---|
| `users` | 1 | **2** |
| `cards` | 0 | **1** |
| `cards WHERE is_completed = 1` | 0 | **0** |
| `card_user` | 0 | **1** |
| `user_skill` | 0 | **0** |
| `skills` | 0 | **0** |

The only row that matters is the third one, and it is still zero. A completed,
assigned card is what a ground-truth record is made of; without one there is no
dataset, whatever the other counts do.

The export runs and produces a valid, empty dataset. `run_eval.py` refuses it
and exits `1` with a message saying so, rather than printing a table of zeroes
that would read like a measurement.

**There is no real evaluation evidence for this recommender, and this section
does not pretend otherwise.** No amount of harness quality substitutes for
having zero completed assignments to learn from.

### The synthetic fixture, and what it is not

`ai-engine/eval/fixtures/synthetic_ground_truth.json` holds six invented users
and nine invented tasks. It is **hand-written fake data**, labelled
`"source": "synthetic"` inside the file, and `run_eval.py` prints a warning on
every run that reads it.

It exists for two reasons: the harness needs something to be tested against
(`tests/test_behaviour_eval_harness.py`), and 3C needs a fixed target to
develop against before real data exists. It is **not** evidence.

It was **not** touched by Faz 3C. Adjusting a fixture until the new algorithm
looks good is the most comfortable way to fake a result, so the file is exactly
as 3B wrote it, and the numbers below are what it says — not what anyone wanted
it to say.

### 3C against the baselines

`docker compose exec -T ai-engine python eval/run_eval.py --dataset eval/fixtures/synthetic_ground_truth.json`

| ranker | records | hit@3 | MRR | saturated | top-tie |
|---|---|---|---|---|---|
| `random` | 8 | 0.750 | 0.535 | — | 0.000 |
| `most_senior` | 8 | 0.375 | 0.452 | — | 0.000 |
| `frozen_3a` | 8 | **1.000** | **0.854** | 0.021 | 0.000 |
| `current` | 8 | 1.000 | 0.854 | **0.000** | 0.000 |
| `current_desc_only` | 8 | 1.000 | **0.875** | **0.000** | 0.000 |

**3C did not beat `frozen_3a` on hit@3 or MRR. It tied.** That is the result,
and the goal it was set was to exceed the bar, so this is a miss and is
reported as one.

What actually happened, from the per-record ranks:

- Six of the eight records have exactly one candidate holding the required
  skill. Both engines put that person first. `hit@3` is at its ceiling (`1.000`)
  for both and cannot move; **MRR is decided entirely by the remaining two
  records**, where three candidates each hold the one required skill.
- On those two, the fixture sets `min_required_level: 2` for every requirement
  and every holder is at level 2 or above, so `proficiency_fit` is `1.0` for
  all three. No skill in the fixture has an `expires_at`, so `freshness` is
  `1.0` for all three. **Two of the four components are constant across exactly
  the candidates that need separating**, and the ranking falls to `text_sim`,
  which prefers the more focused profile. The true assignee is the broader
  profile in both cases, so both engines rank them second and third.
- This is why the weight grid search finds all 969 lattice points equal (see
  [The weights](#the-weights-and-how-they-were-chosen)). **The tie is
  structural, not a tuning failure.** No weight vector can separate candidates
  whose separating components are identical.

**The one lever that does move it is `required_level`.** `current_desc_only`
withholds `required_skills`, so requirement levels come from the card's
`complexity_level` instead of its flat `min_required_level: 2` floor — and on
this fixture the extracted requirement set is **identical to the curated one in
all 8 records**, so that row isolates the threshold rule and nothing else. With
complexity-derived thresholds, MRR is `0.875` and the bar is cleared.

Reading `required_level` as `max(min_required_level, complexity_level)` — "the
floor is an eligibility gate, the complexity is what the work actually demands"
— is a defensible rule, and it is the rule that would let this section report a
win. **It was not adopted**, for two reasons that outrank the number: the
prescribed rule for this phase is "`min_required_level` when present", and
picking the other rule *after* seeing which one scores better on eight invented
records is the exact failure mode this whole harness exists to prevent. It is
written down here as the first thing to test **against real data**, not as a
change to make because the fixture liked it.

What 3C did move, on this fixture:

- `saturated_rate` `0.021 → 0.000` — the clamp is gone.
- Every defect the behavioural tests named (below) went from red to green.
- `most_senior` and `random` are beaten comfortably by both engines, which is
  the floor check, not an achievement.

Note the `random` row: `0.750` on a six-candidate pool where the expected value
is `0.500`. Eight records is nowhere near enough to pin a rate down, and that
one cell is the clearest demonstration in this document of why **these figures
are directional, not evidential.** They show the harness computes and
separates. They do not show the engine is good — in either direction, including
the tie above.

### Behavioural tests — the stronger guarantee right now

Because the data volume is what it is, `ai-engine/tests/test_behaviour_*.py`
carries more weight than any metric here. They assert what the engine *should*
do in the product's terms, and three of them failed before 3C. Those three were
marked `xfail(strict=True)` so that fixing one would XPASS and turn the suite
red, forcing whoever fixed it to delete the marker — the only reliable way to
stop a stale "known broken" annotation outliving the bug it described.

**All three now pass and the markers are gone.**

| Test | Defect | Before | After |
|---|---|---|---|
| `..._java_task_does_not_credit_a_javascript_only_candidate` | `word in user_skill_string` was a **substring** test, so `"java"` was found inside `"javascript"` | JS-only candidate **27.2** on a Java task, unrelated MySQL candidate **2.2** | both **0.0**; a `java` holder scores **97.1** |
| `..._expired_skill_does_not_rank_level_with_a_fresh_one` | `expires_at` was dropped at the schema-to-scorer boundary | a skill that expired in 2020 scored **identically** to a current one | expired scores strictly lower, and the explanation says `fresh: false` |
| `..._adding_a_task_irrelevant_skill_does_not_raise_the_score` | `weight * 2` was added for **every** taxonomy skill, task-irrelevant included | adding `docker` moved a Kubernetes task's score **2.4 → 5.2** | irrelevant skills move nothing; taxonomy weight no longer enters the score |

Two more passed before and still pass:
`..._two_identical_skill_sets_score_identically` and
`..._candidate_order_does_not_change_any_score`. If ranking ever stops being a
function of the profile, every number in `eval/` stops meaning anything. 3C
added a third of the same kind — `..._score_does_not_depend_on_the_pool` — which
went from *false* to true when the IDF moved to startup.

**Do not make one of these pass by weakening its assertion to match today's
output.** A test that agrees with the bug is worse than no test: it promotes
the defect to a specification and makes the eventual fix look like a
regression.

Golden recordings: 3C re-cut all four and added `levels_and_expiry`, with
`CASE_IDS` in `test_golden_parity.py` updated to match — see
[What the rewrite did to the numbers](#what-the-rewrite-did-to-the-numbers) for
the diff. Two suites were added alongside them:
`tests/test_score_bounds.py` (range and self-consistency properties over a
fixed 400-case sweep) and `tests/test_skill_aliases.py` (what the alias table
recognises, and what it refuses to load).

### What the next phase should do with this

1. **`withTimestamps()` on `Card::users()` — landed; this is no longer item
   one.** `card_user.created_at` is written now, so a real-data record can
   reach `clean`. What is left is historical residue: assignments written
   before the fix stay `NULL`, stay `unknown`, and cannot be backfilled.
2. **Re-export and re-run once real assignments exist.** Every number in this
   section comes from an invented fixture. If the real dataset is still empty,
   or still entirely `unknown`, **say so** and lean on the behavioural tests
   rather than manufacturing numbers.
3. **Test `required_level = max(min_required_level, complexity_level)` against
   real data.** It is the one change the fixture suggests would break the tie
   with `frozen_3a`, and adopting it on the strength of eight invented records
   would be fitting the algorithm to the fixture.
4. **Revisit the conditional terms.** `proficiency_fit` and `freshness` average
   over matched skills, which gives anyone who matches anything a floor of 40.
   Averaging over the required set instead would spread the low end; whether
   that ranks better is an empirical question nobody can answer yet.
5. **Watch `saturated_rate` and the histogram together.** A gain in one with no
   movement in the other is a result to be suspicious of — that was true of 3A
   and it is true of 3C.
