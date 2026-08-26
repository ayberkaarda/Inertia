<?php

namespace Tests\Feature;

use App\Console\Commands\ExportEvalDatasetCommand;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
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
        $listId = DB::table('lists')->value('id');

        if ($listId === null) {
            $workspaceId = DB::table('workspaces')->insertGetId([
                'name' => 'Gercek Workspace',
                'slug' => 'gercek-workspace',
                'owner_id' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $boardId = DB::table('boards')->insertGetId([
                'workspace_id' => $workspaceId,
                'title' => 'Gercek Pano',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $listId = DB::table('lists')->insertGetId([
                'board_id' => $boardId,
                'title' => 'Backlog',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /** @var Card $card */
        $card = Card::query()->create([
            'list_id' => $listId,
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
        $this->assertSame(0, DB::table('workspaces')->count());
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
}
