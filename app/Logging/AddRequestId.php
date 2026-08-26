<?php

namespace App\Logging;

use Illuminate\Log\Logger as IlluminateLogger;
use Monolog\Logger as MonologLogger;

/**
 * Channel tap that pushes RequestIdProcessor onto a channel's Monolog logger.
 *
 * Needed because the `processors` channel option is only honoured by the
 * `monolog` driver. The `single` / `daily` drivers build their handler
 * themselves and have no such option, so a tap is the only supported way to
 * reach their logger - which is exactly why the readable local channel gets a
 * request id at all instead of it being a JSON-only luxury.
 */
final class AddRequestId
{
    public function __invoke(IlluminateLogger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof MonologLogger) {
            $monolog->pushProcessor(new RequestIdProcessor);
        }
    }
}
