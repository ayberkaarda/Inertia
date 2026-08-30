<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property int|null $user_id Sprint'i OLUSTURAN kisi; kolon eklenmeden onceki legacy sprintlerde null. Salt koken kaydi, yetkide KULLANILMAZ (ADR-0012).
 * @property string $status 'planned'|'active'|'completed'|'expired' (enum)
 * @property \Illuminate\Support\Carbon|null $start_date
 * @property \Illuminate\Support\Carbon|null $end_date
 * @property string|null $required_skill
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $creator
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Card> $tasks
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\SprintFile> $files
 */
class Sprint extends Model
{
    protected $fillable = ['name', 'user_id', 'status', 'start_date', 'end_date', 'required_skill'];

    /**
     * end_date daha once cast'siz duruyordu: PHP tarafinda ham string
     * geliyor, tarih aritmetigi gereken her yerde yeniden ayristiriliyordu.
     * Iki tarih ucu da artik date.
     *
     * Bicim BILEREK 'date:Y-m-d': ciplak 'date' cast'i JSON'a
     * "2026-09-01T00:00:00.000000Z" olarak seriye giriyor ve bu, kolonu
     * dogrudan basan / <input type="date"> value'suna veren mevcut React
     * ekranlarini (Sprints/Index, Dashboard) bozardi. Y-m-d ile HTTP
     * govdesi bugunku ham string ile birebir ayni kaliyor; degisen tek sey
     * PHP tarafinin artik Carbon almasi.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    // Sprint'i OLUSTURAN kullanici.
    // Dikkat: sprint'e "katilan" kisiler bu ilişki degil, gorevler (Card)
    // uzerinden card_user pivotunda duruyor; isimler bilerek ayri.
    // NULL olabilir: user_id kolonu eklenmeden once acilmis legacy
    // sprintler (backfill YAPILMADI, bkz. migration docblock'u).
    //
    // YETKIDE KULLANILMIYOR — BILEREK (ADR-0012). cards.user_id'nin aksine bu
    // kolon salt koken/audit kaydidir: sprint yonetimi (store/update/destroy/
    // updateStatus) 'create-sprint' gate'iyle admin'e baglidir ve sahiplik
    // kurali degerlendirildikten sonra REDDEDILDI. Bir yetki kontrolunun bu
    // kolona bakmaya baslamasi o ADR'yi yeniden acmak demektir.
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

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
