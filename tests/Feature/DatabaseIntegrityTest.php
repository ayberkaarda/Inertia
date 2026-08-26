<?php

namespace Tests\Feature;

use App\Models\Skill;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Şema seviyesindeki garantilerin regresyon testleri.
 *
 * Buradaki iddiaların hepsi MIGRATION'ların ürettiği şema hakkında; hiçbiri
 * controller davranışını ölçmüyor. Amaç, ileride bir migration sessizce geri
 * alındığında ya da bir ilişki tanımı değiştiğinde bunun testte patlaması:
 *
 *  - Sorgu yollarının dayandığı index'ler gerçekten var mı?
 *  - Pivot tablolarda mükerrer satır DB seviyesinde imkânsız mı?
 *  - Ölü şema artıkları (skill_user tablosu, messages.is_read kolonu) geri geldi mi?
 *  - user_skill pivot damgaları yazılıyor mu? (Faz 3B'nin veri ön koşulu.)
 *  - users.timezone hem şemada hem toplu atamada mevcut mu?
 */
class DatabaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function makeSkill(string $name = 'PHP'): int
    {
        return DB::table('skills')->insertGetId([
            'name' => $name.'-'.uniqid(),
            'category' => 'hard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeCard(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'DI Workspace',
            'slug' => 'di-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'DI Board',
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
            'title' => 'DI Card',
            'position' => 0,
            'complexity_level' => 1,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeBadge(): int
    {
        return DB::table('badges')->insertGetId([
            'name' => 'DI Badge-'.uniqid(),
            'category' => 'frontend',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------
    // 1. Index'ler
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0:string,1:string}>
     */
    public static function indexProvider(): array
    {
        return [
            'chat sorgusu' => ['messages', 'messages_conversation_id_created_at_index'],
            'dashboard suzgeci' => ['cards', 'cards_sprint_id_is_completed_index'],
            'ExpireSprintsJob taramasi' => ['sprints', 'sprints_status_end_date_index'],
            'ApplySkillDecayJob taramasi' => ['user_skill', 'user_skill_expires_at_index'],
        ];
    }

    #[DataProvider('indexProvider')]
    public function test_performance_indexes_exist(string $table, string $index): void
    {
        $this->assertContains(
            $index,
            Schema::getIndexListing($table),
            "{$table} tablosunda {$index} index'i yok — sorgu tam taramaya düşer."
        );
    }

    // ------------------------------------------------------------------
    // 2. Unique constraint'ler
    // ------------------------------------------------------------------

    public function test_user_skill_rejects_duplicate_pair(): void
    {
        $user = User::factory()->create();
        $skillId = $this->makeSkill();

        $row = [
            'user_id' => $user->id,
            'skill_id' => $skillId,
            'proficiency_level' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('user_skill')->insert($row);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('user_skill')->insert($row);
    }

    public function test_card_user_rejects_duplicate_pair(): void
    {
        $user = User::factory()->create();
        $cardId = $this->makeCard();

        $row = [
            'card_id' => $cardId,
            'user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('card_user')->insert($row);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('card_user')->insert($row);
    }

    /**
     * badge_user BİLEREK unique DEĞİL — ve bu test o durumu görünür tutuyor.
     *
     * Denetimin tespiti doğru: composite anahtar hiç uygulanmamış (bkz.
     * 2026_08_26_090100_add_unique_constraints_to_pivot_tables docblock'u).
     * Ama mükerrer (user_id, badge_id) satırı burada kaza değil, yürürlükteki
     * davranış: Api\TalentMatrixController learning path öğelerini
     * `badge->id.'-'.$historyIndex` ile numaralandırıyor, yani aynı rozetin
     * birden çok kez kazanılabildiğini VARSAYIYOR.
     *
     * Dolayısıyla bu test bir iddia değil, bir İŞARET: gün gelip "aynı rozet tek
     * satır, last_earned_at güncellenir" kararı verilirse bu test kırmızıya döner
     * ve karar bilinçli olarak buradan geçer — sessizce kaymaz.
     */
    public function test_badge_user_still_allows_duplicate_pairs_by_design(): void
    {
        $user = User::factory()->create();
        $badgeId = $this->makeBadge();

        $row = [
            'user_id' => $user->id,
            'badge_id' => $badgeId,
            'last_earned_at' => now(),
            'expires_at' => now()->addDays(30),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('badge_user')->insert($row);
        DB::table('badge_user')->insert($row);

        $this->assertSame(2, DB::table('badge_user')->where('user_id', $user->id)->count());
    }

    // ------------------------------------------------------------------
    // 3. user_skill pivot damgaları
    // ------------------------------------------------------------------

    /**
     * User::skills() ilişkisi withTimestamps() içermediği sürece attach() pivot
     * satırını damgasız yazıyordu; created_at NULL kalıyordu. Faz 3B'nin
     * "yetenek göreve atanmadan önce mi sonra mı edinildi" ayrımı bu damgaya
     * dayandığı için burada kilitleniyor.
     */
    public function test_attaching_a_skill_writes_pivot_timestamps(): void
    {
        $user = User::factory()->create();
        $skillId = $this->makeSkill();

        $user->skills()->attach($skillId, ['proficiency_level' => 5]);

        $pivot = DB::table('user_skill')
            ->where('user_id', $user->id)
            ->where('skill_id', $skillId)
            ->first();

        $this->assertNotNull($pivot);
        $this->assertNotNull($pivot->created_at, 'user_skill.created_at attach() sırasında yazılmadı.');
        $this->assertNotNull($pivot->updated_at, 'user_skill.updated_at attach() sırasında yazılmadı.');
    }

    public function test_syncing_skills_writes_pivot_timestamps(): void
    {
        $user = User::factory()->create();
        $skillId = $this->makeSkill('Vue');

        $user->skills()->sync([$skillId => ['proficiency_level' => 2]]);

        $this->assertNotNull(
            DB::table('user_skill')->where('user_id', $user->id)->value('created_at'),
            'sync() pivot damgalarını yazmadı.'
        );
    }

    /**
     * Skill::users() tarafında withTimestamps() zaten vardı; iki yönün de aynı
     * davranması gerektiğini kayda geçiriyoruz ki ileride biri tekrar ayrılmasın.
     */
    public function test_both_sides_of_the_user_skill_relation_agree_on_timestamps(): void
    {
        $user = User::factory()->create();
        $skill = Skill::create(['name' => 'Symfony-'.uniqid(), 'category' => 'hard']);

        $skill->users()->attach($user->id, ['proficiency_level' => 1]);

        $this->assertNotNull(
            DB::table('user_skill')->where('skill_id', $skill->id)->value('created_at')
        );
    }

    // ------------------------------------------------------------------
    // 4. Ölü şema artıkları
    // ------------------------------------------------------------------

    public function test_dead_skill_user_table_is_gone(): void
    {
        $this->assertFalse(
            Schema::hasTable('skill_user'),
            'skill_user geri geldi; uygulamanın kullandığı tablo user_skill.'
        );
        $this->assertTrue(Schema::hasTable('user_skill'));
    }

    public function test_dead_is_read_column_is_gone_and_read_at_remains(): void
    {
        $this->assertFalse(
            Schema::hasColumn('messages', 'is_read'),
            'messages.is_read geri geldi; okundu bilgisi read_at kolonunda tutuluyor.'
        );
        $this->assertTrue(Schema::hasColumn('messages', 'read_at'));
    }

    // ------------------------------------------------------------------
    // 5. users.timezone
    // ------------------------------------------------------------------

    public function test_users_have_a_nullable_timezone_column(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'timezone'));

        $user = User::factory()->create();

        $this->assertNull($user->fresh()->timezone, 'timezone varsayılanı null olmalı (= UTC).');
    }

    public function test_timezone_is_mass_assignable(): void
    {
        $user = User::factory()->create();

        $user->fill(['timezone' => 'Europe/Istanbul'])->save();

        $this->assertSame('Europe/Istanbul', $user->fresh()->timezone);
    }
}
