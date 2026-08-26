<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AiRecommendationResource;
use App\Models\Card;
use App\Models\Skill;
use App\Models\User;
use App\Services\AiEngine\AiEngineBadResponseException;
use App\Services\AiEngine\AiEngineClient;
use App\Services\AiEngine\AiEngineException;
use App\Services\AiEngine\RecommendationEventLogger;
use App\Services\AiEngine\RecommendationPayloadBuilder;
use App\Services\AiEngine\RosterCache;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
     * Kart seçicide listelenecek en fazla görev sayısı.
     *
     * Seçici bir görev ARAMA aracı değil, açık işlerin kısa listesi: aşağıdaki
     * sorgu zaten yalnızca aktif/planlanan sprintlerin tamamlanmamış
     * kartlarını alıyor. Tavan, o filtrenin beklenmedik biçimde genişlediği
     * gün (ör. yüzlerce açık kart) sayfanın gövdesini ve <select> öğesini
     * savunmasız bırakmamak için var.
     */
    private const CARD_PICKER_LIMIT = 50;

    public function __construct(
        private readonly AiEngineClient $aiEngine,
        private readonly RecommendationPayloadBuilder $payloadBuilder,
        private readonly RosterCache $rosterCache,
        private readonly RecommendationEventLogger $eventLogger,
    ) {}

    /**
     * Ön filtrenin devreye girdiği aday sayısı eşiği.
     *
     * Neden 150 — ölçümle, sezgiyle değil (bkz. docs/MATCHING.md,
     * "Performance"): 100 sahte kullanıcıyla uçtan uca istek ~ölçülen süre
     * içinde tamamlanıyor ve bunun ezici çoğunluğu HTTP + JSON, skorlama
     * değil. Bu ölçekte ön filtre net bir kayıp: gövdeyi küçültmek için
     * fazladan bir sorgu atar, kazandığı milisaniye ölçüm gürültüsünün
     * altında kalır ve motoru gereksizce daraltır.
     *
     * Eşik, gövdenin taşımaya başladığı yerde duruyor. 150 aday × ~10
     * yetenek, JSON'da yüz kilobaytlar mertebesinde bir istek gövdesi
     * demek; asıl maliyet orada, skorlamanın kendisinde değil. Motorun sert
     * tavanı 1000 aday (MAX_USERS), yani eşik tavanın epey altında ve
     * havuzun tavana dayanması ihtimalinden ÖNCE devreye giriyor.
     */
    private const PREFILTER_THRESHOLD = 150;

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

            // Faz 9 madde 1: ekranın serbest metin dışındaki yarısı. Backend
            // `card_id`'yi baştan beri kabul ediyordu ama arayüzün seçecek bir
            // kartı yoktu, dolayısıyla sözleşmenin zengin yarısı (görevin
            // gerçek complexity_level'ı ve card_skill üzerindeki asgari seviye
            // talepleri) üretimde HİÇ kullanılmıyordu.
            'assignableCards' => $this->assignableCards(),

            // "Ata" düğmesinin görünürlüğü. Bu bir yetki KARARI DEĞİL, o
            // kararın aynası: gerçek kontrol SprintController::assignUserToTask
            // içindeki `Gate::authorize('assign-tasks')`. Burada okunmasının
            // tek sebebi, yetkisi olmayan kullanıcıya kesin 403 alacağı bir
            // düğme göstermemek.
            'canAssign' => Gate::allows('assign-tasks'),
        ]);
    }

    /**
     * Kart seçicinin listesi: aktif/planlanan sprintlerdeki AÇIK görevler.
     *
     * Neden bu filtre: öneri döngüsünün çıktısı bir ATAMA. Tamamlanmış bir
     * karta ya da bitmiş bir sprintin kartına kimse atanmaz, dolayısıyla onları
     * listelemek kullanıcıyı reddedilecek bir işe davet etmek olurdu. Filtre,
     * aynı dosyadaki `dbProjects` sorgusunun filtresiyle birebir aynıdır.
     *
     * SORGU SAYISI: kartlar + sprintler + requiredSkills + users = 4 sorgu ve
     * bu sayı KART SAYISIYLA BÜYÜMEZ (hepsi eager). Sayfa zaten `dbProjects`
     * için aynı ilişkileri yüklüyor; buradaki ek maliyet sabit.
     *
     * @return list<array<string, mixed>>
     */
    private function assignableCards(): array
    {
        return Card::query()
            ->with(['requiredSkills', 'sprint:id,name', 'users:id'])
            ->where('is_completed', false)
            ->whereHas('sprint', fn ($query) => $query->whereIn('status', ['active', 'planned']))
            ->latest('id')
            ->take(self::CARD_PICKER_LIMIT)
            ->get()
            ->map(fn (Card $card): array => [
                'id' => (int) $card->id,
                'title' => (string) $card->title,
                'complexity_level' => (int) $card->complexity_level,
                'sprint_name' => $card->sprint?->name,

                // Motora giden gövdenin aynası: seçici bir kart işaretlendiğinde
                // kullanıcı, isteğin hangi yetenek taleplerini taşıyacağını
                // EKRANDA görüyor. Aksi hâlde `card_id` görünmez bir yan etki
                // olurdu ve "neden bu sonuç" sorusunun cevabı arayüzde olmazdı.
                'required_skills' => $card->requiredSkills
                    ->map(fn (Skill $skill): array => [
                        'id' => (int) $skill->id,
                        'name' => (string) $skill->name,
                        'min_required_level' => (int) data_get($skill, 'pivot.min_required_level', 1),
                    ])
                    ->values()
                    ->all(),

                // Zaten atanmışları arayüz işaretleyebilsin diye. Atama
                // idempotent (`syncWithoutDetaching`), yani bu bir güvenlik
                // kontrolü değil; ikinci kez atamanın kullanıcıya hiçbir şey
                // söylememesini engelliyor.
                'assigned_user_ids' => $card->users->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ])
            ->all();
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
        $this->validateRecommendationRequest($request);

        try {
            $payload = $this->recommend($request);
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
        $this->validateRecommendationRequest($request);

        return new AiRecommendationResource($this->recommend($request));
    }

    /**
     * Havuzu, görevin istediği yeteneklerden EN AZ BİRİNE sahip adaylara indirir.
     *
     * NE ZAMAN ÇALIŞIR — üç koşul birden:
     *   1. Havuz PREFILTER_THRESHOLD'u aşıyor. Altındaysa filtre net kayıp:
     *      kazanacağı milisaniye ölçüm gürültüsünün altında (bkz. sabitin
     *      açıklaması ve docs/MATCHING.md "Performance").
     *   2. Görevin KÜRATE EDİLMİŞ bir yetenek listesi var (card_skill).
     *      Serbest metinde filtre uygulanamaz: hangi yeteneklerin istendiğini
     *      metinden çıkaran taksonomi motorda, Laravel'de değil. Burada
     *      tahmin yürütmek, iki yerde iki farklı eşleştirici tutmak olurdu.
     *   3. Filtre sonucu, motorun döndürmesi beklenen aday sayısını
     *      karşılıyor (aşağıdaki taban kontrolü).
     *
     * NEDEN SONUÇLARI DEĞİŞTİRMEZ
     * Gerekli yeteneklerin hiçbirine sahip olmayan bir adayın coverage,
     * proficiency_fit ve freshness bileşenleri TANIM GEREĞİ sıfırdır; geriye
     * yalnızca text_sim kalır, ağırlığı 0.10. Yani böyle bir aday 10 puanın
     * üstüne çıkamaz, en az bir eşleşmesi olan aday ise coverage'dan tek
     * başına en az 50/n puan alır. Eleyip elemenin sıralamanın tepesini
     * değiştirmediği yer burası.
     *
     * ...AMA BİR İSTİSNA VAR, VE ONU ELEMİYORUZ
     * Hiç kimse gerekli yeteneklere sahip değilse, filtre havuzu BOŞALTIR ve
     * motor `{"recommendations": []}` döner — oysa filtresiz hâlde düşük
     * puanlı da olsa bir liste dönerdi. "Kimse tam uymuyor ama en yakınları
     * bunlar" cevabı, "cevap yok"tan iyidir. Bu yüzden filtre sonucu
     * beklenen aday sayısını karşılamıyorsa TAM HAVUZA geri dönülür; ön
     * filtre bir optimizasyondur, bir iş kuralı değil.
     *
     * @param  array<int, array<string, mixed>>  $roster
     * @return array<int, array<string, mixed>>
     */
    private function prefilter(array $roster, ?Card $card, ?int $maxCandidates): array
    {
        if (count($roster) <= self::PREFILTER_THRESHOLD || $card === null) {
            return $roster;
        }

        $required = $card->requiredSkills
            ->map(fn (Skill $skill): string => mb_strtolower(trim((string) $skill->name)))
            ->filter()
            ->all();

        if ($required === []) {
            return $roster;
        }

        $required = array_flip($required);

        $matching = array_values(array_filter(
            $roster,
            static function (array $entry) use ($required): bool {
                foreach ((array) ($entry['skills'] ?? []) as $skill) {
                    $name = mb_strtolower(trim((string) ($skill['name'] ?? '')));
                    if ($name !== '' && isset($required[$name])) {
                        return true;
                    }
                }

                return false;
            },
        ));

        // Taban: motordan kaç aday isteniyorsa en az o kadarı kalmalı.
        // max_candidates verilmediyse çağıran tüm listeyi bekliyor demektir;
        // o durumda filtre yalnızca hiç kimseyi elemediğinde değil, en az
        // bir aday bıraktığında kabul edilir.
        $floor = $maxCandidates ?? 1;

        return count($matching) >= $floor ? $matching : $roster;
    }

    /**
     * Öneri isteğinin doğrulaması.
     *
     * task_description sözleşmesi DEĞİŞMEDİ. card_id ve max_candidates
     * isteğe bağlı EKLERDİR: card_id verildiğinde görevin gerçek zorluk
     * seviyesi ve card_skill üzerindeki asgari seviye talepleri de motora
     * gider; verilmediğinde gövdenin şekli aynı kalır, alanlar null olur.
     */
    private function validateRecommendationRequest(Request $request): void
    {
        $request->validate([
            'task_description' => 'required|string|min:5',
            'card_id' => 'sometimes|nullable|integer|exists:cards,id',
            'max_candidates' => 'sometimes|nullable|integer|min:1|max:50',
        ]);
    }

    /**
     * 🧠 Yapay Zeka Öneri Motoru Entegrasyonu.
     *
     * Faz 0.5 düzeltmeleri KORUNUYOR: motorun adresi/timeout'u yalnızca
     * config('services.ai_engine.*') üzerinden okunur ve alt sistemden gelen
     * istisna mesajı istemciye sızdırılmaz (yalnızca log'a yazılır).
     *
     * Faz 3A: ham Http çağrısı AiEngineClient'a taşındı (retry + üstel geri
     * çekilme + devre kesici) ve gövde zengin veri sözleşmesine geçti.
     * Motor kapalıyken uygulama ÇÖKMEZ: aşağıdaki iki HttpException, uçların
     * "öneri kullanılamıyor" yanıtına dönüşür (sürümsüz uçta {"error": ...},
     * sürümlenmiş uçta RFC 7807 problem+json).
     *
     * @return array<string, mixed>
     *
     * @throws HttpException
     */
    private function recommend(Request $request): array
    {
        $taskDescription = (string) $request->input('task_description');

        $cardId = $request->input('card_id');
        $card = is_numeric($cardId)
            ? Card::with('requiredSkills')->find((int) $cardId)
            : null;

        $maxCandidates = $request->input('max_candidates');
        $maxCandidates = is_numeric($maxCandidates) ? (int) $maxCandidates : null;

        // ÖNBELLEK: aday listesi isteği atana göre DEĞİŞMEDİĞİ için tek,
        // kimlik taşımayan anahtarla saklanıyor — gerekçesi ve o gerekçenin
        // testi RosterCache'te. Sıcak yolda üç sorgu birden düşüyor
        // (users + user_skill/skills + badge_user/badges) ve payload kurulumu
        // da atlanıyor, çünkü önbellekte duran şey gövdenin kendisi.
        $roster = $this->rosterCache->remember(
            fn (): array => $this->payloadBuilder->roster(
                // TEK sorguda tüm kullanıcılar + pivot verisi. skills/badges
                // eager yüklenir; sorgu sayısı kullanıcı sayısıyla BÜYÜMEZ.
                User::with(['skills', 'badges'])->get()
            ),
        );

        $payload = $this->payloadBuilder->build(
            $taskDescription,
            $this->prefilter($roster, $card, $maxCandidates),
            $card,
            $maxCandidates,
        );

        try {
            $aiData = $this->aiEngine->recommend($payload);
        } catch (AiEngineBadResponseException $e) {
            // Motora ULAŞILDI ama kullanılabilir bir yanıt vermedi.
            throw new HttpException(502, 'FastAPI server is not responding.');
        } catch (AiEngineException $e) {
            // Motora hiç ulaşılamadı ya da devre kesici açık.
            throw new HttpException(500, 'AI Server Down.');
        }

        /** @var array<int, mixed> $recommendations */
        $recommendations = array_values((array) ($aiData['recommendations'] ?? []));

        // 2. YAPAY ZEKADAN DÖNERKEN: yalnızca UI'ın ihtiyaç duyduğu rozetleri ekle.
        //
        // Faz 3C: burası eskiden motorun `matched_skills` alanını KULLANICININ
        // TÜM YETENEK LİSTESİYLE eziyordu. İki ayrı sorun birdendi:
        //   - Motorun cevabı zaten sahteydi (aynı listeyi geri döndürüyordu),
        //     bu yüzden ezmek fark ettirmiyordu; skoru 0 olan adayın bile
        //     "eşleşen yetenekleri" doluydu.
        //   - Motor artık GERÇEK kesişimi döndürüyor. Onu ezmek, arayüzde
        //     görünen gerekçeyi skorun hesaplandığı veriden koparırdı.
        // Bu yüzden `matched_skills` ve `explanation` motordan geldiği gibi
        // geçer; Laravel yalnızca rozetleri ekler, çünkü rozetler eşleşmenin
        // değil profilin bir parçası ve motor onları ayrı döndürmüyor.
        // Roster yukarıda zaten elimizde; ikinci bir sorgu atmıyoruz.
        $rosterById = [];
        foreach ($roster as $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $rosterById[(int) $entry['id']] = $entry;
            }
        }

        foreach ($recommendations as &$rec) {
            if (! is_array($rec)) {
                continue;
            }

            $entry = $rosterById[(int) ($rec['user_id'] ?? 0)] ?? null;

            if ($entry !== null) {
                $actualBadges = array_column((array) ($entry['badges'] ?? []), 'name');

                // Profilinde hiç veri olmayan kullanıcı için arayüz etiketi.
                // Bunlar bir EŞLEŞME iddiası değil, boş profilin görsel
                // karşılığıdır; skorun hesabına girmez.
                $rec['badges'] = $actualBadges === [] && ((array) ($entry['skills'] ?? [])) === []
                    ? ['🛡️ Rookie', '🌱 Fast Learner']
                    : $actualBadges;
            }
        }
        unset($rec);

        $aiData['recommendations'] = $recommendations;

        // Faz 9 madde 3: GÖSTERİM kaydı. Buraya konuyor çünkü kaydedilmesi
        // gereken şey "motorun ne döndürdüğü" değil, KULLANICIYA NE
        // GÖSTERİLDİĞİ — yani rozetlerin eklendiği, yukarıdaki son hâl.
        //
        // Sıcak yola eklenen maliyet TEK bir INSERT ve aday sayısıyla
        // büyümüyor (roadmap'in "RosterCache'in kazandırdığı tasarrufun bir
        // kısmı geri verilir" riski ölçülebilir kalsın diye skorlar JSON —
        // gerekçesi migration'da).
        //
        // Yazma patlarsa öneri gösterimi BOZULMAZ: logger Throwable'ı yutup
        // report()'a devrediyor ve null döner (VaultAuditLogger deseni).
        $actor = $request->user();

        $aiData['recommendation_id'] = $this->eventLogger->impression(
            $taskDescription,
            $recommendations,
            $card,
            $actor instanceof User ? $actor : null,
        );

        return $aiData;
    }
}
