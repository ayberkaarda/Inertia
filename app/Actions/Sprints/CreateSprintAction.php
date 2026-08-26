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
 *
 * $creatorId: sprints.user_id, yani sprint'i AÇAN kişi. Sprint'in sahibi
 * daha önce hiçbir yerde saklanmıyordu; kolon eklendiğine göre yazan tek
 * yol da burasıdır. Nullable kalıyor çünkü kolon eklenmeden önceki
 * sprintlerde bu bilgi yok (backfill yapılmadı) — yeni açılan her sprint
 * ise dolu doğar. Yetki kuralları (Gate: create-sprint) bu turda BİLEREK
 * değişmedi; burada yalnızca veri kaydediliyor.
 */
class CreateSprintAction
{
    public function __invoke(string $name, string $endDate, ?string $requiredSkill = null, ?int $creatorId = null): Sprint
    {
        $sprint = Sprint::create([
            'name' => $name,
            'user_id' => $creatorId,
            'end_date' => $endDate,
            'required_skill' => $requiredSkill ?? '',
            'status' => SprintStatus::PLANNED,
        ]);

        SprintUpdated::dispatch();

        return $sprint;
    }
}
