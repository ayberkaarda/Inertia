<?php

namespace App\Jobs;

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Sessiz paslanma" motoru: expires_at'i geçmiş user_skill satırlarında
 * proficiency_level'ı bir kademe düşürür, level 1'e düşmüş yeteneği siler.
 *
 * Daha önce Api\DashboardController::processSkillDecay olarak SADECE dashboard
 * API'si çağrıldığında çalışıyordu. Yazma korumasız bir read-modify-write olduğu
 * için eşzamanlı istekler arasında kayıp güncelleme / çifte ceza mümkündü.
 *
 * Race condition çözümü — iki katman:
 *
 *  1. Atomik koşullu UPDATE/DELETE (asıl garanti). Her satır read-modify-write
 *     yerine compare-and-swap ile yazılıyor: WHERE'e hem okunan proficiency_level
 *     hem de "expires_at hâlâ geçmiş mi" koşulu ekleniyor. Somut olarak şunu
 *     engelliyor: job satırı okuduktan SONRA ama yazmadan ÖNCE başka bir yazar
 *     (level-up motoru — bugün SkillProgressionService::recordTaskCompletion(),
 *     CompleteTaskAction üzerinden çağrılıyor; eskiden aynı kod
 *     SprintController::toggleTaskCompletion içindeydi — veya paralel bir decay
 *     koşumu) satırı değiştirirse, job'ın bayat yazması 0 satır etkiler.
 *     Eski kodda bu yazma level-up'ı ezip üstüne bir de ceza uyguluyordu
 *     (lost update). Aynı garanti job'ı idempotent de yapıyor: decay sonrası
 *     expires_at geleceğe itildiği için ikinci koşum satırı hiç seçmez.
 *     Kilit sunucusu düşse, worker çökse, iki farklı makine aynı anda koşsa bile
 *     veritabanı seviyesinde geçerli.
 *
 *  2. WithoutOverlapping middleware (yük azaltma katmanı). Cache kilidi
 *     kaybolabilir veya expireAfter ile düşebilir; tek başına doğruluk garantisi
 *     DEĞİL. Normal şartlarda ikinci bir koşumun tüm pivot tabloyu boşuna
 *     taramasını engeller.
 *
 * Sadece WithoutOverlapping seçilmedi çünkü kilit tabanlı koruma best-effort'tur
 * ve zaten job DIŞINDAN gelen eşzamanlı yazara (level-up motoru) karşı hiçbir şey
 * yapmaz. Asıl koruma CAS; kilit yalnızca gereksiz yükü kesiyor.
 */
class ApplySkillDecayJob implements ShouldQueue
{
    use Queueable;

    /**
     * Tek seferde işlenecek pivot satırı sayısı.
     */
    public const CHUNK_SIZE = 500;

    /**
     * Level 1'e düşen yetenek 30 gün, üstü 15 gün sonra tekrar paslanır.
     * (Taşınan mantıkla birebir aynı.)
     */
    public const DECAY_WINDOW_DAYS = 15;

    public const RESET_WINDOW_DAYS = 30;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300];

    public int $timeout = 300;

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('jobs:apply-skill-decay'))
                ->expireAfter(600)
                ->dontRelease(),
        ];
    }

    public function handle(): void
    {
        // Tek bir zaman anlık görüntüsü: hem satırları seçmek hem de yazma
        // sırasındaki koşulu kurmak için aynı değer kullanılıyor.
        $now = Carbon::now();

        DB::table('user_skill')
            ->select('id', 'proficiency_level')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->chunkById(self::CHUNK_SIZE, function (Collection $rows) use ($now): void {
                foreach ($rows as $row) {
                    $this->decayRow($row->id, (int) $row->proficiency_level, $now);
                }
            });
    }

    /**
     * Tek satırlık compare-and-swap. Eşzamanlı bir koşum aynı satırı önce
     * işlediyse WHERE koşulları tutmaz ve 0 satır etkilenir (çifte decay yok).
     */
    private function decayRow(int $id, int $currentLevel, Carbon $now): void
    {
        if ($currentLevel > 1) {
            $newLevel = $currentLevel - 1;
            $newExpiresAt = $newLevel === 1
                ? $now->copy()->addDays(self::RESET_WINDOW_DAYS)
                : $now->copy()->addDays(self::DECAY_WINDOW_DAYS);

            DB::table('user_skill')
                ->where('id', $id)
                ->where('proficiency_level', $currentLevel)
                ->where('expires_at', '<', $now)
                ->update([
                    'proficiency_level' => $newLevel,
                    'tasks_completed' => 0,
                    'expires_at' => $newExpiresAt,
                ]);

            return;
        }

        // Level 1 ve altı: yetenek tamamen kaybedilir.
        DB::table('user_skill')
            ->where('id', $id)
            ->where('proficiency_level', $currentLevel)
            ->where('expires_at', '<', $now)
            ->delete();
    }
}
