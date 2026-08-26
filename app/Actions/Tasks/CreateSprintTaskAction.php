<?php

namespace App\Actions\Tasks;

use App\Events\SprintUpdated;
use App\Models\Card;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Sprints\SprintRequirementResolver;

/**
 * Sprint altında yeni görev (Card) açar ve sprintin gereksinimlerini göreve
 * miras bırakır: adı skills tablosunda geçenler requiredSkills'e,
 * badges tablosunda geçenler badges'e bağlanır.
 *
 * Daha önce SprintController::storeTask içindeydi.
 */
class CreateSprintTaskAction
{
    /**
     * Sprintten miras alınan yeteneğin görevdeki asgari gereklilik seviyesi.
     */
    public const DEFAULT_MIN_REQUIRED_SKILL_LEVEL = 1;

    /**
     * Yeni görevin kolon içindeki başlangıç sırası (cards.position).
     */
    public const DEFAULT_POSITION = 0;

    public function __construct(
        private readonly SprintRequirementResolver $requirements,
    ) {}

    public function __invoke(Sprint $sprint, string $title, int $complexityLevel, ?User $creator = null): Card
    {
        $card = Card::create([
            'title' => $title,
            'complexity_level' => $complexityLevel,
            // creator: edit-task / delete-task gate'leri buna bakıyor
            'user_id' => $creator?->id,
            'sprint_id' => $sprint->id,
            'position' => self::DEFAULT_POSITION,
            'description' => '',
        ]);

        // SPRINT'İN YETENEKLERİNİ GÖREVE MİRAS BIRAKIYORUZ
        $skillIds = $this->requirements->skillIds($sprint);
        if ($skillIds !== []) {
            $skillsWithPivot = [];
            foreach ($skillIds as $id) {
                $skillsWithPivot[$id] = ['min_required_level' => self::DEFAULT_MIN_REQUIRED_SKILL_LEVEL];
            }
            $card->requiredSkills()->syncWithoutDetaching($skillsWithPivot);
        }

        $badgeIds = $this->requirements->badgeIds($sprint);
        if ($badgeIds !== []) {
            $card->badges()->syncWithoutDetaching($badgeIds);
        }

        SprintUpdated::dispatch();

        return $card;
    }
}
