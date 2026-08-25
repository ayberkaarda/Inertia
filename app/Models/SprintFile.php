<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $sprint_id
 * @property int $user_id
 * @property string $file_name
 * @property string $file_path
 * @property string|null $file_type
 * @property string|null $file_size
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Sprint $sprint
 * @property-read \App\Models\User $uploader
 */
class SprintFile extends Model
{
    protected $guarded = [];

    /**
     * Dosyalar private diskte (storage/app/private) tutuluyor ve indirme yalnızca
     * dropbox.download endpoint'inden yapılıyor. Bu yüzden dahili depolama yolunun
     * Inertia props'u ile tarayıcıya sızmasına gerek yok.
     */
    protected $hidden = ['file_path'];

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
