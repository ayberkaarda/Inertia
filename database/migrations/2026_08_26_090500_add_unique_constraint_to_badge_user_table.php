<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * badge_user pivotuna (user_id, badge_id) unique constraint ekler.
 *
 * Karar: 2026_08_26_090100_add_unique_constraints_to_pivot_tables.php
 * badge_user'ı bilerek kapsam dışı bırakmıştı çünkü o zaman
 * TalentMatrixController mükerrer (user_id, badge_id) satırının VAR
 * OLABİLECEĞİ varsayımıyla yazılmıştı (id üretimi badge->id.'-'.$historyIndex).
 * Bu varsayım yeniden incelendi: uygulamadaki TÜM yazma yolları zaten tek-satır
 * semantiği uyguluyor —
 *   - BadgeAwardService::awardForCompletedTask() syncWithoutDetaching kullanıyor
 *     (mevcut pivot satırını günceller, yeni satır açmaz),
 *   - UserManagementController rozet atamasında sync() kullanıyor.
 * Mükerrer satır üreten gerçek bir kod yolu yok; sadece testler bunu raw
 * DB::table('badge_user')->insert() ile kurgulamıştı. Pivot şeması
 * (last_earned_at, expires_at) zaten "bir kullanıcı bir rozeti bir kez taşır,
 * süresi yenilenir" modeli için tasarlanmış. Bu yüzden artık unique ekleniyor.
 *
 * Dedup: canlı veritabanında bu tabloda 0 satır olduğu doğrulandı, ama başka
 * ortamlarda (eski dump, yerel kopya) mükerrer satır kalmış olabilir. up()
 * önce her (user_id, badge_id) çifti için last_earned_at'i en yeni olan satırı
 * tutup fazlalıkları siliyor, sonra unique'i ekliyor.
 */
return new class extends Migration
{
    private string $uniqueName = 'badge_user_user_id_badge_id_unique';

    private string $fkIndexName = 'badge_user_user_id_foreign';

    private string $fkColumn = 'user_id';

    public function up(): void
    {
        $this->dedupeDuplicateBadgeRows();

        Schema::table('badge_user', function (Blueprint $blueprint) {
            $blueprint->unique(['user_id', 'badge_id'], $this->uniqueName);
        });
    }

    /**
     * down() hakkında — bkz. 2026_08_26_090100_add_unique_constraints_to_pivot_tables.php:
     * MySQL, unique index'in en soldaki kolonu (user_id) bir foreign key
     * kolonuysa, o FK için daha önce otomatik açtığı tek kolonluk index'i
     * (badge_user_user_id_foreign) artık gereksiz sayıp DÜŞÜRÜYOR (unique index
     * FK'yi zaten karşılıyor). Naif bir down(), yani sadece dropUnique(),
     * "Cannot drop index ...: needed in a foreign key constraint" (errno 1553)
     * ile patlıyor. Bu yüzden down() önce FK'nin ihtiyaç duyduğu tek kolonluk
     * index'i geri kuruyor, sonra unique'i düşürüyor. Index hâlâ duruyorsa
     * (ör. bu davranışı göstermeyen SQLite) tekrar oluşturulmuyor.
     */
    public function down(): void
    {
        if (! in_array($this->fkIndexName, Schema::getIndexListing('badge_user'), true)) {
            Schema::table('badge_user', function (Blueprint $blueprint) {
                $blueprint->index($this->fkColumn, $this->fkIndexName);
            });
        }

        Schema::table('badge_user', function (Blueprint $blueprint) {
            $blueprint->dropUnique($this->uniqueName);
        });
    }

    /**
     * Her (user_id, badge_id) çifti için last_earned_at'i en yeni olan satırı
     * tutar, geri kalanları siler. last_earned_at eşitse (ya da her ikisi de
     * null ise) id'si en büyük (en son eklenen) satır tutulur.
     */
    private function dedupeDuplicateBadgeRows(): void
    {
        $duplicatePairs = DB::table('badge_user')
            ->select('user_id', 'badge_id')
            ->groupBy('user_id', 'badge_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicatePairs as $pair) {
            $rows = DB::table('badge_user')
                ->where('user_id', $pair->user_id)
                ->where('badge_id', $pair->badge_id)
                ->orderByDesc('last_earned_at')
                ->orderByDesc('id')
                ->get(['id']);

            $idsToDelete = $rows->pluck('id')->skip(1)->values()->all();

            if (! empty($idsToDelete)) {
                DB::table('badge_user')->whereIn('id', $idsToDelete)->delete();
            }
        }
    }
};
