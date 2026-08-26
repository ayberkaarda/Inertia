<?php

namespace App\Jobs;

use App\Models\Sprint;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;

/**
 * Deadline'ı geçmiş sprintleri 'expired' durumuna alır.
 *
 * Bu mantık daha önce SprintController::index ve Api\DashboardController::index
 * içinde birebir kopyalanmış hâlde, HER GET isteğinde çalışıyordu; kimse o
 * sayfaları açmazsa hiçbir sprint expire olmuyordu. Artık zamanlayıcı tetikliyor
 * (bkz. routes/console.php).
 *
 * İdempotenlik: koşullu bir UPDATE kullanılıyor. Bir sprint 'expired' olduktan
 * sonra whereIn('status', ...) koşulunu sağlamadığı için ikinci koşum onu hiç
 * görmez; updated_at dahil hiçbir yan etki üretmez.
 */
class ExpireSprintsJob implements ShouldQueue
{
    use Queueable;

    /**
     * Expire edilebilir durumlar. 'completed' ve 'expired' bilerek dışarıda:
     * tamamlanmış bir sprint tarihi geçse de expired olmamalı.
     * (Taşınan mantıkla birebir aynı liste.)
     *
     * @var list<string>
     */
    public const EXPIRABLE_STATUSES = ['planned', 'active'];

    /**
     * Tek seferde işlenecek sprint sayısı.
     */
    public const CHUNK_SIZE = 500;

    /**
     * Geçici DB/kilit hatalarında yeniden denensin.
     */
    public int $tries = 3;

    /**
     * Denemeler arası bekleme (saniye).
     *
     * @var list<int>
     */
    public array $backoff = [60, 300];

    public int $timeout = 120;

    /**
     * Aynı anda ikinci bir koşum başlamasın. Doğruluk zaten aşağıdaki koşullu
     * UPDATE ile garanti altında; bu kilit yalnızca gereksiz iş yükünü önler.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('jobs:expire-sprints'))
                ->expireAfter(300)
                ->dontRelease(),
        ];
    }

    public function handle(): void
    {
        // Karşılaştırma tarihi bir kez sabitleniyor ki chunk'lar arasında gece
        // yarısı geçilse bile tek koşum içinde tutarlı davranalım.
        $today = now()->toDateString();

        Sprint::query()
            ->select('id')
            ->whereIn('status', self::EXPIRABLE_STATUSES)
            ->whereDate('end_date', '<', $today)
            ->chunkById(self::CHUNK_SIZE, function (Collection $sprints) use ($today): void {
                Sprint::query()
                    ->whereIn('id', $sprints->pluck('id')->all())
                    // Koşullar UPDATE'te tekrarlanıyor: satır okunduktan sonra
                    // başka bir koşum/istek onu değiştirdiyse burada eşleşmez.
                    ->whereIn('status', self::EXPIRABLE_STATUSES)
                    ->whereDate('end_date', '<', $today)
                    ->update(['status' => 'expired']);
            });
    }
}
