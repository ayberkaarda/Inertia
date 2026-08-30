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
 *
 * $startDate: sprints.start_date. Alan gönderilmediğinde varsayılan bugünün
 * tarihidir, çünkü istemci başlangıç belirtmediyse sprint'in başlangıcı
 * doğal olarak AÇILDIĞI GÜN'dür; NULL bırakmak kolonu var olmadığı duruma
 * geri döndürür ve "sprint süresinin %X'i geçti" gibi hiçbir süre hesabını
 * mümkün kılmazdı. Geçmiş satırlar backfill EDİLMEZ — $creatorId (user_id)
 * ile aynı desen: kolon eklenmeden önceki sprintlerde bu bilgi yok, yeni
 * açılan her sprint ise dolu doğar.
 */
class CreateSprintAction
{
    public function __invoke(string $name, string $endDate, ?string $requiredSkill = null, ?int $creatorId = null, ?string $startDate = null): Sprint
    {
        $sprint = Sprint::create([
            'name' => $name,
            'user_id' => $creatorId,
            'end_date' => $endDate,
            'start_date' => $startDate ?? now()->toDateString(),
            'required_skill' => $requiredSkill ?? '',
            'status' => SprintStatus::PLANNED,
        ]);

        SprintUpdated::dispatch();

        return $sprint;
    }
}
