<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ölü kolonu düşürür.
 *
 * messages.is_read, read_at (2026_05_18_141440) eklendiğinde işlevsiz kaldı.
 * Faz 0.5'te Message::$fillable listesinden çıkarıldı ama kolon şemada durmaya
 * devam etti; her INSERT'te sessizce default 0 yazılıyordu ve "okundu" bilgisi
 * artık read_at'te tutulduğu için bu kolon kalıcı olarak yanlış (her zaman 0)
 * bir ikinci kaynak oluşturuyordu.
 *
 * Kullanım araması: 'is_read' dizesi app/, resources/, routes/, tests/ ve
 * database/ altında SIFIR kez geçiyor — tek eşleşme onu oluşturan migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('is_read');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('is_read')->default(false);
        });
    }
};
