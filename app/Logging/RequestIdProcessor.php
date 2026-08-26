<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Stamps every record with the correlation id in force.
 *
 * The id is written into `extra` because that is the only slot Monolog gives a
 * processor, and `extra` is where a processor's output belongs by convention -
 * `context` is the caller's namespace and must not be written into from here.
 * JsonFormatter then lifts the key back out to the top level so the JSON line
 * has the same shape the ai-engine emits; formatters that do not (the readable
 * `single` channel) simply render it as part of the trailing extra array,
 * which is still a searchable `request_id` on every line.
 */
final class RequestIdProcessor implements ProcessorInterface
{
    public const KEY = 'request_id';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(extra: [
            ...$record->extra,
            self::KEY => RequestId::currentOrAbsent(),
        ]);
    }
}
