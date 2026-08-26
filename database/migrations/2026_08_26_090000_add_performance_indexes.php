<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Denetimde tam tarama (full scan) adayı olarak ölçülen dört sorgu yolu için
 * index'ler. Her biri gerçek bir çağıranla eşleşiyor:
 *
 *  - messages(conversation_id, created_at) : sohbet penceresi mesajları
 *    konuşmaya göre süzüp tarihe göre sıralıyor. Var olan tekil
 *    messages_conversation_id_foreign index'i sıralamayı karşılamıyordu,
 *    sıralama için ayrıca filesort gerekiyordu.
 *  - cards(sprint_id, is_completed)        : dashboard'un "sprintteki açık /
 *    tamamlanmış görev" süzgeçleri.
 *  - sprints(status, end_date)             : ExpireSprintsJob her 15 dakikada bir
 *    status + end_date üzerinden tarıyor; sprints tablosunda PRIMARY dışında HİÇ
 *    index yoktu.
 *  - user_skill(expires_at)                : ApplySkillDecayJob'ın chunk taraması.
 *
 * Index adları açıkça veriliyor ki down() tahmine dayanmasın.
 *
 * down() hakkında — MySQL davranışı, bu tuzağa bir kez düşüldü, kayda geçiyor:
 * bileşik bir index'in EN SOLDAKİ kolonu bir foreign key'in kolonuysa, MySQL o FK
 * için daha önce otomatik açtığı tek kolonluk index'i artık gereksiz sayıp
 * DÜŞÜRÜYOR (yeni index FK'yi zaten karşılıyor). Somut sonuç: messages'ta
 * messages_conversation_id_foreign, cards'ta cards_sprint_id_foreign index'leri
 * bu migration uygulanınca yok oldu. Dolayısıyla naif bir down() — sadece
 * dropIndex — "Cannot drop index ...: needed in a foreign key constraint"
 * (errno 1553) ile patlıyor. down() bu yüzden önce FK'nin ihtiyaç duyduğu tek
 * kolonluk index'i geri kuruyor, sonra bileşik index'i düşürüyor.
 *
 * Hem up() hem down() var/yok kontrolü yapıyor: bu davranışı göstermeyen
 * sürücülerde (SQLite) fazladan index oluşturulmuyor, ve yarım kalmış bir
 * koşumdan sonra tekrar çalıştırmak patlamıyor.
 */
return new class extends Migration
{
    /**
     * [tablo, index adı, index kolonları, FK index adı (yoksa null), FK kolonu]
     *
     * @var list<array{0:string,1:string,2:array<int,string>,3:string|null,4:string|null}>
     */
    private array $indexes = [
        ['messages', 'messages_conversation_id_created_at_index', ['conversation_id', 'created_at'], 'messages_conversation_id_foreign', 'conversation_id'],
        ['cards', 'cards_sprint_id_is_completed_index', ['sprint_id', 'is_completed'], 'cards_sprint_id_foreign', 'sprint_id'],
        ['sprints', 'sprints_status_end_date_index', ['status', 'end_date'], null, null],
        ['user_skill', 'user_skill_expires_at_index', ['expires_at'], null, null],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$table, $name, $columns]) {
            if (in_array($name, Schema::getIndexListing($table), true)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name, $columns) {
                $blueprint->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes) as [$table, $name, , $fkIndexName, $fkColumn]) {
            if ($fkIndexName !== null && $fkColumn !== null
                && ! in_array($fkIndexName, Schema::getIndexListing($table), true)) {
                Schema::table($table, function (Blueprint $blueprint) use ($fkIndexName, $fkColumn) {
                    $blueprint->index($fkColumn, $fkIndexName);
                });
            }

            if (! in_array($name, Schema::getIndexListing($table), true)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropIndex($name);
            });
        }
    }
};
