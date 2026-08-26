<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ölü tabloyu düşürür.
 *
 * skill_user (2026_04_18_214953) ile user_skill (2026_03_08_000001) neredeyse
 * özdeş; uygulamanın tamamı user_skill kullanıyor. skill_user'a migration
 * dosyasının kendisi dışında tek bir referans yok (app/, resources/, routes/,
 * tests/, ai-engine/ üzerinde grep ile doğrulandı). Eloquent'in alfabetik
 * konvansiyon riski de kapalı: hem User::skills() hem Skill::users() tabloyu
 * açıkça 'user_skill' olarak veriyor, yani yanlışlıkla buraya düşen bir yol yok.
 *
 * Düşürmeden önce canlı veritabanında SELECT COUNT(*) FROM skill_user çalıştırıldı:
 * 0 satır. Veri kaybı yok.
 *
 * down() tabloyu orijinal şemasıyla birebir geri kurar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('skill_user');
    }

    public function down(): void
    {
        Schema::create('skill_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->foreignId('skill_id')->constrained()->onDelete('cascade');
            $table->integer('proficiency_level')->default(1);
            $table->timestamps();
        });
    }
};
