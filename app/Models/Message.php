<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $conversation_id
 * @property int $sender_id
 * @property string $body
 * @property \Illuminate\Support\Carbon|null $read_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Conversation $conversation
 * @property-read \App\Models\User $sender
 */
class Message extends Model
{
    protected $fillable = ['conversation_id', 'sender_id', 'body', 'read_at'];

    /**
     * `read_at` bilinçli olarak datetime'a cast ediliyor.
     *
     * Cast olmadan bu kolon istemciye veritabanının ham "Y-m-d H:i:s" metni
     * olarak gidiyordu: saat dilimi bilgisi taşımayan, ayrıştırılamaz bir
     * damga. Cast ile `created_at` gibi UTC ISO 8601 olarak serileşir; böylece
     * ilk sayfa yükünde gelen okundu damgası ile MessagesRead olayının
     * taşıdığı damga aynı biçimde olur ve istemci hiçbir yerde kendi saatinden
     * damga uydurmak zorunda kalmaz.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
