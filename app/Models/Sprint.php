<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $status 'planned'|'active'|'completed'|'expired' (enum)
 * @property string|null $end_date date kolonu; modelde cast YOK, ham string doner.
 * @property string|null $required_skill
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Card> $tasks
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\SprintFile> $files
 */
class Sprint extends Model
{
    protected $fillable = ['name', 'status', 'end_date', 'required_skill'];

    // Bir sprintin birden çok görevi (Card) olur
    public function tasks(): HasMany
    {
        return $this->hasMany(Card::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(SprintFile::class);
    }
}
