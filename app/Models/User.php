<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $avatar
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string $password
 * @property string $role 'admin'|'user'|'observer'
 * @property string|null $timezone IANA saat dilimi; null = config('app.timezone') (UTC).
 * @property string|null $remember_token
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read string $developer_title
 * @property-read string $talent_score
 * @property-read float|int $average_skill_level
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Skill> $active_skills
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Badge> $active_badges
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Workspace> $ownedWorkspaces
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Board> $boards
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Skill> $skills
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Badge> $badges
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Card> $tasks
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Card> $cards
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Notification> $notifications
 */
class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'timezone',
    ];

    protected $appends = ['developer_title', 'talent_score'];

    public function ownedWorkspaces(): HasMany
    {
        return $this->hasMany(Workspace::class, 'owner_id');
    }

    // withTimestamps(): board_user şeması timestamps() ile geldi ve
    // Board::users() tarafı zaten withTimestamps() kullanıyordu; bu taraf
    // (User::boards()) eksikti — user_skill'de görülenle aynı asimetri deseni.
    public function boards(): BelongsToMany
    {
        return $this->belongsToMany(Board::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    // 🌟 GÜNCELLENDİ: expires_at pivot tablosuna eklendi
    //
    // withTimestamps() DİKKAT: user_skill şeması ilk günden timestamps() ile
    // geldi ama HİÇBİR yazma yolu bu damgaları doldurmuyordu. Yetenek atamasının
    // TEK yazma yolu bu ilişki (attach/sync/updateExistingPivot) ve
    // withTimestamps() olmadan Eloquent created_at/updated_at'e dokunmuyor;
    // ApplySkillDecayJob'ın raw DB::table('user_skill')->update() çağrıları da
    // yazmıyor. Skill::users() tarafında withTimestamps() zaten vardı ama
    // uygulamada o yönden yazan bir çağıran yok, yani sızıntıyı kapatmıyordu.
    // created_at, Faz 3B'nin (AI değerlendirme veri seti) ön koşulu: bir
    // yeteneğin göreve ATANMADAN ÖNCE mi SONRA mı edinildiğini ancak bu damga
    // ayırt ettiriyor. Bu düzeltme yalnızca BUNDAN SONRAKİ yazmaları damgalar;
    // mevcut satırların created_at'i NULL kalır ve geriye dönük üretilemez.
    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'user_skill')
            ->withPivot(['proficiency_level', 'expires_at', 'tasks_completed'])
            ->withTimestamps();
    }

    // 🌟 YENİ: Sadece süresi dolmamış (aktif) yetenekleri getiren özellik
    public function getActiveSkillsAttribute()
    {
        return $this->skills()->where(function ($q) {
            $q->whereNull('user_skill.expires_at')
                ->orWhere('user_skill.expires_at', '>', now());
        })->get();
    }

    public function badges(): BelongsToMany
    {
        return $this->belongsToMany(Badge::class, 'badge_user')
            ->withPivot(['last_earned_at', 'expires_at'])
            ->withTimestamps();
    }

    // withTimestamps(): card_user şeması timestamps() ile geldi ama ne bu
    // ilişki ne de Card::users() onları dolduruyordu (o taraf da ayrıca
    // düzeltildi). created_at, Faz 3B'nin veri ön koşulu: bir yeteneğin göreve
    // atanmadan önce mi sonra mı edinildiğini ancak bu damga ayırt ettiriyor.
    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Card::class, 'card_user')
            ->withTimestamps();
    }

    public function cards(): BelongsToMany
    {
        return $this->belongsToMany(Card::class, 'card_user')
            ->withTimestamps();
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class)->orderBy('created_at', 'desc');
    }

    public function isAdmin()
    {
        return $this->role === 'admin';
    }

    public function isUser()
    {
        return $this->role === 'user';
    }

    public function getActiveBadgesAttribute()
    {
        return $this->badges()->wherePivot('expires_at', '>', now())->get();
    }

    public function getDeveloperTitleAttribute()
    {
        $badges = $this->active_badges;
        $count = $badges->count();

        if ($count == 0) {
            return 'Rookie (No Active Badges)';
        }

        $hasFrontend = $badges->where('category', 'frontend')->count() > 0;
        $hasBackend = $badges->where('category', 'backend')->count() > 0;

        $levelrole = 'Developer';
        if ($hasFrontend && $hasBackend) {
            $levelrole = 'Software Developer';
        } elseif ($hasFrontend) {
            $levelrole = 'Frontend Developer';
        } elseif ($hasBackend) {
            $levelrole = 'Backend Developer';
        }

        $level = '';
        if ($count <= 2) {
            $level = 'Junior ';
        } elseif ($count <= 5) {
            $level = 'Mid-Level ';
        } else {
            $level = 'Senior ';
        }

        return $level.$levelrole;
    }

    public function getTalentScoreAttribute()
    {
        $activeBadgesCount = $this->active_badges->count();
        $totalBadgesCount = $this->badges()->count();
        $expiredBadgesCount = $totalBadgesCount - $activeBadgesCount;

        if ($totalBadgesCount == 0) {
            return '1.0';
        }

        $score = 2.0 + ($activeBadgesCount * 1.5) + ($expiredBadgesCount * 0.3);

        if ($score > 9.9) {
            $score = 9.9;
        }

        return number_format($score, 1);
    }

    public function getAverageSkillLevelAttribute()
    {
        return $this->skills()->avg('proficiency_level') ?: 0;
    }

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
