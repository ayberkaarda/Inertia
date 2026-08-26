<?php

use App\Jobs\ApplySkillDecayJob;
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
