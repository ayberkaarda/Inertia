<?php

use App\Exceptions\ProblemDetails;
use App\Http\Controllers\HealthController;
use App\Logging\RequestId;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            // Sürümlenmiş JSON API'si bilinçli olarak varsayılan "api"
            // yığınına DEĞİL, "web" yığınına bağlanıyor. Bu uygulama bir SPA
            // değil; kimlik doğrulama oturum çerezine dayanıyor ve bu uçlar
            // tarayıcıdan aynı origin üzerinden axios ile çağrılıyor.
            // Durumsuz "api" yığını oturumu göremez, dolayısıyla auth
            // middleware'i her isteği reddederdi.
            Route::middleware('web')
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api.php'));

            // DEEP HEALTH CHECK — declared here, and NOT in routes/web.php,
            // because it must not carry the `web` middleware group.
            //
            // `web` starts a session, and this deployment's session driver is
            // Redis. A health endpoint that opens a Redis-backed session in
            // order to report on Redis is not a health endpoint: the moment
            // Redis dies it stops answering at all and the operator learns
            // "500" instead of "redis is down". The same argument rules out a
            // `throttle:` middleware here - the rate limiter is backed by the
            // cache store this route exists to inspect, so rate limiting it
            // would couple availability of the diagnosis to the health of the
            // thing being diagnosed. The endpoint stays cheap instead: every
            // probe is time-boxed (config/health.php) and the response body
            // is deliberately free of anything worth scraping.
            //
            // Laravel's own `/up` (health: above) is untouched: the framework
            // uses it itself and it must stay trivial and dependency-free.
            Route::get('/health', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // FIRST in the global stack, so that every request - web, API, /up,
        // /health - has a correlation id before any other middleware can log
        // or fail. See App\Http\Middleware\AssignRequestId.
        $middleware->prepend(\App\Http\Middleware\AssignRequestId::class);

        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\ObserverMiddleware::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // RFC 7807 (application/problem+json) — YALNIZCA gerçek JSON API
        // istekleri için.
        //
        // Bu koşul kritik: Inertia istekleri kendi hata protokolünü bekler
        // (doğrulama hatasında 302 + session errors, sürüm uyuşmazlığında
        // 409 vb.). Bu istekleri problem+json'a çevirmek arayüzdeki tüm
        // hata gösterimini kırardı. Bu yüzden dönüşüm ProblemDetails
        // içindeki iki koşula bağlı: yol /api/v1/* olacak VE istek
        // X-Inertia başlığı taşımayacak. Diğer her şey (web sayfaları,
        // Inertia ziyaretleri ve kullanımdan kaldırılmış sürümsüz uçlar)
        // Laravel'in varsayılan davranışında bırakılır.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! ProblemDetails::appliesTo($request)) {
                return null;
            }

            return ProblemDetails::fromThrowable($e, $request);
        });
    })
    ->booted(function (Application $app): void {
        // QUEUED JOBS — the other half of the correlation story.
        //
        // A job has no HTTP request, so there is no header to adopt. It does
        // not need one: Laravel serialises the Context repository (hidden
        // entries included) into the job payload at dispatch and rehydrates it
        // in the worker, so a job dispatched by a web request already runs
        // under that request's id and its log lines join the same trace. That
        // is why RequestId stores the value in Context and nowhere else.
        //
        // What is left is the job dispatched with no correlation scope at all
        // - from the scheduler, from an artisan command, or retried after a
        // restart. Those would log `-` forever and be impossible to group. So
        // when nothing was inherited, the job's own uuid becomes the id: it is
        // already unique, already stable across the job's attempts, and it is
        // the exact value written to the `failed_jobs` table, which makes a
        // failure row and its log lines mutually searchable.
        //
        // Registered here rather than in AppServiceProvider because this
        // listener must run AFTER the framework's own JobProcessing listener
        // (which hydrates the payload's context, and would otherwise wipe an
        // id we set first). `booted` guarantees that ordering.
        $app['events']->listen(function (JobProcessing $event): void {
            RequestId::adoptIfAbsent($event->job->uuid());
        });
    })->create();
