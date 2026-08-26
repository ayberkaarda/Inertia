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
     * `body` durağan halde şifreli, `read_at` datetime.
     *
     * ------------------------------------------------------------------
     * `body` => 'encrypted'
     * ------------------------------------------------------------------
     * Kolon artık `Crypt::encryptString()` çıktısını tutuyor: veritabanı
     * dökümü, yedek artefaktı, `mysqldump` çıktısı ya da bir SELECT ile
     * kolonu okuyan herkes mesaj metnini değil, MAC'li bir zarf görür.
     * Anahtar `APP_KEY`; dolayısıyla bu koruma yalnızca VERİTABANINA erişimi
     * olup UYGULAMA ANAHTARINA erişimi olmayan tarafa karşıdır (çalınmış bir
     * dump, yanlış paylaşılmış bir yedek, DBA gözü). Uygulamayı çalıştıran
     * makineyi ele geçiren biri için bir şey değiştirmez.
     *
     * BU UÇTAN UCA ŞİFRELEME DEĞİL. Sunucu her mesajı düz metin olarak
     * görüyor: onu şifreleyen, çözen ve yayına düz metin koyan da o. Arayüzdeki
     * "TLS Secured" rozeti bu yüzden aynen kalıyor — rozeti "Encrypted"
     * yapmak, Faz 0.5'te düzeltilmiş bir yalanı geri getirmek olurdu.
     *
     * KISIT — sunucu tarafı sorgu: şifreli kolonda `WHERE body LIKE ...`,
     * `ORDER BY body` ya da bir FULLTEXT index artık çalışmaz (ciphertext
     * rastgeledir). Bugün böyle bir sorgu yok — tüm erişim Eloquent üzerinden;
     * ileride mesaj araması istenirse bu cast'in kaldırılması değil, ayrı bir
     * arama tasarımı gerekir.
     *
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
            'body' => 'encrypted',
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
