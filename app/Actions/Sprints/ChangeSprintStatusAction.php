<?php

namespace App\Actions\Sprints;

use App\Events\SprintUpdated;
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
            $sprint->tasks()->update(['is_completed' => true]);
        }

        $sprint->update(['status' => $status]);

        SprintUpdated::dispatch();

        return $sprint;
    }
}
