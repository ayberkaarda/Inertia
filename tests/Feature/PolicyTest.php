<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Conversation;
use App\Models\Notification;
use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use App\Policies\CardPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\NotificationPolicy;
use App\Policies\SprintFilePolicy;
use Database\Factories\ConversationFactory;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Policy'lerin KENDİSİNİ doğrular — HTTP katmanından, middleware'den ve
 * controller'lardan bağımsız olarak. Böylece yetki mantığının doğruluğu,
 * onu çağıran endpoint'in varlığından/şeklinden bağımsız kanıtlanır.
 *
 * Not: Policy'ler hiçbir yerde AÇIKÇA kayıt edilmiyor. Laravel 13'te
 * (AuthServiceProvider iskelette yok) App\Models\X -> App\Policies\XPolicy
 * eşlemesi Gate::guessPolicyName() otomatik keşfiyle çözülüyor; ilk test
 * bunu doğrudan kanıtlıyor.
 */
class PolicyTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------
    // Kayıt / otomatik keşif
    // ---------------------------------------------------------------

    public function test_policies_are_discovered_without_explicit_registration(): void
    {
        $gate = app(GateContract::class);

        $this->assertInstanceOf(ConversationPolicy::class, $gate->getPolicyFor(Conversation::class));
        $this->assertInstanceOf(SprintFilePolicy::class, $gate->getPolicyFor(SprintFile::class));
        $this->assertInstanceOf(NotificationPolicy::class, $gate->getPolicyFor(Notification::class));
        $this->assertInstanceOf(CardPolicy::class, $gate->getPolicyFor(Card::class));
    }

    // ---------------------------------------------------------------
    // ConversationPolicy
    // ---------------------------------------------------------------

    private function makeConversation(User $one, User $two): Conversation
    {
        return ConversationFactory::new()->create([
            'user_one_id' => $one->id,
            'user_two_id' => $two->id,
        ]);
    }

    public function test_conversation_view_allows_both_participants_and_denies_outsiders(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $intruder = User::factory()->create();
        $conversation = $this->makeConversation($one, $two);

        $this->assertTrue(Gate::forUser($one)->allows('view', $conversation));
        $this->assertTrue(Gate::forUser($two)->allows('view', $conversation));
        $this->assertTrue(Gate::forUser($intruder)->denies('view', $conversation));
    }

    public function test_conversation_send_message_allows_participant_and_denies_outsider(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $intruder = User::factory()->create();
        $conversation = $this->makeConversation($one, $two);

        $this->assertTrue(Gate::forUser($one)->allows('sendMessage', $conversation));
        $this->assertTrue(Gate::forUser($intruder)->denies('sendMessage', $conversation));
    }

    public function test_conversation_mark_as_read_allows_participant_and_denies_outsider(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $intruder = User::factory()->create();
        $conversation = $this->makeConversation($one, $two);

        $this->assertTrue(Gate::forUser($two)->allows('markAsRead', $conversation));
        $this->assertTrue(Gate::forUser($intruder)->denies('markAsRead', $conversation));
    }

    /**
     * Admin rolü sohbet gizliliğini DELMEZ: kural saf üyeliktir.
     */
    public function test_admin_is_not_a_participant_shortcut_for_conversations(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->assertTrue(Gate::forUser($admin)->denies('view', $this->makeConversation($one, $two)));
    }

    // ---------------------------------------------------------------
    // SprintFilePolicy (vault)
    // ---------------------------------------------------------------

    private function seedBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'Policy Workspace',
            'slug' => 'policy-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Policy Board',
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeSprint(array $attributes = []): Sprint
    {
        return Sprint::create(array_merge([
            'name' => 'Policy Sprint',
            'status' => 'active',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
        ], $attributes));
    }

    private function makeCard(Sprint $sprint, int $listId, ?User $creator = null): Card
    {
        return Card::create([
            'list_id' => $listId,
            'user_id' => $creator?->id,
            'sprint_id' => $sprint->id,
            'title' => 'A mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ]);
    }

    private function makeFile(Sprint $sprint, User $uploader): SprintFile
    {
        return SprintFile::create([
            'sprint_id' => $sprint->id,
            'user_id' => $uploader->id,
            'file_name' => 'plan.pdf',
            'file_path' => 'dropbox/'.$sprint->id.'/'.uniqid().'.pdf',
            'file_type' => 'pdf',
            'file_size' => 10,
        ]);
    }

    public function test_vault_view_allows_assigned_user_and_denies_outsider(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $this->makeCard($sprint, $listId)->users()->attach($member->id);

        $file = $this->makeFile($sprint, $member);

        $this->assertTrue(Gate::forUser($member)->allows('view', $file));
        $this->assertTrue(Gate::forUser($outsider)->denies('view', $file));
    }

    public function test_view_vault_allows_assigned_user_and_denies_outsider(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $this->makeCard($sprint, $listId)->users()->attach($member->id);

        $this->assertTrue(Gate::forUser($member)->allows('viewVault', [SprintFile::class, $sprint]));
        $this->assertTrue(Gate::forUser($outsider)->denies('viewVault', [SprintFile::class, $sprint]));
    }

    public function test_vault_create_allows_assigned_user_on_an_active_sprint(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create();
        $this->makeCard($sprint, $listId)->users()->attach($member->id);

        $this->assertTrue(Gate::forUser($member)->allows('create', [SprintFile::class, $sprint]));
    }

    public function test_vault_create_denies_user_without_a_task_in_the_sprint(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $this->makeCard($sprint, $listId)->users()->attach($member->id);

        $this->assertTrue(Gate::forUser($outsider)->denies('create', [SprintFile::class, $sprint]));
    }

    public function test_vault_create_denies_everyone_on_an_expired_sprint(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint(['status' => 'expired']);
        $member = User::factory()->create();
        $this->makeCard($sprint, $listId)->users()->attach($member->id);

        $this->assertTrue(Gate::forUser($member)->denies('create', [SprintFile::class, $sprint]));
    }

    public function test_vault_delete_allows_uploader_and_denies_another_sprint_member(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $uploader = User::factory()->create();
        $teammate = User::factory()->create();
        $card = $this->makeCard($sprint, $listId);
        $card->users()->attach([$uploader->id, $teammate->id]);

        $file = $this->makeFile($sprint, $uploader);

        $this->assertTrue(Gate::forUser($uploader)->allows('delete', $file));
        $this->assertTrue(Gate::forUser($teammate)->denies('delete', $file));
    }

    public function test_vault_delete_denies_uploader_on_an_expired_sprint(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint(['status' => 'expired']);
        $uploader = User::factory()->create();
        $this->makeCard($sprint, $listId)->users()->attach($uploader->id);

        $file = $this->makeFile($sprint, $uploader);

        $this->assertTrue(Gate::forUser($uploader)->denies('delete', $file));
    }

    /**
     * index() (listeleme) ile view() (indirme) aynı sorguyu paylaşıyor:
     * listelenen sprint kümesi, indirmeye izin verilen kümeyle birebir aynı olmalı.
     */
    public function test_accessible_sprints_query_matches_the_download_rule(): void
    {
        $listId = $this->seedBoardList();
        $mine = $this->makeSprint(['name' => 'Mine']);
        $theirs = $this->makeSprint(['name' => 'Theirs']);

        $member = User::factory()->create();
        $other = User::factory()->create();
        $this->makeCard($mine, $listId)->users()->attach($member->id);
        $this->makeCard($theirs, $listId)->users()->attach($other->id);

        $visible = SprintFilePolicy::accessibleSprints($member)->pluck('id')->all();

        $this->assertSame([$mine->id], $visible);

        $mineFile = $this->makeFile($mine, $member);
        $theirsFile = $this->makeFile($theirs, $other);

        $this->assertTrue(Gate::forUser($member)->allows('view', $mineFile));
        $this->assertTrue(Gate::forUser($member)->denies('view', $theirsFile));
    }

    // ---------------------------------------------------------------
    // NotificationPolicy
    // ---------------------------------------------------------------

    public function test_notification_mark_as_read_allows_owner_and_denies_others(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        $notification = Notification::create([
            'user_id' => $owner->id,
            'type' => 'message',
            'message' => json_encode(['text' => 'hi', 'link' => '/']),
        ]);

        $this->assertTrue(Gate::forUser($owner)->allows('markAsRead', $notification));
        $this->assertTrue(Gate::forUser($stranger)->denies('markAsRead', $notification));
    }

    // ---------------------------------------------------------------
    // CardPolicy — AppServiceProvider'dan taşınan kurallar
    // ---------------------------------------------------------------

    public function test_edit_task_allows_creator_and_admin_but_denies_stranger(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($sprint, $listId, $creator);

        $this->assertTrue(Gate::forUser($creator)->allows('edit-task', $card));
        $this->assertTrue(Gate::forUser($admin)->allows('edit-task', $card));
        $this->assertTrue(Gate::forUser($stranger)->denies('edit-task', $card));
    }

    public function test_delete_task_allows_creator_and_denies_stranger_and_observer(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);
        $observer = User::factory()->create(['role' => 'observer']);
        $card = $this->makeCard($sprint, $listId, $creator);
        $observerCard = $this->makeCard($sprint, $listId, $observer);

        $this->assertTrue(Gate::forUser($creator)->allows('delete-task', $card));
        $this->assertTrue(Gate::forUser($stranger)->denies('delete-task', $card));
        // Observer kendi oluşturduğu kartı bile silemez.
        $this->assertTrue(Gate::forUser($observer)->denies('delete-task', $observerCard));
    }

    public function test_legacy_card_without_a_creator_is_admin_only(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $user = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($sprint, $listId, null);

        $this->assertTrue(Gate::forUser($user)->denies('edit-task', $card));
        $this->assertTrue(Gate::forUser($admin)->allows('edit-task', $card));
    }

    public function test_complete_task_allows_assignee_creator_and_admin(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $assignee = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($sprint, $listId, $creator);
        $card->users()->attach($assignee->id);

        $this->assertTrue(Gate::forUser($creator)->allows('complete-task', $card));
        $this->assertTrue(Gate::forUser($assignee)->allows('complete-task', $card));
        $this->assertTrue(Gate::forUser($admin)->allows('complete-task', $card));
    }

    public function test_complete_task_denies_unrelated_user_and_observer(): void
    {
        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);
        $observer = User::factory()->create(['role' => 'observer']);
        $card = $this->makeCard($sprint, $listId, $creator);
        $card->users()->attach($observer->id);

        $this->assertTrue(Gate::forUser($stranger)->denies('complete-task', $card));
        // Observer atanmış olsa bile tamamlayamaz.
        $this->assertTrue(Gate::forUser($observer)->denies('complete-task', $card));
    }

    /**
     * Regresyon: Gate, ilk argüman yoksa Policy'yi devreye sokmaz. Karttan
     * bağımsız 'complete-task' çağrısı AppServiceProvider'daki ince closure
     * üzerinden yine Policy'ye düşmeli ve eski davranışı korumalı.
     */
    public function test_complete_task_without_a_card_falls_back_to_the_role_rule(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $observer = User::factory()->create(['role' => 'observer']);

        $this->assertTrue(Gate::forUser($user)->allows('complete-task'));
        $this->assertTrue(Gate::forUser($observer)->denies('complete-task'));
    }

    // ---------------------------------------------------------------
    // Gate olarak KALAN, model'e bağlı olmayan rol yetkileri
    // ---------------------------------------------------------------

    public function test_role_only_gates_remain_gates_and_still_work(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['role' => 'user']);
        $observer = User::factory()->create(['role' => 'observer']);

        $this->assertTrue(Gate::forUser($admin)->allows('create-sprint'));
        $this->assertTrue(Gate::forUser($user)->denies('create-sprint'));

        $this->assertTrue(Gate::forUser($admin)->allows('assign-tasks'));
        $this->assertTrue(Gate::forUser($user)->denies('assign-tasks'));

        $this->assertTrue(Gate::forUser($observer)->allows('manage-users'));
        $this->assertTrue(Gate::forUser($user)->denies('manage-users'));

        $this->assertTrue(Gate::forUser($user)->allows('create-task'));
        $this->assertTrue(Gate::forUser($observer)->denies('create-task'));
    }
}
