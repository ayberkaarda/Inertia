<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Database\Factories\ConversationFactory;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * `messages.body` durağan halde şifreli.
 *
 * Bu testler iki ayrı şeyi ayrı ayrı ölçüyor ve ikisini birbirine
 * KARIŞTIRMIYOR:
 *
 *  - HAM KOLON: `DB::table('messages')` ile okunduğunda düz metin GÖRÜNMEMELİ.
 *    Cast'i atlamak zorunlu; Eloquent üzerinden bakmak şifrelemeyi test etmez,
 *    yalnızca cast'in kendi kendini geri çevirdiğini test eder.
 *  - UYGULAMA AKIŞI: kullanıcı hiçbir fark görmemeli. Gönderme yanıtı, oda
 *    geçmişi ve inbox önizlemesi düz metin taşımaya devam etmeli.
 *
 * Ayrıca: bu ŞİFRELEME UÇTAN UCA DEĞİL. Sunucu her mesajı düz metin görüyor
 * ve yayına düz metin koyuyor. Buradaki hiçbir test bunun aksini iddia etmez;
 * risk `e2e/README.md` içinde açıkça yazılı.
 */
class MessageEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIRMATION = 'Bu veritabanının GÜNCEL bir yedeği var mı ve devam edilsin mi?';

    /**
     * @return array{0: User, 1: User, 2: Conversation}
     */
    private function conversation(): array
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        $conversation = ConversationFactory::new()->create([
            'user_one_id' => $me->id,
            'user_two_id' => $peer->id,
        ]);

        return [$me, $peer, $conversation];
    }

    /**
     * Cast'i atlayarak ham kolon değerini oku.
     */
    private function rawBody(int $id): string
    {
        return (string) DB::table('messages')->where('id', $id)->value('body');
    }

    /**
     * Cast'i atlayarak ESKİ (şifreleme öncesi) bir satır yaz.
     */
    private function insertLegacyRow(Conversation $conversation, User $sender, string $body): int
    {
        return (int) DB::table('messages')->insertGetId([
            'conversation_id' => $conversation->id,
            'sender_id' => $sender->id,
            'body' => $body,
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------
    // 1) Kolon gerçekten şifreli
    // ------------------------------------------------------------------

    public function test_body_is_ciphertext_in_the_column_and_plaintext_through_the_model(): void
    {
        [$me, , $conversation] = $this->conversation();

        $plaintext = 'meet me at the docks at midnight';

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $me->id,
            'body' => $plaintext,
        ]);

        $raw = $this->rawBody($message->id);

        $this->assertNotSame($plaintext, $raw, 'body kolonu düz metin tutuyor.');
        $this->assertStringNotContainsString($plaintext, $raw, 'düz metin ham kolonda görünüyor.');
        $this->assertStringNotContainsString('midnight', $raw);

        // Zarf gerçekten Laravel zarfı ve gerçekten bizim anahtarımızla yazılmış.
        $this->assertSame($plaintext, Crypt::decryptString($raw));

        // Model tarafında hiçbir fark yok.
        $this->assertSame($plaintext, $message->fresh()->body);
    }

    public function test_body_at_the_validation_limit_survives_the_round_trip(): void
    {
        [$me, , $conversation] = $this->conversation();

        // `max:5000` KARAKTER. En kötü durum: her karakter 4 bayt.
        $plaintext = str_repeat('🔒', 5000);
        $this->assertSame(5000, mb_strlen($plaintext));
        $this->assertSame(20000, strlen($plaintext));

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $me->id,
            'body' => $plaintext,
        ]);

        $this->assertSame($plaintext, $message->fresh()->body);
        $this->assertStringNotContainsString('🔒', $this->rawBody($message->id));

        // Migration'ın gerekçesini ölç: en kötü durumdaki ciphertext TEXT'in
        // 65.535 baytlık sınırının yarısından fazlasını yiyor. MEDIUMTEXT'e
        // genişletme kararı bu sayıya dayanıyor.
        $bytes = strlen($this->rawBody($message->id));
        $this->assertGreaterThan(65535 * 0.5, $bytes);
        $this->assertLessThan(65535, $bytes);
    }

    // ------------------------------------------------------------------
    // 2) Uygulama akışı bozulmadı
    // ------------------------------------------------------------------

    public function test_sending_a_message_returns_plaintext_and_stores_ciphertext(): void
    {
        [$me, $peer, $conversation] = $this->conversation();

        $plaintext = 'the payload is readable to me';

        $response = $this->actingAs($me)
            ->postJson('/chat/'.$conversation->id.'/message', ['body' => $plaintext]);

        $response->assertOk();
        $response->assertJsonPath('body', $plaintext);

        $id = (int) $response->json('id');
        $this->assertStringNotContainsString($plaintext, $this->rawBody($id));

        // Karşı taraf odayı açtığında düz metni görüyor.
        $this->actingAs($peer)
            ->get('/chat/'.$me->id)
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($plaintext) {
                $messages = $page->toArray()['props']['messages'];
                $this->assertCount(1, $messages);
                $this->assertSame($plaintext, ((array) $messages[0])['body']);
            });

        // Inbox önizlemesi de.
        $this->actingAs($peer)
            ->get('/inbox')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($plaintext) {
                $conversations = $page->toArray()['props']['conversations'];
                $this->assertCount(1, $conversations);
                $this->assertSame($plaintext, ((array) $conversations[0])['last_message']);
            });
    }

    public function test_marking_as_read_does_not_disturb_the_encrypted_body(): void
    {
        [$me, $peer, $conversation] = $this->conversation();

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $peer->id,
            'body' => 'read me',
        ]);

        $before = $this->rawBody($message->id);

        $this->actingAs($me)
            ->postJson('/chat/'.$conversation->id.'/read')
            ->assertOk();

        // Toplu UPDATE yalnızca `read_at`'e dokunuyor: ciphertext bayt bayt aynı.
        $this->assertSame($before, $this->rawBody($message->id));
        $this->assertSame('read me', $message->fresh()->body);
        $this->assertNotNull($message->fresh()->read_at);
    }

    // ------------------------------------------------------------------
    // 3) Taşıma komutu
    // ------------------------------------------------------------------

    public function test_command_encrypts_legacy_plaintext_rows(): void
    {
        [$me, , $conversation] = $this->conversation();

        $id = $this->insertLegacyRow($conversation, $me, 'legacy plaintext row');

        $this->assertSame('legacy plaintext row', $this->rawBody($id));

        $this->artisan('messages:encrypt-bodies', ['--force' => true])
            ->assertSuccessful();

        $raw = $this->rawBody($id);

        $this->assertNotSame('legacy plaintext row', $raw);
        $this->assertSame('legacy plaintext row', Crypt::decryptString($raw));
        $this->assertSame('legacy plaintext row', Message::find($id)->body);
    }

    public function test_command_is_idempotent_and_does_not_double_encrypt(): void
    {
        [$me, , $conversation] = $this->conversation();

        $id = $this->insertLegacyRow($conversation, $me, 'run me twice');

        $this->artisan('messages:encrypt-bodies', ['--force' => true])->assertSuccessful();
        $afterFirst = $this->rawBody($id);

        $this->artisan('messages:encrypt-bodies', ['--force' => true])->assertSuccessful();
        $afterSecond = $this->rawBody($id);

        // Ciphertext dokunulmadan bırakıldı — yeniden şifrelenseydi rastgele IV
        // yüzünden farklı olurdu, çift şifrelenseydi zaten daha uzun olurdu.
        $this->assertSame($afterFirst, $afterSecond);

        // ÇİFT ŞİFRELEME KANITI: bir kez çözmek düz metni vermeli. Çift
        // şifrelenmiş olsaydı bir kez çözmek yine bir zarf verirdi.
        $once = Crypt::decryptString($afterSecond);
        $this->assertSame('run me twice', $once);
        $this->assertSame('run me twice', Message::find($id)->body);
    }

    public function test_command_leaves_already_encrypted_rows_untouched(): void
    {
        [$me, , $conversation] = $this->conversation();

        // Cast üzerinden yazılmış, yani zaten şifreli bir satır.
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $me->id,
            'body' => 'already encrypted',
        ]);

        $before = $this->rawBody($message->id);

        $this->artisan('messages:encrypt-bodies', ['--force' => true])
            ->assertSuccessful();

        $this->assertSame($before, $this->rawBody($message->id));
    }

    public function test_command_refuses_rows_that_look_encrypted_but_cannot_be_decrypted(): void
    {
        [$me, , $conversation] = $this->conversation();

        // Başka bir anahtarla yazılmış geçerli bir Laravel zarfı: zarf sezgisi
        // "şifreli" der, MAC doğrulaması "benim anahtarım değil" der.
        $foreign = new Encrypter(random_bytes(32), 'aes-256-cbc');
        $orphan = $this->insertLegacyRow($conversation, $me, $foreign->encryptString('written under a lost key'));

        // Yanında gerçek bir düz metin satırı da olsun: komut ona da
        // DOKUNMAMALI, çünkü hiçbir şey yazmadan durur.
        $plain = $this->insertLegacyRow($conversation, $me, 'innocent bystander');

        $orphanBefore = $this->rawBody($orphan);

        $this->artisan('messages:encrypt-bodies', ['--force' => true])
            ->assertFailed();

        $this->assertSame($orphanBefore, $this->rawBody($orphan));
        $this->assertSame('innocent bystander', $this->rawBody($plain));
    }

    public function test_command_requires_confirmation_before_writing(): void
    {
        [$me, , $conversation] = $this->conversation();

        $id = $this->insertLegacyRow($conversation, $me, 'not without a backup');

        $this->artisan('messages:encrypt-bodies')
            ->expectsConfirmation(self::CONFIRMATION, 'no')
            ->assertFailed();

        $this->assertSame('not without a backup', $this->rawBody($id));

        $this->artisan('messages:encrypt-bodies')
            ->expectsConfirmation(self::CONFIRMATION, 'yes')
            ->assertSuccessful();

        $this->assertSame('not without a backup', Crypt::decryptString($this->rawBody($id)));
    }

    public function test_dry_run_writes_nothing(): void
    {
        [$me, , $conversation] = $this->conversation();

        $id = $this->insertLegacyRow($conversation, $me, 'look but do not touch');

        $this->artisan('messages:encrypt-bodies', ['--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame('look but do not touch', $this->rawBody($id));
    }
}
