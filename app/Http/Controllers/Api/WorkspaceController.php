<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Card;
use App\Models\Sprint;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class WorkspaceController extends Controller
{
    public function index()
    {
        // =====================================================================
        // 1. ÜST STAT KARTLARI (Gerçek Veri Agregasyonları)
        // =====================================================================
        $totalHours = Card::sum('estimated_hours') ?? 0;

        try {
            // Projedeki benzersiz yetenek gereksinimleri
            $skillCount = DB::table('card_skill')->distinct('skill_id')->count() ?? 0;
        } catch (\Exception $e) {
            $skillCount = 0; // Pivot tablo yoksa veya boşsa 0 döndür
        }

        $avgComplexity = round(Card::avg('complexity_level'), 1) ?? 0;
        $activeUsers = User::count();

        $stats = [
            ['title' => 'Total Capacity', 'value' => $totalHours.'h'],
            ['title' => 'Skill Density', 'value' => $skillCount],
            ['title' => 'Avg. Task Complexity', 'value' => $avgComplexity],
            ['title' => 'Resource Allocation', 'value' => $activeUsers.' Users'],
        ];

        // =====================================================================
        // 2. ACTIVE SPRINTS (Gerçek Sprint ve Görev Ortalamaları)
        //
        // Bu liste HİÇBİR ZAMAN board okumadı — kaynağı baştan beri
        // Sprint::whereIn('status', ...). 'Board' adlandırması ölü board
        // katmanından kalma bir yanlış etiketti ve o katmanla birlikte
        // düştü. Rota adı (workspaces.index) ve sayfa bileşeni adı
        // DEĞİŞMEDİ: ikisi de routes/web.php'ye bağlı, o dosya kapsam dışı.
        // =====================================================================
        $activeSprints = Sprint::whereIn('status', ['active', 'planned'])
            ->latest()
            ->get()
            ->map(function ($sprint) {
                // Bu sprinte ait görevlerin ortalama zorluğunu al (Görev yoksa 0)
                $avgSprintComplexity = round($sprint->tasks()->avg('complexity_level')) ?: 0;

                // COMPLEXITY BALANCE (eski adiyla "AI Match / AI Health").
                //
                // Burada AI yok: deger tek bir aritmetik ifadeden geliyor -
                // sprint gorevlerinin ORTALAMA complexity_level'i referans
                // seviye 7'den ne kadar sapiyorsa endeks o kadar dusuyor.
                // Girdi tek bir kolon (cards.complexity_level), model yok,
                // AI motoruna cagri yok. "AI" etiketi olculmemis bir zekayi
                // olculmus gibi gosteriyordu; metrik duruyor, adi gercege
                // uyduruldu. Anahtar da 'match' -> 'balance' oldu, cunku
                // "match" bir esleme oldugu izlenimini veriyordu.
                $balanceIndex = max(0, 100 - (abs($avgSprintComplexity - 7) * 10));

                return [
                    'name' => $sprint->name,
                    'balance' => $balanceIndex,
                    'complexity' => $avgSprintComplexity,
                ];
            });

        // =====================================================================
        // 3. AUTHORS TABLE (Kullanıcıların Gerçek İş Yükü ve Verileri)
        // =====================================================================
        $authorUsers = User::take(6)->get();
        $authorUserIds = $authorUsers->pluck('id');

        // 1. Gerçek İş Yükü (N+1 düzeltmesi: her yazar için ayrı sorgu yerine
        // TEK gruplu toplam sorgusu)
        try {
            $workloadByUserId = DB::table('cards')
                ->join('card_user', 'cards.id', '=', 'card_user.card_id')
                ->whereIn('card_user.user_id', $authorUserIds)
                ->select('card_user.user_id', DB::raw('SUM(cards.estimated_hours) as total'))
                ->groupBy('card_user.user_id')
                ->pluck('total', 'user_id');
        } catch (\Exception $e) {
            $workloadByUserId = collect();
        }

        // 2. Gerçek Yetenek (N+1 düzeltmesi: her yazar için 2 ayrı sorgu yerine
        // TEK sorguda tüm ilk yetenekleri, TEK sorguda tüm isimleri çekiyoruz)
        try {
            $topSkillIdByUserId = DB::table('user_skill')
                ->whereIn('user_id', $authorUserIds)
                ->orderBy('id')
                ->get(['user_id', 'skill_id'])
                ->groupBy('user_id')
                ->map(fn ($rows) => $rows->first()->skill_id);

            $skillNameById = DB::table('skills')
                ->whereIn('id', $topSkillIdByUserId->values()->filter()->unique())
                ->pluck('name', 'id');
        } catch (\Exception $e) {
            $topSkillIdByUserId = collect();
            $skillNameById = collect();
        }

        $authors = $authorUsers
            ->map(function ($user) use ($workloadByUserId, $topSkillIdByUserId, $skillNameById) {
                $workload = $workloadByUserId->get($user->id, 0);

                $topSkillId = $topSkillIdByUserId->get($user->id);
                // Eğer skills tablonuz varsa adını çekiyoruz, yoksa varsayılan metin.
                $topSkillName = $topSkillId ? $skillNameById->get($topSkillId) : 'Developer';

                return [
                    'name' => $user->name,
                    'skill' => $topSkillName ?? 'Developer',
                    'workload' => $workload.'h estimated',
                ];
            })
            // En çok iş yükü olan yazılımcıyı listenin en üstüne çıkarır
            ->sortByDesc(function ($author) {
                return (int) str_replace('h estimated', '', $author['workload']);
            })
            ->values();

        // =====================================================================
        // 4. EKRANA GÖNDERİM
        // =====================================================================
        return Inertia::render('Workspaces/Index', [
            'dbStats' => $stats,
            'dbSprints' => $activeSprints,
            'dbAuthors' => $authors,
        ]);
    }
}
