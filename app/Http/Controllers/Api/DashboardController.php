<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DashboardStatsResource;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Workspace;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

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
     * @return array<string, mixed>
     */
    private function buildStats(): array
    {
        $user = request()->user();

        $user->loadMissing(['skills', 'badges']);

        // 1. GLOBAL SYNERGY
        $globalSynergy = $this->calculateGlobalSynergy();

        // 2. SKILL MATCH RATE
        $userMatchRate = $this->calculateUserSkillMatchRate($user);

        // 3. SKILL BALANCE
        $totalSystemSkills = Skill::count() ?: 1;
        $userUniqueSkillsCount = DB::table('user_skill')
            ->where('user_id', $user->id)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->distinct('skill_id')
            ->count();

        $balanceScore = round(($userUniqueSkillsCount / $totalSystemSkills) * 10);
        $balanceDisplay = max(1, $balanceScore).'/10';

        // 4. DİNAMİK GRAFİK VERİSİ
        $chartData = $this->getEfficiencyData();

        // 🌟 Sadece AKTİF ve PLANLANMIŞ sprintlerin ID'lerini al (Expired olanlar kalkanı geçemez)
        $activeSprintIds = Sprint::whereIn('status', ['active', 'planned'])->pluck('id')->toArray();

        // 🌟 AKILLI ÖNERİ MOTORU: Kullanıcının Yetenek + Rozetlerine göre aktif görevleri tara
        $smartSuggestion = $this->getSmartSuggestion($user, $activeSprintIds);

        return [
            'skill_match_rate' => (int) $userMatchRate,
            'avg_complexity' => round(Card::avg('complexity_level'), 1) ?: 5.0,
            'bottleneck_alerts' => Card::where('complexity_level', '>=', 8)->where('is_completed', false)->count(),
            'global_synergy' => (int) $globalSynergy,
            'skill_balance' => $balanceDisplay,
            'efficiency_data' => $chartData,

            // 🌟 FİLTRELENDİ: Sadece aktif/planlanmış sprintteki bitmemiş görevleri tabloya bas
            'tasks' => Card::with(['users', 'requiredSkills', 'badges'])
                ->where('is_completed', false)
                ->whereIn('sprint_id', $activeSprintIds)
                ->latest()
                ->take(3)
                ->get(),

            'smart_suggestion' => $smartSuggestion,

            'active_sprints_list' => Sprint::where('status', 'active')->with('tasks.users')->latest()->take(3)->get(),
            'active_sprints' => count($activeSprintIds),
            'dbTalent' => User::all(['id', 'name', 'email', 'avatar']),
            'notifications' => $user->notifications()->latest()->take(10)->get(),

            'search_workspaces' => Workspace::latest()->take(20)->get(['id', 'name', 'slug']),
            'search_tasks' => Card::with('requiredSkills')->latest()->take(50)->get(),
            'search_users' => User::latest()->take(50)->get(['id', 'name', 'email', 'avatar']),
            'search_sprints' => Sprint::latest()->take(20)->get(['id', 'name', 'status']),
        ];
    }

    private function getSmartSuggestion($user, $activeSprintIds)
    {
        $userKeywords = array_merge(
            $user->skills->pluck('name')->map(fn ($s) => strtolower($s))->toArray(),
            $user->badges->pluck('name')->map(fn ($b) => strtolower($b))->toArray()
        );

        $activeCards = Card::with('requiredSkills')
            ->where('is_completed', false)
            ->whereIn('sprint_id', $activeSprintIds)
            ->get();

        if ($activeCards->isEmpty()) {
            return null;
        }

        $bestCard = null;
        $bestMatchRate = 0;

        foreach ($activeCards as $card) {
            $reqSkills = $card->requiredSkills->pluck('name')->map(fn ($s) => strtolower($s))->toArray();

            if (empty($reqSkills)) {
                $matchRate = 50;
            } else {
                $intersect = array_intersect($userKeywords, $reqSkills);
                $matchRate = (count($intersect) / count($reqSkills)) * 100;
            }

            if ($matchRate >= $bestMatchRate) {
                $bestMatchRate = $matchRate;
                $bestCard = $card;
            }
        }

        if ($bestMatchRate == 0 && count($userKeywords) > 0) {
            return null;
        }

        return [
            'card' => $bestCard,
            'match_rate' => round($bestMatchRate),
        ];
    }

    private function getEfficiencyData()
    {
        // Taşınabilirlik: MySQL'de MONTH(), SQLite'ta (test veritabanı)
        // strftime() var. Aynı sorgunun her iki sürücüde de çalışması için
        // ay ifadesi sürücüye göre seçiliyor; MySQL yolu değişmiyor.
        $monthExpression = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%m', created_at) AS INTEGER)"
            : 'MONTH(created_at)';

        $data = Card::select(
            DB::raw($monthExpression.' as month_num'),
            DB::raw('SUM(complexity_level * 5) as estimated'),
            DB::raw('SUM(CASE WHEN is_completed = 1 THEN complexity_level * 4.8 ELSE 0 END) as actual')
        )
            ->whereYear('created_at', date('Y'))
            ->groupBy('month_num')
            ->orderBy('month_num')
            ->get();

        if ($data->isEmpty()) {
            return [['month' => Carbon::now()->format('M'), 'estimated' => 0, 'actual' => 0]];
        }

        return $data->map(function ($item) {
            return [
                'month' => Carbon::create()->month($item->month_num)->format('M'),
                'estimated' => (int) $item->estimated,
                'actual' => (int) $item->actual,
            ];
        })->values()->toArray();
    }

    private function calculateGlobalSynergy()
    {
        $assignedCards = Card::has('users')->with('requiredSkills', 'users')->get();
        if ($assignedCards->isEmpty()) {
            return 85;
        }

        $totalRate = 0;
        $totalAssignments = 0;

        foreach ($assignedCards as $card) {
            $requiredIds = $card->requiredSkills->pluck('id')->toArray();
            if (empty($requiredIds)) {
                continue;
            }

            foreach ($card->users as $u) {
                $userSkillIds = DB::table('user_skill')
                    ->where('user_id', $u->id)
                    ->where(function ($q) {
                        $q->whereNull('expires_at')
                            ->orWhere('expires_at', '>', now());
                    })
                    ->pluck('skill_id')->toArray();

                $matches = array_intersect($userSkillIds, $requiredIds);
                $totalRate += (count($matches) / count($requiredIds)) * 100;
                $totalAssignments++;
            }
        }

        return $totalAssignments > 0 ? round($totalRate / $totalAssignments) : 85;
    }

    private function calculateUserSkillMatchRate($user)
    {
        $userSkillIds = DB::table('user_skill')
            ->where('user_id', $user->id)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->pluck('skill_id')->toArray();

        if (empty($userSkillIds)) {
            return 15;
        }

        $requiredSkillIds = DB::table('card_skill')->distinct()->pluck('skill_id')->toArray();
        if (empty($requiredSkillIds)) {
            return 95;
        }

        $matches = array_intersect($userSkillIds, $requiredSkillIds);
        $rate = (count($matches) / count($requiredSkillIds)) * 100;

        return min(100, round($rate));
    }
}
