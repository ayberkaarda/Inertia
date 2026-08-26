<?php

namespace App\Actions\Sprints;

use App\Events\SprintUpdated;
use App\Models\Sprint;
use App\Services\Sprints\SprintStatus;

/**
 * Yeni sprint açar.
 *
 * Buradaki tek "iş kuralı" başlangıç durumudur: sprint her zaman PLANNED
 * doğar (istemci status gönderemez) ve required_skill hiçbir zaman NULL
 * yazılmaz — boş metin olur, çünkü tüm okuyucular (SprintRequirementResolver,
 * Api uçları) bu kolonu metin olarak ayrıştırıyor.
 */
class CreateSprintAction
{
    public function __invoke(string $name, string $endDate, ?string $requiredSkill = null): Sprint
    {
        $sprint = Sprint::create([
            'name' => $name,
            'end_date' => $endDate,
            'required_skill' => $requiredSkill ?? '',
            'status' => SprintStatus::PLANNED,
        ]);

        SprintUpdated::dispatch();

        return $sprint;
    }
}
