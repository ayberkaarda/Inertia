<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kartı oluşturan kullanıcıyı (creator) kalıcı olarak kaydeder.
     *
     * NULL = "legacy kart, creator bilinmiyor" -> edit-task / delete-task
     * gate'leri bu kartlar için yalnızca admin'e izin verir.
     * Geçmiş kayıtlar için backfill YOK: creator hiç saklanmadığı için
     * doldurulacak güvenilir bir kaynak bulunmuyor.
     */
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->nullable()
                ->after('list_id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
