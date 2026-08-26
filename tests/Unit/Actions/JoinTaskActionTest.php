<?php

namespace Tests\Unit\Actions;

use App\Actions\Tasks\JoinTaskAction;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Gamification\SkillProgressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * JoinTaskAction (eski SprintController::joinTask gövdesi) doğrudan test edilir.
 */
class JoinTaskActionTest extends TestCase
{
    use RefreshDatabase;

    private function action(): JoinTaskAction
    {
        return app(JoinTaskAction::class);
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

    private function makeCard(string $requiredSkill = ''): Card
    {
        $sprint = Sprint::create([
            'name' => 'Sprint One',
            'status' => 'active',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => $requiredSkill,
        ]);

        return Card::create([
            'list_id' => $this->makeBoardList(),
            'sprint_id' => $sprint->id,
            'title' => 'A mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ]);
    }

    private function pivot(User $user, Skill $skill): ?object
    {
        return DB::table('user_skill')
            ->where('user_id', $user->id)
            ->where('skill_id', $skill->id)
            ->first();
    }

    public function test_it_assigns_the_user_to_the_task(): void
    {
        $card = $this->makeCard();
        $user = User::factory()->create(['role' => 'user']);

        ($this->action())($card, $user);

        $this->assertDatabaseHas('card_user', [
            'card_id' => $card->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_joining_twice_does_not_duplicate_the_assignment(): void
    {
        $card = $this->makeCard();
        $user = User::factory()->create(['role' => 'user']);

        ($this->action())($card, $user);
        ($this->action())($card, $user);

        $this->assertSame(1, DB::table('card_user')
            ->where('card_id', $card->id)
            ->where('user_id', $user->id)
            ->count());
    }

    public function test_it_grants_the_sprint_skills_with_starter_values(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $card = $this->makeCard('PHP');
        $user = User::factory()->create(['role' => 'user']);

        ($this->action())($card, $user);

        $pivot = $this->pivot($user, $skill);
        $this->assertNotNull($pivot);
        $this->assertSame(SkillProgressionService::STARTER_PROFICIENCY_LEVEL, (int) $pivot->proficiency_level);
        $this->assertSame(SkillProgressionService::STARTER_TASKS_COMPLETED, (int) $pivot->tasks_completed);
        $this->assertSame(
            now()->addDays(SkillProgressionService::STARTER_SKILL_LIFETIME_DAYS)->format('Y-m-d'),
            substr((string) $pivot->expires_at, 0, 10),
            'Yeni yeteneğin ömrü +30 gün olmalı'
        );
    }

    public function test_an_existing_skill_is_left_untouched(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $card = $this->makeCard('PHP');
        $user = User::factory()->create(['role' => 'user']);

        $expiresAt = now()->addDays(3)->format('Y-m-d H:i:s');
        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skill->id,
            'proficiency_level' => 7,
            'tasks_completed' => 2,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ($this->action())($card, $user);

        $pivot = $this->pivot($user, $skill);
        $this->assertSame(7, (int) $pivot->proficiency_level, 'Mevcut level 1\'e düşürülmemeli');
        $this->assertSame(2, (int) $pivot->tasks_completed, 'Mevcut XP sıfırlanmamalı');
        $this->assertSame($expiresAt, $pivot->expires_at, 'Mevcut süre uzatılmamalı');
        $this->assertSame(1, DB::table('user_skill')->where('user_id', $user->id)->count());
    }

    public function test_missing_skills_are_added_next_to_existing_ones(): void
    {
        $php = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $react = Skill::create(['name' => 'React', 'category' => 'hard']);
        $card = $this->makeCard('PHP, React');
        $user = User::factory()->create(['role' => 'user']);

        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $php->id,
            'proficiency_level' => 6,
            'tasks_completed' => 1,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ($this->action())($card, $user);

        $this->assertSame(6, (int) $this->pivot($user, $php)->proficiency_level);
        $this->assertSame(
            SkillProgressionService::STARTER_PROFICIENCY_LEVEL,
            (int) $this->pivot($user, $react)->proficiency_level
        );
    }

    public function test_a_sprint_without_required_skills_grants_nothing(): void
    {
        Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $card = $this->makeCard('');
        $user = User::factory()->create(['role' => 'user']);

        ($this->action())($card, $user);

        $this->assertSame(0, DB::table('user_skill')->where('user_id', $user->id)->count());
    }

    public function test_badge_names_in_required_skill_are_not_granted_as_skills(): void
    {
        // required_skill kolonu hem skill hem badge adı taşıyabiliyor; katılım
        // yalnızca SKILL tarafını veriyor (taşınan davranış).
        Badge::create(['name' => 'Takım Oyuncusu', 'category' => 'general']);
        $card = $this->makeCard('Takım Oyuncusu');
        $user = User::factory()->create(['role' => 'user']);

        ($this->action())($card, $user);

        $this->assertSame(0, DB::table('user_skill')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('badge_user')->where('user_id', $user->id)->count());
    }

    public function test_a_task_without_a_sprint_still_assigns_the_user(): void
    {
        $card = Card::create([
            'list_id' => $this->makeBoardList(),
            'sprint_id' => null,
            'title' => 'Orphan mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ]);
        $user = User::factory()->create(['role' => 'user']);

        ($this->action())($card, $user);

        $this->assertDatabaseHas('card_user', [
            'card_id' => $card->id,
            'user_id' => $user->id,
        ]);
        $this->assertSame(0, DB::table('user_skill')->where('user_id', $user->id)->count());
    }
}
