<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property int $owner_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Board> $boards
 */
class Workspace extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'owner_id',
    ];

    public function boards(): HasMany
    {
        return $this->hasMany(Board::class);
    }
}
