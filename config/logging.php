<?php

use App\Logging\AddRequestId;
use App\Logging\JsonFormatter;
use App\Logging\RequestIdProcessor;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

/*
|--------------------------------------------------------------------------
| Log format
|--------------------------------------------------------------------------
|
| Two audiences, one application. A human tailing a file wants aligned,
| readable lines; a log pipeline wants one parseable object per line and
| chokes on multi-line stack traces. LOG_FORMAT picks which of the two the
| DEFAULT stack is built for:
|
|   text -> the "single" channel (storage/logs/laravel.log, readable)
|   json -> the "json" channel   (stderr, one JSON object per line, the same
|                                 shape the ai-engine emits)
|
| The default is derived from the environment rather than hard-coded, because
| the wrong default is silent in both directions: readable logs in production
| are only discovered when someone first tries to query them, and JSON in
| local development is only discovered when someone first tries to read them.
|
| LOG_STACK still wins when it is set explicitly - it names channels directly,
| so it is the more specific instruction. The containers use exactly that to
| run both at once (see docker-compose.yml).
*/
$logFormat = strtolower((string) env('LOG_FORMAT', env('APP_ENV') === 'production' ? 'json' : 'text'));
$defaultStack = $logFormat === 'json' ? 'json' : 'single';

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that is utilized to write
    | messages to your logs. The value provided here should match one of
    | the channels present in the list of "channels" configured below.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Laravel
    | utilizes the Monolog PHP logging library, which includes a variety
    | of powerful log handlers and formatters that you're free to use.
    |
    | Available drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog", "custom", "stack"
    |
    */

    'channels' => [

        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', $defaultStack)),
            'ignore_exceptions' => false,
        ],

        /*
        | Structured output: one JSON object per line on the container's
        | stderr, carrying `request_id` as a top-level field.
        |
        | stderr rather than a file because a container's log IS its stdio -
        | `docker compose logs`, and in a real deployment the platform's log
        | driver, read that stream, so nothing has to be mounted, rotated or
        | shipped. Specifically stderr and not stdout: php-fpm closes the
        | workers' stdout at startup (php bug #73886), which is why the
        | official image's docker.conf routes worker output to fd 2 with
        | `catch_workers_output = yes` and `decorate_workers_output = no` -
        | that pairing is what keeps these lines intact rather than prefixed
        | with "child said into stderr:" and unparseable.
        */
        'json' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => env('LOG_JSON_STREAM', 'php://stderr'),
            ],
            'formatter' => JsonFormatter::class,
            'processors' => [PsrLogMessageProcessor::class, RequestIdProcessor::class],
        ],

        /*
        | The readable channel. `tap` and not `processors`: the "single"
        | driver builds its own handler and never reads a `processors` key, so
        | a tap is the only supported way to reach its Monolog logger. Without
        | it the request id would be a JSON-only feature and the file a
        | developer actually tails would be the one log with no correlation.
        */
        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
            'tap' => [AddRequestId::class],
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
            'tap' => [AddRequestId::class],
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => env('LOG_SLACK_USERNAME', 'Laravel Log'),
            'emoji' => env('LOG_SLACK_EMOJI', ':boom:'),
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class, RequestIdProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

    ],

];
