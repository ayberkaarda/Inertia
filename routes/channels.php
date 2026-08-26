<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

// Web oturumunu (session) yayın yetkilendirmesine bağlayan /broadcasting/auth
// rotası. DİKKAT — bu satır artık GEREKLİ DEĞİL, zararsız bir tekrar:
// bootstrap/app.php `withRouting(channels: ...)` veriyor, framework bunu
// withBroadcasting()'e devrediyor ve orası ÖNCE `Broadcast::routes(null)`
// çağırıp SONRA bu dosyayı require ediyor. BroadcastManager::routes() null
// attribute'u tam olarak `['middleware' => ['web']]`e çeviriyor, yani aşağıdaki
// çağrı aynı rotayı aynı middleware ile ikinci kez kaydediyor — RouteCollection
// aynı method+uri anahtarını üzerine yazdığı için `route:list --path=broadcasting`
// tek satır gösteriyor. Bırakılıyor çünkü niyeti okunur kılıyor; ama "bu satır
// olmazsa oturum bağlanmaz" DOĞRU DEĞİL.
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

// Kullanıcının kendi özel kanalı — App\Events\NewNotification buraya yayın yapar.
//
// Neden burada Policy yok? Policy'ler bir MODEL üzerinde yetki tanımlar; burada
// korunan bir Conversation/Notification kaydı değil, kullanıcının kimliğinin
// kendisi. Kural modelden bağımsız ve tek satır: "yalnızca kendi kanalın". Bunu
// bir UserPolicy'ye taşımak tek gerçek kaynağı bölmek dışında bir şey
// kazandırmazdı.
//
// Karşılaştırma bilinçli olarak STRING üzerinden yapılıyor. `(int)` dönüşümü
// "12abc" gibi bir kanal adını 12'ye indirger ve kullanıcı 12'ye `user.12abc`
// aboneliğini açardı. O kanala kimse yayın yapmadığı için veri sızmazdı, ama
// yetkilendirme kanal adını birebir doğrulamalı; gevşek eşleşmeye güvenmek
// yerine reddediyoruz. (tests/Feature/ChatRealtimeTest.php bunu doğruluyor.)
Broadcast::channel('user.{id}', function ($user, $id) {
    return $user && (string) $user->id === (string) $id;
});
