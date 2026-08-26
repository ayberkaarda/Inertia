<?php

namespace App\Logging;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * The correlation id that ties one logical operation together across
 * processes: an inbound HTTP request, every Laravel log line it produces, the
 * queued jobs it dispatches, and the FastAPI ai-engine call it makes.
 *
 * WHERE THE VALUE LIVES: Laravel's Context repository, as HIDDEN data.
 *
 *   - Hidden (not plain) context because Context's own log processor copies
 *     *visible* context into every record's `extra`. Storing it visibly would
 *     put `request_id` inside `extra` on every line while RequestIdProcessor
 *     also lifts it to the top level - the same value twice, in two places,
 *     with nothing deciding which one a log consumer should trust.
 *
 *   - Context (not a plain static, not the container) because Context is the
 *     one store Laravel already serialises into the queue payload and
 *     rehydrates in the worker (Illuminate\Log\Context\ContextServiceProvider
 *     registers `Queue::createPayloadUsing` + a `JobProcessing` listener).
 *     Hidden data is dehydrated and hydrated alongside visible data, so a job
 *     dispatched by a web request runs under the id of that request without a
 *     single line of propagation code of our own. Getting this for free is the
 *     entire reason for the storage choice.
 *
 * A job that was NOT dispatched from a request (scheduler, artisan) has no id
 * to inherit; bootstrap/app.php mints one per job from the job uuid so those
 * lines are still correlatable. Console commands that never touch a job log
 * with `-` - the same "no correlation scope" marker the ai-engine uses for its
 * startup lines - so the field is present on every line in both services and
 * consumers never special-case a missing key.
 */
final class RequestId
{
    /**
     * Wire header. Matches ai-engine's REQUEST_ID_HEADER (comparison there is
     * case-insensitive, as it is here).
     */
    public const HEADER = 'X-Request-Id';

    /** Emitted when no correlation scope is bound. Same marker ai-engine uses. */
    public const ABSENT = '-';

    private const KEY = 'request_id';

    /**
     * Deliberately BELOW ai-engine's 200 character ceiling: anything Laravel
     * accepts and forwards is guaranteed to survive the engine's own
     * validation, so the id in the two log streams can never diverge because
     * one side silently rejected what the other accepted.
     */
    private const MAX_LENGTH = 128;

    /**
     * Bind the caller's id if it is usable, otherwise mint one. Returns the id
     * that was actually bound - which is what the response header must echo.
     */
    public static function adopt(?string $inbound): string
    {
        return self::set(self::sanitize($inbound) ?? self::mint());
    }

    public static function set(string $id): string
    {
        Context::addHidden(self::KEY, $id);

        return $id;
    }

    /**
     * The bound id, or null. Reading NEVER mints: a log line must describe the
     * scope it was written in, not create one as a side effect of formatting.
     */
    public static function current(): ?string
    {
        $value = Context::getHidden(self::KEY);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** The bound id, or the "no scope" marker. For log formatting. */
    public static function currentOrAbsent(): string
    {
        return self::current() ?? self::ABSENT;
    }

    /**
     * The bound id, minting and binding one if there is none.
     *
     * This is the accessor for code that is about to PROPAGATE the id
     * outwards (an outgoing HTTP call): such a call has to carry something,
     * and whatever it carries must also be what this process logs - so the
     * minted value is stored, not just returned.
     */
    public static function get(): string
    {
        return self::current() ?? self::set(self::mint());
    }

    /**
     * Bind $id only if nothing is bound yet, and report the id in force.
     * Used by the queue hook: a job that inherited an id from the dispatching
     * request must keep it, a job that inherited nothing gets its own.
     */
    public static function adoptIfAbsent(?string $candidate): string
    {
        $current = self::current();

        if ($current !== null) {
            return $current;
        }

        return self::set(self::sanitize($candidate) ?? self::mint());
    }

    public static function forget(): void
    {
        Context::forgetHidden(self::KEY);
    }

    /**
     * Accept an inbound header value or reject it outright.
     *
     * The value is attacker controlled and ends up in a log stream, so it is
     * validated rather than repaired: printable ASCII only (no newline can be
     * injected to forge a second log record, no control byte can corrupt the
     * JSON line), non-empty, and within the length ceiling.
     *
     * REJECTED, NOT TRUNCATED. Truncating an over-long id would produce a
     * value the caller never used and cannot search for, while still looking
     * like successful correlation. Minting a fresh id makes the break visible
     * in the response header instead of hiding it.
     */
    public static function sanitize(?string $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $candidate = trim($raw);

        if ($candidate === '' || strlen($candidate) > self::MAX_LENGTH) {
            return null;
        }

        // Printable ASCII, matching ai-engine's `32 <= ord(c) < 127` rule.
        if (preg_match('/^[\x20-\x7E]+$/', $candidate) !== 1) {
            return null;
        }

        return $candidate;
    }

    private static function mint(): string
    {
        return (string) Str::uuid();
    }
}
