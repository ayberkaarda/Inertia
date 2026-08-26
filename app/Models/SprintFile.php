<?php

namespace App\Models;

use App\Observers\SprintFileObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $sprint_id
 * @property int $user_id
 * @property string $file_name
 * @property string $file_path
 * @property string|null $file_type
 * @property int|null $file_size
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Sprint $sprint
 * @property-read \App\Models\User $uploader
 */
#[ObservedBy([SprintFileObserver::class])]
class SprintFile extends Model
{
    /**
     * Was $guarded = [], i.e. every column mass assignable including the
     * primary key, sprint_id and user_id. Nothing exploited it today
     * (DropboxController builds the attribute array by hand rather than
     * passing request data through), but an allow-list costs nothing and
     * removes the possibility that a future `create($request->all())` lets a
     * caller plant a row against someone else's sprint or under someone
     * else's name.
     *
     * file_path is on the list because the controller sets it from the value
     * Storage returned, never from input.
     *
     * @var list<string>
     */
    protected $fillable = [
        'sprint_id',
        'user_id',
        'file_name',
        'file_path',
        'file_type',
        'file_size',
    ];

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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
    }
}
