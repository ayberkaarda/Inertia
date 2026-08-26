<?php

namespace App\Services\Dashboard;

use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard istatistiklerinin HESAPLANMASI.
 *
 * Daha önce Api\DashboardController'ın private metotlarıydı; denetimde
 * "~15 ayrı sorgu + User::all() + Card::take(50)" olarak ölçülen pahalı
 * blok budur. Buraya taşınmasının iki nedeni var:
 *
 *  1. Controller inceldi: artık sadece "kimin için" sorusunu cevaplayıp
 *     sonucu Resource'a veriyor.
 *  2. Hesap, HTTP katmanından bağımsız olarak önbelleğe alınabilir hâle
 *     geldi (bkz. DashboardCache).
 *
 * DAVRANIŞ BİREBİR KORUNDU: sorgular, sıraları, sihirli sabitler (85, 15,
 * 95, 5.0) ve dönen dizinin anahtar sırası taşınan koddaki gibidir.
 * ApiContractTest ve QueryEfficiencyTest bu ucun gövdesini denetliyor.
 *
 * TAŞINAN KODDAN AYRILAN İKİ NOKTA — ikisi de bilinçli:
 *
 *  1. efficiency_data'nın ikinci serisi (dürüstlük turu). Ayrıntı ve gerekçe
 *     getEfficiencyData() docblock'unda; MetricHonestyTest bekçisi.
 *  2. `search_workspaces` anahtarı KALDIRILDI. Board/workspace katmanı
 *     düşürüldüğünde (bkz. drop_dead_board_layer migration'ı) bu anahtarın
 *     arkasında okunacak tablo kalmadı; sonsuza kadar boş dizi döndüren bir
 *     anahtar bırakmak yerine sözleşmeden çıkarıldı. Gövde artık 15 anahtar
 *     taşıyor, 16 değil.
 */
class DashboardStatsService
{
    /**
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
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

            'search_tasks' => Card::with('requiredSkills')->latest()->take(50)->get(),
            'search_users' => User::latest()->take(50)->get(['id', 'name', 'email', 'avatar']),
            'search_sprints' => Sprint::latest()->take(20)->get(['id', 'name', 'status']),
        ];
    }

    /**
     * @param  array<int, int>  $activeSprintIds
     * @return array<string, mixed>|null
     */
    private function getSmartSuggestion(User $user, array $activeSprintIds): ?array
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

    /**
     * Efficiency Tracking grafiginin verisi.
     *
     * DURUSTLUK NOTU - eski "actual" (gerceklesen) serisi KALDIRILDI.
     * Eskiden ikinci seri SUM(complexity_level * 4.8) idi, yani birinci
     * serinin (complexity_level * 5) sabit 0.96 kati. Olculmus hicbir sey
     * yoktu: grafik her ay, her veri kumesinde "tahminin %4 altinda
     * kaldik" diyordu. Gercek efor kolonu (cards.actual_hours) sema'da
     * var ama uygulama kodunda onu YAZAN tek bir yol bile yok. Dolduran tek
     * yer `DemoSeeder` (`'actual_hours' => 12 + ($i * 2)`) — yani ne uygulama
     * yazmasi, ne de rastgele bir deger: deterministik bir uydurma.
     * `DatabaseSeeder` bolundukten sonra temel seeder hicbir kart uretmiyor.
     * Dolayisiyla "gerceklesen" diye gosterilebilecek bir olcum mevcut degil.
     *
     * Yerine bosluk birakilmadi: ikinci seri artik "completed", yani
     * TAMAMLANMIS kartlarin ayni birimdeki (complexity x 5) tahmini
     * hacmi. Uydurma carpan yok; iki seri de ayni olculmus kolondan
     * (complexity_level) turuyor ve fark "planlanan hacim vs. bitmis
     * hacim" (burn-up) anlamina geliyor - grafigin duzeni korunuyor,
     * iddia ise artik dogru. UI tarafinda da seri "Completed" olarak
     * etiketlendi ve alt basliga birimin olculmus saat OLMADIGI yazildi.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getEfficiencyData(): array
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
            DB::raw('SUM(CASE WHEN is_completed = 1 THEN complexity_level * 5 ELSE 0 END) as completed')
        )
            ->whereYear('created_at', date('Y'))
            ->groupBy('month_num')
            ->orderBy('month_num')
            ->get();

        if ($data->isEmpty()) {
            return [['month' => Carbon::now()->format('M'), 'estimated' => 0, 'completed' => 0]];
        }

        return $data->map(function ($item) {
            return [
                'month' => Carbon::create()->month($item->month_num)->format('M'),
                'estimated' => (int) $item->estimated,
                'completed' => (int) $item->completed,
            ];
        })->values()->toArray();
    }

    private function calculateGlobalSynergy(): float|int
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

    private function calculateUserSkillMatchRate(User $user): float|int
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
