<?php

namespace App\Services\Gamification;

use App\Models\Badge;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Rozet (badge) dağıtım kuralları.
 *
 * Rozetin ömrü daha önce SprintController::toggleTaskCompletion içinde çıplak
 * `now()->addDays(60)` olarak duruyordu; isimli sabite alındı. Yazma şekli
 * (rozet başına bir syncWithoutDetaching) taşınan kodla birebir aynıdır.
 */
class BadgeAwardService
{
    /**
     * Kazanılan rozetin geçerlilik süresi. Süre dolduğunda rozet "solmuş"
     * sayılır; her yeni kazanımda baştan 60 güne uzar.
     */
    public const BADGE_LIFETIME_DAYS = 60;

    /**
     * Görevi tamamlayan kullanıcıya görevin rozetlerini verir/tazeler.
     * Kullanıcı rozete zaten sahipse süresi uzatılır (detach edilmez).
     *
     * @param  Collection<int, Badge>  $badges
     */
    public function awardForCompletedTask(User $user, Collection $badges): void
    {
        foreach ($badges as $badge) {
            $user->badges()->syncWithoutDetaching([
                $badge->id => [
                    'last_earned_at' => now(),
                    'expires_at' => now()->addDays(self::BADGE_LIFETIME_DAYS),
                ],
            ]);
        }
    }
}
