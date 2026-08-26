<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Notification;
use App\Models\User;
use App\Services\Dashboard\DashboardCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Api\DashboardController::index önbelleğinin testleri.
 *
 * Uç denetimde "~15 ayrı sorgu + User::all() + Card::take(50)" olarak
 * ölçülmüştü ve SidebarHeaderLayout.jsx ile Dashboard.jsx aynı sayfada onu
 * İKİ KEZ çağırıyor. Buradaki testler önbelleğin üç şeyi aynı anda sağladığını
 * kilitliyor:
 *
 *   1. GÖVDE DEĞİŞMEDİ — soğuk ve sıcak önbellek birebir aynı JSON'u döner
 *      (ApiContractTest ve QueryEfficiencyTest bu ucun sözleşmesini denetliyor).
 *   2. GERÇEKTEN UCUZLADI — ikinci istek belirgin şekilde daha az sorgu atar.
 *   3. GÜVENLİ — önbellek kullanıcıya özel. Global bir anahtar, ilk isteği
 *      atan kullanıcının kişisel verisini (smart_suggestion, notifications,
 *      skill_match_rate) herkese servis ederdi.
 *
 * Not: phpunit.xml CACHE_STORE=array'i zorluyor. Laravel'de ArrayStore da
 * RedisStore gibi TaggableStore'dan türüyor, bu yüzden tag'li önbellek testte
 * de canlıdaki gibi çalışıyor; phpunit.xml'e dokunmaya gerek kalmadı.
 */
class DashboardCacheTest extends TestCase
{
    use RefreshDatabase;

    private const VERSIONED_ENDPOINT = '/api/v1/dashboard';

    // ------------------------------------------------------------------
    // Kurulum yardımcıları (QueryEfficiencyTest ile aynı desen: Card ve
    // Sprint modellerinde factory yok, DB::table / Model::create kullanılıyor)
    // ------------------------------------------------------------------

    private function seedBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'Cache Workspace',
            'slug' => 'cache-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Cache Board',
            'color' => '#ffffff',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('lists')->insertGetId([
            'board_id' => $boardId,
            'title' => 'Backlog',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeSprint(string $status = 'active'): int
    {
        return DB::table('sprints')->insertGetId([
            'name' => 'Cache Sprint',
            'status' => $status,
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeSkill(string $name): int
    {
        return DB::table('skills')->insertGetId([
            'name' => $name,
            'category' => 'hard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function grantSkill(User $user, int $skillId): void
    {
        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skillId,
            'proficiency_level' => 5,
            'tasks_completed' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeCard(int $listId, int $sprintId, string $title, int $complexity = 9, bool $completed = false): Card
    {
        return Card::create([
            'list_id' => $listId,
            'sprint_id' => $sprintId,
            'title' => $title,
            'description' => '',
            'position' => 0,
            'complexity_level' => $complexity,
            'estimated_hours' => 8,
            'is_completed' => $completed,
        ]);
    }

    /**
     * $callback içinde çalışan tüm sorguları sayar; önceki (kurulum
     * aşamasındaki) sorguları dahil etmez. QueryEfficiencyTest'teki kalıbın
     * aynısı.
     */
    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $count = count(DB::getQueryLog());
        DB::flushQueryLog();

        return $count;
    }

    // ==================================================================
    // 1. Gövde değişmedi: soğuk == sıcak
    // ==================================================================

    public function test_cold_and_warm_cache_return_the_identical_body(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill('React');

        $user = User::factory()->create(['role' => 'user']);
        $this->grantSkill($user, $skillId);

        $card = $this->makeCard($listId, $sprintId, 'Open Task');
        $card->requiredSkills()->syncWithoutDetaching([$skillId => ['min_required_level' => 1]]);
        $card->users()->syncWithoutDetaching([$user->id]);

        Notification::create([
            'user_id' => $user->id,
            'type' => 'info',
            'message' => 'Cold/warm parity',
        ]);

        $cold = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $cold->assertOk();

        $warm = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $warm->assertOk();

        $this->assertSame(
            $cold->getContent(),
            $warm->getContent(),
            'Önbellek sıcakken gövde soğuk isteğinkinden farklı — /api/v1/dashboard sözleşmesi bozuldu.'
        );

        // Zarf da aynı kalmalı: kökte sadece "data".
        $this->assertSame(['data'], array_keys($warm->json()));
    }

    public function test_deprecated_flat_endpoint_body_is_also_identical_when_cached(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $user = User::factory()->create(['role' => 'user']);
        $this->makeCard($listId, $sprintId, 'Legacy Task');

        $cold = $this->actingAs($user)->getJson('/dashboard-stats');
        $cold->assertOk();
        $cold->assertHeader('Deprecation', 'true');

        $warm = $this->actingAs($user)->getJson('/dashboard-stats');
        $warm->assertOk();
        $warm->assertHeader('Deprecation', 'true');

        $this->assertSame($cold->getContent(), $warm->getContent());
        // Eski istemciler yükü kökten okuyor; zarf EKLENMEMELİ.
        $this->assertArrayNotHasKey('data', $warm->json());
        $this->assertArrayHasKey('skill_match_rate', $warm->json());
    }

    // ==================================================================
    // 2. Gerçekten ucuzladı
    // ==================================================================

    public function test_second_request_runs_significantly_fewer_queries(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill('Go');

        $user = User::factory()->create(['role' => 'user']);
        $this->grantSkill($user, $skillId);

        for ($i = 0; $i < 3; $i++) {
            $card = $this->makeCard($listId, $sprintId, 'Task '.$i);
            $card->requiredSkills()->syncWithoutDetaching([$skillId => ['min_required_level' => 1]]);
            $card->users()->syncWithoutDetaching([$user->id]);
        }

        $coldQueries = $this->countQueries(function () use ($user) {
            $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT)->assertOk();
        });

        $warmQueries = $this->countQueries(function () use ($user) {
            $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT)->assertOk();
        });

        $this->assertGreaterThanOrEqual(
            10,
            $coldQueries,
            'Soğuk istek beklenenden az sorgu attı; test artık gerçek maliyeti ölçmüyor olabilir.'
        );

        $this->assertLessThan(
            (int) ($coldQueries / 2),
            $warmQueries,
            "Sıcak istek belirgin şekilde daha ucuz olmalı. Soğuk: {$coldQueries}, sıcak: {$warmQueries}."
        );

        // Sıcak yolda dashboard hesabından TEK BİR sorgu bile kalmamalı.
        // Geriye sayılan birkaç sorgu HandleInertiaRequests::share'in her
        // istekte paylaştığı rozet/bildirim propları; bu görevin kapsamı
        // dışındalar ve önbellekten bağımsız olarak her istekte çalışıyorlar.
        $this->assertLessThanOrEqual(
            5,
            $warmQueries,
            "Sıcak istekte dashboard hesabından sorgu sızıyor olabilir (sıcak: {$warmQueries})."
        );
    }

    // ==================================================================
    // 3. GÜVENLİK — önbellek kullanıcıya özel
    // ==================================================================

    public function test_cached_dashboard_is_isolated_per_user(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill('Rust');

        // A: yetenekli + kişisel bildirimi olan kullanıcı
        $userA = User::factory()->create(['role' => 'user']);
        $this->grantSkill($userA, $skillId);
        Notification::create([
            'user_id' => $userA->id,
            'type' => 'info',
            'message' => 'SECRET-FOR-A',
        ]);

        // B: yeteneksiz + kendi bildirimi olan kullanıcı
        $userB = User::factory()->create(['role' => 'user']);
        Notification::create([
            'user_id' => $userB->id,
            'type' => 'info',
            'message' => 'SECRET-FOR-B',
        ]);

        $card = $this->makeCard($listId, $sprintId, 'Rust Task');
        $card->requiredSkills()->syncWithoutDetaching([$skillId => ['min_required_level' => 1]]);

        // A önce istiyor: önbelleği A'nın verisiyle ısıtır.
        $responseA = $this->actingAs($userA)->getJson(self::VERSIONED_ENDPOINT);
        $responseA->assertOk();
        $dataA = $responseA->json('data');

        // B sonra istiyor: A'nın ısıttığı girdiyi ASLA görmemeli.
        $responseB = $this->actingAs($userB)->getJson(self::VERSIONED_ENDPOINT);
        $responseB->assertOk();
        $dataB = $responseB->json('data');

        $this->assertStringNotContainsString(
            'SECRET-FOR-A',
            (string) $responseB->getContent(),
            'B kullanıcısı A kullanıcısının bildirimini gördü — önbellek anahtarı kullanıcıya özel değil (yatay yetki ihlali).'
        );
        $this->assertStringContainsString('SECRET-FOR-B', (string) $responseB->getContent());

        // Kişisel istatistikler de karışmamalı: A'nın yeteneği var, B'nin yok.
        $this->assertNotSame(
            $dataA['skill_match_rate'],
            $dataB['skill_match_rate'],
            'İki kullanıcı aynı skill_match_rate değerini aldı — önbellek girdisi paylaşılıyor.'
        );
        $this->assertSame(15, $dataB['skill_match_rate']);

        // A'nın gövdesi ısınmadan önceki hâliyle aynı kalmalı (B onu ezmedi).
        $responseAAgain = $this->actingAs($userA)->getJson(self::VERSIONED_ENDPOINT);
        $responseAAgain->assertOk();
        $this->assertSame($responseA->getContent(), $responseAAgain->getContent());
    }

    public function test_cache_entry_is_written_under_a_user_scoped_key(): void
    {
        $this->seedBoardList();
        $userA = User::factory()->create(['role' => 'user']);
        $userB = User::factory()->create(['role' => 'user']);

        $cache = app(DashboardCache::class);
        $tagged = Cache::tags([DashboardCache::TAG]);

        $this->actingAs($userA)->getJson(self::VERSIONED_ENDPOINT)->assertOk();

        $this->assertNotNull(
            $tagged->get($cache->key($userA->id)),
            'A kullanıcısının isteği "'.$cache->key($userA->id).'" anahtarını yazmalıydı.'
        );
        $this->assertNull(
            $tagged->get($cache->key($userB->id)),
            'B kullanıcısı hiç istek atmadı; ona ait bir önbellek girdisi olmamalı.'
        );
    }

    // ==================================================================
    // 4. Olay bazlı geçersiz kılma
    // ==================================================================

    public function test_completing_a_card_invalidates_the_cache(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $user = User::factory()->create(['role' => 'user']);

        // complexity_level >= 8 ve tamamlanmamış => bottleneck_alerts = 1
        $card = $this->makeCard($listId, $sprintId, 'Heavy Task', 9);

        $before = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $before->assertOk();
        $this->assertSame(1, $before->json('data.bottleneck_alerts'));

        // Kart tamamlanıyor (Card observer -> DashboardCache::flush)
        $card->update(['is_completed' => true]);

        $after = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $after->assertOk();
        $this->assertSame(
            0,
            $after->json('data.bottleneck_alerts'),
            'Kart tamamlandıktan sonra hâlâ eski gövde dönüyor — önbellek geçersiz kılınmamış.'
        );
    }

    public function test_assigning_a_user_to_a_task_invalidates_the_cache(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill('Kotlin');

        $user = User::factory()->create(['role' => 'user']);
        $this->grantSkill($user, $skillId);

        $card = $this->makeCard($listId, $sprintId, 'Unassigned Task');
        $card->requiredSkills()->syncWithoutDetaching([$skillId => ['min_required_level' => 1]]);

        // Atanmış kart yok => global_synergy varsayılan 85
        $before = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $before->assertOk();
        $this->assertSame(85, $before->json('data.global_synergy'));

        // Kullanıcı-göreve atama SADECE card_user pivotuna yazar; Eloquent
        // bunun için model olayı üretmez. Katman 3 (yazma dinleyicisi) yoksa
        // bu istek bayat 85'i döndürürdü.
        $card->users()->syncWithoutDetaching([$user->id]);

        $after = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $after->assertOk();
        $this->assertSame(
            100,
            $after->json('data.global_synergy'),
            'Pivot yazması (kullanıcı-göreve atama) önbelleği geçersiz kılmadı.'
        );
    }

    public function test_granting_a_skill_through_the_pivot_invalidates_the_cache(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill('Elixir');

        $user = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($listId, $sprintId, 'Elixir Task');
        $card->requiredSkills()->syncWithoutDetaching([$skillId => ['min_required_level' => 1]]);

        $before = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $before->assertOk();
        $this->assertSame(15, $before->json('data.skill_match_rate'));

        // Yetenek verme de saf pivot yazması (user_skill).
        $this->grantSkill($user, $skillId);

        $after = $this->actingAs($user)->getJson(self::VERSIONED_ENDPOINT);
        $after->assertOk();
        $this->assertSame(
            100,
            $after->json('data.skill_match_rate'),
            'user_skill pivot yazması önbelleği geçersiz kılmadı.'
        );
    }
}
