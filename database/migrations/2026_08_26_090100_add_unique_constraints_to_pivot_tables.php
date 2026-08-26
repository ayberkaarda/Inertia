<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pivot tablolarında mükerrer satırı veritabanı seviyesinde imkânsız kılar.
 *
 * Neden gerekli: attach() çift çağrıldığında Eloquent kontrol yapmaz, ikinci bir
 * satır yazar. user_skill'de bu sadece "çirkin" değil, YANLIŞ sonuç üretiyordu:
 * ApplySkillDecayJob pivot satırlarını tek tek gezdiği için aynı (user, skill)
 * çiftinin iki satırı gerçek anlamda ÇİFT decay yiyordu ve
 * User::getAverageSkillLevelAttribute() ortalamayı mükerrer satır üzerinden
 * alıyordu.
 *
 * Uygulanmadan önce canlı veritabanında GROUP BY ... HAVING COUNT(*) > 1 ile
 * mükerrer satır ölçüldü: user_skill 0, card_user 0.
 *
 * badge_user BİLEREK KAPSAM DIŞI. Denetimin tespiti doğrulandı — composite
 * anahtar gerçekten hiç uygulanmamış: 2026_04_30_072220_create_badges_table
 * tabloyu $table->id() ile oluşturuyor, sonraki
 * 2026_05_04_093542_create_final_badge_pivot_tables ise primary(['badge_id',
 * 'user_id']) denemesini `if (! Schema::hasTable('badge_user'))` koşuluna
 * sarmış; tablo o noktada zaten var olduğu için blok hiç çalışmamış. Canlı
 * şemada da PRIMARY(id) ve iki tekil FK index'i dışında bir şey yok.
 *
 * Buna rağmen unique EKLENMEDİ, çünkü mükerrer (user_id, badge_id) satırı
 * burada kaza değil, YÜRÜRLÜKTEKİ DAVRANIŞ: Api\TalentMatrixController "learning
 * path" listesini aynı rozetin birden çok kez kazanılabildiği varsayımıyla
 * kuruyor ve öğe id'sini `badge->id.'-'.$historyIndex` olarak üretiyor;
 * QueryEfficiencyTest::test_talent_matrix_badge_history_ids_are_deterministic_and_unique
 * de tam olarak bu senaryoyu (aynı rozetin ikinci satırı) kurup sonuçta 3 öğe
 * bekliyor. Unique eklemek o testi ve arkasındaki ürün kararını tek taraflı
 * değiştirmek olurdu — "aynı rozet birden çok kez kazanılabilir mi, yoksa
 * last_earned_at güncellenmeli mi" sorusu şema değil ürün kararı.
 */
return new class extends Migration
{
    /**
     * [tablo, unique index adı, unique kolonlar, FK index adı, FK kolonu]
     *
     * @var list<array{0:string,1:string,2:array<int,string>,3:string,4:string}>
     */
    private array $constraints = [
        ['user_skill', 'user_skill_user_id_skill_id_unique', ['user_id', 'skill_id'], 'user_skill_user_id_foreign', 'user_id'],
        ['card_user', 'card_user_card_id_user_id_unique', ['card_id', 'user_id'], 'card_user_card_id_foreign', 'card_id'],
    ];

    public function up(): void
    {
        foreach ($this->constraints as [$table, $uniqueName, $columns]) {
            Schema::table($table, function (Blueprint $blueprint) use ($uniqueName, $columns) {
                $blueprint->unique($columns, $uniqueName);
            });
        }
    }

    /**
     * down() hakkında — bu tuzağa bir kez düşüldü, kayda geçiyor: MySQL, unique
     * index'in EN SOLDAKİ kolonu bir foreign key'in kolonuysa, o FK için daha
     * önce otomatik açtığı tek kolonluk index'i artık gereksiz sayıp DÜŞÜRÜYOR
     * (unique index FK'yi zaten karşılıyor). Sonuç: naif bir down(), yani sadece
     * dropUnique(), "Cannot drop index ...: needed in a foreign key constraint"
     * (errno 1553) ile patlıyor. Bu yüzden down() önce FK'nin ihtiyaç duyduğu tek
     * kolonluk index'i geri kuruyor, sonra unique'i düşürüyor. Index hâlâ
     * duruyorsa (ör. bu davranışı göstermeyen SQLite) tekrar oluşturulmuyor.
     */
    public function down(): void
    {
        foreach (array_reverse($this->constraints) as [$table, $uniqueName, , $fkIndexName, $fkColumn]) {
            if (! in_array($fkIndexName, Schema::getIndexListing($table), true)) {
                Schema::table($table, function (Blueprint $blueprint) use ($fkIndexName, $fkColumn) {
                    $blueprint->index($fkColumn, $fkIndexName);
                });
            }

            Schema::table($table, function (Blueprint $blueprint) use ($uniqueName) {
                $blueprint->dropUnique($uniqueName);
            });
        }
    }
};
