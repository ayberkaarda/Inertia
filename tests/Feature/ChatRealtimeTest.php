<?php

namespace Tests\Feature;

use App\Events\MessagesRead;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Database\Factories\ConversationFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Faz 4 — gerçek zamanlı sohbetin iki kırılgan noktası:
 *
 *  1) OKUNDU BİLGİSİ YARIŞI. Eskiden aynı iş iki yerden yapılıyordu:
 *     `ChatController::show()` odaya girişte mesajları okundu işaretleyip
 *     MessagesRead yayını yapıyor, Room.jsx da mount'ta POST /read atıyordu.
 *     Üstüne gelen her mesaj için istemci bir POST /read daha atıyordu. Sonuç:
 *     tek bir "kullanıcı odaya baktı" olgusu için üç HTTP isteği ve dört yayın.
 *     Buradaki testler işaretleme sorumluluğunun TEK sahibi olduğunu ve boş
 *     işaretlemenin yayına dönüşmediğini kanıtlar.
 *
 *  2) KANAL YETKİLENDİRMESİ. `chat.{id}` Faz 0.5'te ConversationPolicy'ye
 *     bağlanmıştı ama `user.{id}` hiç test edilmemişti. Aşağıdaki testler iki
 *     kanalı da GERÇEK /broadcasting/auth ucundan geçirir: kanal adı eşleşmesi,
 *     oturum middleware'i ve yetki kapısı dahil tam yol doğrulanır.
 *
 * Not: test ortamı normalde BROADCAST_CONNECTION=null kullanır ve
 * NullBroadcaster::auth() hiçbir yetki kontrolü yapmadan boş döner — yani
 * varsayılan sürücüyle /broadcasting/auth testi hiçbir şey kanıtlamaz. Bu
 * yüzden bu sınıf uygulamayı "reverb" sürücüsüyle ayağa kaldırır. Reverb
 * sürücüsü PusherBroadcaster'a çözülür; imza üretimi tamamen yereldir (HMAC),
 * dolayısıyla testler ağa çıkmaz.
 */
class ChatRealtimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // phpunit.xml <server> girdilerinin üzerine yazıyoruz; uygulama
        // oluşturulmadan ÖNCE olmak zorunda, config bu değerlerden okunuyor.
        $_SERVER['BROADCAST_CONNECTION'] = 'reverb';
        $_SERVER['REVERB_APP_ID'] = 'test-app-id';
        $_SERVER['REVERB_APP_KEY'] = 'test-app-key';
        $_SERVER['REVERB_APP_SECRET'] = 'test-app-secret';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        unset(
            $_SERVER['BROADCAST_CONNECTION'],
            $_SERVER['REVERB_APP_ID'],
            $_SERVER['REVERB_APP_KEY'],
            $_SERVER['REVERB_APP_SECRET'],
        );

        parent::tearDown();
    }

    /**
     * @return array{0: User, 1: User, 2: Conversation}
     */
    private function conversationBetween(): array
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        $conversation = ConversationFactory::new()->create([
            'user_one_id' => $me->id,
            'user_two_id' => $peer->id,
        ]);

        return [$me, $peer, $conversation];
    }

    private function messageFrom(Conversation $conversation, User $sender, string $body = 'hi'): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $sender->id,
            'body' => $body,
            'read_at' => null,
        ]);
    }

    private function authRequest(?User $user, string $channel)
    {
        $request = $user ? $this->actingAs($user) : $this;

        return $request->postJson('/broadcasting/auth', [
            'socket_id' => '123456.7890123',
            'channel_name' => $channel,
        ]);
    }

    // ------------------------------------------------------------------
    // 1) Çift iş / çift yayın
    // ------------------------------------------------------------------

    public function test_opening_the_room_does_not_mark_messages_read_or_broadcast(): void
    {
        Event::fake([MessagesRead::class]);

        [$me, $peer, $conversation] = $this->conversationBetween();
        $message = $this->messageFrom($conversation, $peer);

        $this->actingAs($me)->get('/chat/'.$peer->id)->assertOk();

        // Okundu bilgisi bir GÖRÜNTÜLENME olgusudur, bir GET değil. Sayfayı
        // üretmek tek başına "okundu" anlamına gelmemeli; bunu yalnızca
        // istemcinin tetiklediği /read ucu yapar.
        $this->assertNull($message->fresh()->read_at);
        Event::assertNotDispatched(MessagesRead::class);
    }

    public function test_mark_as_read_broadcasts_exactly_once_and_carries_the_server_timestamp(): void
    {
        Event::fake([MessagesRead::class]);

        [$me, $peer, $conversation] = $this->conversationBetween();
        $this->messageFrom($conversation, $peer, 'first');
        $this->messageFrom($conversation, $peer, 'second');

        $response = $this->actingAs($me)->postJson('/chat/'.$conversation->id.'/read');

        $response->assertOk();
        $response->assertJson(['success' => true, 'updated' => 2]);

        $readAt = $response->json('read_at');
        $this->assertIsString($readAt);

        Event::assertDispatchedTimes(MessagesRead::class, 1);
        Event::assertDispatched(MessagesRead::class, function (MessagesRead $event) use ($conversation, $me, $readAt) {
            // Damganın olayın içinde olması şart: istemci artık `new Date()` ile
            // kendi saatinden bir okundu zamanı uydurmuyor, bunu kullanıyor.
            return $event->conversationId === $conversation->id
                && $event->userId === $me->id
                && $event->readAt === $readAt;
        });

        // Yayınlanan damga veritabanına yazılanla aynı olmalı.
        $stored = Message::where('conversation_id', $conversation->id)->get();
        $this->assertCount(2, $stored);
        foreach ($stored as $message) {
            $this->assertNotNull($message->read_at);
            $this->assertSame($readAt, $message->read_at->toISOString());
        }
    }

    public function test_a_read_request_with_nothing_unread_does_not_broadcast(): void
    {
        Event::fake([MessagesRead::class]);

        [$me, $peer, $conversation] = $this->conversationBetween();
        $this->messageFrom($conversation, $peer);

        $this->actingAs($me)->postJson('/chat/'.$conversation->id.'/read')->assertOk();

        // İkinci istek (istemci debounce'undan sızan fazladan bir tetik, ya da
        // sekmenin yeniden odaklanması) hiçbir şeyi değiştirmez — dolayısıyla
        // karşı tarafa yollanacak bir haber de yoktur.
        $second = $this->actingAs($me)->postJson('/chat/'.$conversation->id.'/read');

        $second->assertOk();
        $second->assertJson(['updated' => 0, 'read_at' => null]);
        Event::assertDispatchedTimes(MessagesRead::class, 1);
    }

    public function test_the_reader_never_marks_their_own_messages_read(): void
    {
        Event::fake([MessagesRead::class]);

        [$me, $peer, $conversation] = $this->conversationBetween();
        $mine = $this->messageFrom($conversation, $me, 'mine');
        $theirs = $this->messageFrom($conversation, $peer, 'theirs');

        $this->actingAs($me)->postJson('/chat/'.$conversation->id.'/read')->assertOk();

        $this->assertNull($mine->fresh()->read_at, 'Kendi mesajını okundu işaretlemek çift tiki yalan söyletir.');
        $this->assertNotNull($theirs->fresh()->read_at);
    }

    public function test_marking_many_messages_read_stays_a_single_update_query(): void
    {
        Event::fake([MessagesRead::class]);

        [$me, $peer, $conversation] = $this->conversationBetween();

        for ($i = 0; $i < 25; $i++) {
            $this->messageFrom($conversation, $peer, 'burst '.$i);
        }

        $updates = [];
        DB::listen(function ($query) use (&$updates) {
            if (str_starts_with(strtoupper(ltrim($query->sql)), 'UPDATE')) {
                $updates[] = $query->sql;
            }
        });

        $this->actingAs($me)->postJson('/chat/'.$conversation->id.'/read')->assertOk();

        // Toplu işaretleme TEK bir UPDATE olarak kalmalı. Satır satır
        // güncellemeye dönmek 25 mesajda 25 sorgu demekti.
        $this->assertCount(1, $updates, 'Okundu işaretleme tek toplu UPDATE olmaktan çıktı: '.implode(' | ', $updates));
    }

    // ------------------------------------------------------------------
    // 2) Reverb kanal yetkilendirmesi — chat.{id}
    // ------------------------------------------------------------------

    public function test_participant_can_authorize_the_conversation_channel(): void
    {
        [$me, , $conversation] = $this->conversationBetween();

        $this->authRequest($me, 'private-chat.'.$conversation->id)->assertOk();
    }

    public function test_non_participant_cannot_authorize_the_conversation_channel(): void
    {
        [, , $conversation] = $this->conversationBetween();
        $intruder = User::factory()->create();

        $this->authRequest($intruder, 'private-chat.'.$conversation->id)->assertForbidden();
    }

    public function test_guest_cannot_authorize_the_conversation_channel(): void
    {
        [, , $conversation] = $this->conversationBetween();

        $this->authRequest(null, 'private-chat.'.$conversation->id)->assertForbidden();
    }

    public function test_authorizing_a_missing_conversation_channel_is_rejected_not_a_500(): void
    {
        $user = User::factory()->create();

        // Faz 0.5'te giderilen null-deref: olmayan bir id ile 500 değil, ret.
        $this->authRequest($user, 'private-chat.999999')->assertForbidden();
    }

    // ------------------------------------------------------------------
    // 3) Reverb kanal yetkilendirmesi — user.{id}
    //
    // Bu kanalı NewNotification kullanıyor ve Faz 0.5 kapsamında test
    // edilmemişti. Kural tek satır ama etkisi büyük: gevşek bir eşleşme,
    // bir kullanıcının başkasının bildirim akışını dinlemesi demek.
    // ------------------------------------------------------------------

    public function test_user_can_authorize_their_own_notification_channel(): void
    {
        $user = User::factory()->create();

        $this->authRequest($user, 'private-user.'.$user->id)->assertOk();
    }

    public function test_user_cannot_authorize_another_users_notification_channel(): void
    {
        $user = User::factory()->create();
        $victim = User::factory()->create();

        $this->authRequest($user, 'private-user.'.$victim->id)->assertForbidden();
    }

    public function test_guest_cannot_authorize_a_notification_channel(): void
    {
        $victim = User::factory()->create();

        $this->authRequest(null, 'private-user.'.$victim->id)->assertForbidden();
    }

    public function test_a_channel_name_that_only_numerically_resembles_the_user_id_is_rejected(): void
    {
        $user = User::factory()->create();

        // `(int) "12abc" === 12` olduğu için gevşek karşılaştırma bu kanalı
        // açardı. Kanal adı birebir doğrulanmalı.
        $this->authRequest($user, 'private-user.'.$user->id.'abc')->assertForbidden();
        $this->authRequest($user, 'private-user.0'.$user->id)->assertForbidden();
        $this->authRequest($user, 'private-user. '.$user->id)->assertForbidden();
    }
}
