<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `messages.body` TEXT -> MEDIUMTEXT.
 *
 * NEDEN: kolon artık düz metin değil, `Crypt::encryptString()` zarfı tutuyor
 * (`Message::casts()`). Zarf metni büyütür: JSON + base64 sarmalı ~%33 şişme
 * artı sabit iv/mac/tag yükü getirir. Doğrulama kuralı `max:5000` KARAKTER;
 * UTF-8'de bir karakter 4 bayta kadar çıkabildiği için en kötü durum ~20 KB
 * düz metin -> ~36 KB ciphertext. TEXT'in sınırı 65.535 BAYT, yani en kötü
 * durumda sınırın ~%55'ine oturuyoruz.
 *
 * %55 "sığıyor" demektir ama tampon bırakmaz. Kolonun taşması sessiz bir
 * kesme (strict mod kapalıysa) ya da bir yazma hatası (açıksa) üretir; ilki
 * ciphertext'i KALICI olarak çözülemez yapar, çünkü MAC artık tutmaz ve
 * kesilen baytları geri getirecek bir şey yoktur. Bir kolon tipi genişletmek
 * bunun yanında bedavadır: MEDIUMTEXT 16 MB'a çıkar ve InnoDB'de her ikisi de
 * satır dışı saklanan BLOB ailesindendir, yani satır formatı değişmez.
 *
 * NEDEN SADECE MySQL: MEDIUMTEXT bir MySQL depolama sınıfıdır. SQLite (test
 * paketi, `phpunit.xml`) tiplemesi dinamiktir ve TEXT'in pratik bir uzunluk
 * sınırı yoktur (varsayılan SQLITE_MAX_LENGTH 1 GB); Laravel'in SQLite
 * grameri `mediumText`i zaten `text`e çevirir. Orada bu migration'ın
 * yapabileceği tek şey, hiçbir şey kazandırmayan bir tablo yeniden inşası
 * olurdu — `change()` SQLite'ta tabloyu kopyalayarak kurar ve `messages`
 * üzerinde korunması gereken bir index (`messages_conversation_id_created_at_index`,
 * `DatabaseIntegrityTest` tarafından denetleniyor) ile iki foreign key var.
 * Kazanç sıfır, risk sıfırdan büyük: dokunmuyoruz.
 *
 * Ham SQL kullanılıyor çünkü kolonun mevcut karakter seti ve collation'ı
 * (`utf8mb4` / `utf8mb4_unicode_ci`) MODIFY sırasında AÇIKÇA tekrarlanmalı;
 * atlanırsa MySQL tablo varsayılanına düşer ve ileride tablo varsayılanı
 * değişirse bu kolon sessizce onunla birlikte kayar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->onMySql()) {
            return;
        }

        DB::statement('ALTER TABLE `messages` MODIFY `body` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
    }

    /**
     * Geri alma DARALTMADIR ve daraltma veri kaybedebilir.
     *
     * TEXT'e dönerken 65.535 baytı aşan her satır kesilir; kesilen bir
     * ciphertext bir daha ASLA çözülemez. Bu yüzden önce ölçüyoruz: böyle bir
     * satır varsa migration sessizce veri bozmak yerine patlar.
     */
    public function down(): void
    {
        if (! $this->onMySql()) {
            return;
        }

        $tooLong = DB::table('messages')
            ->whereRaw('LENGTH(`body`) > 65535')
            ->count();

        if ($tooLong > 0) {
            throw new RuntimeException(
                "messages.body: {$tooLong} satır TEXT sınırını (65535 bayt) aşıyor. ".
                'Bu rollback onları sessizce keserdi ve kesilen ciphertext kalıcı olarak '.
                'çözülemez hale gelirdi. Rollback iptal edildi.'
            );
        }

        DB::statement('ALTER TABLE `messages` MODIFY `body` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
    }

    private function onMySql(): bool
    {
        return in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
