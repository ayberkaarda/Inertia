<?php

namespace App\Http\Controllers;

use App\Logging\RequestId;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PDO;
use Throwable;

/**
 * Deep health check: GET /health.
 *
 * Route registration, and why it carries no middleware, is documented in
 * bootstrap/app.php. Criticality and time budgets are in config/health.php.
 *
 * ------------------------------------------------------------------------
 * AUTHENTICATION: none. The body is redacted instead.
 * ------------------------------------------------------------------------
 * The objection to an open health endpoint is real - health output leaks
 * internals: versions, hostnames, driver names, exception text naming tables
 * and users. But the answer to it cannot be "require a session", because the
 * callers that matter have no session and never will: a container HEALTHCHECK,
 * a Kubernetes readiness probe, a load balancer, an uptime monitor. An
 * endpoint they cannot use is not a health endpoint. Bolting on a shared
 * token instead only moves the problem - it is one more secret to provision,
 * rotate and leak, and it is the first thing omitted when a probe is
 * configured in a hurry, at which point the endpoint reports "unhealthy" for
 * entirely the wrong reason.
 *
 * So the leak is closed at the source rather than behind a gate: this
 * response contains no versions, no hostnames, no connection strings, no
 * driver names and no exception text. Per check it says only which dependency
 * it is, whether it is up, whether it is critical, and how long it took. The
 * full diagnosis - exception class, message, the driver in use - is written to
 * the structured log under this request's correlation id, where an operator
 * who is already inside the system can read it and an internet scanner
 * cannot.
 *
 * What remains disclosed is "component X is down", which is the irreducible
 * purpose of the endpoint and no more than the difference between a 200 and a
 * 503 already tells anyone who can send two requests.
 */
class HealthController extends Controller
{
    private const OK = 'ok';

    private const DOWN = 'down';

    private const TIMEOUT = 'timeout';

    public function __invoke(): JsonResponse
    {
        /** @var array<string, array{status: string, critical: bool, duration_ms: float}> $checks */
        $checks = [];

        /** @var array<string, string> $failures */
        $failures = [];

        foreach ($this->probes() as $name => $probe) {
            [$status, $detail, $durationMs] = $this->run($name, $probe);

            $checks[$name] = [
                'status' => $status,
                'critical' => $this->isCritical($name),
                'duration_ms' => $durationMs,
            ];

            if ($detail !== null) {
                $failures[$name] = $detail;
            }
        }

        $criticalDown = false;
        $anyDown = false;

        foreach ($checks as $check) {
            if ($check['status'] === self::OK) {
                continue;
            }

            $anyDown = true;

            if ($check['critical']) {
                $criticalDown = true;
            }
        }

        $status = $criticalDown ? 'down' : ($anyDown ? 'degraded' : self::OK);

        $this->report($status, $checks, $failures);

        return response()
            ->json([
                'status' => $status,
                // Echoed so an operator reading a failed probe can jump
                // straight to the log lines carrying the detail this body
                // deliberately omits.
                'request_id' => RequestId::currentOrAbsent(),
                'checks' => $checks,
            ], $criticalDown ? 503 : 200)
            // A cached health response is a lie with a timestamp on it.
            ->header('Cache-Control', 'no-store, max-age=0');
    }

    /**
     * @return array<string, callable(float): (string|null)>
     */
    private function probes(): array
    {
        return [
            'database' => fn (float $timeout): ?string => $this->checkDatabase($timeout),
            'cache' => fn (float $timeout): ?string => $this->checkCache($timeout),
            'queue' => fn (float $timeout): ?string => $this->checkQueue($timeout),
            'ai_engine' => fn (float $timeout): ?string => $this->checkAiEngine($timeout),
        ];
    }

    /**
     * Run one probe in isolation.
     *
     * Every probe is wrapped: a dependency that is down must not stop the
     * others from being reported, which is the entire point of a multi-check
     * endpoint. A probe returns null on success, or a detail string describing
     * the failure - and that string goes to the log, never to the response.
     *
     * @param  callable(float): (string|null)  $probe
     * @return array{0: string, 1: string|null, 2: float}
     */
    private function run(string $name, callable $probe): array
    {
        $timeout = (float) config("health.timeouts.{$name}", 2);
        $startedAt = microtime(true);

        try {
            $detail = $probe($timeout);
        } catch (Throwable $e) {
            $elapsed = $this->elapsedMs($startedAt);

            return [
                // A probe that threw after blowing its budget almost always
                // threw BECAUSE of the budget (connect timeout, read timeout).
                // Reporting that as "timeout" rather than a flat "down" is the
                // difference between "the backend is gone" and "the backend is
                // there but too slow to use" - different incidents, different
                // responses.
                $elapsed >= $timeout * 1000 ? self::TIMEOUT : self::DOWN,
                $this->describe($e),
                $elapsed,
            ];
        }

        $elapsed = $this->elapsedMs($startedAt);

        if ($detail !== null) {
            return [self::DOWN, $detail, $elapsed];
        }

        // Succeeded, but too late to be useful. Reported as a timeout instead
        // of silently as "ok"; see config/health.php on how hard a budget can
        // actually be enforced under php-fpm.
        if ($elapsed >= $timeout * 1000) {
            return [self::TIMEOUT, sprintf('exceeded %.0fms budget (%.1fms)', $timeout * 1000, $elapsed), $elapsed];
        }

        return [self::OK, null, $elapsed];
    }

    /**
     * A dedicated, short-lived connection rather than the application's.
     *
     * The application connection may already be open and apparently healthy
     * inside this worker while the server behind it has gone; and when it is
     * NOT open, the connect attempt inherits whatever (usually unbounded)
     * timeout the app config carries, which is exactly the hang this endpoint
     * must not have. A throwaway connection with PDO::ATTR_TIMEOUT set is the
     * only way to put a real ceiling on that wait. The cost is one extra
     * handshake per probe - the right thing to spend to keep the report
     * bounded and honest.
     */
    private function checkDatabase(float $timeout): ?string
    {
        $default = (string) config('database.default');

        /** @var array<string, mixed> $connection */
        $connection = (array) config("database.connections.{$default}", []);

        if ($connection === []) {
            return "no database connection is configured for [{$default}]";
        }

        /** @var array<int|string, mixed> $options */
        $options = (array) ($connection['options'] ?? []);
        $options[PDO::ATTR_TIMEOUT] = max(1, (int) ceil($timeout));
        $connection['options'] = $options;

        config(['database.connections.health' => $connection]);

        try {
            DB::connection('health')->select('select 1');
        } finally {
            // Never leave the throwaway connection (or its config entry)
            // behind: it would otherwise accumulate one idle server connection
            // per probe for the lifetime of the worker.
            DB::purge('health');
            config(['database.connections.health' => null]);
        }

        return null;
    }

    /**
     * Write-read-forget against the store the application is CONFIGURED to
     * use, not against Redis by name. A "redis" check would be wrong the day a
     * deployment moves the cache elsewhere, and it would also report green
     * while the store the app actually reads is broken.
     */
    private function checkCache(float $timeout): ?string
    {
        $key = 'health:probe:'.Str::random(12);
        $expected = (string) Str::uuid();

        Cache::put($key, $expected, 10);
        $actual = Cache::get($key);
        Cache::forget($key);

        if ($actual !== $expected) {
            // A silently discarding cache (misconfigured store, evicting under
            // memory pressure, wrong prefix) answers every write with success
            // and every read with null. Only a roundtrip catches that.
            return 'cache roundtrip returned a different value than was written';
        }

        return null;
    }

    /**
     * size(), not push(): the probe must not enqueue work. Asking for the
     * depth of the default queue still needs a live connection and a
     * successful command, so it proves the same thing without leaving a job
     * behind on every poll.
     */
    private function checkQueue(float $timeout): ?string
    {
        $name = (string) config('queue.default');

        if (config("queue.connections.{$name}") === null) {
            // Not a hypothetical: QUEUE_CONNECTION is overridden per service
            // (docker-compose.yml) and a value with no matching entry makes
            // every dispatch throw at runtime while everything else looks fine.
            return "no queue connection is configured for [{$name}]";
        }

        Queue::connection()->size();

        return null;
    }

    /**
     * The engine's own /healthz, which is UNSIGNED by contract: it is listed
     * in ai-engine's UNSIGNED_PATHS precisely so that "the process is up but
     * misconfigured" can be told apart from "the process is down" - a signed
     * probe returns 401 in both cases and can never make that distinction. So
     * this call deliberately sends no HMAC headers.
     *
     * It does send X-Request-Id: the engine adopts it, echoes it back and
     * stamps its own log lines with it, so one id spans both services.
     */
    private function checkAiEngine(float $timeout): ?string
    {
        $url = rtrim((string) config('services.ai_engine.url'), '/').'/healthz';

        $response = Http::connectTimeout($timeout)
            ->timeout($timeout)
            ->withHeaders([
                'Accept' => 'application/json',
                RequestId::HEADER => RequestId::get(),
            ])
            ->get($url);

        if (! $response->successful()) {
            return 'ai-engine /healthz returned HTTP '.$response->status();
        }

        // The engine answers 200 with signing_secret_configured=false when the
        // shared secret is missing: the process is alive but every signed call
        // it serves is returning 401. Reporting that as healthy would hide a
        // total outage of the feature behind a green check.
        if ($response->json('signing_secret_configured') === false) {
            return 'ai-engine is up but reports no signing secret configured';
        }

        return null;
    }

    private function isCritical(string $name): bool
    {
        return (bool) config("health.critical.{$name}", false);
    }

    private function elapsedMs(float $startedAt): float
    {
        return round((microtime(true) - $startedAt) * 1000, 2);
    }

    /**
     * Exception class plus message, for the LOG only. Never returned to the
     * caller: driver exception messages routinely quote hostnames, usernames,
     * table names and SQL.
     */
    private function describe(Throwable $e): string
    {
        return $e::class.': '.$e->getMessage();
    }

    /**
     * @param  array<string, array{status: string, critical: bool, duration_ms: float}>  $checks
     * @param  array<string, string>  $failures
     */
    private function report(string $status, array $checks, array $failures): void
    {
        $context = ['health_status' => $status, 'checks' => $checks];

        if ($failures !== []) {
            $context['failures'] = $failures;
        }

        // Levels chosen so the endpoint is quiet when it is boring. A
        // readiness probe is polled every few seconds forever; logging each
        // healthy poll at info would bury every other line in the system.
        match ($status) {
            'down' => Log::error('Health check reports a critical dependency down.', $context),
            'degraded' => Log::warning('Health check reports a degraded dependency.', $context),
            default => Log::debug('Health check passed.', $context),
        };
    }
}
