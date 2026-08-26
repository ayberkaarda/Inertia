<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AiRecommendationResource;
use App\Models\Card;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AiInsightsController extends Controller
{
    /**
     * Eski (sürümsüz) uçlar için gönderilen kullanımdan kaldırma başlıkları.
     *
     * @var array<string, string>
     */
    private const DEPRECATION_HEADERS = [
        'Deprecation' => 'true',
        'Link' => '</api/v1/ai/recommendations>; rel="successor-version"',
    ];

    /**
     * AI Insights Ana Sayfa Verileri
     */
    public function index()
    {
        // 1. Talent Optimization Matrix Verileri (Gerçek Algoritmik Veriler)
        $talentUsers = User::with('skills')->take(8)->get();
        $talentUserIds = $talentUsers->pluck('id');

        // Zaman pencereleri: orijinal koddaki mutasyon zincirini birebir koruyoruz
        // ($now->subDays(30) sonrasında $now zaten -30 günde; ikinci subDays(60)
        // onu -90 güne taşıyor, yani $sixtyDaysAgo aslında "now - 90 gün" oluyor).
        $now = Carbon::now();
        $thirtyDaysAgo = clone $now->subDays(30);
        $sixtyDaysAgo = clone $now->subDays(60);

        // N+1 düzeltmesi: 8 kullanıcı için 24 ayrı sorgu yerine, tamamlanmış
        // görevleri TEK sorguda çekip kullanıcıya göre grupluyoruz.
        $completedCardRowsByUser = DB::table('cards')
            ->join('card_user', 'cards.id', '=', 'card_user.card_id')
            ->whereIn('card_user.user_id', $talentUserIds)
            ->where('cards.is_completed', true)
            ->select('card_user.user_id', 'cards.complexity_level', 'cards.updated_at')
            ->get()
            ->groupBy('user_id');

        $dbTalent = $talentUsers->map(function ($user) use ($completedCardRowsByUser, $thirtyDaysAgo, $sixtyDaysAgo) {

            // --- A. GENEL PERFORMANS İNDEKSİ ---
            $completedTasks = $completedCardRowsByUser->get($user->id, collect());

            $performance = $completedTasks->count() > 0
                ? min(100, $completedTasks->avg('complexity_level') * 10 + 20)
                : 30; // Görev yoksa taban puan

            // --- B. GERÇEK GELİŞİM (GROWTH) HESAPLAMASI ---

            // Son 30 günde tamamlanan görevlerin toplam zorluk (efor) puanı
            $recentScore = $completedTasks
                ->filter(fn ($row) => Carbon::parse($row->updated_at)->gte($thirtyDaysAgo))
                ->sum('complexity_level');

            // Önceki 30 günde (31-60 gün arası) tamamlanan görevlerin toplam efor puanı
            $pastScore = $completedTasks
                ->filter(fn ($row) => Carbon::parse($row->updated_at)->between($sixtyDaysAgo, $thirtyDaysAgo))
                ->sum('complexity_level');

            // Büyüme Oranını (Yüzdesini) Hesapla
            if ($pastScore > 0) {
                $growthValue = (($recentScore - $pastScore) / $pastScore) * 100;
            } else {
                $growthValue = $recentScore > 0 ? 15 : 0;
            }

            // Değeri yuvarla ve UI için formatla
            $growthValue = round($growthValue);
            $growthDisplay = ($growthValue > 0 ? '+' : '').$growthValue.'%';

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'skills' => $user->skills->pluck('name')->take(2)->toArray() ?: ['Generalist'],
                'performance' => round($performance),
                'growth' => $growthDisplay,
                'growth_raw' => $growthValue,
            ];
        });

        // 🌟 2. Project Insights (Gerçekçi ve Akıllı Görev Analizi)
        $dbProjects = Card::with(['users.skills', 'users.badges', 'requiredSkills', 'sprint'])
            ->where('is_completed', false)
            ->whereHas('sprint', function ($q) {
                $q->whereIn('status', ['active', 'planned']);
            })
            ->latest()
            ->take(6)
            ->get()
            ->map(function ($card) {

                // --- 1. Eşleşme Skoru (Confidence) Hesaplama ---
                $reqSkills = $card->requiredSkills->pluck('name')->map(fn ($s) => strtolower($s))->toArray();
                $assignedUsers = $card->users;

                if ($assignedUsers->isEmpty()) {
                    // Görev kimseye atanmamışsa güven skoru düşük olur (Örn: 20 ile 40 arası)
                    $confidence = max(15, 50 - ($card->complexity_level * 5));
                    $reason = 'Unassigned Risk';
                } elseif (empty($reqSkills)) {
                    // Görev atanmış ama özel bir yetenek gerektirmiyorsa, zorluğa göre ortalama bir güven ver
                    $confidence = max(50, 90 - ($card->complexity_level * 4));
                    $reason = 'General Task';
                } else {
                    // Görev atanmış ve yetenek gerektiriyorsa GERÇEK EŞLEŞMEYİ hesapla
                    $totalMatchRate = 0;
                    foreach ($assignedUsers as $user) {
                        $userKeywords = array_merge(
                            $user->skills->pluck('name')->map(fn ($s) => strtolower($s))->toArray(),
                            $user->badges->pluck('name')->map(fn ($b) => strtolower($b))->toArray()
                        );

                        $intersect = array_intersect($userKeywords, $reqSkills);
                        $totalMatchRate += (count($intersect) / count($reqSkills)) * 100;
                    }

                    // Atanan kişilerin ortalama eşleşme yüzdesi
                    $avgMatchRate = $totalMatchRate / $assignedUsers->count();

                    // Zorluk çarpanı ekle (Görev kolaysa güven biraz daha artar, zorsa azalır)
                    $difficultyModifier = (5 - $card->complexity_level) * 2;

                    $confidence = min(99, max(10, round($avgMatchRate + $difficultyModifier)));

                    if ($confidence >= 80) {
                        $reason = 'High Synergy';
                    } elseif ($confidence >= 50) {
                        $reason = 'Skill Balanced';
                    } else {
                        $reason = 'Skill Gap Detected';
                    }
                }

                // Ekrana yansıt
                return [
                    'name' => $card->title,
                    'complexity' => $card->complexity_level,
                    'reason' => $reason,
                    'confidence' => $confidence,
                ];
            });

        return Inertia::render('AiInsights', [
            'dbTalent' => $dbTalent,
            'dbProjects' => $dbProjects,
        ]);
    }

    /**
     * POST /api/ai/recommendations — KULLANIMDAN KALDIRILDI.
     *
     * Zarfsız (düz) eski gövde ve eski hata şekli ({"error": "..."}) geriye
     * dönük uyumluluk için birebir korunuyor: önbellekteki eski JS paketleri
     * ve açık kalmış sekmeler hâlâ bu yolu ve bu alan adını okuyor.
     * Yeni sözleşme /api/v1/ai/recommendations üzerinde yaşıyor.
     */
    public function getRecommendations(Request $request): JsonResponse
    {
        $request->validate([
            'task_description' => 'required|string|min:5',
        ]);

        try {
            $payload = $this->recommend((string) $request->input('task_description'));
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode())
                ->withHeaders(self::DEPRECATION_HEADERS);
        }

        return response()->json($payload)->withHeaders(self::DEPRECATION_HEADERS);
    }

    /**
     * POST /api/v1/ai/recommendations — sürümlenmiş, Resource zarflı API.
     *
     * Hatalar burada bilinçli olarak istisna hâlinde bırakılıyor; sürümlenmiş
     * uçlarda bunları RFC 7807 (application/problem+json) gövdesine çeviren
     * tek yer bootstrap/app.php'deki exception handler'dır.
     */
    public function store(Request $request): AiRecommendationResource
    {
        $request->validate([
            'task_description' => 'required|string|min:5',
        ]);

        return new AiRecommendationResource(
            $this->recommend((string) $request->input('task_description'))
        );
    }

    /**
     * 🧠 Yapay Zeka Öneri Motoru Entegrasyonu.
     *
     * Faz 0.5 düzeltmeleri KORUNUYOR: motorun adresi/timeout'u yalnızca
     * config('services.ai_engine.*') üzerinden okunur ve alt sistemden gelen
     * istisna mesajı istemciye sızdırılmaz (yalnızca log'a yazılır).
     *
     * @return array<string, mixed>
     *
     * @throws HttpException
     */
    private function recommend(string $taskDescription): array
    {
        // 1. YAPAY ZEKAYA GİDERKEN: Hem Yetenekleri Hem Rozetleri birleştirip yolla!
        $users = User::with(['skills', 'badges'])->get()->map(function ($user) {
            $userSkills = $user->skills->pluck('name')->toArray();
            $userBadges = $user->badges->pluck('name')->toArray();

            return [
                'id' => $user->id,
                'name' => $user->name,
                // AI'nin ikisini de taraması için birleştiriyoruz
                'skills' => array_merge($userSkills, $userBadges) ?: ['Generalist'],
            ];
        });

        try {
            $response = Http::timeout(config('services.ai_engine.timeout'))
                ->post(config('services.ai_engine.url').'/api/recommend-user', [
                    'task_description' => $taskDescription,
                    'users' => $users->toArray(),
                ]);
        } catch (\Exception $e) {
            Log::error('AI engine request failed: '.$e->getMessage());

            throw new HttpException(500, 'AI Server Down.');
        }

        if (! $response->successful()) {
            throw new HttpException(502, 'FastAPI server is not responding.');
        }

        $aiData = $response->json();

        // 2. YAPAY ZEKADAN DÖNERKEN: UI için Skills ve Badges'i tekrar ayır
        $userIds = collect($aiData['recommendations'])->pluck('user_id');
        $usersDb = User::with(['skills', 'badges'])->whereIn('id', $userIds)->get()->keyBy('id');

        foreach ($aiData['recommendations'] as &$rec) {
            $user = $usersDb->get($rec['user_id']);

            if ($user) {
                $actualSkills = $user->skills->pluck('name')->toArray();
                $actualBadges = $user->badges->pluck('name')->toArray();

                // Eğer ikisi de boşsa Rookie rozetini bas
                if (empty($actualSkills) && empty($actualBadges)) {
                    $rec['matched_skills'] = [];
                    $rec['badges'] = ['🛡️ Rookie', '🌱 Fast Learner'];
                } else {
                    // Değilse gerçek verileri ata
                    $rec['matched_skills'] = $actualSkills;
                    $rec['badges'] = $actualBadges;
                }
            }
        }

        return $aiData;
    }
}
