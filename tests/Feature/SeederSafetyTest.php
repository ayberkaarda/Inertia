<?php

namespace Tests\Feature;

use App\Console\Commands\ExportEvalDatasetCommand;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\ShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Seeder'larin sozlesmesi: `db:seed` VERI SILMEZ ve OLCUM UYDURMAZ.
 *
 * ------------------------------------------------------------------------
 * BULGU (olculdu, tahmin degil)
 * ------------------------------------------------------------------------
 * Eski `DatabaseSeeder` iki sey yapiyordu: (a) `Card::truncate()` +
 * `card_user` truncate — yani her ortamda butun kartlari ve atamalari
 * siliyordu; (b) 6 adet sahte "tamamlanmis + atanmis" kart uretiyordu.
 *
 * Faz 3B'de `Card::users()` iliskisi `withTimestamps()` kazaninca (b)
 * sessizce zehirli hale geldi: uydurma atamalar artik DAMGALI, dolayisiyla
 * `ai:export-eval-dataset` acisindan kusursuz. Duzeltmeden onceki olcum
 * (sqlite, in-memory): 6 kayit, 6'si `leakage: "clean"`. Sizinti bayraklari
 * bunu yakalayamaz cunku verinin kusuru tarihlenebilirligi degil, hic
 * yasanmamis olmasi.
 *
 * Asagidaki testler her iki yarayi da kapali tutuyor.
 *
 * @see \Database\Seeders\DatabaseSeeder
 * @see \Database\Seeders\DemoSeeder
 * @see \App\Console\Commands\ExportEvalDatasetCommand
 */
class SeederSafetyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Demo verisinden BAGIMSIZ, gercek bir "tamamlanmis + atanmis" kart.
     *
     * Kontrol grubu: dislama mekanizmasinin her seyi degil, yalnizca demo
     * kayitlarini eledigini gosterir. Aksi halde "veri seti bos" da testi
     * gecerdi.
     */
    private function makeRealAssignedCard(User $user, ?int $sprintId = null): Card
    {
        /** @var Card $card */
        $card = Card::query()->create([
            'sprint_id' => $sprintId,
            'title' => 'Gercek tamamlanmis gorev',
            'description' => 'Gercekten yapilmis is.',
            'complexity_level' => 4,
            'is_completed' => true,
        ]);

        $card->users()->attach($user->id, [
            'created_at' => now()->subMonth(),
            'updated_at' => now()->subMonth(),
        ]);

        return $card;
    }

    /**
     * Seeder'i `db:seed` komutunu ARADAN CIKARARAK calistirir.
     *
     * `$this->seed()` komutu cagirir; komut production'da `ConfirmableTrait`
     * yuzunden once onay sorar ve test ortaminda soru soramadigi icin baska
     * bir istisnayla patlar. O onay ekrani bir savunma degil: `--force` ile
     * gecilir ve zaten CI/deploy betikleri hep `--force` kullanir. Burada
     * olculen sey seeder'in KENDI reddi.
     */
    private function runDemoSeeder(): void
    {
        (new DemoSeeder)->setContainer($this->app)->run();
    }

    /**
     * @return array<string, mixed>
     */
    private function export(): array
    {
        $path = storage_path('framework/testing/seeder-safety-'.uniqid().'.json');

        $this->artisan('ai:export-eval-dataset', ['--output' => $path])->assertSuccessful();

        $contents = file_get_contents($path);
        $this->assertIsString($contents);
        @unlink($path);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    // ------------------------------------------------------------------
    // 1. DatabaseSeeder: idempotent ve yikici degil
    // ------------------------------------------------------------------

    public function test_the_default_seeder_is_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);

        $after = [
            'users' => User::query()->count(),
            'skills' => Skill::query()->count(),
            'badges' => Badge::query()->count(),
        ];

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($after, [
            'users' => User::query()->count(),
            'skills' => Skill::query()->count(),
            'badges' => Badge::query()->count(),
        ], 'Ikinci kosum kayit cogaltti.');
    }

    public function test_the_default_seeder_does_not_touch_the_admin_password(): void
    {
        // `updateOrCreate` olsaydi seeder'in her kosumu yoneticinin parolasini
        // tohum degerine geri dondururdu: sessiz bir guvenlik gerilemesi.
        $this->seed(DatabaseSeeder::class);

        /** @var User $admin */
        $admin = User::query()->where('email', DatabaseSeeder::ADMIN_EMAIL)->firstOrFail();
        $admin->forceFill(['password' => bcrypt('kullanici-kendi-parolasi')])->save();
        $hash = (string) $admin->password;

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($hash, (string) $admin->fresh()?->password);
    }

    public function test_the_default_seeder_deletes_no_cards_and_no_assignments(): void
    {
        // Eski surumun asil zarari: `db:seed` production'da bir kez
        // calistirilirsa butun kartlar ve atamalar giderdi.
        $user = User::factory()->create();
        $card = $this->makeRealAssignedCard($user);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('cards', ['id' => $card->id]);
        $this->assertDatabaseHas('card_user', ['card_id' => $card->id, 'user_id' => $user->id]);
    }

    public function test_the_default_seeder_fabricates_no_completed_cards(): void
    {
        // Temel veri seeder'i olcum uretmez. Bir tek sahte "tamamlanmis +
        // atanmis" kart bile ground truth'a girer ve metrigi uydurur.
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Card::query()->count());
        $this->assertSame(0, DB::table('card_user')->count());
        $this->assertSame([], $this->export()['records']);
    }

    // ------------------------------------------------------------------
    // 2. DemoSeeder: production'da reddeder
    // ------------------------------------------------------------------

    public function test_the_demo_seeder_refuses_to_run_in_production(): void
    {
        App::detectEnvironment(fn () => 'production');

        try {
            $this->expectException(RuntimeException::class);
            $this->runDemoSeeder();
        } finally {
            App::detectEnvironment(fn () => 'testing');
        }
    }

    public function test_the_demo_seeder_writes_nothing_when_it_refuses(): void
    {
        App::detectEnvironment(fn () => 'production');

        try {
            $this->runDemoSeeder();
            $this->fail('DemoSeeder production ortaminda calisti.');
        } catch (RuntimeException) {
            // beklenen
        } finally {
            App::detectEnvironment(fn () => 'testing');
        }

        // Kontrol production kosumunun EN BASINDA olmali: tek bir satir bile
        // yazilmissa demo veri urun verisine karismis demektir.
        $this->assertSame(0, Card::query()->count());
        $this->assertSame(0, Sprint::query()->count());
    }

    // ------------------------------------------------------------------
    // 3. Asil test: demo verisi ground truth'a GIRMEZ
    // ------------------------------------------------------------------

    public function test_demo_records_do_not_reach_the_ground_truth(): void
    {
        $this->seed(DemoSeeder::class);

        $demoCardIds = Card::query()
            ->whereIn(
                'sprint_id',
                Sprint::query()->where('name', ExportEvalDatasetCommand::DEMO_SPRINT_NAME)->select('id')
            )
            ->pluck('id')
            ->all();

        // Once bu kartlarin GERCEKTEN nitelikli gorundugunu kanitla: aksi
        // halde "dislandi" sonucu bosluga isaret edebilirdi.
        $this->assertCount(DemoSeeder::CARD_COUNT, $demoCardIds);
        $this->assertSame(
            DemoSeeder::CARD_COUNT,
            DB::table('card_user')->whereIn('card_id', $demoCardIds)->whereNotNull('created_at')->count(),
            'Demo atamalari damgali degil; test artik dogru seyi olcmuyor.'
        );

        /** @var User $user */
        $user = User::query()->firstOrFail();
        $real = $this->makeRealAssignedCard($user);

        $payload = $this->export();
        $exportedIds = array_column($payload['records'], 'card_id');

        $this->assertSame([$real->id], $exportedIds, 'Demo kart ground truth a sizdi.');
        $this->assertSame(DemoSeeder::CARD_COUNT, $payload['counts']['demo_excluded']);
        $this->assertSame(1, $payload['counts']['records']);

        // Kontrol kaydi `clean` cikmali: dislama her seyi degil, demo
        // kayitlarini eliyor.
        $this->assertSame('clean', $payload['records'][0]['leakage']);
    }

    public function test_the_exclusion_is_announced_not_silent(): void
    {
        // Sessiz suzme, sessiz zehirlenme kadar kotu: dosyayi sonradan acan
        // kisi eksik sayilarin nedenini gorebilmeli.
        $this->seed(DemoSeeder::class);

        $path = storage_path('framework/testing/seeder-safety-warn.json');

        $this->artisan('ai:export-eval-dataset', ['--output' => $path])
            ->expectsOutputToContain('DEMO VERISI BULUNDU')
            ->assertSuccessful();

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        @unlink($path);

        $this->assertStringContainsString('demo', strtolower((string) $payload['note']));
        $this->assertSame(DemoSeeder::CARD_COUNT, $payload['counts']['demo_excluded']);
    }

    public function test_the_demo_seeder_is_repeatable_and_spares_real_cards(): void
    {
        $this->seed(DemoSeeder::class);

        /** @var User $user */
        $user = User::query()->firstOrFail();
        $real = $this->makeRealAssignedCard($user);

        $this->seed(DemoSeeder::class);

        // Demo kartlar cogalmadi (eski kusak silinip yenisi kuruldu)...
        $this->assertSame(DemoSeeder::CARD_COUNT + 1, Card::query()->count());
        // ...ve silme kapsami demo sprint'iyle sinirli kaldi.
        $this->assertDatabaseHas('cards', ['id' => $real->id]);
        $this->assertDatabaseHas('card_user', ['card_id' => $real->id, 'user_id' => $user->id]);
    }

    // ------------------------------------------------------------------
    // 4. ShowcaseSeeder: README vitrin verisi ayni sozlesmeye uyuyor
    // ------------------------------------------------------------------

    /**
     * ShowcaseSeeder `Skill::where('name', ...)->first()` ile SkillSeeder'in
     * urettigi kanonik isimlere, `Badge::where('name', ...)->first()` ile de
     * BadgeSeeder'in isimlerine bagimli; ikisi de once calismis olmali.
     */
    private function runShowcaseSeeder(): void
    {
        $this->seed(DatabaseSeeder::class);
        (new ShowcaseSeeder)->setContainer($this->app)->run();
    }

    public function test_the_showcase_seeder_refuses_to_run_in_production(): void
    {
        $this->seed(DatabaseSeeder::class);

        App::detectEnvironment(fn () => 'production');

        try {
            $this->expectException(RuntimeException::class);
            (new ShowcaseSeeder)->setContainer($this->app)->run();
        } finally {
            App::detectEnvironment(fn () => 'testing');
        }
    }

    public function test_the_showcase_seeder_writes_nothing_when_it_refuses(): void
    {
        $this->seed(DatabaseSeeder::class);

        App::detectEnvironment(fn () => 'production');

        try {
            (new ShowcaseSeeder)->setContainer($this->app)->run();
            $this->fail('ShowcaseSeeder production ortaminda calisti.');
        } catch (RuntimeException) {
            // beklenen
        } finally {
            App::detectEnvironment(fn () => 'testing');
        }

        // Kontrol production kosumunun EN BASINDA olmali: DatabaseSeeder'in
        // urettigi temel verinin (admin) disinda hicbir sey yazilmamis olmali.
        $this->assertSame(0, Sprint::query()->count());
        $this->assertSame(0, Card::query()->count());
        $this->assertSame(0, DB::table('user_skill')->count());
        $this->assertSame(0, DB::table('badge_user')->count());
        $this->assertSame(0, SprintFile::query()->count());
    }

    public function test_the_showcase_seeder_is_idempotent(): void
    {
        $this->runShowcaseSeeder();

        $after = [
            'users' => User::query()->count(),
            'user_skill' => DB::table('user_skill')->count(),
            'badge_user' => DB::table('badge_user')->count(),
            'sprints' => Sprint::query()->count(),
            'cards' => Card::query()->count(),
            'card_user' => DB::table('card_user')->count(),
            'card_skill' => DB::table('card_skill')->count(),
            'sprint_files' => SprintFile::query()->count(),
            'conversations' => Conversation::query()->count(),
            'messages' => Message::query()->count(),
        ];

        // Ikinci kosum: DatabaseSeeder tekrar cagirilmiyor (zaten idempotent
        // oldugu ayrica test ediliyor), yalniz ShowcaseSeeder tekrar calisiyor.
        (new ShowcaseSeeder)->setContainer($this->app)->run();

        $this->assertSame($after, [
            'users' => User::query()->count(),
            'user_skill' => DB::table('user_skill')->count(),
            'badge_user' => DB::table('badge_user')->count(),
            'sprints' => Sprint::query()->count(),
            'cards' => Card::query()->count(),
            'card_user' => DB::table('card_user')->count(),
            'card_skill' => DB::table('card_skill')->count(),
            'sprint_files' => SprintFile::query()->count(),
            'conversations' => Conversation::query()->count(),
            'messages' => Message::query()->count(),
        ], 'Ikinci kosum kayit cogaltti.');
    }

    /**
     * `test_the_showcase_seeder_is_idempotent` yalnizca SAYILARIN sabit
     * kaldigini kanitliyor — bu, sayi sabit kalirken ICERIGIN degistigi bir
     * hatayi (ornegin: ayni sayida ama farkli gonderen/govde/zaman damgasiyla
     * yeniden yazilmis mesajlar) yakalamaz.
     *
     * Konusma `id`'si BILEREK karsilastirmaya dahil: `ensureConversation()`
     * `firstOrCreate` kullandigi icin bu id kosumlar arasinda SABIT kalmasi
     * gereken tek anahtar — asil idempotentlik sozlesmesi budur.
     *
     * Mesaj `id`'si ise BILEREK KARSILASTIRMA DISI: `purgePreviousShowcaseMessages`
     * onceki mesaj satirlarini SILIP yeniden yaziyor (DemoSeeder'in kartlar
     * icin kurdugu "purge + recreate" deseniyle ayni — orada da kart id'leri
     * her kosumda degisir, bkz. DemoSeeder::purgePreviousDemoCards), yani
     * mesaj id'sinin kosumlar arasi degismesi BEKLENEN davranis, ihlal degil.
     * Asil garanti SAYI ve ICERIK (gonderen, cozulmus govde, zaman damgasi)
     * sabitligidir — burada dogrulanan da bu.
     */
    public function test_the_showcase_seeder_leaves_conversation_content_unchanged_on_rerun(): void
    {
        $this->runShowcaseSeeder();

        $admin = User::query()->where('email', DatabaseSeeder::ADMIN_EMAIL)->firstOrFail();

        $snapshot = function () use ($admin): array {
            return Conversation::query()
                ->where('user_one_id', $admin->id)->orWhere('user_two_id', $admin->id)
                ->with('messages')
                ->orderBy('id')
                ->get()
                ->map(fn (Conversation $c) => [
                    'id' => $c->id,
                    'messages' => $c->messages
                        ->sortBy('created_at')
                        ->map(fn (Message $m) => [
                            $m->sender_id,
                            $m->body,
                            optional($m->created_at)->toIso8601String(),
                            optional($m->read_at)->toIso8601String(),
                        ])
                        ->values()
                        ->all(),
                ])
                ->all();
        };

        $before = $snapshot();
        $this->assertNotSame([], $before, 'Test hicbir seyi kanitlamiyor: admin icin hic konusma yok.');

        (new ShowcaseSeeder)->setContainer($this->app)->run();

        $this->assertEquals($before, $snapshot(), 'Ikinci kosum ayni konusmaya farkli icerik yazdi.');
    }

    /**
     * `/inbox` ekran goruntusunun kabul kriteri: admin'in en az 2, en fazla
     * 3 konusmasi olmali (gorev tanimi "2-3 konusma") ve her konusmada
     * 4-8 mesaj olmali. Sayilar tutarsa ekran goruntusu "0 active" gostermez.
     */
    public function test_admin_has_two_or_three_showcase_conversations_with_realistic_message_counts(): void
    {
        $this->runShowcaseSeeder();

        $admin = User::query()->where('email', DatabaseSeeder::ADMIN_EMAIL)->firstOrFail();

        $conversations = Conversation::query()
            ->where('user_one_id', $admin->id)->orWhere('user_two_id', $admin->id)
            ->withCount('messages')
            ->get();

        $this->assertGreaterThanOrEqual(2, $conversations->count());
        $this->assertLessThanOrEqual(3, $conversations->count());

        foreach ($conversations as $conversation) {
            $this->assertGreaterThanOrEqual(4, $conversation->messages_count);
            $this->assertLessThanOrEqual(8, $conversation->messages_count);
        }
    }

    /**
     * `messages.body` durağan halde şifreli olmalı (bkz. Message modelinin
     * `encrypted` cast'i, MessageEncryptionTest). Bu, ShowcaseSeeder'in ham
     * `DB::table('messages')->insert(...)` DEGIL model uzerinden
     * (`$conversation->messages()->create(...)`) yazdiginin kaniti: ham yazma
     * cast'i atlar ve ham kolonda DUZ METIN birakirdi.
     */
    public function test_showcase_messages_are_encrypted_at_rest(): void
    {
        $this->runShowcaseSeeder();

        $admin = User::query()->where('email', DatabaseSeeder::ADMIN_EMAIL)->firstOrFail();
        $conversationId = Conversation::query()
            ->where('user_one_id', $admin->id)->orWhere('user_two_id', $admin->id)
            ->value('id');

        /** @var \App\Models\Message $message */
        $message = Message::query()->where('conversation_id', $conversationId)->firstOrFail();

        $rawBody = (string) DB::table('messages')->where('id', $message->id)->value('body');

        $this->assertNotSame($message->body, $rawBody, 'Ham kolon duz metin — cast atlanmis olabilir.');
        $this->assertNotSame('', trim($message->body), 'Cozulmus govde bos.');
    }

    /**
     * MUTLAK DEGISMEZ: ShowcaseSeeder'in sprint'i DemoSeeder'in korumasindan
     * (sprint adi esitligi) YARARLANAMAZ, yani gercekten kendi uretimiyle
     * bu kurala uydugunu kanitlamasi gerekiyor.
     */
    public function test_showcase_completed_cards_have_no_assignees(): void
    {
        $this->runShowcaseSeeder();

        $showcaseSprintId = Sprint::query()->where('name', ShowcaseSeeder::SPRINT_NAME)->value('id');

        $this->assertNotNull($showcaseSprintId, 'Vitrin sprint\'i olusturulmadi.');
        $this->assertGreaterThan(
            0,
            Card::query()->where('sprint_id', $showcaseSprintId)->where('is_completed', true)->count(),
            'Test hicbir seyi kanitlamiyor: vitrin sprintinde tamamlanmis kart yok.'
        );

        $violations = Card::query()
            ->where('sprint_id', $showcaseSprintId)
            ->where('is_completed', true)
            ->whereHas('users')
            ->count();

        $this->assertSame(0, $violations, 'Tamamlanmis bir vitrin kartinin atanan kullanicisi var.');
    }

    public function test_showcase_seeder_does_not_grow_the_ground_truth_dataset(): void
    {
        // Bos bir veritabaninda "artmadi" kanitlamaz, cunku zaten 0'dan
        // 0'a gitmek onemsiz. Gercek dev ortamiyla aynı şekli kurmak icin
        // hem demo verisi (dislanan) hem de GERCEK bir tamamlanmis+atanmis
        // kart (dislanmayan, clean) once seed ediliyor.
        $this->seed(DemoSeeder::class);

        $user = User::factory()->create();
        $real = $this->makeRealAssignedCard($user);

        $before = $this->export();
        $this->assertSame(1, $before['counts']['records']);
        $this->assertSame([$real->id], array_column($before['records'], 'card_id'));

        $this->runShowcaseSeeder();

        $after = $this->export();

        $this->assertSame(
            $before['counts']['records'],
            $after['counts']['records'],
            'ShowcaseSeeder ai:export-eval-dataset kayit sayisini artirdi.'
        );
        $this->assertSame([$real->id], array_column($after['records'], 'card_id'));
    }

    // ------------------------------------------------------------------
    // 5. Genel degismez: status <-> is_completed HICBIR kartta ayrismaz
    // ------------------------------------------------------------------

    /**
     * Card modelinin docblock'unda ilan edilen degismez:
     * `status === 'done'` <=> `is_completed === true` (app/Models/Card.php:86-120).
     *
     * Bu, YALNIZCA DemoSeeder icin degil, seed edilen HERHANGI bir kart icin
     * gecerli olmasi gereken genel bir kural — bu yuzden burada tek bir
     * seeder'a degil, DatabaseSeeder + DemoSeeder + ShowcaseSeeder'in BIRLIKTE
     * urettigi butun veriye bakiyor.
     *
     * BULGU: DemoSeeder `WithoutModelEvents` kullaniyor ve demo kartlarini
     * `Card::create([... 'is_completed' => true ...])` ile olusturuyor, ama
     * `status` alanina hic dokunmuyordu (kolon, `is_completed` yazildiktan
     * SONRA, Faz 8'de eklendi). Sonuc: 6 demo kart `status = 'todo'` +
     * `is_completed = 1` ile DB'ye giriyordu — degismezin ihlali. Bu test
     * duzeltmeden ONCE KIRMIZIYDI (bkz. DemoSeeder::run() icindeki guncel
     * yorum), duzeltmeden SONRA yesile donuyor.
     */
    public function test_no_seeded_card_has_a_status_is_completed_mismatch(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);
        (new ShowcaseSeeder)->setContainer($this->app)->run();

        $this->assertGreaterThan(0, Card::query()->count(), 'Test hicbir seyi kanitlamiyor: hic kart yok.');

        $mismatched = Card::query()
            ->where(function ($query) {
                $query->where('status', Card::STATUS_DONE)->where('is_completed', false);
            })
            ->orWhere(function ($query) {
                $query->where('status', '!=', Card::STATUS_DONE)->where('is_completed', true);
            })
            ->count();

        $this->assertSame(
            0,
            $mismatched,
            'status <-> is_completed degismezi ihlal eden en az bir kart var (bkz. app/Models/Card.php:86-120).'
        );
    }
}
