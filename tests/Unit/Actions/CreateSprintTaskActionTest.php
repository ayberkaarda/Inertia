<?php

namespace Tests\Unit\Actions;

use App\Actions\Tasks\CreateSprintTaskAction;
use App\Models\Badge;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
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

    /**
     * Sprint görevleri sabit list_id'ye yazıldığı için testte o id'yi taşıyan
     * workspace -> board -> list zincirini elle kuruyoruz.
     */
    private function seedBoardList(): int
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
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);

        $card = ($this->action())($sprint, 'My own mission', 4, $creator);

        $this->assertSame('My own mission', $card->title);
        $this->assertSame(4, (int) $card->complexity_level);
        $this->assertSame($listId, $card->list_id);
        $this->assertSame(CreateSprintTaskAction::DEFAULT_BOARD_LIST_ID, $card->list_id);
        $this->assertSame($sprint->id, $card->sprint_id);
        $this->assertSame($creator->id, $card->user_id);
        $this->assertSame(CreateSprintTaskAction::DEFAULT_POSITION, $card->position);
        $this->assertSame('', $card->description);
    }

    public function test_a_task_can_be_created_without_a_creator(): void
    {
        $this->seedBoardList();
        $sprint = $this->makeSprint();

        $card = ($this->action())($sprint, 'Ownerless mission', 2, null);

        $this->assertNull($card->user_id);
    }

    public function test_it_inherits_the_sprint_skills_with_the_default_minimum_level(): void
    {
        $this->seedBoardList();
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
        $this->seedBoardList();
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
        $this->seedBoardList();
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $badge = Badge::create(['name' => 'PHP', 'category' => 'backend']);
        $sprint = $this->makeSprint('PHP');

        $card = ($this->action())($sprint, 'Dual mission', 5, null);

        $this->assertDatabaseHas('card_skill', ['card_id' => $card->id, 'skill_id' => $skill->id]);
        $this->assertDatabaseHas('badge_card', ['card_id' => $card->id, 'badge_id' => $badge->id]);
    }

    public function test_unknown_requirement_names_are_ignored(): void
    {
        $this->seedBoardList();
        $sprint = $this->makeSprint('Telepati');

        $card = ($this->action())($sprint, 'Impossible mission', 5, null);

        $this->assertSame(0, DB::table('card_skill')->where('card_id', $card->id)->count());
        $this->assertSame(0, DB::table('badge_card')->where('card_id', $card->id)->count());
    }

    public function test_it_fails_loudly_when_the_default_board_list_is_missing(): void
    {
        // Hiç liste yok: eskiden anlamsız bir foreign key hatası veriyordu.
        $sprint = $this->makeSprint();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/lists\.id=1/');

        ($this->action())($sprint, 'Doomed mission', 3, null);
    }

    public function test_no_card_is_written_when_the_default_board_list_is_missing(): void
    {
        $sprint = $this->makeSprint();

        try {
            ($this->action())($sprint, 'Doomed mission', 3, null);
        } catch (RuntimeException) {
            // beklenen
        }

        $this->assertDatabaseMissing('cards', ['title' => 'Doomed mission']);
    }
}
