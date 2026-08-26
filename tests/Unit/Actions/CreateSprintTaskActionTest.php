<?php

namespace Tests\Unit\Actions;

use App\Actions\Tasks\CreateSprintTaskAction;
use App\Models\Badge;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * CreateSprintTaskAction (eski SprintController::storeTask gövdesi).
 */
class CreateSprintTaskActionTest extends TestCase
{
    use RefreshDatabase;

    private function action(): CreateSprintTaskAction
    {
        return app(CreateSprintTaskAction::class);
    }

    private function makeSprint(string $requiredSkill = ''): Sprint
    {
        return Sprint::create([
            'name' => 'Sprint One',
            'status' => 'planned',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => $requiredSkill,
        ]);
    }

    public function test_it_creates_the_card_with_its_defaults_and_creator(): void
    {
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);

        $card = ($this->action())($sprint, 'My own mission', 4, $creator);

        $this->assertSame('My own mission', $card->title);
        $this->assertSame(4, (int) $card->complexity_level);
        $this->assertSame($sprint->id, $card->sprint_id);
        $this->assertSame($creator->id, $card->user_id);
        $this->assertSame(CreateSprintTaskAction::DEFAULT_POSITION, $card->position);
        $this->assertSame('', $card->description);
    }

    public function test_a_task_can_be_created_without_a_creator(): void
    {
        $sprint = $this->makeSprint();

        $card = ($this->action())($sprint, 'Ownerless mission', 2, null);

        $this->assertNull($card->user_id);
    }

    public function test_it_inherits_the_sprint_skills_with_the_default_minimum_level(): void
    {
        $php = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $react = Skill::create(['name' => 'React', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP, React');

        $card = ($this->action())($sprint, 'Skilled mission', 5, null);

        $rows = DB::table('card_skill')->where('card_id', $card->id)->get();
        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(
            [$php->id, $react->id],
            $rows->pluck('skill_id')->map(fn ($id) => (int) $id)->all()
        );
        foreach ($rows as $row) {
            $this->assertSame(
                CreateSprintTaskAction::DEFAULT_MIN_REQUIRED_SKILL_LEVEL,
                (int) $row->min_required_level
            );
        }
    }

    public function test_it_inherits_the_sprint_badges(): void
    {
        $badge = Badge::create(['name' => 'Takım Oyuncusu', 'category' => 'general']);
        $sprint = $this->makeSprint('Takım Oyuncusu');

        $card = ($this->action())($sprint, 'Badged mission', 5, null);

        $this->assertDatabaseHas('badge_card', [
            'card_id' => $card->id,
            'badge_id' => $badge->id,
        ]);
    }

    public function test_the_same_name_can_be_both_a_skill_and_a_badge(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $badge = Badge::create(['name' => 'PHP', 'category' => 'backend']);
        $sprint = $this->makeSprint('PHP');

        $card = ($this->action())($sprint, 'Dual mission', 5, null);

        $this->assertDatabaseHas('card_skill', ['card_id' => $card->id, 'skill_id' => $skill->id]);
        $this->assertDatabaseHas('badge_card', ['card_id' => $card->id, 'badge_id' => $badge->id]);
    }

    public function test_unknown_requirement_names_are_ignored(): void
    {
        $sprint = $this->makeSprint('Telepati');

        $card = ($this->action())($sprint, 'Impossible mission', 5, null);

        $this->assertSame(0, DB::table('card_skill')->where('card_id', $card->id)->count());
        $this->assertSame(0, DB::table('badge_card')->where('card_id', $card->id)->count());
    }

    // ------------------------------------------------------------------
    // Olu board katmani gercekten dustu mu?
    //
    // Burada eskiden iki test vardi:
    // test_it_fails_loudly_when_the_default_board_list_is_missing ve
    // test_no_card_is_written_when_the_default_board_list_is_missing.
    // Ikisi de `lists.id = 1` yoksa gorev acilamamasini -- yani
    // resolveBoardListId()'nin fail-fast'ini -- dogruluyordu. O hata modu
    // artik YOK: kolon da, tablo da, sabit de dustu. Silinen iki testin
    // yerine, kaldirilan seyin gercekten kalktigini ve sessizce geri
    // gelemeyecegini dogrulayan uc test geliyor.
    // ------------------------------------------------------------------

    public function test_cards_no_longer_carry_a_board_list_column(): void
    {
        $this->assertFalse(
            Schema::hasColumn('cards', 'list_id'),
            'cards.list_id hala semada: olu board katmani tam dusmemis.'
        );
    }

    public function test_the_dead_board_tables_are_gone(): void
    {
        foreach (['workspaces', 'boards', 'lists', 'board_user'] as $table) {
            $this->assertFalse(
                Schema::hasTable($table),
                "'{$table}' tablosu hala duruyor."
            );
        }
    }

    public function test_the_default_board_list_guard_is_gone_for_good(): void
    {
        // Sabit ya da cozucu geri gelirse bu test duser: ikisi de yalnizca
        // cards.list_id yuzunden vardi ve o kolon artik yok.
        $action = new ReflectionClass(CreateSprintTaskAction::class);

        $this->assertFalse($action->hasConstant('DEFAULT_BOARD_LIST_ID'));
        $this->assertFalse($action->hasMethod('resolveBoardListId'));

        // Ve gorev acmak hicbir board iskelesi olmadan calisiyor.
        $card = ($this->action())($this->makeSprint(), 'No scaffolding needed', 3, null);

        $this->assertTrue($card->exists);
        $this->assertSame('No scaffolding needed', $card->title);
    }
}
