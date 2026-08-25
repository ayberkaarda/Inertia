<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

// 🌟 BU SATIR HAYAT KURTARIR! Web oturumunu (session) Reverb'e bağlar.
Broadcast::routes(['middleware' => ['web']]);

Broadcast::channel('chat.{conversationId}', function ($user, $conversationId) {
    $conversation = Conversation::find($conversationId);

    // Null kontrolü ŞART: olmayan bir conversation id ile 500 yerine ret dönmeli.
    if (! $user || ! $conversation) {
        return false;
    }

    // Üyelik kuralı inline tekrarlanmıyor; ConversationPolicy'den geliyor.
    return Gate::forUser($user)->allows('view', $conversation);
});

Broadcast::channel('user.{id}', function ($user, $id) {
    return $user && (int) $user->id === (int) $id;
});
