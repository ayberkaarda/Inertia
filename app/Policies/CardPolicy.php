<?php

namespace App\Policies;

use App\Models\Card;
use App\Models\User;

/**
 * Kart (görev) yetkilendirmesinin TEK kaynağı.
 *
 * AppServiceProvider'daki 'edit-task' / 'delete-task' / 'complete-task'
 * Gate closure'ları buraya taşındı. Gate, ability adını camelCase'e çevirip
 * (edit-task -> editTask) Policy'yi çağırdığı için SprintController'daki
 * `Gate::authorize('edit-task', $card)` çağrıları DEĞİŞMEDEN çalışmaya devam eder.
 */
class CardPolicy
{
    /**
     * Gate ability: 'edit-task'
     */
    public function editTask(User $user, Card $card): bool
    {
        return $this->ownsOrAdministers($user, $card);
    }

    /**
     * Gate ability: 'delete-task'
     */
    public function deleteTask(User $user, Card $card): bool
    {
        return $this->ownsOrAdministers($user, $card);
    }

    /**
     * Gate ability: 'complete-task'
     *
     * Tamamlama işlemi rozet + XP + level-up motorunu tetikleyip karta ATANMIŞ
     * kişilere ödül dağıttığı için alakasız kullanıcı başkasının kartını bitiremez.
     * Observer asla; Admin her zaman; diğerleri sadece karta atanmışlarsa VEYA
     * kartı kendileri oluşturmuşlarsa.
     *
     * $card null geçilirse (karttan bağımsız genel kontrol) eski davranış korunur.
     */
    public function completeTask(User $user, ?Card $card = null): bool
    {
        if ($user->role === 'observer') {
            return false;
        }

        if ($user->isAdmin() || $card === null) {
            return true;
        }

        return $user->id === $card->user_id
            || $card->users()->whereKey($user->id)->exists();
    }

    /**
     * Düzenleme/silme için ortak kural: Admin VEYA kartı oluşturan kişi,
     * ve her hâlükârda observer değil.
     */
    private function ownsOrAdministers(User $user, Card $card): bool
    {
        return ($user->isAdmin() || $user->id === $card->user_id) && $user->role !== 'observer';
    }
}
