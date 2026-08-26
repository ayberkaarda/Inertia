<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DashboardStatsResource;
use App\Models\User;
use App\Services\Dashboard\DashboardCache;
use App\Services\Dashboard\DashboardStatsService;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    /**
     * Eski (sürümsüz) uçlar için gönderilen kullanımdan kaldırma başlıkları.
     *
     * @var array<string, string>
     */
    private const DEPRECATION_HEADERS = [
        'Deprecation' => 'true',
        'Link' => '</api/v1/dashboard>; rel="successor-version"',
    ];

    public function __construct(
        private readonly DashboardStatsService $stats,
        private readonly DashboardCache $cache,
    ) {}

    /**
     * GET /api/v1/dashboard — sürümlenmiş, Resource zarflı gerçek JSON API.
     */
    public function index(): DashboardStatsResource
    {
        return new DashboardStatsResource($this->buildStats());
    }

    /**
     * GET /dashboard-stats ve GET /api/dashboard — KULLANIMDAN KALDIRILDI.
     *
     * Yalnızca geriye dönük uyumluluk için duruyor: tarayıcıda açık kalmış
     * sekmeler ve önbellekteki eski JS paketleri hâlâ bu yolları çağırıyor.
     * Zarfsız (düz) eski gövde bilinçli olarak korunuyor; yeni sözleşme
     * /api/v1/dashboard üzerinde yaşıyor.
     */
    public function legacyIndex(): JsonResponse
    {
        return response()->json($this->buildStats())
            ->withHeaders(self::DEPRECATION_HEADERS);
    }

    /**
     * Hesap DashboardStatsService'te, önbellek DashboardCache'te.
     *
     * Önbellek anahtarı KULLANICIYA ÖZEL: gövdedeki smart_suggestion,
     * skill_match_rate, skill_balance ve notifications alanları isteği atan
     * kullanıcıya göre değişiyor. (Gerekçenin tamamı DashboardCache'te.)
     *
     * Aynı sayfada bu uç iki kez çağrılıyor (SidebarHeaderLayout.jsx ve
     * Dashboard.jsx); ikinci çağrı artık hesabı tekrarlamıyor.
     *
     * @return array<string, mixed>
     */
    private function buildStats(): array
    {
        /** @var User $user */
        $user = request()->user();

        return $this->cache->remember(
            $user->id,
            fn (): array => $this->stats->build($user),
        );
    }
}
