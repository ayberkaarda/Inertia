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

    protected $casts = [
        'due_date' => 'date',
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
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    // Kartın tamamlanması için gereken yetenekler
    public function requiredSkills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'card_skill')
            ->withPivot('min_required_level');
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
