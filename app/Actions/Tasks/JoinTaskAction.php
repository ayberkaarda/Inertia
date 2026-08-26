<?php

namespace App\Actions\Tasks;

use App\Events\SprintUpdated;
use App\Models\Card;
use App\Models\User;
use App\Services\Gamification\SkillProgressionService;
use App\Services\Sprints\SprintRequirementResolver;

/**
 * Kullanıcıyı bir göreve katar ve göreve bağlı sprintin gerektirdiği
 * yetenekleri kullanıcıya başlangıç seviyesinde tanımlar.
 *
 * Daha önce SprintController::joinTask içindeydi. Davranış birebir korundu:
 * kullanıcıda zaten var olan yetenekler ezilmez, yalnızca eksik olanlar
 * eklenir.
 */
class JoinTaskAction
{
    public function __construct(
        private readonly SprintRequirementResolver $requirements,
        private readonly SkillProgressionService $skills,
    ) {}

    public function __invoke(Card $card, User $user): void
    {
        // 1. Kullanıcıyı göreve ekle (zaten atanmışsa yeniden eklenmez)
        $card->users()->syncWithoutDetaching([$user->id]);

        // 2. Sprint'in yeteneklerini kullanıcıya miras bırak
        $this->skills->grantStarterSkills($user, $this->requirements->skillIds($card->sprint));

        SprintUpdated::dispatch();
    }
}
