<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kart durumunu iki değerli `is_completed` bayrağından üç durumlu bir durum
 * makinesine taşır: todo / in_progress / done.
 *
 * `completed_at` bu fazın ölçülebilir kazancıdır: tamamlanma anının tek izi
 * bugüne kadar `cards.updated_at` idi ve o kolon başlık düzenlemesi dahil HER
 * yazmada eziliyordu. Ayrı bir damga olmadan lead time (created_at ->
 * completed_at) ve cycle time hesaplanamıyordu.
 *
 * GERİYE DOLDURMA: `is_completed = 1` olan satırlar `done` damgalanır ve
 * `completed_at` elde bulunan en iyi yaklaşıklıkla (`updated_at`) doldurulur.
 * Bu bir tahmindir ve öyle olduğu biliniyor — ondan öncesi için gerçek
 * tamamlanma anı hiç kaydedilmemişti.
 *
 * GEÇİŞ DÖNEMİ SÖZLEŞMESİ (bilerek böyle):
 * `is_completed` kolonu DÜŞÜRÜLMEDİ. Geçiş boyunca SQL seviyesinde "bitti mi"
 * sorusunun fiziksel cevabı hâlâ `is_completed`'dır; `status` ise aynı gerçeğin
 * üç durumlu alan seviyesindeki görünümüdür. İkisi Card modelinin `saving`
 * kancasında İKİ YÖNLÜ senkron tutulur (bkz. App\Models\Card::booted()).
 * Sebep: `cards` tablosuna modeli atlayarak ham SQL ile yazan çağrı yolları var
 * (örn. tests/Feature/EvalDatasetExportTest); `is_completed`'ı bugün düşürmek ya
 * da okumaları `status`'a çevirmek o yolları sessizce bozardı. Kolonun
 * düşürülmesi `status`'un tek yazan yol olduğu kanıtlandıktan sonraki bir işidir.
 *
 * `cards_sprint_id_is_completed_index` bu yüzden yerinde kalıyor
 * (bkz. tests/Feature/DatabaseIntegrityTest::indexProvider).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->enum('status', ['todo', 'in_progress', 'done'])
                ->default('todo')
                ->after('is_completed');

            $table->timestamp('completed_at')
                ->nullable()
                ->after('status');
        });

        DB::table('cards')
            ->where('is_completed', true)
            ->update([
                'status' => 'done',
                'completed_at' => DB::raw('updated_at'),
            ]);
    }

    /**
     * Şemayı birebir geri kurar: iki kolon da düşer, `is_completed` zaten hiç
     * dokunulmadığı için geri dönüşte veri kaybı yoktur — bu migration'ın
     * eklediği tek bilgi `completed_at` damgasıdır ve o da `updated_at`'ten
     * türetilmişti.
     *
     * FK içermeyen iki düz kolon olduğu için 2026_08_26_090100'deki MySQL
     * FK-index tuzağı (errno 1553) burada geçerli değil: düşen kolonların
     * hiçbiri bir foreign key'in tek dayanağı değil.
     */
    public function down(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->dropColumn(['status', 'completed_at']);
        });
    }
};
