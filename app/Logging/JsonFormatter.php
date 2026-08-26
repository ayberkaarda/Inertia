<?php

namespace App\Logging;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;

/**
 * One JSON object per line, deliberately the SAME shape the ai-engine's
 * app/core/logging.py JsonFormatter emits:
 *
 *   {"timestamp","level","logger","request_id","message", ...}
 *
 * The two services are read together - a single correlation id spans both - so
 * a log pipeline should be able to apply one parser and one set of field
 * mappings to the whole stack. Divergent key names ("time" vs "timestamp",
 * "severity" vs "level") is the cost paid later, at query time, forever.
 *
 * Where the two intentionally differ: the ai-engine flattens `extra=` keys to
 * the top level, this formatter nests Laravel's `context` under "context" and
 * anything a processor added under "extra". Laravel context is caller supplied
 * and routinely contains keys like "message", "level" or "exception"; hoisting
 * it would let a single Log::info() call overwrite the record's own envelope.
 * Nesting makes that structurally impossible.
 */
final class JsonFormatter extends NormalizerFormatter
{
    public function __construct()
    {
        // ISO-8601 with microseconds and an explicit offset - sortable, and
        // unambiguous when containers in different zones ship to one place.
        parent::__construct('Y-m-d\TH:i:s.uP');
    }

    /**
     * @return string
     */
    public function format(LogRecord $record)
    {
        /** @var array<string, mixed> $normalized */
        $normalized = $this->normalizeRecord($record);

        /** @var array<string, mixed> $extra */
        $extra = is_array($normalized['extra'] ?? null) ? $normalized['extra'] : [];

        // RequestIdProcessor put it in `extra`; it belongs at the top level.
        $requestId = $extra[RequestIdProcessor::KEY] ?? null;
        unset($extra[RequestIdProcessor::KEY]);

        /** @var array<string, mixed> $context */
        $context = is_array($normalized['context'] ?? null) ? $normalized['context'] : [];

        $payload = [
            'timestamp' => $normalized['datetime'] ?? null,
            'level' => $normalized['level_name'] ?? null,
            'logger' => $normalized['channel'] ?? null,
            // Always present, even with no processor attached, so consumers
            // never have to special-case a missing key.
            'request_id' => is_string($requestId) ? $requestId : RequestId::ABSENT,
            'message' => $normalized['message'] ?? '',
        ];

        if ($context !== []) {
            $payload['context'] = $context;
        }

        if ($extra !== []) {
            $payload['extra'] = $extra;
        }

        // true = never let an unencodable value silently kill the log line;
        // Monolog substitutes a diagnostic instead of throwing inside a
        // handler, where the throw would surface as a mystery 500.
        return $this->toJson($payload, true)."\n";
    }

    /**
     * @param  array<mixed>  $records
     * @return string
     */
    public function formatBatch(array $records)
    {
        $out = '';

        foreach ($records as $record) {
            if ($record instanceof LogRecord) {
                $out .= $this->format($record);
            }
        }

        return $out;
    }
}
