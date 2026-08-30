<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Sprint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class SprintAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function makeSprint(array $attributes = []): Sprint
    {
        return Sprint::create(array_merge([
            'name' => 'Sprint One',
            'status' => 'planned',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
        ], $attributes));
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
    // updateStatus: yetki + doğrulama
    // ---------------------------------------------------------------

    public function test_non_admin_cannot_change_sprint_status(): void
    {
        $sprint = $this->makeSprint();
        $user = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($user)
            ->put("/sprints/{$sprint->id}/status", ['status' => 'completed']);

        $response->assertForbidden();
        $this->assertSame('planned', $sprint->fresh()->status);
    }

    /**
     * NOT: Observer'lar için GET dışı her istek zaten global ObserverMiddleware
     * tarafından yakalanıp back() ile 302 döndürülüyor; controller'daki Gate'e
     * hiç ulaşılmıyor. Bu yüzden HTTP seviyesinde 403 değil 302 bekliyoruz,
     * gate'in kendisini ise doğrudan Gate::forUser ile doğruluyoruz.
     */
    public function test_observer_cannot_change_sprint_status(): void
    {
        $sprint = $this->makeSprint();
        $observer = User::factory()->create(['role' => 'observer']);

        $this->actingAs($observer)
            ->put("/sprints/{$sprint->id}/status", ['status' => 'completed'])
            ->assertRedirect();

        $this->assertSame('planned', $sprint->fresh()->status);
        $this->assertTrue(Gate::forUser($observer)->denies('create-sprint'));
    }

    public function test_non_admin_cannot_mass_complete_tasks_via_sprint_status(): void
    {
        $sprint = $this->makeSprint();
        $attacker = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($sprint);

        $this->actingAs($attacker)
            ->put("/sprints/{$sprint->id}/status", ['status' => 'completed'])
            ->assertForbidden();

        // Level-up / XP motorunu tetikleyen toplu tamamlama gerçekleşmemeli.
        $this->assertFalse((bool) $card->fresh()->is_completed);
    }

    public function test_admin_can_change_sprint_status_and_completes_its_tasks(): void
    {
        $sprint = $this->makeSprint();
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($sprint);

        $this->actingAs($admin)
            ->put("/sprints/{$sprint->id}/status", ['status' => 'completed'])
            ->assertRedirect();

        $this->assertSame('completed', $sprint->fresh()->status);
        $this->assertTrue((bool) $card->fresh()->is_completed);
    }

    public function test_invalid_sprint_status_is_rejected(): void
    {
        $sprint = $this->makeSprint();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->put("/sprints/{$sprint->id}/status", ['status' => 'super-completed'])
            ->assertSessionHasErrors('status');

        $this->assertSame('planned', $sprint->fresh()->status);
    }

    public function test_missing_sprint_status_is_rejected(): void
    {
        $sprint = $this->makeSprint(['status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->put("/sprints/{$sprint->id}/status", [])
            ->assertSessionHasErrors('status');

        $this->assertSame('active', $sprint->fresh()->status);
    }

    // ---------------------------------------------------------------
    // update: mass assignment regresyonu
    // ---------------------------------------------------------------

    public function test_sprint_update_cannot_overwrite_status_via_mass_assignment(): void
    {
        $sprint = $this->makeSprint();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->put("/sprints/{$sprint->id}", [
            'name' => 'Renamed Sprint',
            'end_date' => now()->addWeeks(2)->toDateString(),
            'status' => 'completed', // <- dışarıdan enjekte edilen alan
        ])->assertRedirect();

        $fresh = $sprint->fresh();
        $this->assertSame('Renamed Sprint', $fresh->name);
        $this->assertSame('planned', $fresh->status, 'status alanı update() üzerinden ezilememeli');
    }

    public function test_sprint_update_ignores_unknown_columns(): void
    {
        $sprint = $this->makeSprint();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->put("/sprints/{$sprint->id}", [
            'name' => 'Still Fine',
            'end_date' => now()->addWeeks(2)->toDateString(),
            'id' => 9999,
        ])->assertRedirect();

        $this->assertNotNull(Sprint::find($sprint->id));
        $this->assertNull(Sprint::find(9999));
    }

    public function test_non_admin_cannot_update_sprint(): void
    {
        $sprint = $this->makeSprint();
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)->put("/sprints/{$sprint->id}", [
            'name' => 'Hijacked',
            'end_date' => now()->addWeek()->toDateString(),
        ])->assertForbidden();

        $this->assertSame('Sprint One', $sprint->fresh()->name);
    }

    // ---------------------------------------------------------------
    // ADR-0012: sprints.user_id (creator) yetkide KULLANILMAZ.
    // Sahiplik tabanlı sprint yetkisi değerlendirildi ve reddedildi;
    // kolon salt köken/audit kaydı. Bu bölüm o kararı mühürler: bu
    // testler kırılıyorsa ADR-0012 bilerek yeniden açılıyor olmalı.
    // ---------------------------------------------------------------

    public function test_sprint_creator_ownership_grants_no_authority(): void
    {
        $creator = User::factory()->create(['role' => 'user']);

        // Sprint, admin olmayan kullanıcının KENDİ user_id'sini taşıyor
        // (pratikte bu satır ancak sonradan yetkisi düşürülmüş bir admin'den
        // doğabilir; kural tam da bu yüzden kolona hiç bakmıyor).
        $sprint = $this->makeSprint(['user_id' => $creator->id]);
        $this->assertSame($creator->id, $sprint->creator->id);

        $this->actingAs($creator)->put("/sprints/{$sprint->id}", [
            'name' => 'Renamed by owner',
            'end_date' => now()->addWeeks(2)->toDateString(),
        ])->assertForbidden();

        $this->actingAs($creator)
            ->put("/sprints/{$sprint->id}/status", ['status' => 'completed'])
            ->assertForbidden();

        $this->actingAs($creator)
            ->delete("/sprints/{$sprint->id}")
            ->assertForbidden();

        $fresh = $sprint->fresh();
        $this->assertSame('Sprint One', $fresh->name);
        $this->assertSame('planned', $fresh->status);
    }

    public function test_null_creator_sprint_behaves_identically_to_owned_sprint(): void
    {
        // Legacy satır (backfill yok, user_id NULL) ne sessizce herkese
        // açılır ne de kilitli kalır: admin olmayan için dolu-creator'lı
        // sprint ile birebir aynı (403), admin için yönetilebilir.
        $legacy = $this->makeSprint(['user_id' => null]);
        $this->assertNull($legacy->user_id);

        $user = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($user)->put("/sprints/{$legacy->id}", [
            'name' => 'Hijacked legacy',
            'end_date' => now()->addWeek()->toDateString(),
        ])->assertForbidden();

        $this->actingAs($admin)->put("/sprints/{$legacy->id}", [
            'name' => 'Admin renamed legacy',
            'end_date' => now()->addWeeks(2)->toDateString(),
        ])->assertRedirect();

        $this->assertSame('Admin renamed legacy', $legacy->fresh()->name);

        $this->actingAs($admin)->delete("/sprints/{$legacy->id}")->assertRedirect();
        $this->assertDatabaseMissing('sprints', ['id' => $legacy->id]);
    }

    // ---------------------------------------------------------------
    // storeTask: create-task gate + creator kaydı
    // ---------------------------------------------------------------

    public function test_task_creation_records_the_creator(): void
    {
        $sprint = $this->makeSprint();
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)->post("/sprints/{$sprint->id}/tasks", [
            'title' => 'My own mission',
            'complexity_level' => 4,
        ])->assertRedirect();

        $card = Card::where('title', 'My own mission')->firstOrFail();
        $this->assertSame($user->id, $card->user_id);
        $this->assertSame($user->id, $card->creator->id);
    }

    public function test_observer_cannot_create_task(): void
    {
        $sprint = $this->makeSprint();
        $observer = User::factory()->create(['role' => 'observer']);

        $this->actingAs($observer)->post("/sprints/{$sprint->id}/tasks", [
            'title' => 'Observer mission',
            'complexity_level' => 4,
        ])->assertRedirect(); // ObserverMiddleware, create-task gate'inden önce yakalıyor

        $this->assertDatabaseMissing('cards', ['title' => 'Observer mission']);
        $this->assertTrue(Gate::forUser($observer)->denies('create-task'));
    }

    // ---------------------------------------------------------------
    // updateTask / destroyTask: creator sahipliği
    // ---------------------------------------------------------------

    public function test_creator_can_edit_own_task(): void
    {
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($sprint, $creator);

        $this->actingAs($creator)->put("/tasks/{$card->id}", [
            'title' => 'Edited by creator',
            'complexity_level' => 7,
        ])->assertRedirect();

        $this->assertSame('Edited by creator', $card->fresh()->title);
    }

    public function test_non_creator_cannot_edit_someone_elses_task(): void
    {
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($sprint, $creator);

        $this->actingAs($stranger)->put("/tasks/{$card->id}", [
            'title' => 'Hijacked title',
            'complexity_level' => 9,
        ])->assertForbidden();

        $this->assertSame('A mission', $card->fresh()->title);
    }

    public function test_creator_can_delete_own_task_but_stranger_cannot(): void
    {
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($sprint, $creator);

        $this->actingAs($stranger)->delete("/tasks/{$card->id}")->assertForbidden();
        $this->assertDatabaseHas('cards', ['id' => $card->id]);

        $this->actingAs($creator)->delete("/tasks/{$card->id}")->assertRedirect();
        $this->assertDatabaseMissing('cards', ['id' => $card->id]);
    }

    public function test_legacy_task_without_creator_is_admin_only(): void
    {
        $sprint = $this->makeSprint();
        $user = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);

        // user_id NULL = migration öncesi "legacy" kart.
        $card = $this->makeCard($sprint, null);
        $this->assertNull($card->user_id);

        $this->actingAs($user)->put("/tasks/{$card->id}", [
            'title' => 'Nope',
            'complexity_level' => 2,
        ])->assertForbidden();

        $this->actingAs($admin)->put("/tasks/{$card->id}", [
            'title' => 'Admin fix',
            'complexity_level' => 2,
        ])->assertRedirect();

        $this->assertSame('Admin fix', $card->fresh()->title);
    }

    public function test_observer_who_created_a_task_still_cannot_edit_it(): void
    {
        $sprint = $this->makeSprint();
        $observer = User::factory()->create(['role' => 'observer']);
        $card = $this->makeCard($sprint, $observer);

        $this->actingAs($observer)->put("/tasks/{$card->id}", [
            'title' => 'Observer edit',
            'complexity_level' => 2,
        ])->assertRedirect(); // ObserverMiddleware, edit-task gate'inden önce yakalıyor

        $this->assertSame('A mission', $card->fresh()->title);
        $this->assertTrue(Gate::forUser($observer)->denies('edit-task', $card));
        $this->assertTrue(Gate::forUser($observer)->denies('delete-task', $card));
    }

    // ---------------------------------------------------------------
    // toggleTaskCompletion: complete-task gate
    // ---------------------------------------------------------------

    public function test_unrelated_user_cannot_complete_someone_elses_task(): void
    {
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $assignee = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);

        $card = $this->makeCard($sprint, $creator);
        $card->users()->attach($assignee->id);

        $this->actingAs($stranger)
            ->patch("/tasks/{$card->id}/toggle-completion")
            ->assertForbidden();

        $this->assertFalse((bool) $card->fresh()->is_completed);
    }

    public function test_assigned_user_can_complete_task(): void
    {
        $sprint = $this->makeSprint();
        $assignee = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($sprint);
        $card->users()->attach($assignee->id);

        $this->actingAs($assignee)
            ->patch("/tasks/{$card->id}/toggle-completion")
            ->assertRedirect();

        $this->assertTrue((bool) $card->fresh()->is_completed);
    }

    public function test_admin_can_complete_any_task(): void
    {
        $sprint = $this->makeSprint();
        $admin = User::factory()->create(['role' => 'admin']);
        $card = $this->makeCard($sprint);

        $this->actingAs($admin)
            ->patch("/tasks/{$card->id}/toggle-completion")
            ->assertRedirect();

        $this->assertTrue((bool) $card->fresh()->is_completed);
    }

    public function test_observer_cannot_complete_task_even_when_assigned(): void
    {
        $sprint = $this->makeSprint();
        $observer = User::factory()->create(['role' => 'observer']);
        $card = $this->makeCard($sprint);
        $card->users()->attach($observer->id);

        $this->actingAs($observer)
            ->patch("/tasks/{$card->id}/toggle-completion")
            ->assertRedirect(); // ObserverMiddleware, complete-task gate'inden önce yakalıyor

        $this->assertFalse((bool) $card->fresh()->is_completed);
        $this->assertTrue(Gate::forUser($observer)->denies('complete-task', $card));
    }

    public function test_guest_cannot_reach_sprint_endpoints(): void
    {
        $sprint = $this->makeSprint();

        $this->put("/sprints/{$sprint->id}/status", ['status' => 'completed'])
            ->assertRedirect('/login');

        $this->assertSame('planned', $sprint->fresh()->status);
    }
}
