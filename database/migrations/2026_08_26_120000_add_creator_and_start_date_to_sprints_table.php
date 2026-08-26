<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * sprints tablosuna OLUSTURAN (user_id) ve BASLANGIC TARIHI (start_date) ekler.
 *
 * Neden:
 *  - user_id: sprint'in sahibi hicbir yerde ifade edilemiyordu. Bu yuzden
 *    yetkilendirme kalici olarak "yalnizca admin"e mahkumdu; "sprint'i acan
 *    kisi kendi sprint'ini duzenleyebilir" gibi bir kural yazilamiyordu,
 *    cunku yazilacak kolon yoktu. Kolon zemini burada hazirlaniyor;
 *    SprintPolicy / Gate kurallari BILEREK bu turda degistirilmedi -
 *    yetki degisikligi ayri bir urun karari.
 *  - start_date: yalnizca end_date vardi. Sprint suresi, gecen sure yuzdesi
 *    ve velocity gibi her hesap iki uc gerektiriyor; baslangic olmadan
 *    "sprint'in %60'i gecti" turu her ifade tahmin olurdu.
 *
 * BACKFILL YOK. Kolon eklenmeden once olusturulmus sprintlerde olusturan
 * bilgisi hicbir yerde saklanmadi; uydurmak yerine NULL birakiliyor.
 * cards.user_id icin de ayni karar verilmisti (bkz.
 * 2026_08_25_161001_add_user_id_to_cards_table).
 *
 * down() notu: buradaki user_id tek kolonluk bir FK; hicbir unique/bilesik
 * index'in en solunda degil. Yani 2026_08_26_090100_add_unique_constraints_
 * to_pivot_tables'taki MySQL tuzagi (unique index FK'nin index'ini yutuyor,
 * naif dropUnique errno 1553 veriyor) bu tabloda olusmuyor:
 * dropConstrainedForeignId once FK'yi, sonra kolonu dusuruyor ve geriye
 * ihtiyac duyulan bir index kalmiyor. Yine de asagida sema kontrolu var,
 * boylece down() kismi bir up()'tan sonra da calisir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sprints', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->nullable()
                ->after('name')
                ->constrained('users')
                ->nullOnDelete();

            $table->date('start_date')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('sprints', function (Blueprint $table) {
            if (Schema::hasColumn('sprints', 'start_date')) {
                $table->dropColumn('start_date');
            }

            if (Schema::hasColumn('sprints', 'user_id')) {
                $table->dropConstrainedForeignId('user_id');
            }
        });
    }
};
