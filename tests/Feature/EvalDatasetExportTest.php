<?php

namespace Tests\Feature;

use App\Console\Commands\ExportEvalDatasetCommand;
use App\Models\Card;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `php artisan ai:export-eval-dataset` sözleşmesi.
 *
 * Komutun tek işi geçmiş atamalardan ölçülebilir bir "ground truth" seti
 * çıkarmak. Buradaki testlerin çoğu tek bir şeyi kovalıyor: VERİ SIZINTISI.
 *
 * `JoinTaskAction` bir kullanıcıyı göreve katarken sprint'in gerektirdiği
 * yetenekleri o kullanıcıya otomatik veriyor. Dolayısıyla bir profildeki
 * yetenek, atamanın SEBEBİ değil SONUCU olabilir. Böyle bir profil üzerinde
 * "motor doğru kişiyi bulmuş mu" diye ölçmek, cevap anahtarını soru kâğıdına
 * yazıp sınav yapmaktır. Aşağıdaki testler komutun bunu (a) elenebiliyorsa
 * elediğini, (b) elenemiyorsa SESSİZ KALMADIĞINI doğruluyor.
 *
 * @see \App\Console\Commands\ExportEvalDatasetCommand
 * @see docs/MATCHING.md — "Evaluation"
 */
class EvalDatasetExportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Kartın sahibi bilerek ÇOK ESKİ bir tarihle yaratılıyor: bu kullanıcı
     * yalnızca workspace/board zincirini kurmak için var, ama aday havuzuna
     * o da giriyor. "Atamadan sonra kaydolan aday olamaz" kuralına takılıp
     * havuzdan düşseydi, testlerin sayımı gizemli biçimde değişirdi.
     */
    private function makeCard(string $title = 'Eval Card', ?string $description = null, ?int $sprintId = null): int
    {
        $owner = User::factory()->create([
            'role' => 'admin',
            'created_at' => '2020-01-01 00:00:00',
        ]);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'Eval Workspace',
            'slug' => 'eval-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Eval Board',
            'color' => '#ffffff',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $listId = DB::table('lists')->insertGetId([
            'board_id' => $boardId,
            'title' => 'Backlog',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('cards')->insertGetId([
            'list_id' => $listId,
            'sprint_id' => $sprintId,
            'title' => $title,
            'description' => $description,
            'position' => 0,
            'complexity_level' => 3,
            'version' => 1,
            'is_completed' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeSprint(string $name): int
    {
        return DB::table('sprints')->insertGetId([
            'name' => $name,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeSkill(string $name): Skill
    {
        /** @var Skill $skill */
        $skill = Skill::query()->create(['name' => $name.'-'.uniqid(), 'category' => 'hard']);

        return $skill;
    }

    /**
     * Kullanıcıyı karta atar. `$assignedAt` null ise damga da NULL kalır —
     * uygulamanın bugünkü davranışı (bkz. test_missing_assignment_date_...).
     */
    private function assign(int $cardId, User $user, ?string $assignedAt): void
    {
        DB::table('card_user')->insert([
            'card_id' => $cardId,
            'user_id' => $user->id,
            'created_at' => $assignedAt,
            'updated_at' => $assignedAt,
        ]);
    }

    private function giveSkill(User $user, Skill $skill, int $level, ?string $acquiredAt): void
    {
        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skill->id,
            'proficiency_level' => $level,
            'tasks_completed' => 0,
            'created_at' => $acquiredAt,
            'updated_at' => $acquiredAt,
        ]);
    }

    /**
     * Komutu çalıştırıp çıktısını dizi olarak döndürür.
     *
     * @return array<string, mixed>
     */
    private function export(): array
    {
        $path = storage_path('framework/testing/eval-'.uniqid().'.json');

        $this->artisan('ai:export-eval-dataset', ['--output' => $path])
            ->assertSuccessful();

        $contents = file_get_contents($path);
        $this->assertIsString($contents);
        @unlink($path);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    // ------------------------------------------------------------------
    // 1. Kapsam: neyin kayıt olduğu, neyin olmadığı
    // ------------------------------------------------------------------

    public function test_an_empty_database_produces_an_empty_dataset_not_a_crash(): void
    {
        $payload = $this->export();

        $this->assertSame(ExportEvalDatasetCommand::SCHEMA_VERSION, $payload['schema_version']);
        $this->assertSame('real', $payload['source']);
        $this->assertSame([], $payload['records']);
        $this->assertSame(0, $payload['counts']['records']);
    }

    public function test_an_empty_dataset_says_so_in_its_own_note(): void
    {
        // Boş bir dosyanın "neden boş" olduğunu dosyanın kendisi söylemeli;
        // aksi halde ileride biri onu bir ölçüm sanır.
        $payload = $this->export();

        $this->assertStringContainsString('bos', strtolower((string) $payload['note']));
    }

    public function test_only_completed_and_assigned_cards_become_records(): void
    {
        $user = User::factory()->create();

        $completedAndAssigned = $this->makeCard('Tamamlandi + atandi');
        $this->assign($completedAndAssigned, $user, '2026-06-01 09:00:00');

        // Tamamlanmış ama kimseye atanmamış: doğru cevabı yok.
        $this->makeCard('Tamamlandi, atanmadi');

        // Atandı ama tamamlanmamış: sonucu henüz bilinmiyor.
        $openCard = $this->makeCard('Acik kart');
        DB::table('cards')->where('id', $openCard)->update(['is_completed' => false]);
        $this->assign($openCard, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertCount(1, $payload['records']);
        $this->assertSame($completedAndAssigned, $payload['records'][0]['card_id']);
    }

    public function test_a_card_with_two_assignees_becomes_two_records(): void
    {
        // Metrik "tek doğru cevap" varsayıyor; iki atananı tek kayıtta
        // birleştirmek o varsayımı sessizce bozardı.
        $first = User::factory()->create();
        $second = User::factory()->create();
        $cardId = $this->makeCard();

        $this->assign($cardId, $first, '2026-06-01 09:00:00');
        $this->assign($cardId, $second, '2026-06-02 09:00:00');

        $payload = $this->export();

        $this->assertCount(2, $payload['records']);
        $this->assertSame(
            [$first->id, $second->id],
            array_column($payload['records'], 'assigned_user_id')
        );
    }

    public function test_the_description_falls_back_to_the_title_when_it_is_empty(): void
    {
        // Motor yalnızca `description` üzerinden skorluyor. Boş bırakmak
        // kaydı skorlanamaz hale getirirdi; başlık elimizdeki tek sinyal.
        $user = User::factory()->create();
        $cardId = $this->makeCard('Redis onbellek katmani', null);
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertSame('Redis onbellek katmani', $payload['records'][0]['description']);
    }

    public function test_the_whole_user_base_is_offered_as_the_candidate_pool(): void
    {
        // Herkes atama tarihinden ÖNCE kaydolmuş olmalı, yoksa aşağıdaki
        // "sonradan katılan aday olamaz" kuralı devreye girer.
        $registered = ['created_at' => '2026-01-01 00:00:00'];

        $assignee = User::factory()->create($registered);
        User::factory()->count(3)->create($registered);

        $cardId = $this->makeCard();
        $this->assign($cardId, $assignee, '2026-06-01 09:00:00');

        $payload = $this->export();

        // 4 kullanıcı + kartı üreten admin (makeCard) = 5.
        $this->assertCount(5, $payload['records'][0]['candidates']);
    }

    public function test_users_registered_after_the_assignment_are_not_candidates(): void
    {
        // O tarihte var olmayan biri seçilemezdi; havuza koymak metriği
        // gerçekte olmayan bir alternatife karşı ölçerdi.
        $assignee = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $latecomer = User::factory()->create(['created_at' => '2026-12-31 00:00:00']);

        $cardId = $this->makeCard();
        $this->assign($cardId, $assignee, '2026-06-01 09:00:00');

        $payload = $this->export();
        $ids = array_column($payload['records'][0]['candidates'], 'id');

        $this->assertContains($assignee->id, $ids);
        $this->assertNotContains($latecomer->id, $ids);
    }

    // ------------------------------------------------------------------
    // 1b. Seed verisi: sızıntı bayraklarının GÖREMEDİĞİ kirlenme
    // ------------------------------------------------------------------

    public function test_demo_seeded_cards_are_excluded_and_counted(): void
    {
        // `DemoSeeder` kartları tamamlanmış, atanmış ve damgalı üretir; bu
        // sınıftaki bütün sızıntı denetimlerinden `clean` olarak geçerler.
        // Ayırt edilebilen tek şey kaynakları: demo sprint'i.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);

        $demoSprint = $this->makeSprint(ExportEvalDatasetCommand::DEMO_SPRINT_NAME);
        $demoCard = $this->makeCard('Archived Task System Log #1', null, $demoSprint);
        $this->assign($demoCard, $user, '2026-06-01 09:00:00');

        $realCard = $this->makeCard('Gercek gorev');
        $this->assign($realCard, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertSame([$realCard], array_column($payload['records'], 'card_id'));
        $this->assertSame(1, $payload['counts']['demo_excluded']);
        $this->assertSame(1, $payload['counts']['records']);
    }

    public function test_the_exclusion_is_reported_in_the_dataset_itself(): void
    {
        // Sessizce süzmek, sessizce zehirlenmek kadar kötü: dosyayı altı ay
        // sonra açan kişi eksik sayıların nedenini dosyanın kendisinde
        // görebilmeli (`--stdout` kipinde konsol uyarısı da yok).
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $demoSprint = $this->makeSprint(ExportEvalDatasetCommand::DEMO_SPRINT_NAME);
        $demoCard = $this->makeCard('Archived Task System Log #1', null, $demoSprint);
        $this->assign($demoCard, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertSame([], $payload['records']);
        $this->assertSame(1, $payload['counts']['demo_excluded']);
        $this->assertStringContainsString('demo', strtolower((string) $payload['note']));
    }

    public function test_an_ordinary_sprint_is_not_mistaken_for_the_demo_sprint(): void
    {
        // Dışlama tam isim eşleşmesiyle yapılıyor; "sprint'i olan kart"
        // ya da benzer isimli bir sprint elenirse gerçek ölçüm veri kaybeder.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);

        $sprint = $this->makeSprint(ExportEvalDatasetCommand::DEMO_SPRINT_NAME.' (2026 Guz)');
        $cardId = $this->makeCard('Sprint gorevi', null, $sprint);
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertSame([$cardId], array_column($payload['records'], 'card_id'));
        $this->assertSame(0, $payload['counts']['demo_excluded']);
    }

    // ------------------------------------------------------------------
    // 2. Sızıntı: elenebilen kısım
    // ------------------------------------------------------------------

    public function test_skills_acquired_after_the_assignment_are_dropped(): void
    {
        // İşin özü. `JoinTaskAction` göreve katılan kullanıcıya sprint'in
        // yeteneklerini veriyor; o yetenek atamanın sonucu, sebebi değil.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $before = $this->makeSkill('laravel');
        $after = $this->makeSkill('docker');

        $this->giveSkill($user, $before, 4, '2026-05-01 00:00:00');
        $this->giveSkill($user, $after, 1, '2026-07-01 00:00:00');

        $cardId = $this->makeCard();
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $payload = $this->export();
        $candidate = collect($payload['records'][0]['candidates'])->firstWhere('id', $user->id);
        $names = array_column($candidate['skills'], 'name');

        $this->assertContains($before->name, $names);
        $this->assertNotContains($after->name, $names, 'Atamadan sonra edinilen yetenek elenmedi.');
    }

    public function test_a_fully_datable_record_is_marked_clean(): void
    {
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $this->giveSkill($user, $this->makeSkill('php'), 5, '2026-05-01 00:00:00');

        $cardId = $this->makeCard();
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertSame('clean', $payload['records'][0]['leakage']);
        $this->assertSame([], $payload['records'][0]['leakage_reasons']);
        $this->assertSame(1, $payload['counts']['clean']);
    }

    // ------------------------------------------------------------------
    // 3. Sızıntı: elenEMEyen kısım — NULL damgalar
    // ------------------------------------------------------------------

    public function test_a_skill_without_a_timestamp_marks_the_record_unknown(): void
    {
        // `user_skill.created_at` damgası sonradan eklendi ve geriye dönük
        // üretilemez. Bu satırlarda sızıntı AYIRT EDİLEMEZ.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $this->giveSkill($user, $this->makeSkill('vue'), 3, null);

        $cardId = $this->makeCard();
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertSame('unknown', $payload['records'][0]['leakage']);
        $this->assertContains(
            ExportEvalDatasetCommand::REASON_NO_SKILL_TIMESTAMP,
            $payload['records'][0]['leakage_reasons']
        );
        $this->assertSame(0, $payload['counts']['clean']);
        $this->assertSame(1, $payload['counts']['leakage_unknown']);
    }

    public function test_an_undatable_skill_is_flagged_but_kept(): void
    {
        // Atmak profili sistematik olarak eksiltir ve motoru haksız yere kötü
        // gösterirdi. Tutup işaretlemek kararı `run_eval.py`'ye bırakır — o da
        // bu kayıtları varsayılan olarak SKORLAMIYOR.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $skill = $this->makeSkill('angular');
        $this->giveSkill($user, $skill, 3, null);

        $cardId = $this->makeCard();
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $payload = $this->export();
        $candidate = collect($payload['records'][0]['candidates'])->firstWhere('id', $user->id);

        $this->assertSame([$skill->name], array_column($candidate['skills'], 'name'));
    }

    public function test_a_missing_assignment_date_marks_the_record_unknown(): void
    {
        // `Card::users()` ilişkisinde `withTimestamps()` yok, yani uygulama
        // `card_user.created_at`'i hiç yazmıyor. Karşılaştıracak bir tarih
        // olmadan hiçbir yetenek "atamadan sonra" diye elenemez.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $this->giveSkill($user, $this->makeSkill('python'), 5, '2026-05-01 00:00:00');

        $cardId = $this->makeCard();
        $this->assign($cardId, $user, null);

        $payload = $this->export();

        $this->assertNull($payload['records'][0]['assignment_date']);
        $this->assertSame('unknown', $payload['records'][0]['leakage']);
        $this->assertContains(
            ExportEvalDatasetCommand::REASON_NO_ASSIGNMENT_DATE,
            $payload['records'][0]['leakage_reasons']
        );
    }

    public function test_the_exporter_reflects_however_the_application_writes_card_user(): void
    {
        // Sabitlenen şey uygulamanın davranışı DEĞİL, ihracatçının sözleşmesi:
        // atama tarihi ne yazılmışsa onu bildirir ve yazılmamışsa kaydı
        // işaretler. `Card::users()` bir gün `withTimestamps()` kazanırsa bu
        // test yeşil kalır ve kayıtlar kendiliğinden `clean` olmaya başlar.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $cardId = $this->makeCard();

        /** @var Card $card */
        $card = Card::query()->findOrFail($cardId);
        $card->users()->syncWithoutDetaching([$user->id]);

        $stamped = DB::table('card_user')->where('card_id', $cardId)->value('created_at') !== null;

        $payload = $this->export();
        $record = $payload['records'][0];

        $this->assertSame($stamped, $record['assignment_date'] !== null);
        $this->assertSame(
            $stamped,
            ! in_array(
                ExportEvalDatasetCommand::REASON_NO_ASSIGNMENT_DATE,
                $record['leakage_reasons'],
                true
            )
        );
    }

    // ------------------------------------------------------------------
    // 4. Tekrarlanabilirlik
    // ------------------------------------------------------------------

    public function test_the_same_database_produces_a_byte_identical_file(): void
    {
        // Değerlendirme setinin diff'lenebilir olması gerekiyor: iki koşum
        // arasındaki fark VERİDEKİ fark olmalı, üretim zamanı ya da rastgele
        // sıralama değil.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        User::factory()->count(2)->create(['created_at' => '2026-01-01 00:00:00']);
        $this->giveSkill($user, $this->makeSkill('react'), 4, '2026-05-01 00:00:00');

        $cardId = $this->makeCard();
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $first = storage_path('framework/testing/eval-a-'.uniqid().'.json');
        $second = storage_path('framework/testing/eval-b-'.uniqid().'.json');

        $this->artisan('ai:export-eval-dataset', ['--output' => $first])->assertSuccessful();
        $this->artisan('ai:export-eval-dataset', ['--output' => $second])->assertSuccessful();

        $this->assertSame(hash_file('sha256', $first), hash_file('sha256', $second));

        @unlink($first);
        @unlink($second);
    }

    public function test_the_output_carries_no_wall_clock_value(): void
    {
        // Tekrarlanabilirliğin tek gerçek düşmanı bu. Bir "generated_at" alanı
        // eklemek yukarıdaki hash testini de sessizce anlamsızlaştırırdı.
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $cardId = $this->makeCard();
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        $payload = $this->export();

        $this->assertArrayNotHasKey('generated_at', $payload);
        $this->assertArrayNotHasKey('exported_at', $payload);
        $this->assertSame(
            ['schema_version', 'source', 'note', 'counts', 'records'],
            array_keys($payload)
        );
    }

    public function test_stdout_mode_writes_the_same_json_without_touching_disk(): void
    {
        $user = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $cardId = $this->makeCard();
        $this->assign($cardId, $user, '2026-06-01 09:00:00');

        // `Artisan::call` + `Artisan::output()`, `$this->artisan(...)` değil:
        // komut JSON'u tek parça halinde `output->write()` ile basıyor ve
        // PendingCommand'in beklenti mekanizması satır bazlı `writeln`
        // çağrılarını izliyor, ham yazmaları görmüyor.
        $exitCode = Artisan::call('ai:export-eval-dataset', ['--stdout' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"schema_version": 1', $output);
        $this->assertStringContainsString('"assigned_user_id": '.$user->id, $output);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->export(), $decoded);
    }
}
