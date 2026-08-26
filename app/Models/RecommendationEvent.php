<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Öneri döngüsündeki tek bir olay: ya bir GÖSTERİM ya da bir SEÇİM.
 *
 * İkisinin neden ayrı satır olduğu, skorların neden JSON tutulduğu ve
 * kullanıcı silindiğinde ne olduğu migration'ın docblock'unda
 * (2026_08_26_160000_create_recommendation_events_table) gerekçeleriyle
 * yazılı. Buradaki tek ek kural: satırlar EKLEMELİ. `UPDATED_AT = null`
 * bunun Eloquent tarafındaki karşılığı — bir olay kaydı sonradan
 * düzeltilmez, gerekiyorsa yeni bir olay yazılır.
 *
 * @property int $id
 * @property string $event_type
 * @property string|null $recommendation_id
 * @property int|null $card_id
 * @property string|null $card_title
 * @property int|null $actor_id
 * @property string|null $task_description
 * @property int|null $candidate_count
 * @property array<int, mixed>|null $candidates
 * @property int|null $selected_user_id
 * @property string|null $selected_user_name
 * @property int|null $selected_rank
 * @property int|null $selected_score
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read \App\Models\Card|null $card
 * @property-read \App\Models\User|null $actor
 * @property-read \App\Models\User|null $selectedUser
 */
class RecommendationEvent extends Model
{
    /**
     * Olay kayıtları eklemelidir; `updated_at` onların yeniden yazılabildiğini
     * ima ederdi (VaultAuditLog ile aynı karar).
     */
    public const UPDATED_AT = null;

    /** Motorun önerisi kullanıcıya GÖSTERİLDİ. */
    public const EVENT_IMPRESSION = 'impression';

    /** Gösterilenlerden biri (ya da öneriden bağımsız biri) göreve ATANDI. */
    public const EVENT_SELECTION = 'selection';

    /**
     * @var list<string>
     */
    public const EVENT_TYPES = [
        self::EVENT_IMPRESSION,
        self::EVENT_SELECTION,
    ];

    /**
     * SAKLAMA SÜRESİ (gün).
     *
     * Bu tablo kişisel veri tutar: "kim kime önerildi ve seçilmedi". Roadmap
     * Faz 9'un birinci riski, sürenin baştan tanımlanmazsa sonradan
     * tanımlanamamasıdır — bu sabit o riskin kapatılmasıdır.
     *
     * NEDEN 180: verinin tek tüketicisi değerlendirme döngüsü (kabul oranı,
     * sıralama kalitesi) ve o döngü mevsimlik okunuyor; iki çeyrek, bir
     * "önce/sonra" karşılaştırması için gereken en kısa pencere. Daha uzunu
     * ölçüme hiçbir şey katmadan kişisel veri biriktirmek olurdu.
     *
     * Bu sabit bugün bir ZORUNLULUK DEĞİL, bir SÖZDÜR: süreyi uygulayan
     * süpürücü ayrı bir iştir. `stale()` scope'u o süpürücünün hangi satırları
     * seçeceğini bugünden sabitliyor, böylece "hangi tarih kolonuna göre"
     * sorusu sonradan tartışılmıyor.
     */
    public const RETENTION_DAYS = 180;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_type',
        'recommendation_id',
        'card_id',
        'card_title',
        'actor_id',
        'task_description',
        'candidate_count',
        'candidates',
        'selected_user_id',
        'selected_user_name',
        'selected_rank',
        'selected_score',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function selectedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'selected_user_id');
    }

    /**
     * @param  Builder<RecommendationEvent>  $query
     * @return Builder<RecommendationEvent>
     */
    public function scopeImpressions(Builder $query): Builder
    {
        return $query->where('event_type', self::EVENT_IMPRESSION);
    }

    /**
     * @param  Builder<RecommendationEvent>  $query
     * @return Builder<RecommendationEvent>
     */
    public function scopeSelections(Builder $query): Builder
    {
        return $query->where('event_type', self::EVENT_SELECTION);
    }

    /**
     * Saklama süresini aşmış satırlar — bkz. RETENTION_DAYS.
     *
     * @param  Builder<RecommendationEvent>  $query
     * @return Builder<RecommendationEvent>
     */
    public function scopeStale(Builder $query): Builder
    {
        return $query->where('created_at', '<', Carbon::now()->subDays(self::RETENTION_DAYS));
    }

    /**
     * ÖNERİ KABUL ORANI — bu tablonun var olma sebebi olan soru.
     *
     * "Gösterilen kaç öneri listesinden en az bir kişi gerçekten atandı?"
     * Pay ve payda AYNI birimde: gösterim (recommendation_id), atama değil.
     * Bir listeden iki kişi atanırsa oran 2/1 olmaz — DISTINCT bunu
     * garantiliyor.
     *
     * Paydadan `recommendation_id IS NULL` satırları COUNT(DISTINCT) sayesinde
     * kendiliğinden düşüyor; onlar öneriden geçmemiş atamalardır (bkz.
     * migration, ŞEMA KARARI 1c) ve bu oranın konusu değildirler.
     *
     * TEK SORGU: tamamlanma kriteri "kabul oranı tek bir sorguyla
     * hesaplanabilmeli" diyor; iki COUNT tek SELECT içinde alınıyor.
     *
     * `rate`, hiç gösterim yoksa null — sıfıra bölmek yerine "ölçüm yok"
     * demek. 0.0 döndürmek "hiç kabul edilmedi" yalanı olurdu.
     *
     * @return array{impressions: int, accepted: int, rate: float|null}
     */
    public static function acceptanceRate(): array
    {
        $row = DB::table((new self)->getTable())
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN event_type = ? THEN recommendation_id END) AS impressions,'
                .' COUNT(DISTINCT CASE WHEN event_type = ? THEN recommendation_id END) AS accepted',
                [self::EVENT_IMPRESSION, self::EVENT_SELECTION]
            )
            ->first();

        $impressions = (int) ($row->impressions ?? 0);
        $accepted = (int) ($row->accepted ?? 0);

        return [
            'impressions' => $impressions,
            'accepted' => $accepted,
            'rate' => $impressions > 0 ? round($accepted / $impressions, 4) : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'candidates' => 'array',
            'candidate_count' => 'integer',
            'selected_rank' => 'integer',
            'selected_score' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
