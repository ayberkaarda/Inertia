<?php

namespace App\Policies;

use App\Models\Notification;
use App\Models\User;

/**
 * Bildirim sahipliğinin TEK kaynağı.
 *
 * Controller, bildirimi hâlâ `$user->notifications()->findOrFail($id)` ile
 * ÇEKİYOR — yani başkasının bildirimi için 404 dönen mevcut davranış aynen
 * korunuyor (403'e çevirmek davranışı değiştirirdi). Policy, kuralın kendisini
 * merkezileştirir ve ikinci bir savunma katmanı olarak çağrılır.
 */
class NotificationPolicy
{
    /**
     * Bildirimi okundu olarak işaretleme: yalnızca bildirimin sahibi.
     */
    public function markAsRead(User $user, Notification $notification): bool
    {
        return $notification->user_id === $user->id;
    }
}
