<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int|null $user_id Karti OLUSTURAN kisi; kolon eklenmeden onceki legacy kartlarda null.
 * @property string $title
 * @property string|null $description
 * @property int $position
 * @property int $complexity_level
 * @property int|null $estimated_hours
 * @property int|null $actual_hours
 * @property int $version
 * @property int|null $sprint_id
 * @property bool $is_completed
 * @property string|null $status Card::STATUS_* — todo / in_progress / done. Yalnızca HENÜZ KAYDEDİLMEMİŞ bir modelde null olabilir; kayıt sırasında booted() todo'ya sabitler.
 * @property \Illuminate\Support\Carbon|null $completed_at done'a İLK giriş anı; done değilken her zaman null.
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $creator
 * @property-read \App\Models\Sprint|null $sprint
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\User> $users
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Skill> $requiredSkills
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Badge> $badges
 */
class Card extends Model
{
    public const STATUS_TODO = 'todo';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_DONE = 'done';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_TODO, self::STATUS_IN_PROGRESS, self::STATUS_DONE];

    /**
     * Durum makinesinin izin verdiği geçişler.
     *
     * `done` BİLEREK terminal: oradan çıkış yok. Gerekçe kozmetik değil —
     * done'a girişin yan etkileri geri alınamaz:
     *  - SkillProgressionService::recordTaskCompletion() monotondur
     *    (tasks_completed artar, eşikte proficiency_level bir üste çıkar ve
     *    expires_at uzar); hiçbir telafi fonksiyonu yok.
     *  - BadgeAwardService::awardForCompletedTask() üyelik açısından idempotent
     *    ama HER çağrıda last_earned_at / expires_at tazeler; tekrarlı done
     *    geçişi rozeti süresiz canlı tutardı.
     * Geri geçişi bu iki yan etki telafi edilebilir hâle gelmeden açmak durum
     * makinesini bir XP pompasına çevirir. `todo <-> in_progress` serbesttir,
     * `-> done` tek yönlüdür.
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_TRANSITIONS = [
        self::STATUS_TODO => [self::STATUS_IN_PROGRESS, self::STATUS_DONE],
        self::STATUS_IN_PROGRESS => [self::STATUS_TODO, self::STATUS_DONE],
        self::STATUS_DONE => [],
    ];

    protected $fillable = [
        'user_id', 'title', 'description',
        'position', 'complexity_level', 'estimated_hours', 'actual_hours', 'version', 'sprint_id', 'is_completed',
        'status',
    ];

    // 'due_date' cast'i KALDIRILDI: cards tablosunda boyle bir kolon hic
    // olmadi (ne create_cards_table'da ne sonraki hicbir migration'da) ve
    // uygulamanin baska hicbir yerinde adi gecmiyordu. Var olmayan bir
    // kolona cast tanimlamak sessizce yaniltici: modele bakan "kartin bir
    // teslim tarihi var" saniyor. Kolon eklenirse cast de geri gelir.
    //
    // 'completed_at' BİLEREK fillable DEĞİL: değerini tek bir yer yazar —
    // aşağıdaki saving kancası. Dışarıdan (istek gövdesi, seeder, toplu
    // atama) enjekte edilebilseydi lead time ölçümü ilk günden yalan olurdu.
    protected $casts = [
        'is_completed' => 'boolean',
        'completed_at' => 'datetime',
    ];

    /**
     * `status` <-> `is_completed` İKİ YÖNLÜ senkronu ve `completed_at` damgası.
     *
     * Geçiş dönemi sözleşmesi (bkz. 2026_08_26_130000 migration'ı):
     *  - Değişmez: `status === done`  <=>  `is_completed === true`  <=>
     *    `completed_at !== null`.
     *  - `status` verilmişse o kazanır (yeni yol).
     *  - Yalnızca `is_completed` verilmişse eski yol kabul edilir ve `status`
     *    ona uydurulur (true -> done, false -> todo). Eski çağrı yolları ve
     *    mevcut testler bu sayede tek satır bile değişmeden çalışmaya devam eder.
     *  - `completed_at` yalnızca done'a İLK girişte damgalanır; zaten doluysa
     *    ASLA tazelenmez. Yan etkilerin "ilk giriş" koşulu (CompleteTaskAction)
     *    tam olarak bu alana bakar.
     *
     * SINIR — ham SQL bu katmanı atlar. `DB::table('cards')->insert/update(...)`
     * ile yazılan satırlarda kanca çalışmaz, dolayısıyla `status` DB
     * varsayılanında (`todo`) kalabilirken `is_completed = 1` olabilir. SQL
     * seviyesindeki "bitti mi" okumalarının bu yüzden `is_completed` üzerinde
     * kalması gerekiyor; `status` alan seviyesinin görünümüdür.
     */
    protected static function booted(): void
    {
        static::saving(function (self $card): void {
            $statusProvided = $card->isDirty('status');
            $flagProvided = $card->isDirty('is_completed');

            if ($statusProvided) {
                $card->is_completed = $card->status === self::STATUS_DONE;
            } elseif ($flagProvided) {
                $card->status = $card->is_completed ? self::STATUS_DONE : self::STATUS_TODO;
            } elseif ($card->status === null) {
                // Ne biri ne öteki verilmiş: yeni kart todo doğar. (DB
                // varsayılanı da todo, ama bellekteki model null kalmasın.)
                $card->status = self::STATUS_TODO;
                $card->is_completed = false;
            }

            if ($card->status === self::STATUS_DONE) {
                if ($card->completed_at === null) {
                    $card->completed_at = $card->freshTimestamp();
                }
            } else {
                $card->completed_at = null;
            }
        });
    }

    /**
     * Durum makinesinin kapısı. `done` terminaldir — gerekçe
     * ALLOWED_TRANSITIONS docblock'unda.
     */
    public static function canTransitionTo(?string $from, string $to): bool
    {
        if (! in_array($to, self::STATUSES, true)) {
            return false;
        }

        return in_array($to, self::ALLOWED_TRANSITIONS[$from ?? self::STATUS_TODO] ?? [], true);
    }

    public function isDone(): bool
    {
        return $this->status === self::STATUS_DONE;
    }

    // Kartı oluşturan kullanıcı (creator).
    // Dikkat: aşağıdaki users() pivot ilişkisi "karta ATANAN" kişilerdir,
    // bu ilişki ise "kartı OLUŞTURAN" tek kişidir. İsimler bilerek ayrıldı.
    // NULL olabilir: user_id kolonu eklenmeden önce oluşturulmuş legacy kartlar.
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    // İŞTE EKSİK OLAN VE YENİ EKLEDİĞİMİZ KISIM BURASI:
    // Bu karta atanan kullanıcıları getirir (Many-to-Many)
    //
    // withTimestamps() DİKKAT: card_user şeması timestamps() ile geldi ama bu
    // ilişki onları doldurmuyordu; attach()/sync() ile atama yapılan görevlerde
    // card_user.created_at NULL kalıyordu. Faz 3B'nin (AI değerlendirme veri
    // seti) ön koşulu tam olarak bu damga: bir yeteneğin görev ATANMADAN ÖNCE mi
    // SONRA mı edinildiğini yalnızca bu created_at ayırt ettiriyor (bkz.
    // JoinTaskAction — katılınca sprint'in skill'leri otomatik ekleniyor,
    // sızıntıyı dışlamak için atama tarihi gerekiyor). Aynı asimetri
    // User::tasks()/cards() tarafında da vardı, orası da düzeltildi. Bu düzeltme
    // yalnızca BUNDAN SONRAKİ yazmaları damgalar; daha önce yazılmış satırların
    // created_at'i NULL kalır (düzeltme anında card_user'da 0 satır vardı, yani
    // geriye dönük kayıp yok — o tarihten sonraki her atama damgalı).
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    // Kartın tamamlanması için gereken yetenekler
    //
    // withTimestamps(): card_skill şeması timestamps() ile geldi ve
    // Skill::cards() tarafı zaten withTimestamps() kullanıyordu; bu taraf
    // (Card::requiredSkills()) eksikti. user_skill'de görülen aynı asimetri
    // deseni — iki yönden biri damgalıyor, diğeri damgalamıyor.
    public function requiredSkills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'card_skill')
            ->withPivot('min_required_level')
            ->withTimestamps();
    }

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    public function badges(): BelongsToMany
    {
        return $this->belongsToMany(Badge::class);
    }

    /**
     * Akıllı Eşleştirme (Smart Matching)
     * Bu karta atanan kullanıcının uyum skorunu hesaplar.
     */
    public function calculateMatchScore(User $user)
    {
        $required = $this->requiredSkills;
        $userSkills = $user->skills->pluck('pivot.proficiency_level', 'id');

        if ($required->isEmpty()) {
            return 100;
        }

        $totalMatch = 0;
        foreach ($required as $skill) {
            $userLevel = $userSkills[$skill->id] ?? 0;
            // Kullanıcı seviyesi / Gereken seviye oranı (max 1 olacak şekilde)
            $totalMatch += min(1, $userLevel / $skill->pivot->min_required_level);
        }

        return round(($totalMatch / $required->count()) * 100, 2);
    }
}
