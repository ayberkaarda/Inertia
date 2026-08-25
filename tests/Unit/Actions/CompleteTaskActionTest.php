<?php

namespace Tests\Unit\Actions;

use App\Actions\Tasks\CompleteTaskAction;
use App\Events\SprintUpdated;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Gamification\BadgeAwardService;
use App\Services\Gamification\SkillProgressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * CompleteTaskAction (eski SprintController::toggleTaskCompletion gövdesi)
 * doğrudan, HTTP katmanı olmadan test edilir. Kapsanan motor: rozet dağıtımı,
 * XP sayacı, level atlama, level cap ve expires_at tazeleme.
 *
 * NOT: Bu testler veritabanına dokunuyor (motorun kendisi user_skill pivotuna
 * ham query builder ile yazıyor, mock'lanabilir bir sınır yok). "Unit" olması
 * HTTP/route/middleware katmanının devrede olmamasından geliyor — refactor'ın
 * asıl kazancı da bu.
 */
class CompleteTaskActionTest extends TestCase
{
    use RefreshDatabase;

    private function action(): CompleteTaskAction
    {
        return app(CompleteTaskAction::class);
    }

    private function makeSprint(string $requiredSkill = ''): Sprint
    {
        return Sprint::create([
            'name' => 'Sprint One',
            'status' => 'active',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => $requiredSkill,
        ]);
    }

    private function makeBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'WS',
            'slug' => 'ws-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Board',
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

    private function makeCard(Sprint $sprint): Card
    {
        return Card::create([
            'list_id' => $this->makeBoardList(),
            'sprint_id' => $sprint->id,
            'title' => 'A mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ]);
    }

    /**
     * user_skill pivotuna doğrudan satır yazar (pivot için factory yok).
     */
    private function attachSkill(User $user, Skill $skill, int $level, int $tasksCompleted, ?string $expiresAt = null): void
    {
        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skill->id,
            'proficiency_level' => $level,
            'tasks_completed' => $tasksCompleted,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function pivot(User $user, Skill $skill): ?object
    {
        return DB::table('user_skill')
            ->where('user_id', $user->id)
            ->where('skill_id', $skill->id)
            ->first();
    }

    // ---------------------------------------------------------------
    // Tamamlama ve erken dönüş
    // ---------------------------------------------------------------

    public function test_it_marks_the_task_completed_and_broadcasts(): void
    {
        Event::fake([SprintUpdated::class]);

        $card = $this->makeCard($this->makeSprint());

        $this->assertTrue(($this->action())($card));

        $this->assertTrue((bool) $card->fresh()->getAttribute('is_completed'));
        Event::assertDispatched(SprintUpdated::class);
    }

    public function test_an_already_completed_task_is_a_no_op(): void
    {
        Event::fake([SprintUpdated::class]);

        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);
        $this->attachSkill($user, $skill, 2, 1);

        // İlk çağrı ödülleri dağıtır.
        $this->assertTrue(($this->action())($card));
        $this->assertSame(2, (int) $this->pivot($user, $skill)->tasks_completed);

        // İkinci çağrı hiçbir şeye dokunmamalı: XP tekrar artmamalı.
        $this->assertFalse(($this->action())($card->fresh()));
        $this->assertSame(2, (int) $this->pivot($user, $skill)->tasks_completed);

        Event::assertDispatchedTimes(SprintUpdated::class, 1);
    }

    // ---------------------------------------------------------------
    // Level-up motoru
    // ---------------------------------------------------------------

    public function test_below_the_threshold_only_the_counter_moves(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);

        $expiresAt = now()->addDays(3)->format('Y-m-d H:i:s');
        $this->attachSkill($user, $skill, 4, 0, $expiresAt);

        ($this->action())($card);

        $pivot = $this->pivot($user, $skill);
        $this->assertSame(1, (int) $pivot->tasks_completed);
        $this->assertSame(4, (int) $pivot->proficiency_level, 'Eşiğin altında level artmamalı');
        $this->assertSame($expiresAt, $pivot->expires_at, 'Eşiğin altında süre tazelenmemeli');
    }

    public function test_reaching_the_threshold_levels_up_resets_the_counter_and_refreshes_expiry(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);

        // 2 + 1 = 3 = TASKS_REQUIRED_FOR_LEVEL_UP
        $this->attachSkill($user, $skill, 4, SkillProgressionService::TASKS_REQUIRED_FOR_LEVEL_UP - 1, now()->subDay()->format('Y-m-d H:i:s'));

        ($this->action())($card);

        $pivot = $this->pivot($user, $skill);
        $this->assertSame(0, (int) $pivot->tasks_completed, 'Eşikte sayaç sıfırlanmalı');
        $this->assertSame(5, (int) $pivot->proficiency_level, 'Eşikte level bir artmalı');
        $this->assertSame(
            now()->addDays(SkillProgressionService::LEVEL_UP_REFRESH_DAYS)->format('Y-m-d'),
            substr((string) $pivot->expires_at, 0, 10),
            'Eşikte expires_at +15 güne tazelenmeli'
        );
    }

    public function test_level_stops_at_the_cap_but_the_counter_and_expiry_still_refresh(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);

        $this->attachSkill(
            $user,
            $skill,
            SkillProgressionService::MAX_PROFICIENCY_LEVEL,
            SkillProgressionService::TASKS_REQUIRED_FOR_LEVEL_UP - 1,
            now()->subDay()->format('Y-m-d H:i:s')
        );

        ($this->action())($card);

        $pivot = $this->pivot($user, $skill);
        $this->assertSame(
            SkillProgressionService::MAX_PROFICIENCY_LEVEL,
            (int) $pivot->proficiency_level,
            'Level cap aşılmamalı'
        );
        $this->assertSame(0, (int) $pivot->tasks_completed, 'Cap\'te de sayaç sıfırlanmalı');
        $this->assertSame(
            now()->addDays(SkillProgressionService::LEVEL_UP_REFRESH_DAYS)->format('Y-m-d'),
            substr((string) $pivot->expires_at, 0, 10),
            'Cap\'te de süre tazelenmeli'
        );
    }

    public function test_a_counter_above_the_threshold_also_levels_up_once(): void
    {
        // Eski verilerde sayaç 3'ün üzerinde kalmış olabilir; kural ">=" olduğu
        // için bu satır da tek seferde level atlar (taşınan davranış).
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);
        $this->attachSkill($user, $skill, 1, 9);

        ($this->action())($card);

        $pivot = $this->pivot($user, $skill);
        $this->assertSame(2, (int) $pivot->proficiency_level);
        $this->assertSame(0, (int) $pivot->tasks_completed);
    }

    public function test_a_skill_the_user_does_not_have_is_not_granted_on_completion(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);

        ($this->action())($card);

        $this->assertNull($this->pivot($user, $skill), 'Tamamlama yeteneği kendiliğinden vermemeli');
    }

    public function test_every_assigned_user_progresses(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);

        $first = User::factory()->create(['role' => 'user']);
        $second = User::factory()->create(['role' => 'user']);
        $card->users()->attach([$first->id, $second->id]);
        $this->attachSkill($first, $skill, 1, 0);
        $this->attachSkill($second, $skill, 3, 2);

        ($this->action())($card);

        $this->assertSame(1, (int) $this->pivot($first, $skill)->tasks_completed);
        $this->assertSame(1, (int) $this->pivot($first, $skill)->proficiency_level);
        $this->assertSame(0, (int) $this->pivot($second, $skill)->tasks_completed);
        $this->assertSame(4, (int) $this->pivot($second, $skill)->proficiency_level);
    }

    public function test_only_the_sprints_required_skills_progress(): void
    {
        $required = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $unrelated = Skill::create(['name' => 'Go', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);
        $this->attachSkill($user, $required, 1, 0);
        $this->attachSkill($user, $unrelated, 1, 2);

        ($this->action())($card);

        $this->assertSame(1, (int) $this->pivot($user, $required)->tasks_completed);
        $this->assertSame(2, (int) $this->pivot($user, $unrelated)->tasks_completed, 'İlgisiz yetenek dokunulmadan kalmalı');
        $this->assertSame(1, (int) $this->pivot($user, $unrelated)->proficiency_level);
    }

    public function test_a_sprint_without_required_skills_touches_no_pivot(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $card = $this->makeCard($this->makeSprint(''));
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);
        $this->attachSkill($user, $skill, 2, 2);

        ($this->action())($card);

        $this->assertSame(2, (int) $this->pivot($user, $skill)->tasks_completed);
        $this->assertSame(2, (int) $this->pivot($user, $skill)->proficiency_level);
    }

    public function test_required_skill_names_are_trimmed_and_split_on_commas(): void
    {
        $php = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $react = Skill::create(['name' => 'React', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP,   React');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);
        $this->attachSkill($user, $php, 1, 0);
        $this->attachSkill($user, $react, 1, 0);

        ($this->action())($card);

        $this->assertSame(1, (int) $this->pivot($user, $php)->tasks_completed);
        $this->assertSame(1, (int) $this->pivot($user, $react)->tasks_completed);
    }

    // ---------------------------------------------------------------
    // Rozet dağıtımı
    // ---------------------------------------------------------------

    public function test_badges_are_awarded_with_the_configured_lifetime(): void
    {
        $badge = Badge::create(['name' => 'Takım Oyuncusu', 'category' => 'general']);
        $card = $this->makeCard($this->makeSprint());
        $card->badges()->attach($badge->id);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);

        ($this->action())($card);

        $row = DB::table('badge_user')
            ->where('user_id', $user->id)
            ->where('badge_id', $badge->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(now()->format('Y-m-d'), substr((string) $row->last_earned_at, 0, 10));
        $this->assertSame(
            now()->addDays(BadgeAwardService::BADGE_LIFETIME_DAYS)->format('Y-m-d'),
            substr((string) $row->expires_at, 0, 10),
            'Rozet süresi +60 gün olmalı'
        );
    }

    public function test_an_existing_badge_is_refreshed_not_duplicated(): void
    {
        $badge = Badge::create(['name' => 'Takım Oyuncusu', 'category' => 'general']);
        $card = $this->makeCard($this->makeSprint());
        $card->badges()->attach($badge->id);
        $user = User::factory()->create(['role' => 'user']);
        $card->users()->attach($user->id);

        DB::table('badge_user')->insert([
            'user_id' => $user->id,
            'badge_id' => $badge->id,
            'last_earned_at' => now()->subDays(50),
            'expires_at' => now()->subDay(),
            'created_at' => now()->subDays(50),
            'updated_at' => now()->subDays(50),
        ]);

        ($this->action())($card);

        $rows = DB::table('badge_user')
            ->where('user_id', $user->id)
            ->where('badge_id', $badge->id)
            ->get();

        $this->assertCount(1, $rows, 'Rozet çoğaltılmamalı');
        $this->assertSame(
            now()->addDays(BadgeAwardService::BADGE_LIFETIME_DAYS)->format('Y-m-d'),
            substr((string) $rows[0]->expires_at, 0, 10),
            'Süresi dolmuş rozet yeniden 60 güne uzamalı'
        );
    }

    public function test_a_task_without_assigned_users_completes_without_awards(): void
    {
        $badge = Badge::create(['name' => 'Takım Oyuncusu', 'category' => 'general']);
        $card = $this->makeCard($this->makeSprint());
        $card->badges()->attach($badge->id);

        $this->assertTrue(($this->action())($card));

        $this->assertTrue((bool) $card->fresh()->getAttribute('is_completed'));
        $this->assertSame(0, DB::table('badge_user')->count());
    }
}
