<?php

use App\Exceptions\ProblemDetails;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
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
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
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
    })->create();
