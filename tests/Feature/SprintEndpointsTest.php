<?php

namespace Tests\Feature;

use App\Actions\Tasks\CreateSprintTaskAction;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Gamification\SkillProgressionService;
use App\Services\Sprints\SprintStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * SprintController uçlarının KABLOLAMASINI doğrular: istek -> FormRequest ->
 * Action -> yanıt zinciri. Yetkilendirme kapsamı SprintAuthorizationTest'te,
 * iş mantığı ise tests/Unit/Actions altında; buradaki testler yalnızca
 * "controller doğru Action'ı doğru girdiyle çağırıyor mu" sorusuna bakar.
 */
class SprintEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function makeSprint(string $requiredSkill = ''): Sprint
    {
        return Sprint::create([
            'name' => 'Sprint One',
            'status' => SprintStatus::PLANNED,
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => $requiredSkill,
        ]);
    }

    private function makeCard(Sprint $sprint, ?User $creator = null): Card
    {
        return Card::create([
            'user_id' => $creator?->id,
            'sprint_id' => $sprint->id,
            'title' => 'A mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ]);
    }

    // ---------------------------------------------------------------
    // store
    // ---------------------------------------------------------------

    public function test_a_new_sprint_starts_as_planned_with_an_empty_requirement(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/sprints', [
            'name' => 'Fresh Sprint',
            'end_date' => now()->addWeeks(2)->toDateString(),
        ])->assertRedirect(route('sprints.index'));

        $sprint = Sprint::where('name', 'Fresh Sprint')->firstOrFail();
        $this->assertSame(SprintStatus::PLANNED, $sprint->status);
        $this->assertSame('', $sprint->required_skill, 'required_skill NULL değil boş metin olmalı');
    }

    public function test_a_new_sprint_keeps_its_requirement_list(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/sprints', [
            'name' => 'Skilled Sprint',
            'end_date' => now()->addWeeks(2)->toDateString(),
            'required_skill' => 'PHP, React',
        ])->assertRedirect();

        $this->assertSame('PHP, React', Sprint::where('name', 'Skilled Sprint')->firstOrFail()->required_skill);
    }

    public function test_a_sprint_cannot_be_created_without_a_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/sprints', [
            'end_date' => now()->addWeeks(2)->toDateString(),
        ])->assertSessionHasErrors('name');

        $this->assertSame(0, Sprint::count());
    }

    public function test_a_sprint_cannot_be_created_with_a_client_supplied_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/sprints', [
            'name' => 'Injected Sprint',
            'end_date' => now()->addWeeks(2)->toDateString(),
            'status' => SprintStatus::COMPLETED,
        ])->assertRedirect();

        $this->assertSame(
            SprintStatus::PLANNED,
            Sprint::where('name', 'Injected Sprint')->firstOrFail()->status,
            'status istemciden gelemez'
        );
    }

    public function test_a_new_sprint_defaults_its_start_date_to_today_when_omitted(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/sprints', [
            'name' => 'Undated Sprint',
            'end_date' => now()->addWeeks(2)->toDateString(),
        ])->assertRedirect(route('sprints.index'));

        $sprint = Sprint::where('name', 'Undated Sprint')->firstOrFail();
        $this->assertNotNull($sprint->start_date, 'start_date NULL kalmamalı');
        $this->assertSame(now()->toDateString(), $sprint->start_date->toDateString());
    }

    public function test_a_new_sprint_keeps_an_explicitly_given_start_date(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $startDate = now()->addDays(3)->toDateString();

        $this->actingAs($admin)->post('/sprints', [
            'name' => 'Dated Sprint',
            'end_date' => now()->addWeeks(2)->toDateString(),
            'start_date' => $startDate,
        ])->assertRedirect(route('sprints.index'));

        $sprint = Sprint::where('name', 'Dated Sprint')->firstOrFail();
        $this->assertSame($startDate, $sprint->start_date->toDateString());
    }

    public function test_a_sprint_cannot_start_after_it_ends(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/sprints', [
            'name' => 'Backwards Sprint',
            'end_date' => now()->addWeek()->toDateString(),
            'start_date' => now()->addWeeks(2)->toDateString(),
        ])->assertSessionHasErrors('start_date');

        $this->assertSame(0, Sprint::where('name', 'Backwards Sprint')->count());
    }

    // ---------------------------------------------------------------
    // storeTask / updateTask
    // ---------------------------------------------------------------

    public function test_creating_a_task_inherits_the_sprint_requirements(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $badge = Badge::create(['name' => 'Takım Oyuncusu', 'category' => 'general']);
        $sprint = $this->makeSprint('PHP, Takım Oyuncusu');
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)->post("/sprints/{$sprint->id}/tasks", [
            'title' => 'Inherited mission',
            'complexity_level' => 6,
        ])->assertRedirect(route('sprints.index'));

        $card = Card::where('title', 'Inherited mission')->firstOrFail();
        $this->assertSame($user->id, $card->user_id);
        $this->assertSame(6, $card->complexity_level);
        $this->assertDatabaseHas('card_skill', [
            'card_id' => $card->id,
            'skill_id' => $skill->id,
            'min_required_level' => CreateSprintTaskAction::DEFAULT_MIN_REQUIRED_SKILL_LEVEL,
        ]);
        $this->assertDatabaseHas('badge_card', ['card_id' => $card->id, 'badge_id' => $badge->id]);
    }

    public function test_a_task_cannot_be_created_with_an_out_of_range_complexity(): void
    {
        $sprint = $this->makeSprint();
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)->post("/sprints/{$sprint->id}/tasks", [
            'title' => 'Too complex',
            'complexity_level' => 42,
        ])->assertSessionHasErrors('complexity_level');

        $this->assertDatabaseMissing('cards', ['title' => 'Too complex']);
    }

    public function test_updating_a_task_only_writes_validated_fields(): void
    {
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($sprint, $creator);

        $this->actingAs($creator)->put("/tasks/{$card->id}", [
            'title' => 'Edited mission',
            'complexity_level' => 8,
            'is_completed' => true, // <- dışarıdan enjekte edilen alan
        ])->assertRedirect();

        $fresh = $card->fresh();
        $this->assertSame('Edited mission', $fresh->title);
        $this->assertSame(8, $fresh->complexity_level);
        $this->assertFalse($fresh->is_completed, 'is_completed updateTask üzerinden ezilememeli');
    }

    // ---------------------------------------------------------------
    // joinTask / assignUserToTask
    // ---------------------------------------------------------------

    public function test_joining_a_task_assigns_the_user_and_grants_the_sprint_skills(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)->post(route('tasks.join', $card))->assertRedirect();

        $this->assertDatabaseHas('card_user', ['card_id' => $card->id, 'user_id' => $user->id]);
        $pivot = DB::table('user_skill')
            ->where('user_id', $user->id)
            ->where('skill_id', $skill->id)
            ->first();
        $this->assertNotNull($pivot);
        $this->assertSame(SkillProgressionService::STARTER_PROFICIENCY_LEVEL, (int) $pivot->proficiency_level);
    }

    public function test_assigning_a_user_requires_an_existing_user_id(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post(route('tasks.assign', $card), ['user_id' => 999999])
            ->assertSessionHasErrors('user_id');

        $this->assertSame(0, DB::table('card_user')->where('card_id', $card->id)->count());

        $target = User::factory()->create(['role' => 'user']);
        $this->actingAs($admin)
            ->post(route('tasks.assign', $card), ['user_id' => $target->id])
            ->assertRedirect();

        $this->assertDatabaseHas('card_user', ['card_id' => $card->id, 'user_id' => $target->id]);
    }

    // ---------------------------------------------------------------
    // toggleTaskCompletion
    // ---------------------------------------------------------------

    public function test_completing_a_task_runs_the_progression_engine(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $assignee = User::factory()->create(['role' => 'user']);
        $card->users()->attach($assignee->id);

        DB::table('user_skill')->insert([
            'user_id' => $assignee->id,
            'skill_id' => $skill->id,
            'proficiency_level' => 2,
            'tasks_completed' => SkillProgressionService::TASKS_REQUIRED_FOR_LEVEL_UP - 1,
            'expires_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($assignee)
            ->patch("/tasks/{$card->id}/toggle-completion")
            ->assertRedirect();

        $this->assertTrue($card->fresh()->is_completed);
        $pivot = DB::table('user_skill')
            ->where('user_id', $assignee->id)
            ->where('skill_id', $skill->id)
            ->first();
        $this->assertSame(3, (int) $pivot->proficiency_level);
        $this->assertSame(0, (int) $pivot->tasks_completed);
    }

    public function test_completing_an_already_completed_task_does_not_award_twice(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $assignee = User::factory()->create(['role' => 'user']);
        $card->users()->attach($assignee->id);

        DB::table('user_skill')->insert([
            'user_id' => $assignee->id,
            'skill_id' => $skill->id,
            'proficiency_level' => 2,
            'tasks_completed' => 0,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($assignee)->patch("/tasks/{$card->id}/toggle-completion")->assertRedirect();
        $this->actingAs($assignee)->patch("/tasks/{$card->id}/toggle-completion")->assertRedirect();

        $pivot = DB::table('user_skill')
            ->where('user_id', $assignee->id)
            ->where('skill_id', $skill->id)
            ->first();
        $this->assertSame(1, (int) $pivot->tasks_completed, 'XP yalnızca bir kez artmalı');
    }

    // ---------------------------------------------------------------
    // updateStatus kaskadı
    // ---------------------------------------------------------------

    public function test_completing_a_sprint_completes_its_tasks_without_awarding_anything(): void
    {
        // Kaskad toplu UPDATE'tir: rozet/XP dağıtmaz (taşınan davranış).
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $assignee = User::factory()->create(['role' => 'user']);
        $card->users()->attach($assignee->id);
        DB::table('user_skill')->insert([
            'user_id' => $assignee->id,
            'skill_id' => $skill->id,
            'proficiency_level' => 2,
            'tasks_completed' => 0,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->put("/sprints/{$sprint->id}/status", ['status' => SprintStatus::COMPLETED])
            ->assertRedirect();

        $this->assertTrue($card->fresh()->is_completed);
        $pivot = DB::table('user_skill')
            ->where('user_id', $assignee->id)
            ->where('skill_id', $skill->id)
            ->first();
        $this->assertSame(0, (int) $pivot->tasks_completed);
        $this->assertSame(2, (int) $pivot->proficiency_level);
    }

    public function test_a_non_completed_status_change_leaves_tasks_alone(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->put("/sprints/{$sprint->id}/status", ['status' => SprintStatus::ACTIVE])
            ->assertRedirect();

        $this->assertSame(SprintStatus::ACTIVE, $sprint->fresh()->status);
        $this->assertFalse($card->fresh()->is_completed);
    }
}
