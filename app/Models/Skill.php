<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $name
 * @property string $category 'hard'|'soft' (enum) — yeteneğin TÜRÜ
 * @property string|null $domain 'frontend'|'backend'|'devops'|... — yeteneğin ALANI, yoksa null
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\User> $users
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Card> $cards
 */
class Skill extends Model
{
    /**
     * `category` ve `domain` İKİ AYRI EKSEN, biri diğerinin alt kümesi değil:
     *   category → 'hard' | 'soft'  (yeteneğin türü; enum, zorunlu)
     *   domain   → 'frontend' | 'backend' | ...  (mühendislik alanı; nullable)
     * "Docker" hem 'hard' hem 'devops'tur; "Communication" 'soft'tur ve
     * hiçbir alana ait değildir — bu yüzden domain nullable.
     *
     * Alan sözlüğünün tek kaynağı ai-engine/data/skill_aliases.yaml içindeki
     * `domains` bloğu; SkillSeeder o sözlükten yazar.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'category', 'domain'];

    // Bu yeteneğe sahip olan kullanıcılar
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_skill')
            ->withPivot('proficiency_level') // 1-10 arası seviye
            ->withTimestamps();
    }

    // Bu yeteneği gerektiren kartlar (görevler)
    public function cards(): BelongsToMany
    {
        return $this->belongsToMany(Card::class, 'card_skill')
            ->withPivot('min_required_level')
            ->withTimestamps();
    }
}
