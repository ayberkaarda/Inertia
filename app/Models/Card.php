<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $list_id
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
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\BoardList $boardList
 * @property-read \App\Models\User|null $creator
 * @property-read \App\Models\Sprint|null $sprint
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\User> $users
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Skill> $requiredSkills
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Badge> $badges
 */
class Card extends Model
{
    protected $fillable = [
        'list_id', 'user_id', 'title', 'description',
        'position', 'complexity_level', 'estimated_hours', 'actual_hours', 'version', 'sprint_id', 'is_completed',
    ];

    // 'due_date' cast'i KALDIRILDI: cards tablosunda boyle bir kolon hic
    // olmadi (ne create_cards_table'da ne sonraki hicbir migration'da) ve
    // uygulamanin baska hicbir yerinde adi gecmiyordu. Var olmayan bir
    // kolona cast tanimlamak sessizce yaniltici: modele bakan "kartin bir
    // teslim tarihi var" saniyor. Kolon eklenirse cast de geri gelir.
    protected $casts = [
        'is_completed' => 'boolean',
    ];

    // Kartın ait olduğu liste
    public function boardList(): BelongsTo
    {
        return $this->belongsTo(BoardList::class, 'list_id');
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
    // yalnızca BUNDAN SONRAKİ yazmaları damgalar; mevcut satırların created_at'i
    // NULL kalır (şu an card_user'da 0 satır olduğu için kayıp yok).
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
