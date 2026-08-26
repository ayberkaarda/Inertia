<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regresyon testleri: AiInsightsController, TalentMatrixController ve
 * WorkspaceController içindeki N+1 sorgu desenlerinin gerçekten çözüldüğünü
 * ve TalentMatrixController'daki rand() tabanlı ID üretiminin deterministik
 * hale getirildiğini kanıtlar.
 *
 * Kritik iddia sadece "sorgu sayısı bir üst sınırın altında" değil,
 * "veri hacmi artınca sorgu sayısı ARTMIYOR" (bkz. *_query_count_does_not_grow_*
 * testleri). Sabit bir üst sınır assert'i tek başına N+1'i yakalamaz; asıl kanıt
 * aynı endpoint'in az veri ile ve çok veri ile aynı sayıda sorgu atmasıdır.
 */
class QueryEfficiencyTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------------
    // Ortak kurulum yardımcıları (SprintAuthorizationTest / VaultSecurityTest
    // ile aynı desen: Card ve Sprint modellerinde factory yok, DB::table /
    // Model::create kullanılıyor)
    // ------------------------------------------------------------------

    private function seedBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'QE Workspace',
            'slug' => 'qe-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'QE Board',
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

    private function makeSkill(): int
    {
        return DB::table('skills')->insertGetId([
            'name' => 'Skill-'.uniqid(),
            'category' => 'hard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string,int> kategori => badge id
     */
    private function makeBadgesPerCategory(): array
    {
        $ids = [];
        foreach (['frontend', 'backend', 'devops', 'general'] as $cat) {
            $ids[$cat] = DB::table('badges')->insertGetId([
                'name' => ucfirst($cat).' Badge '.uniqid(),
                'category' => $cat,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $ids;
    }

    private function makeSprint(string $status = 'active'): int
    {
        return DB::table('sprints')->insertGetId([
            'name' => 'QE Sprint',
            'status' => $status,
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Bir kullanıcıya bir yetenek ve verilen rozetleri atar, ardından
     * $cardCount adet TAMAMLANMIŞ görev oluşturup kullanıcıya atar (her
     * göreve $badgeIds listesindeki ilk rozeti bağlar). AiInsights,
     * TalentMatrix ve Workspace endpoint'lerinin ihtiyaç duyduğu veriyi
     * tek yerden, aynı sprint/skill/badge setini yeniden kullanarak üretir
     * (böylece ölçümler yalnızca "kullanıcı/kart sayısı" değişkenini test eder,
     * kapsam dışı diğer N+1'leri -sprint sayısı gibi- kirletmez).
     */
    private function equipUser(User $user, int $listId, int $sprintId, int $skillId, array $badgeIds, int $cardCount = 2): void
    {
        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skillId,
            'proficiency_level' => 5,
            'tasks_completed' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($badgeIds as $badgeId) {
            DB::table('badge_user')->insert([
                'user_id' => $user->id,
                'badge_id' => $badgeId,
                'last_earned_at' => now()->subDays(2),
                'expires_at' => now()->addDays(30),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $firstBadgeId = array_values($badgeIds)[0] ?? null;

        for ($i = 0; $i < $cardCount; $i++) {
            $card = Card::create([
                'list_id' => $listId,
                'sprint_id' => $sprintId,
                'title' => 'Task '.$user->id.'-'.$i,
                'description' => '',
                'position' => 0,
                'complexity_level' => 5,
                'estimated_hours' => 8,
                'is_completed' => true,
                'updated_at' => now()->subDays(5),
            ]);

            DB::table('card_user')->insert([
                'card_id' => $card->id,
                'user_id' => $user->id,
            ]);

            if ($firstBadgeId) {
                DB::table('badge_card')->insertOrIgnore([
                    'badge_id' => $firstBadgeId,
                    'card_id' => $card->id,
                ]);
            }
        }
    }

    /**
     * $callback içinde çalışan tüm sorguları sayar; önceki (kurulum
     * aşamasındaki) sorguları dahil etmez.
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
    // AiInsightsController::index (dbTalent N+1 fix)
    // ==================================================================

    public function test_ai_insights_endpoint_returns_ok_with_expected_shape(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill();
        $badgeIds = $this->makeBadgesPerCategory();

        $me = User::factory()->create(['role' => 'user']);
        $this->equipUser($me, $listId, $sprintId, $skillId, $badgeIds, 2);

        // dbProjects için tamamlanmamış, aktif sprinte bağlı bir görev daha
        Card::create([
            'list_id' => $listId,
            'sprint_id' => $sprintId,
            'title' => 'Open Task',
            'description' => '',
            'position' => 1,
            'complexity_level' => 4,
            'estimated_hours' => 6,
            'is_completed' => false,
        ]);

        $response = $this->actingAs($me)->get(route('ai.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('AiInsights')
            ->has('dbTalent')
            ->has('dbProjects')
        );

        $talent = $response->inertiaProps('dbTalent');
        $this->assertNotEmpty($talent);
        foreach (['id', 'name', 'email', 'avatar', 'skills', 'performance', 'growth', 'growth_raw'] as $key) {
            $this->assertArrayHasKey($key, $talent[0], "dbTalent[0] içinde '$key' anahtarı eksik.");
        }

        $projects = $response->inertiaProps('dbProjects');
        $this->assertNotEmpty($projects);
        foreach (['name', 'complexity', 'reason', 'confidence'] as $key) {
            $this->assertArrayHasKey($key, $projects[0], "dbProjects[0] içinde '$key' anahtarı eksik.");
        }
    }

    public function test_ai_insights_query_count_does_not_grow_with_user_count(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill();
        $badgeIds = $this->makeBadgesPerCategory();

        $me = User::factory()->create(['role' => 'user']);
        $this->equipUser($me, $listId, $sprintId, $skillId, $badgeIds, 2);

        // "ben" dahil toplam 3 kullanıcı (User::take(8) sınırının altında)
        for ($i = 0; $i < 2; $i++) {
            $u = User::factory()->create(['role' => 'user']);
            $this->equipUser($u, $listId, $sprintId, $skillId, $badgeIds, 2);
        }

        $countWith3Users = $this->countQueries(function () use ($me) {
            $this->actingAs($me)->get(route('ai.index'))->assertOk();
        });

        // 3 kullanıcı daha ekle (toplam 6, hâlâ take(8) sınırının altında)
        for ($i = 0; $i < 3; $i++) {
            $u = User::factory()->create(['role' => 'user']);
            $this->equipUser($u, $listId, $sprintId, $skillId, $badgeIds, 2);
        }

        $countWith6Users = $this->countQueries(function () use ($me) {
            $this->actingAs($me)->get(route('ai.index'))->assertOk();
        });

        $this->assertSame(
            $countWith3Users,
            $countWith6Users,
            "AiInsightsController sorgu sayısı kullanıcı sayısıyla büyümemeli (N+1 regresyonu). 3 kullanıcı: {$countWith3Users}, 6 kullanıcı: {$countWith6Users}."
        );
        $this->assertLessThanOrEqual(15, $countWith6Users, 'AiInsightsController beklenenden fazla sorgu atıyor.');
    }

    // ==================================================================
    // TalentMatrixController::index (competency N+1 fix + deterministic id)
    // ==================================================================

    public function test_talent_matrix_endpoint_returns_ok_with_expected_shape(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill();
        $badgeIds = $this->makeBadgesPerCategory();

        $me = User::factory()->create(['role' => 'user']);
        $this->equipUser($me, $listId, $sprintId, $skillId, $badgeIds, 2);

        $response = $this->actingAs($me)->get(route('talent-matrix.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('TalentMatrix')
            ->has('talentScore')
            ->has('dbCompetencies')
            ->has('dbLearningPathNewest')
            ->has('dbLearningPathYesterday')
            ->has('topBadge')
        );

        $competencies = $response->inertiaProps('dbCompetencies');
        $this->assertNotEmpty($competencies);
        foreach (['id', 'category', 'skill', 'tasks'] as $key) {
            $this->assertArrayHasKey($key, $competencies[0], "dbCompetencies[0] içinde '$key' anahtarı eksik.");
        }

        $newest = $response->inertiaProps('dbLearningPathNewest');
        $this->assertNotEmpty($newest);
        foreach (['id', 'skill', 'time', 'status', 'type'] as $key) {
            $this->assertArrayHasKey($key, $newest[0], "dbLearningPathNewest[0] içinde '$key' anahtarı eksik.");
        }
    }

    public function test_talent_matrix_query_count_does_not_grow_with_category_or_card_count(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill();

        $me = User::factory()->create(['role' => 'user']);

        // Sadece 1 rozet kategorisi + 2 tamamlanmış görev
        $oneCategory = ['frontend' => DB::table('badges')->insertGetId([
            'name' => 'Frontend Badge '.uniqid(),
            'category' => 'frontend',
            'created_at' => now(),
            'updated_at' => now(),
        ])];
        $this->equipUser($me, $listId, $sprintId, $skillId, $oneCategory, 2);

        $countWith1Category = $this->countQueries(function () use ($me) {
            $this->actingAs($me)->get(route('talent-matrix.index'))->assertOk();
        });

        // Aynı kullanıcıya kalan 3 kategoriyi ve 10 kat daha fazla tamamlanmış
        // görev ekle (rozet kategorisi sayısı: 1 -> 4, görev sayısı: 2 -> 22)
        $moreBadges = [];
        foreach (['backend', 'devops', 'general'] as $cat) {
            $moreBadges[$cat] = DB::table('badges')->insertGetId([
                'name' => ucfirst($cat).' Badge '.uniqid(),
                'category' => $cat,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        foreach ($moreBadges as $badgeId) {
            DB::table('badge_user')->insert([
                'user_id' => $me->id,
                'badge_id' => $badgeId,
                'last_earned_at' => now()->subDays(2),
                'expires_at' => now()->addDays(30),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        for ($i = 0; $i < 20; $i++) {
            $card = Card::create([
                'list_id' => $listId,
                'sprint_id' => $sprintId,
                'title' => 'Extra Task '.$i,
                'description' => '',
                'position' => 0,
                'complexity_level' => 3,
                'estimated_hours' => 4,
                'is_completed' => true,
                'updated_at' => now()->subDays(3),
            ]);
            DB::table('card_user')->insert(['card_id' => $card->id, 'user_id' => $me->id]);
        }

        $countWith4Categories = $this->countQueries(function () use ($me) {
            $this->actingAs($me)->get(route('talent-matrix.index'))->assertOk();
        });

        $this->assertSame(
            $countWith1Category,
            $countWith4Categories,
            "TalentMatrixController sorgu sayısı rozet kategorisi / tamamlanmış görev sayısıyla büyümemeli (N+1 regresyonu). 1 kategori/2 görev: {$countWith1Category}, 4 kategori/22 görev: {$countWith4Categories}."
        );
        $this->assertLessThanOrEqual(15, $countWith4Categories, 'TalentMatrixController beklenenden fazla sorgu atıyor.');
    }

    public function test_talent_matrix_badge_history_ids_are_deterministic_and_unique(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill();

        $me = User::factory()->create(['role' => 'user']);

        $badgeId = DB::table('badges')->insertGetId([
            'name' => 'Repeatable Badge',
            'category' => 'frontend',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->equipUser($me, $listId, $sprintId, $skillId, ['frontend' => $badgeId], 1);

        // badge_user tablosunda (user_id, badge_id) unique constraint ile
        // korunuyor, yani aynı rozet için ikinci bir satır açılamaz. Burada
        // determinizmi ikinci, FARKLI bir rozetle sınıyoruz: aynı kullanıcının
        // birden fazla rozet geçmişi satırı olduğunda id üretimi (artık sadece
        // badge->id) yine de sabit ve kendi içinde benzersiz kalmalı.
        $secondBadgeId = DB::table('badges')->insertGetId([
            'name' => 'Second Badge',
            'category' => 'backend',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('badge_user')->insert([
            'user_id' => $me->id,
            'badge_id' => $secondBadgeId,
            'last_earned_at' => now()->subDays(10),
            'expires_at' => now()->addDays(30),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response1 = $this->actingAs($me)->get(route('talent-matrix.index'));
        $response2 = $this->actingAs($me)->get(route('talent-matrix.index'));

        $ids1 = collect($response1->inertiaProps('dbLearningPathNewest'))
            ->concat($response1->inertiaProps('dbLearningPathYesterday'))
            ->pluck('id')
            ->values()
            ->all();

        $ids2 = collect($response2->inertiaProps('dbLearningPathNewest'))
            ->concat($response2->inertiaProps('dbLearningPathYesterday'))
            ->pluck('id')
            ->values()
            ->all();

        // Aynı veriyle iki ayrı istek TAMAMEN aynı id listesini üretmeli
        // (rand() ile bu asla garanti edilemezdi).
        $this->assertSame($ids1, $ids2, 'Learning path ID\'leri render\'lar arasında değişmemeli (deterministik olmalı).');

        // 2 gerçek rozet geçmişi satırı + (Newest sekmesi boş kaldığı için
        // eklenen sabit "System AI / Standby" dolgu öğesi) = 3 öğe.
        $this->assertCount(3, $ids1, 'Beklenmeyen öğrenme yolu öğesi sayısı.');
        $this->assertSame($ids1, array_unique($ids1), 'Learning path ID\'leri kendi içinde benzersiz olmalı.');
    }

    // ==================================================================
    // WorkspaceController::index (dbAuthors N+1 fix)
    // ==================================================================

    public function test_workspace_endpoint_returns_ok_with_expected_shape(): void
    {
        $listId = $this->seedBoardList();
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill();
        $badgeIds = $this->makeBadgesPerCategory();

        $me = User::factory()->create(['role' => 'user']);
        $this->equipUser($me, $listId, $sprintId, $skillId, $badgeIds, 2);

        $response = $this->actingAs($me)->get(route('workspaces.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Workspaces/Index')
            ->has('dbStats')
            ->has('dbBoards')
            ->has('dbAuthors')
        );

        $stats = $response->inertiaProps('dbStats');
        $this->assertNotEmpty($stats);
        foreach (['title', 'value'] as $key) {
            $this->assertArrayHasKey($key, $stats[0], "dbStats[0] içinde '$key' anahtarı eksik.");
        }

        $authors = $response->inertiaProps('dbAuthors');
        $this->assertNotEmpty($authors);
        foreach (['name', 'skill', 'workload'] as $key) {
            $this->assertArrayHasKey($key, $authors[0], "dbAuthors[0] içinde '$key' anahtarı eksik.");
        }
    }

    public function test_workspace_query_count_does_not_grow_with_author_count(): void
    {
        $listId = $this->seedBoardList();
        // Tek bir sprint'i yeniden kullanıyoruz: WorkspaceController'daki
        // "Active Boards" bölümü (satır 41-57) bu görevin kapsamı dışında
        // (audit'te işaretlenmedi) ve sprint sayısıyla ayrı bir N+1 taşıyor;
        // burada sadece "yazarlar" (dbAuthors) bölümündeki fix'i izole
        // edebilmek için sprint sayısını sabit tutuyoruz.
        $sprintId = $this->makeSprint('active');
        $skillId = $this->makeSkill();
        $badgeIds = $this->makeBadgesPerCategory();

        $me = User::factory()->create(['role' => 'user']);
        $this->equipUser($me, $listId, $sprintId, $skillId, $badgeIds, 2);

        // Toplam 3 kullanıcı (User::take(6) sınırının altında)
        for ($i = 0; $i < 2; $i++) {
            $u = User::factory()->create(['role' => 'user']);
            $this->equipUser($u, $listId, $sprintId, $skillId, $badgeIds, 2);
        }

        $countWith3Authors = $this->countQueries(function () use ($me) {
            $this->actingAs($me)->get(route('workspaces.index'))->assertOk();
        });

        // Toplam 6 kullanıcı (User::take(6) sınırına tam ulaşır)
        for ($i = 0; $i < 3; $i++) {
            $u = User::factory()->create(['role' => 'user']);
            $this->equipUser($u, $listId, $sprintId, $skillId, $badgeIds, 2);
        }

        $countWith6Authors = $this->countQueries(function () use ($me) {
            $this->actingAs($me)->get(route('workspaces.index'))->assertOk();
        });

        $this->assertSame(
            $countWith3Authors,
            $countWith6Authors,
            "WorkspaceController sorgu sayısı yazar (kullanıcı) sayısıyla büyümemeli (N+1 regresyonu). 3 yazar: {$countWith3Authors}, 6 yazar: {$countWith6Authors}."
        );
        $this->assertLessThanOrEqual(20, $countWith6Authors, 'WorkspaceController beklenenden fazla sorgu atıyor.');
    }
}
