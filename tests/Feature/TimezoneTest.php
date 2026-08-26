<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Saat dilimi uçtan uca: sunucu UTC saklar/gönderir, gösterim istemcide
 * kullanıcının IANA saat diliminde yapılır.
 */
class TimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_update_persists_a_valid_timezone(): void
    {
        $user = User::factory()->create(['timezone' => null]);

        $response = $this->actingAs($user)->patch('/profile', [
            'name' => $user->name,
            'email' => $user->email,
            'timezone' => 'Europe/Istanbul',
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect('/profile');

        $this->assertSame('Europe/Istanbul', $user->refresh()->timezone);
    }

    public function test_profile_update_rejects_an_invalid_timezone(): void
    {
        $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

        $response = $this->actingAs($user)->patch('/profile', [
            'name' => $user->name,
            'email' => $user->email,
            'timezone' => 'Mars/Olympus_Mons',
        ]);

        $response->assertSessionHasErrors('timezone');

        // Geçersiz değer kaydedilmemeli, eski tercih korunmalı.
        $this->assertSame('Europe/Istanbul', $user->refresh()->timezone);
    }

    public function test_an_empty_timezone_clears_the_preference(): void
    {
        $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

        $response = $this->actingAs($user)->patch('/profile', [
            'name' => $user->name,
            'email' => $user->email,
            'timezone' => '',
        ]);

        $response->assertSessionHasNoErrors();

        $this->assertNull($user->refresh()->timezone);
    }

    public function test_shared_inertia_props_expose_the_users_timezone(): void
    {
        $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

        $this->actingAs($user)
            ->get('/profile')
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->where('auth.user.timezone', 'Europe/Istanbul')
            );
    }

    public function test_shared_inertia_timezone_is_null_when_no_preference_is_set(): void
    {
        $user = User::factory()->create(['timezone' => null]);

        $this->actingAs($user)
            ->get('/profile')
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->where('auth.user.timezone', null)
            );
    }

    public function test_chat_room_sends_raw_utc_timestamps_instead_of_preformatted_times(): void
    {
        $sender = User::factory()->create(['timezone' => 'Europe/Istanbul']);
        $receiver = User::factory()->create();

        $conversation = Conversation::create([
            'user_one_id' => $sender->id,
            'user_two_id' => $receiver->id,
        ]);

        // 10:30 UTC = 13:30 Europe/Istanbul. Sunucu 10:30'u göndermeli.
        Carbon::setTestNow('2026-08-26 10:30:00');

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $sender->id,
            'body' => 'utc payload check',
        ]);

        Carbon::setTestNow();

        $this->actingAs($sender)
            ->get('/chat/'.$receiver->id)
            ->assertInertia(function (AssertableInertia $page) use ($message) {
                $messages = $page->toArray()['props']['messages'];

                $this->assertCount(1, $messages);

                $payload = (array) $messages[0];

                $this->assertSame($message->id, $payload['id']);
                // Önceden formatlanmış 'time' alanı artık gönderilmiyor.
                $this->assertArrayNotHasKey('time', $payload);
                $this->assertStringStartsWith('2026-08-26T10:30:00', $payload['created_at']);
            });
    }

    public function test_sending_a_message_returns_a_raw_utc_timestamp(): void
    {
        $sender = User::factory()->create(['timezone' => 'Europe/Istanbul']);
        $receiver = User::factory()->create();

        $conversation = Conversation::create([
            'user_one_id' => $sender->id,
            'user_two_id' => $receiver->id,
        ]);

        Carbon::setTestNow('2026-08-26 10:30:00');

        $response = $this->actingAs($sender)
            ->postJson('/chat/'.$conversation->id.'/message', ['body' => 'hello']);

        Carbon::setTestNow();

        $response->assertOk();
        $response->assertJsonMissingPath('time');

        $this->assertStringStartsWith('2026-08-26T10:30:00', $response->json('created_at'));
    }

    public function test_inbox_sends_a_raw_utc_timestamp_for_the_last_message(): void
    {
        $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
        $other = User::factory()->create();

        $conversation = Conversation::create([
            'user_one_id' => $user->id,
            'user_two_id' => $other->id,
        ]);

        Carbon::setTestNow('2026-08-26 10:30:00');

        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $other->id,
            'body' => 'inbox payload check',
        ]);

        Carbon::setTestNow();

        $this->actingAs($user)
            ->get('/inbox')
            ->assertInertia(function (AssertableInertia $page) {
                $conversations = $page->toArray()['props']['conversations'];

                $this->assertCount(1, $conversations);

                $payload = (array) $conversations[0];

                $this->assertArrayNotHasKey('time', $payload);
                $this->assertStringStartsWith('2026-08-26T10:30:00', $payload['last_message_at']);
            });
    }

    public function test_profile_page_offers_valid_iana_timezone_options(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/profile')
            ->assertInertia(function (AssertableInertia $page) {
                $timezones = $page->toArray()['props']['timezones'];

                $this->assertContains('Europe/Istanbul', $timezones);
                $this->assertContains('UTC', $timezones);
            });
    }
}
