# Matching service contract

The AI engine (`ai-engine/`, FastAPI, reachable inside the compose network as
`http://ai-engine:5000`) ranks candidates against a task description. Its only
client is the Laravel backend, server to server.

This document is the **contract**: what goes on the wire, how a request is
authenticated, and what comes back. It deliberately does **not** document the
score formula — see [Scoring](#scoring) at the bottom.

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

| Field | Type | Required | Used by the engine today |
|---|---|---|---|
| `task.description` / `task_description` | string, ≤ 20000 chars | one of the two | **yes** |
| `task.complexity_level` | int \| null | no | no — accepted and logged |
| `task.required_skills[].skill_id` | int \| null | no | no — accepted and logged |
| `task.required_skills[].name` | string | yes if the entry exists | no — accepted and logged |
| `task.required_skills[].min_required_level` | int \| null | no | no — accepted and logged |
| `users[].id` | int | yes | yes |
| `users[].name` | string | yes | yes |
| `users[].skills[].id` | int \| null | no | no — accepted and logged |
| `users[].skills[].name` | string | yes | **yes** |
| `users[].skills[].proficiency_level` | int \| null | no | no — accepted and logged |
| `users[].skills[].expires_at` | ISO-8601 datetime \| null | no | no — accepted and logged |
| `users[].skills[].tasks_completed` | int \| null | no | no — accepted and logged |
| `users[].badges[].name` | string | yes if the entry exists | **yes** — merged into the skill text |
| `users[].badges[].expires_at` | ISO-8601 datetime \| null | no | no — accepted and logged |
| `max_candidates` | int, 1–1000 \| null | no | no — the engine returns every candidate |

> **"Accepted and logged" means exactly that.** The fields are validated, written
> to the structured log, and then dropped before scoring. Sending them changes
> nothing about the result today. Consuming them is Faz 3C work, gated behind
> the measurement harness of Faz 3B — see [Scoring](#scoring).

Badge names are appended to the candidate's skill text. That preserves the old
behavior, where Laravel merged skills and badges into one `skills` array before
posting. There is no de-duplication: a name that appears as both a skill and a
badge counts twice, exactly as it did before.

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
  "task": "React ve JavaScript ile frontend gelistirme",
  "engine": "Advanced NLP TF-IDF + Direct Hit Booster",
  "recommendations": [
    {
      "user_id": 1,
      "name": "Ada",
      "match_score": 100.0,
      "matched_skills": ["react", "javascript"]
    }
  ]
}
```

- `match_score` is a float in `[0, 100]`, rounded to one decimal.
- `recommendations` is sorted by `match_score`, descending. The sort is stable,
  so tied candidates keep the order they were sent in.
- `matched_skills` echoes the candidate's skill names **verbatim** — same order,
  same casing as the request (badge names appended). It is not a list of the
  skills that matched, despite the name; it is the full input list.
- **`task` and `engine` are omitted entirely when `users` is empty.** That
  branch returns `{"recommendations": []}` and nothing else. This asymmetry is
  long-standing behavior that clients already depend on; treat both keys as
  optional.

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
  "engine": "Advanced NLP TF-IDF + Direct Hit Booster",
  "engine_version": "3a.0",
  "uptime_seconds": 1234.567,
  "taxonomy": {
    "loaded": true,
    "rows": 11,
    "path": "/app/extended_skill_task_assignment.csv"
  },
  "signing_secret_configured": false
}
```

`signing_secret_configured: false` means every signed route is returning `401`
and the deployment needs `AI_ENGINE_SECRET`.

---

## Configuration

| Variable | Default | Meaning |
|---|---|---|
| `AI_ENGINE_SECRET` | *(none)* | Shared HMAC secret. Empty ⇒ all signed routes `401`. |
| `PORT` | `5000` | |
| `TAXONOMY_PATH` | `ai-engine/extended_skill_task_assignment.csv` | Skill taxonomy CSV (`skill_name,category,weight`) |
| `LOG_LEVEL` | `INFO` | |
| `SIGNATURE_TOLERANCE_SECONDS` | `300` | Clock skew allowance, both directions |

The service **refuses to start** when the taxonomy CSV is missing, unparseable,
or lacking a required column. It does not generate sample data to fill the gap —
serving invented scores while reporting healthy is worse than not starting.

## Observability

Logs are one JSON object per line, and every line carries `request_id`. The id
comes from the request's `X-Request-Id` when the caller sends a sane one
(printable ASCII, ≤ 200 chars) and is generated otherwise; either way it is
returned in the response's `X-Request-Id` header, including on a `401`.

---

## Scoring

**Not documented here yet — to be filled in during Faz 3C.**

The score formula, its constants, and their justification belong with the phase
that is allowed to change them. Faz 3A moved the existing engine into
`ai-engine/app/services/scoring.py` without altering a single arithmetic step;
`ai-engine/tests/golden/` holds byte-exact recordings of its responses from
before that move, and `tests/test_golden_parity.py` replays them.

Documenting the current formula now would read as an endorsement of it. It is
known to be coarse — a decent match saturates at the `100.0` cap almost
immediately, so the top of the range carries no information. Faz 3B builds the
measurement harness; Faz 3C changes the formula and writes this section.

What is safe to rely on until then: the response shape above, the `[0, 100]`
range, the descending stable sort, and nothing else about the numbers.
