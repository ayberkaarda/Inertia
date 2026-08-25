<?php

use App\Http\Controllers\Api\AiInsightsController;
use App\Http\Controllers\Api\DashboardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sürümlenmiş JSON API (v1)
|--------------------------------------------------------------------------
|
| Bu dosya YALNIZCA gerçek JSON uçlarını taşır. Uygulamanın geri kalanı bir
| Inertia uygulamasıdır: routes/web.php'deki "Api\" ad alanındaki
| controller'ların çoğu Inertia::render ile SAYFA döndürür, JSON değil.
| Sayfa rotalarını /api/v1 altına taşımak anlamsız olurdu, bu yüzden onlar
| web.php'de kaldı.
|
| Bu grup bilinçli olarak "web" middleware yığınına bağlanır
| (bkz. bootstrap/app.php -> withRouting(then: ...)): kimlik doğrulama
| oturum çerezine dayanıyor ve istekler tarayıcıdan aynı origin üzerinden
| axios ile atılıyor. Durumsuz "api" yığını burada oturumu göremezdi.
|
| Ön ek: /api/v1  •  Rota adı ön eki: api.v1.
|
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::post('/ai/recommendations', [AiInsightsController::class, 'store'])
        ->name('ai.recommendations');
});
