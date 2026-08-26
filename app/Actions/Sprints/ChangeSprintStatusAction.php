<?php

namespace App\Actions\Sprints;

use App\Events\SprintUpdated;
use App\Models\Card;
use App\Models\Sprint;
use App\Services\Sprints\SprintStatus;

/**
 * Sprint durumunu değiştirir.
 *
 * Tek satırlık bir update değil: sprint COMPLETED'a çekildiğinde içindeki TÜM
 * görevler de toplu olarak tamamlanmış işaretlenir. Bu kaskad, taşınan kodla
 * birebir aynı şekilde toplu bir UPDATE'tir — yani görev başına
 * CompleteTaskAction ÇALIŞMAZ, rozet/XP dağıtılmaz. Davranışı değiştirmemek
 * için bilerek böyle bırakıldı; oyunlaştırma açısından tutarsız olduğu
 * (admin tek tıkla görevleri kapatınca kimse ödül almıyor) ayrıca raporlandı.
 */
class ChangeSprintStatusAction
{
    public function __invoke(Sprint $sprint, string $status): Sprint
    {
        if ($status === SprintStatus::COMPLETED) {
            // Toplu UPDATE model olayı üretmez, yani Card::booted()'daki
            // status/is_completed/completed_at senkronu BURADA ÇALIŞMAZ —
            // üç kolonu da elle yazmak zorundayız, yoksa kaskad sessizce
            // "is_completed = 1 ama status = todo" satırları bırakırdı.
            //
            // Yalnızca henüz bitmemiş görevler güncelleniyor: zaten done olan
            // bir kartın completed_at damgası GERÇEK tamamlanma anıdır, sprint
            // kapanışıyla ezilirse lead time ölçümü bozulur.
            $sprint->tasks()
                ->where('is_completed', false)
                ->update([
                    'is_completed' => true,
                    'status' => Card::STATUS_DONE,
                    'completed_at' => now(),
                ]);
        }

        $sprint->update(['status' => $status]);

        SprintUpdated::dispatch();

        return $sprint;
    }
}
