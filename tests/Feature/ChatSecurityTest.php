<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\User;
use Database\Factories\ConversationFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChatSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_participant_cannot_send_message_to_conversation(): void
    {
        $userOne = User::factory()->create();
        $userTwo = User::factory()->create();
        $intruder = User::factory()->create();

        $conversation = ConversationFactory::new()->create([
            'user_one_id' => $userOne->id,
            'user_two_id' => $userTwo->id,
        ]);

        $response = $this
            ->actingAs($intruder)
            ->post("/chat/{$conversation->id}/message", [
                'body' => 'I should not be able to send this.',
            ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'sender_id' => $intruder->id,
        ]);
    }

    public function test_non_participant_cannot_mark_conversation_as_read(): void
    {
        $userOne = User::factory()->create();
        $userTwo = User::factory()->create();
        $intruder = User::factory()->create();

        $conversation = ConversationFactory::new()->create([
            'user_one_id' => $userOne->id,
            'user_two_id' => $userTwo->id,
        ]);

        $response = $this
            ->actingAs($intruder)
            ->post("/chat/{$conversation->id}/read");

        $response->assertForbidden();
    }

    public function test_participant_can_send_message(): void
    {
        $userOne = User::factory()->create();
        $userTwo = User::factory()->create();

        $conversation = ConversationFactory::new()->create([
            'user_one_id' => $userOne->id,
            'user_two_id' => $userTwo->id,
        ]);

        $response = $this
            ->actingAs($userOne)
            ->post("/chat/{$conversation->id}/message", [
                'body' => 'Hello there!',
            ]);

        $this->assertContains($response->getStatusCode(), [200, 302]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'sender_id' => $userOne->id,
        ]);

        // `body` artık durağan halde şifreli (Message::casts()), bu yüzden
        // kolonda düz metin ARANAMAZ. İddia zayıflamıyor, ikiye ayrılıyor:
        // model doğru metni veriyor VE ham kolon o metni taşımıyor.
        $message = Message::where('conversation_id', $conversation->id)->sole();

        $this->assertSame('Hello there!', $message->body);
        $this->assertStringNotContainsString(
            'Hello there!',
            (string) DB::table('messages')->where('id', $message->id)->value('body')
        );
    }

    public function test_message_longer_than_5000_characters_is_rejected(): void
    {
        $userOne = User::factory()->create();
        $userTwo = User::factory()->create();

        $conversation = ConversationFactory::new()->create([
            'user_one_id' => $userOne->id,
            'user_two_id' => $userTwo->id,
        ]);

        $response = $this
            ->actingAs($userOne)
            ->post("/chat/{$conversation->id}/message", [
                'body' => str_repeat('a', 5001),
            ]);

        $response->assertSessionHasErrors('body');

        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'sender_id' => $userOne->id,
        ]);
    }

    public function test_channel_authorization_does_not_throw_for_nonexistent_conversation(): void
    {
        // The test environment forces BROADCAST_CONNECTION=null, whose broadcaster
        // no-ops auth() entirely, so we switch to the "reverb" (Pusher-compatible)
        // driver for this request only. That driver actually invokes the
        // 'chat.{conversationId}' callback registered in routes/channels.php, but
        // never touches the network to do so (HMAC signing is local).
        config(['broadcasting.default' => 'reverb']);

        $user = User::factory()->create();

        // Before the null-check fix, accessing ->user_one_id on a null
        // Conversation here would throw a 500 error instead of denying access.
        $response = $this
            ->actingAs($user)
            ->post('/broadcasting/auth', [
                'channel_name' => 'private-chat.999999',
                'socket_id' => '1234.5678',
            ]);

        $this->assertNotEquals(500, $response->getStatusCode());
        $response->assertForbidden();
    }
}
