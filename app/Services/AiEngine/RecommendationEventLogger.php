<?php

namespace App\Services\AiEngine;

use App\Models\Card;
use App\Models\RecommendationEvent;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * `recommendation_events` tablosunu yazan tek yer (Faz 9, madde 3).
 *
 * ---------------------------------------------------------------------------
 * HATA POLİTİKASI — KAYIT, KAYDETTİĞİ İŞLEMİ ASLA BOZMAZ
 * ---------------------------------------------------------------------------
 * Her iki genel metot da Throwable'ı yutup report()'a devrediyor. Bu, aynı
 * gerekçeyle alınmış AYNI karardır: App\Services\Vault\VaultAuditLogger ve
 * App\Services\Dashboard\DashboardCache::flush(). Bir kullanıcı eyleminin YAN
 * ETKİSİ olarak çalışan defter tutma, o eylemi 500'e çeviremez. Eksik bir
 * kayıt satırı raporda bir boşluktur; başarısız bir öneri ya da başarısız bir
 * atama bozuk üründür.
 *
 * Bedeli açıkça söylensin: bu, kaydı EN İYİ ÇABA yapar, kurcalanamaz değil.
 * "Öneri kabul oranı" bir işletme metriğidir, bir uyum kanıtı değil. Daha
 * güçlüsü, yazmayı asıl işlemle aynı transaction'a sokmayı gerektirirdi —
 * yukarıda tam olarak reddedilen bağ.
 *
 * ---------------------------------------------------------------------------
 * SICAK YOL MALİYETİ
 * ---------------------------------------------------------------------------
 * Gösterim kaydı öneri isteğine TEK bir INSERT ekler; aday sayısıyla BÜYÜMEZ
 * (skorlar JSON — gerekçesi migration'da). Seçim kaydı ise atama yolunda bir
 * SELECT + bir INSERT'tir; atama nadir ve manuel bir yönetici eylemi olduğu
 * için o SELECT'in bedeli, sıranın istemci iddiasına değil sunucunun kendi
 * anlık görüntüsüne dayanmasının karşılığıdır.
 */
class RecommendationEventLogger
{
    /**
     * JSON'a yazılacak en fazla aday sayısı.
     *
     * NEDEN KIRPILIYOR: seçim sıralamanın tepesinde olur — "kabul oranı" ve
     * "seçilen kaçıncı sıradaydı" sorularının ikisi de ilk birkaç adayla
     * ilgili. 500 kişilik bir kuyruğu her gösterimde saklamak bir kayıt
     * satırını yük dökümüne çevirirdi.
     *
     * NEDEN 25: arayüz sayfa başına 6 aday gösteriyor (AiInsights.jsx,
     * itemsPerPage), yani 25 aday dört sayfadan fazlasını kapsıyor. Bir
     * yöneticinin dördüncü sayfanın ötesinden seçim yapması gözlenmedi;
     * yapılırsa `selected_rank` NULL kalır ve bu, kırpmanın kendisini
     * veride görünür kılar (sessiz kayıp değil).
     */
    public const MAX_STORED_CANDIDATES = 25;

    /**
     * Serbest metnin kaydedilen en fazla uzunluğu.
     *
     * Metin kullanıcı kontrolündedir ve sınırsızdır; kolon TEXT olsa bile
     * satırın sınırsız büyümesine izin vermenin bir faydası yok. Kesme
     * VaultAuditLogger'ın User-Agent kesmesiyle aynı desendir.
     */
    public const MAX_TASK_DESCRIPTION_LENGTH = 2000;

    /**
     * Bir öneri listesi kullanıcıya GÖSTERİLDİ.
     *
     * Korelasyon uuid'ini BU METOT üretir ve yalnızca satır gerçekten
     * yazılabildiyse döndürür; yazılamadıysa null. Sebep: yanıttaki
     * `recommendation_id`, "bu kimlikle bir gösterim kaydı VAR" iddiasıdır.
     * Yazma patladığında yine de bir uuid döndürmek, arayüzü sonradan
     * hiçbir gösterime bağlanamayacak bir kimliği geri göndermeye iterdi —
     * yani veriye sahte bir korelasyon yazdırırdı. Null dönmek, döngünün o
     * turda kaydedilmediğini dürüstçe söyler; öneri ekranı ise (hata
     * politikası gereği) hiçbir şey olmamış gibi çalışmaya devam eder.
     *
     * @param  array<int, mixed>  $recommendations  Motorun sıralı çıktısı.
     * @return string|null Kayıt yazıldıysa korelasyon uuid'i, aksi hâlde null.
     */
    public function impression(
        string $taskDescription,
        array $recommendations,
        ?Card $card = null,
        ?User $actor = null,
    ): ?string {
        try {
            $recommendationId = (string) Str::uuid();

            RecommendationEvent::create([
                'event_type' => RecommendationEvent::EVENT_IMPRESSION,
                'recommendation_id' => $recommendationId,
                'card_id' => $card?->getKey(),
                'card_title' => $card?->title,
                'actor_id' => ($actor ?? $this->currentUser())?->getKey(),
                'task_description' => mb_substr($taskDescription, 0, self::MAX_TASK_DESCRIPTION_LENGTH),
                'candidate_count' => count($recommendations),
                'candidates' => $this->snapshot($recommendations),
            ]);

            return $recommendationId;
        } catch (Throwable $e) {
            // Sınıf docblock'u: defter tutma işlemi bozmaz.
            report($e);

            return null;
        }
    }

    /**
     * Bir kullanıcı bir göreve ATANDI.
     *
     * `$recommendationId` NULL olabilir — atama öneri ekranından değil, örneğin
     * Sprints panosundan yapılmıştır. Böyle satırlar da BİLEREK yazılıyor:
     * kabul oranının paydası yalnızca gösterimlerdir, ama "atamaların kaçta
     * kaçı motordan geçti" sorusu ancak öteki yarı da kaydedilirse
     * cevaplanabilir (bkz. migration, ŞEMA KARARI 1c).
     *
     * SIRA VE SKOR İSTEMCİDEN ALINMAZ. İkisi de, korelasyon uuid'ine karşılık
     * gelen GÖSTERİM satırının kendi JSON anlık görüntüsünden okunur. İstemci
     * yalnızca "hangi gösterimden geldiğini" söyleyebilir; o gösterimde kimin
     * kaçıncı sırada, kaç puanla durduğunu sunucu kendi kaydından bilir.
     * Aksi hâlde sıralama kalitesi uydurulabilir bir sayı olurdu.
     */
    public function selection(
        Card $card,
        User $selected,
        ?string $recommendationId = null,
        ?User $actor = null,
    ): void {
        try {
            $shown = $this->shownCandidate($recommendationId, (int) $selected->getKey());

            RecommendationEvent::create([
                'event_type' => RecommendationEvent::EVENT_SELECTION,
                'recommendation_id' => $recommendationId,
                'card_id' => $card->getKey(),
                'card_title' => $card->title,
                'actor_id' => ($actor ?? $this->currentUser())?->getKey(),
                'selected_user_id' => $selected->getKey(),
                'selected_user_name' => $selected->name,
                'selected_rank' => $shown['rank'] ?? null,
                'selected_score' => $shown['match_score'] ?? null,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Seçilen kişinin ilgili gösterimdeki satırı; gösterim yoksa ya da kişi o
     * listede hiç görünmüyorsa boş dizi.
     *
     * Boş dönmek bir hata değil, bir BULGUDUR ve veride öyle görünür:
     * `selected_rank` NULL kalır. İki meşru sebebi var — atama hiç öneriden
     * gelmemiştir, ya da seçilen kişi MAX_STORED_CANDIDATES kırpmasının
     * dışında kalmıştır.
     *
     * @return array{rank?: int, match_score?: int}
     */
    private function shownCandidate(?string $recommendationId, int $userId): array
    {
        if ($recommendationId === null || $recommendationId === '') {
            return [];
        }

        $impression = RecommendationEvent::query()
            ->impressions()
            ->where('recommendation_id', $recommendationId)
            ->latest('id')
            ->first();

        if (! $impression instanceof RecommendationEvent) {
            return [];
        }

        foreach ((array) $impression->candidates as $candidate) {
            if (! is_array($candidate) || (int) ($candidate['user_id'] ?? 0) !== $userId) {
                continue;
            }

            $found = [];

            if (isset($candidate['rank']) && is_numeric($candidate['rank'])) {
                $found['rank'] = (int) $candidate['rank'];
            }

            if (isset($candidate['match_score']) && is_numeric($candidate['match_score'])) {
                $found['match_score'] = (int) round((float) $candidate['match_score']);
            }

            return $found;
        }

        return [];
    }

    /**
     * Motorun çıktısını kayda giren biçime indirger.
     *
     * Ne saklanıyor: sıra, kişi kimliği, GÖSTERİLEN isim (anlık görüntü —
     * kişi silinse bile satır okunabilir kalsın), skor ve skoru oluşturan
     * bileşenler. Ne saklanmıyor: rozetler, eşleşen/eksik yetenek listeleri.
     * Onlar arayüz süsü; kaydın cevaplaması gereken sorulara katkıları yok ve
     * satırı kat kat büyütürlerdi.
     *
     * @param  array<int, mixed>  $recommendations
     * @return list<array<string, mixed>>
     */
    private function snapshot(array $recommendations): array
    {
        $snapshot = [];
        $rank = 0;

        foreach (array_values($recommendations) as $recommendation) {
            $rank++;

            if ($rank > self::MAX_STORED_CANDIDATES) {
                break;
            }

            if (! is_array($recommendation)) {
                continue;
            }

            $components = $recommendation['explanation']['components'] ?? null;

            $snapshot[] = [
                'rank' => $rank,
                'user_id' => (int) ($recommendation['user_id'] ?? 0),
                'name' => (string) ($recommendation['name'] ?? ''),
                'match_score' => is_numeric($recommendation['match_score'] ?? null)
                    ? (int) round((float) $recommendation['match_score'])
                    : null,
                'components' => is_array($components) ? $components : null,
            ];
        }

        return $snapshot;
    }

    private function currentUser(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
