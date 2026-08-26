<?php

use App\Jobs\ApplySkillDecayJob;
use App\Jobs\BackupDatabaseJob;
use App\Jobs\ExpireSprintsJob;
use App\Jobs\SweepOrphanVaultFilesJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Zaman motorları
|--------------------------------------------------------------------------
| Bu iki iş eskiden istek güdümlüydü (SprintController::index ve
| Api\DashboardController::index içinde). Artık scheduler tetikliyor;
| docker-compose'daki `scheduler` servisi `php artisan schedule:work` koşuyor,
| `queue` servisi de kuyruğu işliyor.
|
| withoutOverlapping(): önceki koşum hâlâ sürüyorsa yenisi başlatılmaz.
| onOneServer(): ikisi de GLOBAL yazma yapıyor; çok sunuculu kurulumda aynı
| dakikada yalnızca bir sunucu tetiklemeli. Kilit için atomik cache sürücüsü
| gerekiyor — bu projede CACHE_STORE=redis olduğu için uygun.
*/

// Her 15 dakika. Expiry sınırı gün bazlı (whereDate end_date < bugün), yani
// durum yalnızca gece yarısı değişiyor; günde bir koşum işlevsel olarak
// yeterdi ama scheduler o tek dakikayı kaçırırsa bütün gün expire olmaz.
// 15 dakikalık kendini onaran bir aralık, gece yarısı sonrası görünür
// bayatlığı <=15 dakikayla sınırlıyor ve maliyeti indeksli tek bir UPDATE.
Schedule::job(new ExpireSprintsJob)
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Saatlik. Paslanma pencereleri 15/30 GÜN olduğu için 1 saatlik gecikme en kısa
// pencerenin %0.3'ü — pratikte görünmez. Buna karşılık job tüm user_skill pivot
// tablosunu tarıyor, o yüzden dakikalık koşum gereksiz yük olurdu.
Schedule::job(new ApplySkillDecayJob)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Günlük, KURU ÇALIŞMA (dry-run). Sweeper diskte olup sprint_files'ta karşılığı
// olmayan dosyaları arıyor; varsayılan yapıcı $delete = false demek, yani
// zamanlanmış koşum hiçbir şey silmez, yalnızca log'a bir rapor satırı yazar.
// Silme bilinçli bir insan kararı olmalı çünkü yanlış bir eşleşme veri kaybıdır;
// gerekçenin tamamı SweepOrphanVaultFilesJob docblock'unda. Elle silmek için:
//   php artisan tinker --execute="dispatch_sync(new App\Jobs\SweepOrphanVaultFilesJob(delete: true));"
//
// Sıklık günlük: yetim dosya bir doğruluk sorunu değil, disk sızıntısı. Bir
// günlük gecikmenin maliyeti en fazla bir günlük yetim birikimi.
Schedule::job(new SweepOrphanVaultFilesJob)
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Yedekleme
|--------------------------------------------------------------------------
| docs/AUDIT.md (2.2): `database.sqlite.bak` bozuk ve KURTARILAMAZ. Bu proje
| veri kaybini bir kez yasadi ve bu ise kadar hicbir yedegi yoktu -- MySQL
| verisi tek bir Docker adlandirilmis biriminde, ikinci bir kopyasi hicbir
| yerde. BackupDatabaseJob bunu kapatiyor: sikistirilmis bir mysqldump, onun
| yaninda sprint vault arsivi ve kendi urettigi eski dosyalarin temizligi.
|
| Gunluk, 02:30. Yedek penceresi konusunda tek gercek kisit sudur: gunun en
| sakin saatinde tek bir tutarli anlik goruntu. 03:15'teki yetim tarayicidan
| 45 dakika ONCE kosuyor -- tarayici bugun kuru calisiyor, ama sirasi tersine
| donerse (once silen bir tarayici, sonra yedek) o gunun yedegi silinmis
| dosyalari zaten icermeyecegi icin silmeyi "yedeklenmis" saymak imkansiz
| hale gelir. Yedek her zaman once gelir.
|
| withoutOverlapping(): bir dump onceki dump surerken baslamamali; ikisi ayni
| dosya adini paylasmasa da ayni diski ve ayni veritabanini yarisir.
| onOneServer(): job GLOBAL bir yan urun yaziyor (paylasilan diskteki dosya).
| Cok sunuculu bir kurulumda her sunucunun ayni dakikada ayni anlik goruntuyu
| almasi hem israf hem de saklama penceresini yanlis hesaplatir.
|
| ELLE CALISTIRMA (sweeper'daki desenin aynisi):
|   php artisan tinker --execute="dispatch_sync(new App\Jobs\BackupDatabaseJob);"
|
| GERI YUKLEME: e2e/README.md -> "Database & vault backups".
*/
Schedule::job(new BackupDatabaseJob)
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer();
