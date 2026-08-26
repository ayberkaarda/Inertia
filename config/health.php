<?php

/*
|--------------------------------------------------------------------------
| Deep health check (GET /health)
|--------------------------------------------------------------------------
|
| Laravel's built-in `/up` answers one question: "is this PHP process able to
| boot the framework and return a response?" That is a LIVENESS probe and it
| is deliberately left alone - the framework uses it itself, and a liveness
| probe that talks to a database is a restart loop waiting to happen.
|
| `/health` answers the different question: "can this instance actually serve
| traffic?" It touches the dependencies, and therefore needs the two things a
| dependency check always needs - a time budget, so one wedged backend cannot
| hold the whole report hostage, and a criticality, so the HTTP status code
| means something specific.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Per-check time budget, in seconds
    |--------------------------------------------------------------------------
    |
    | Budgets are per check and the checks are independent: one that blows its
    | budget is reported as "timeout" and the rest are still reported. Kept
    | small on purpose - a health probe that takes ten seconds to admit a
    | backend is gone has already failed at its job, because the orchestrator
    | polling it has usually given up first.
    |
    | HOW HARD THE ENFORCEMENT IS, honestly: PHP under php-fpm cannot preempt
    | a blocking socket read (no pcntl signals in a worker), so a budget is
    | enforced at the DRIVER level wherever a driver exposes one - the health
    | database connection is opened with PDO::ATTR_TIMEOUT, the ai-engine call
    | sets both a connect and a total timeout on the HTTP client. Where the
    | driver's timeout is its own configuration (Redis: REDIS_TIMEOUT), the
    | budget below is still measured and a check that overran is reported as
    | "timeout" rather than "ok", so the answer is truthful even when the wait
    | itself was not preventable. Set REDIS_TIMEOUT low in production.
    */
    'timeouts' => [
        'database' => (float) env('HEALTH_TIMEOUT_DATABASE', 2),
        'cache' => (float) env('HEALTH_TIMEOUT_CACHE', 2),
        'queue' => (float) env('HEALTH_TIMEOUT_QUEUE', 2),
        'ai_engine' => (float) env('HEALTH_TIMEOUT_AI_ENGINE', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Which failures mean "take this instance out of rotation" (HTTP 503)
    |--------------------------------------------------------------------------
    |
    | CRITICAL — the application cannot serve a logged-in user without it:
    |
    |   database  Every authenticated page load reads from it. Nothing
    |             degrades gracefully around a missing database.
    |
    |   cache     Not "the cache is nice for speed": in this deployment the
    |             SESSION driver is Redis and the cache store is Redis, so a
    |             dead cache backend means nobody can log in or stay logged
    |             in. The check is aimed at the store the application is
    |             actually configured to use, which is why it is a `cache`
    |             check and not a `redis` check - it stays correct when a
    |             deployment uses a different store.
    |
    | NON-CRITICAL — degraded, still 200:
    |
    |   queue     Jobs pile up rather than run; every synchronous request path
    |             still works. Pulling instances out of rotation would not
    |             drain the backlog any faster, it would only reduce the
    |             capacity available to serve users. (When the queue is Redis
    |             backed, a genuine Redis outage is caught by `cache` anyway
    |             and does return 503 - counting it twice would only make the
    |             503 fire for queue-only faults like a misnamed queue.)
    |
    |   ai_engine The recommendation engine. AiEngineClient already treats it
    |             as optional - timeout, retry, circuit breaker, and a UI that
    |             renders without recommendations. Returning 503 because it is
    |             down would let a load balancer drain every healthy web
    |             instance over a degraded FEATURE, converting a feature
    |             outage into a site outage. This is the whole reason "degraded
    |             but serving" exists as a distinct state.
    */
    'critical' => [
        'database' => (bool) env('HEALTH_CRITICAL_DATABASE', true),
        'cache' => (bool) env('HEALTH_CRITICAL_CACHE', true),
        'queue' => (bool) env('HEALTH_CRITICAL_QUEUE', false),
        'ai_engine' => (bool) env('HEALTH_CRITICAL_AI_ENGINE', false),
    ],

];
