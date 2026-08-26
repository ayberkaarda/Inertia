<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;

/**
 * Sohbet yetkilendirmesinin TEK kaynağı.
 *
 * Neden ConversationPolicy, MessagePolicy değil?
 * Korunan kaynak mesajın kendisi değil, KONUŞMA. Hem route model binding
 * (`/chat/{conversation}/message`, `/chat/{conversation}/read`) hem de
 * broadcast kanalı (`chat.{conversationId}`) bir Conversation ile çalışıyor;
 * hiçbir yerde tekil bir Message bind edilmiyor. Kural da mesaja değil
 * konuşmaya ait: "yalnızca konuşmanın iki tarafı". Bir MessagePolicy aynı
 * kuralı yalnızca `$message->conversation` üzerinden dolaylı olarak ifade
 * edebilir ve ekstra bir sorgu/ilişki yükü getirirdi.
 */
class ConversationPolicy
{
    /**
     * Konuşmayı görüntüleme (inbox/oda içeriği ve private broadcast kanalı).
     */
    public function view(User $user, Conversation $conversation): bool
    {
        return $this->isParticipant($user, $conversation);
    }

    /**
     * Konuşmaya mesaj gönderme.
     */
    public function sendMessage(User $user, Conversation $conversation): bool
    {
        return $this->isParticipant($user, $conversation);
    }

    /**
     * Karşı tarafın mesajlarını "okundu" işaretleme.
     */
    public function markAsRead(User $user, Conversation $conversation): bool
    {
        return $this->isParticipant($user, $conversation);
    }

    /**
     * Tek gerçek kural: kullanıcı konuşmanın taraflarından biri mi?
     */
    private function isParticipant(User $user, Conversation $conversation): bool
    {
        return $user->id === $conversation->user_one_id
            || $user->id === $conversation->user_two_id;
    }
}
