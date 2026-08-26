<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kullanıcı başına saat dilimi. Denetimdeki tutarsızlık: config/app.php UTC
 * diyor, uygulama tarafındaki bazı yorumlar Europe/Istanbul varsayıyor ve
 * Message::getTimeAttribute() gibi yerlerde format('H:i') kullanıcıya ham UTC
 * gösteriyor.
 *
 * Bu migration YALNIZCA şema + model desteği getiriyor: kolon nullable ve
 * varsayılanı null. null = "tercih belirtilmemiş", okuyan taraf config('app.timezone')
 * (UTC) kullanmalı. Sunum katmanı (controller/frontend dönüşümü) bilerek KAPSAM
 * DIŞI — burada sadece veriyi tutacak yer hazırlanıyor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('timezone')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
