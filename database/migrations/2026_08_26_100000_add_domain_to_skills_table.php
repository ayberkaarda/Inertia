<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `skills.domain` — yeteneğin ALANI (frontend, backend, devops, ...).
 *
 * NEDEN AYRI BİR KOLON, NEDEN `category`'YE EKLENMEDİ
 * `skills.category` bir enum: 'hard' | 'soft'. Bu, yeteneğin TÜRÜNÜ söyler —
 * ölçülebilir teknik bir beceri mi, yoksa davranışsal bir beceri mi. Alan
 * bilgisi (frontend/backend/devops) ise bambaşka bir eksen: yeteneğin hangi
 * mühendislik alanına ait olduğunu söyler. İkisi birbirini dışlamaz, biri
 * diğerinin alt kümesi de değildir — "Docker" hem 'hard' hem 'devops'tur,
 * "Communication" 'soft'tur ve hiçbir teknik alana ait değildir.
 *
 * Bu yüzden enum'a 'frontend' eklemek şemayı bozardı: 'hard' ile 'frontend'
 * arasında seçim yapmak zorunda kalırdık ve hangisini seçersek seçelim
 * diğer bilgiyi kaybederdik. İki eksen, iki kolon.
 *
 * NEDEN NULLABLE
 * Alanı OLMAYAN yetenek normaldir, eksik veri değildir. Seeder'daki
 * 'Communication', 'Teamwork', 'Adaptability' gibi soft yeteneklerin
 * mühendislik alanı yoktur; onlara zorla bir alan uydurmak, sonradan o
 * uydurmayı gerçek veri sanacak biri için tuzak olurdu. NULL burada
 * "bilinmiyor" değil, "yok" demektir.
 *
 * NEDEN ENUM DEĞİL, STRING
 * Alan sözlüğünün tek kaynağı `ai-engine/data/skill_aliases.yaml` içindeki
 * `domains` bloğu — kod gibi versiyonlanan, kod incelemesinden geçen bir
 * dosya. Sözlüğü bir de MySQL enum'una kopyalamak, iki kaynağın sessizce
 * ayrışacağı ve yeni bir alan eklemenin migration gerektireceği anlamına
 * gelirdi. String + index, sözlüğü tek yerde tutar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('skills', function (Blueprint $table) {
            $table->string('domain')->nullable()->after('category');

            // Alana göre filtreleme/gruplama bu kolonun tek kullanım biçimi;
            // düşük kardinaliteli ama seçici olmayan bir index değil, küçük
            // bir tabloda ucuz bir kolaylık.
            $table->index('domain');
        });
    }

    /**
     * `down()` GERÇEKTEN ÇALIŞIR — migrate → rollback → migrate döngüsüyle
     * doğrulandı (bkz. docs/MATCHING.md, "Taxonomy").
     *
     * Index kolondan ÖNCE düşürülüyor. MySQL bir kolonu, üzerindeki index'i
     * kendisi düşürerek bırakır; ama SQLite (testler orada koşmuyor olsa da
     * bu proje her iki sürücüyü de görüyor) bırakmaz ve kolon gidince arkada
     * kalan index tanımı rollback'i patlatır. Sırayı açıkça yazmak, down()'ı
     * sürücüden bağımsız hale getirir.
     */
    public function down(): void
    {
        Schema::table('skills', function (Blueprint $table) {
            $table->dropIndex(['domain']);
            $table->dropColumn('domain');
        });
    }
};
