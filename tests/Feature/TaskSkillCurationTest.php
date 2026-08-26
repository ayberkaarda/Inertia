<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Gamification\SkillProgressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Faz 9 madde 4 — kart başına yetenek / asgari seviye küratörlüğü.
 *
 * NEDEN ÖNEMLİ: `card_skill.min_required_level` gerçek kartlarda HER ZAMAN 1
 * idi; onu yazan tek yol CreateSprintTaskAction'daki sabitti. Sonucu
 * skorlamada görünüyordu — motorun dört bileşeninden biri (`proficiency_fit`)
 * sabit bir paydayla hesaplandığı için hiçbir adayı diğerinden ayıramıyordu.
 * Buradaki testler o kolonun ilk gerçek yazma yolunu ve o yolun motora kadar
 * gittiğini kilitliyor.
 */
class TaskSkillCurationTest extends TestCase
{
    use RefreshDatabase;

    private function makeSprint(): Sprint
    {
        return Sprint::create([
            'name' => 'Curation Sprint',
            'status' => 'active',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
        ]);
    }

    private function makeCard(Sprint $sprint, ?User $creator = null): Card
    {
        return Card::create([
            'user_id' => $creator?->id,
            'sprint_id' => $sprint->id,
            'title' => 'A curated mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 5,
        ]);
    }

    private function makeSkill(string $name): Skill
    {
        return Skill::create(['name' => $name, 'category' => 'hard']);
    }

    public function test_admin_can_raise_the_minimum_required_level_above_one(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $skill = $this->makeSkill('Kubernetes');

        $this->actingAs($admin)
            ->put(route('tasks.skills.update', $card->id), [
                'skills' => [
                    ['skill_id' => $skill->id, 'min_required_level' => 6],
                ],
            ])
            ->assertRedirect();

        $this->assertSame(
            6,
            (int) $card->fresh()->requiredSkills->firstOrFail()->pivot->min_required_level
        );
    }

    /**
     * Uç bir KÜRATÖRLÜK ucudur, ekleme ucu değil: gönderilen liste kartın
     * gereksinimlerinin TAMAMIDIR. Listede olmayan yetenek artık gerekmiyor
     * demektir.
     */
    public function test_the_submitted_list_replaces_the_previous_requirements(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $kept = $this->makeSkill('Kept');
        $dropped = $this->makeSkill('Dropped');

        $card->requiredSkills()->attach([
            $kept->id => ['min_required_level' => 1],
            $dropped->id => ['min_required_level' => 1],
        ]);

        $this->actingAs($admin)
            ->put(route('tasks.skills.update', $card->id), [
                'skills' => [
                    ['skill_id' => $kept->id, 'min_required_level' => 3],
                ],
            ])
            ->assertRedirect();

        $this->assertSame([$kept->id], $card->fresh()->requiredSkills->pluck('id')->all());
    }

    public function test_an_empty_list_clears_every_requirement(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $card->requiredSkills()->attach($this->makeSkill('Obsolete')->id, ['min_required_level' => 2]);

        $this->actingAs($admin)
            ->put(route('tasks.skills.update', $card->id), ['skills' => []])
            ->assertRedirect();

        $this->assertCount(0, $card->fresh()->requiredSkills);
    }

    /**
     * Tamamlanma kriteri: UI üzerinden ayarlanan seviye MOTORA GİDEN GÖVDEDE
     * görünmeli. Ucun yazdığı değer ile öneri isteğinin taşıdığı değer aynı mı,
     * uçtan uca burada ölçülüyor.
     */
    public function test_the_curated_level_reaches_the_engine_payload(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $skill = $this->makeSkill('Terraform');

        $this->actingAs($admin)->put(route('tasks.skills.update', $card->id), [
            'skills' => [
                ['skill_id' => $skill->id, 'min_required_level' => 8],
            ],
        ])->assertRedirect();

        Http::fake([
            '*/api/recommend-user' => Http::response(['recommendations' => []]),
        ]);

        $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Infrastructure as code',
            'card_id' => $card->id,
        ])->assertOk();

        Http::assertSent(function ($request) {
            $required = $request->data()['task']['required_skills'][0] ?? [];

            return ($required['name'] ?? null) === 'Terraform'
                && ($required['min_required_level'] ?? null) === 8;
        });
    }

    // -----------------------------------------------------------------
    // Yetki: YENİ bir model icat edilmedi, mevcut 'edit-task' kullanılıyor
    // -----------------------------------------------------------------

    public function test_an_unrelated_user_cannot_curate_someone_elses_task(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($this->makeSprint(), $owner);
        $skill = $this->makeSkill('Elixir');

        $this->actingAs($stranger)
            ->put(route('tasks.skills.update', $card->id), [
                'skills' => [['skill_id' => $skill->id, 'min_required_level' => 5]],
            ])
            ->assertForbidden();

        $this->assertCount(0, $card->fresh()->requiredSkills);
    }

    public function test_the_task_creator_can_curate_their_own_task(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($this->makeSprint(), $owner);
        $skill = $this->makeSkill('Elixir');

        $this->actingAs($owner)
            ->put(route('tasks.skills.update', $card->id), [
                'skills' => [['skill_id' => $skill->id, 'min_required_level' => 5]],
            ])
            ->assertRedirect();

        $this->assertSame(
            5,
            (int) $card->fresh()->requiredSkills->firstOrFail()->pivot->min_required_level
        );
    }

    // -----------------------------------------------------------------
    // Doğrulama sınırları
    // -----------------------------------------------------------------

    public function test_a_level_above_the_reachable_maximum_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $skill = $this->makeSkill('Impossible');

        $this->actingAs($admin)
            ->putJson(route('tasks.skills.update', $card->id), [
                'skills' => [[
                    'skill_id' => $skill->id,
                    'min_required_level' => SkillProgressionService::MAX_PROFICIENCY_LEVEL + 1,
                ]],
            ])
            ->assertStatus(422);

        $this->assertCount(0, $card->fresh()->requiredSkills);
    }

    public function test_level_zero_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $skill = $this->makeSkill('Zeroed');

        $this->actingAs($admin)
            ->putJson(route('tasks.skills.update', $card->id), [
                'skills' => [['skill_id' => $skill->id, 'min_required_level' => 0]],
            ])
            ->assertStatus(422);
    }

    public function test_the_same_skill_cannot_be_listed_twice(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $skill = $this->makeSkill('Doubled');

        $this->actingAs($admin)
            ->putJson(route('tasks.skills.update', $card->id), [
                'skills' => [
                    ['skill_id' => $skill->id, 'min_required_level' => 2],
                    ['skill_id' => $skill->id, 'min_required_level' => 9],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_the_sprints_page_exposes_skill_options_and_current_requirements(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($this->makeSprint());
        $skill = $this->makeSkill('Haskell');
        $card->requiredSkills()->attach($skill->id, ['min_required_level' => 4]);

        $response = $this->actingAs($admin)->get(route('sprints.index'));

        $response->assertOk();

        $options = $response->inertiaProps('skillOptions');
        $this->assertSame([['id' => $skill->id, 'name' => 'Haskell']], $options);

        $sprints = $response->inertiaProps('initialSprints');
        $this->assertSame(
            4,
            $sprints[0]['tasks'][0]['required_skills'][0]['pivot']['min_required_level']
        );
    }
}
