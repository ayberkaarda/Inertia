<?php

namespace Tests\Feature;

use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Gamification\BadgeAwardService;
use App\Services\Gamification\SkillProgressionService;
use App\Services\Sprints\SprintStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Kartın üç durumlu durum makinesi ve onun EN KRİTİK güvencesi: done'a girişin
 * geri alınamaz yan etkileri (XP/level + rozet tazeleme) yalnızca İLK girişte
 * çalışır, ve `done`'dan geri çıkış yoktur.
 *
 * Neden bu iki şey aynı dosyada: biri diğerinin gerekçesi. Geri geçiş açık
 * olsaydı "ilk giriş" koşulu tek başına yetmezdi — kullanıcı done -> in_progress
 * -> done turlarıyla rozetin expires_at'ini süresiz tazeleyebilirdi
 * (BadgeAwardService::awardForCompletedTask her çağrıda tazeler) ve
 * SkillProgressionService::recordTaskCompletion monoton olduğu için XP geri
 * alınamazdı. Kapı bu yüzden kapalı; açılması için önce o iki yan etkinin
 * telafi edilebilir olması gerekir.
 */
class CardStatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    private function makeSprint(string $requiredSkill = ''): Sprint
    {
        return Sprint::create([
            'name' => 'Sprint One',
            'status' => SprintStatus::ACTIVE,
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

    private function attachSkill(User $user, Skill $skill, int $level = 2, int $tasksCompleted = 0): void
    {
        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skill->id,
            'proficiency_level' => $level,
            'tasks_completed' => $tasksCompleted,
            'expires_at' => null,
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
    // 1. Değişmez: status <-> is_completed <-> completed_at
    // ---------------------------------------------------------------

    public function test_a_new_card_is_born_in_todo_with_no_completion_stamp(): void
    {
        $card = $this->makeCard($this->makeSprint())->fresh();

        $this->assertSame(Card::STATUS_TODO, $card->status);
        $this->assertFalse((bool) $card->is_completed);
        $this->assertNull($card->completed_at);
    }

    public function test_the_legacy_is_completed_write_still_drives_status_and_stamp(): void
    {
        // Geçiş dönemi sözleşmesinin can damarı: eski yazan yollar (mevcut
        // testler dahil) tek satır değişmeden doğru durumu üretmeli.
        $card = $this->makeCard($this->makeSprint());

        $card->update(['is_completed' => true]);

        $card->refresh();
        $this->assertSame(Card::STATUS_DONE, $card->status);
        $this->assertNotNull($card->completed_at);
    }

    public function test_writing_status_drives_the_legacy_flag_in_the_other_direction(): void
    {
        $card = $this->makeCard($this->makeSprint());

        $card->update(['status' => Card::STATUS_DONE]);

        $card->refresh();
        $this->assertTrue((bool) $card->is_completed);
        $this->assertNotNull($card->completed_at);

        // in_progress bir "bitti" durumu DEĞİL: eski bayrak kapalı kalmalı,
        // yoksa dashboard/eval/talent matrix yarım işi tamamlanmış sayardı.
        $other = $this->makeCard($this->makeSprint());
        $other->update(['status' => Card::STATUS_IN_PROGRESS]);
        $other->refresh();
        $this->assertFalse((bool) $other->is_completed);
        $this->assertNull($other->completed_at);
    }

    public function test_completed_at_makes_lead_time_computable(): void
    {
        // Fazın ölçülebilir kazancı. Bu ölçüm `updated_at` ile İMKÂNSIZDI:
        // başlık düzenlemesi damgayı eziyordu. Aşağıda tam olarak o senaryo
        // kuruluyor — tamamlandıktan SONRA yapılan bir düzenleme lead time'ı
        // bozmamalı.
        $card = $this->makeCard($this->makeSprint());
        Card::query()->whereKey($card->id)->update(['created_at' => now()->subDays(5)]);
        $card->refresh();

        $card->update(['status' => Card::STATUS_DONE]);
        $card->refresh();

        $completedAt = $card->completed_at;
        $this->assertNotNull($completedAt);
        $this->assertSame(5, (int) $card->created_at->diffInDays($completedAt));

        $card->update(['title' => 'Baslik sonradan duzeltildi']);
        $card->refresh();

        $this->assertTrue($completedAt->equalTo($card->completed_at), 'duzenleme completed_at damgasini ezmemeli');
        $this->assertSame(5, (int) $card->created_at->diffInDays($card->completed_at));
    }

    // ---------------------------------------------------------------
    // 2. Geçişler — todo <-> in_progress serbest, -> done tek yönlü
    // ---------------------------------------------------------------

    public function test_a_task_walks_todo_to_in_progress_without_awarding_anything(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $assignee = User::factory()->create(['role' => 'user']);
        $card->users()->attach($assignee->id);
        $this->attachSkill($assignee, $skill);

        $this->actingAs($assignee)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_IN_PROGRESS])
            ->assertRedirect();

        $card->refresh();
        $this->assertSame(Card::STATUS_IN_PROGRESS, $card->status);
        $this->assertFalse((bool) $card->is_completed);
        $this->assertNull($card->completed_at);

        // Yarım iş ödül üretmez.
        $this->assertSame(0, (int) $this->pivot($assignee, $skill)->tasks_completed);
    }

    public function test_in_progress_can_go_back_to_todo(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_IN_PROGRESS])
            ->assertRedirect();
        $this->actingAs($admin)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_TODO])
            ->assertRedirect();

        $this->assertSame(Card::STATUS_TODO, $card->fresh()->status);
    }

    public function test_an_empty_body_still_means_done_for_backward_compatibility(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->patch("/tasks/{$card->id}/toggle-completion")
            ->assertRedirect();

        $this->assertSame(Card::STATUS_DONE, $card->fresh()->status);
    }

    public function test_an_unknown_target_status_is_rejected(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => 'archived'])
            ->assertSessionHasErrors('status');

        $this->assertSame(Card::STATUS_TODO, $card->fresh()->status);
    }

    // ---------------------------------------------------------------
    // 3. done TERMİNAL — geri geçiş kapalı
    // ---------------------------------------------------------------

    public function test_a_done_task_cannot_walk_back_to_in_progress(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->patch("/tasks/{$card->id}/toggle-completion")->assertRedirect();
        $stamp = $card->fresh()->completed_at;

        $this->actingAs($admin)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_IN_PROGRESS])
            ->assertForbidden();

        $card->refresh();
        $this->assertSame(Card::STATUS_DONE, $card->status);
        $this->assertTrue((bool) $card->is_completed);
        $this->assertTrue($stamp->equalTo($card->completed_at));
    }

    public function test_a_done_task_cannot_walk_back_to_todo_either(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->patch("/tasks/{$card->id}/toggle-completion")->assertRedirect();

        $this->actingAs($admin)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_TODO])
            ->assertForbidden();

        $this->assertSame(Card::STATUS_DONE, $card->fresh()->status);
    }

    public function test_the_transition_table_itself_closes_the_door(): void
    {
        // Uç değil, kuralın kendisi. Bu iddia bozulursa yukarıdaki iki testin
        // 403'ü tesadüfen başka bir sebepten geliyor demektir.
        $this->assertTrue(Card::canTransitionTo(Card::STATUS_TODO, Card::STATUS_IN_PROGRESS));
        $this->assertTrue(Card::canTransitionTo(Card::STATUS_TODO, Card::STATUS_DONE));
        $this->assertTrue(Card::canTransitionTo(Card::STATUS_IN_PROGRESS, Card::STATUS_TODO));
        $this->assertTrue(Card::canTransitionTo(Card::STATUS_IN_PROGRESS, Card::STATUS_DONE));

        $this->assertFalse(Card::canTransitionTo(Card::STATUS_DONE, Card::STATUS_IN_PROGRESS));
        $this->assertFalse(Card::canTransitionTo(Card::STATUS_DONE, Card::STATUS_TODO));
        $this->assertFalse(Card::canTransitionTo(Card::STATUS_TODO, 'archived'));
    }

    // ---------------------------------------------------------------
    // 4. Yan etkiler yalnızca done'a İLK girişte
    // ---------------------------------------------------------------

    public function test_badge_and_xp_are_granted_exactly_once_on_first_entry_to_done(): void
    {
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $badge = Badge::create(['name' => 'Shipper', 'category' => 'general']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $card->badges()->attach($badge->id);

        $assignee = User::factory()->create(['role' => 'user']);
        $card->users()->attach($assignee->id);
        $this->attachSkill($assignee, $skill);

        // todo -> in_progress -> done: ara durak ödül üretmemeli, done bir kez üretmeli.
        $this->actingAs($assignee)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_IN_PROGRESS])
            ->assertRedirect();
        $this->actingAs($assignee)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_DONE])
            ->assertRedirect();

        $this->assertSame(1, (int) $this->pivot($assignee, $skill)->tasks_completed);
        $this->assertSame(1, DB::table('badge_user')
            ->where('user_id', $assignee->id)
            ->where('badge_id', $badge->id)
            ->count());

        $firstExpiry = DB::table('badge_user')
            ->where('user_id', $assignee->id)
            ->where('badge_id', $badge->id)
            ->value('expires_at');
        $stamp = $card->fresh()->completed_at;

        // Aynı hedefe ikinci istek: no-op. Ne XP, ne rozet tazeleme, ne yeni damga.
        $this->travel(2)->days();
        $this->actingAs($assignee)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_DONE])
            ->assertRedirect();

        $this->assertSame(1, (int) $this->pivot($assignee, $skill)->tasks_completed, 'XP yalnizca ilk giriste');
        $this->assertSame($firstExpiry, DB::table('badge_user')
            ->where('user_id', $assignee->id)
            ->where('badge_id', $badge->id)
            ->value('expires_at'), 'rozetin expires_at degeri tazelenmemeli');
        $this->assertTrue($stamp->equalTo($card->fresh()->completed_at), 'completed_at tazelenmemeli');
    }

    public function test_a_card_completed_before_the_stamp_existed_does_not_award_again(): void
    {
        // Modeli atlayan ham SQL ile yazılmış (dolayısıyla completed_at'i NULL
        // kalmış) eski bir satır ikinci kez ödül dağıtmamalı. `is_completed`
        // erken dönüşün ikinci bekçisi tam olarak bunun için duruyor.
        $skill = Skill::create(['name' => 'PHP', 'category' => 'hard']);
        $sprint = $this->makeSprint('PHP');
        $card = $this->makeCard($sprint);
        $assignee = User::factory()->create(['role' => 'user']);
        $card->users()->attach($assignee->id);
        $this->attachSkill($assignee, $skill);

        DB::table('cards')->where('id', $card->id)->update([
            'is_completed' => true,
            'completed_at' => null,
        ]);

        $this->actingAs($assignee)
            ->patch("/tasks/{$card->id}/toggle-completion")
            ->assertRedirect();

        $this->assertSame(0, (int) $this->pivot($assignee, $skill)->tasks_completed);
    }

    public function test_badge_lifetime_constant_is_the_one_the_first_entry_rule_protects(): void
    {
        // Belgeleyici iddia: geri geçiş açılırsa tazelenecek olan tam olarak bu.
        $this->assertSame(60, BadgeAwardService::BADGE_LIFETIME_DAYS);
        $this->assertGreaterThan(0, SkillProgressionService::TASKS_REQUIRED_FOR_LEVEL_UP);
    }

    // ---------------------------------------------------------------
    // 5. Sprint kaskadı — toplu UPDATE model olayı üretmez
    // ---------------------------------------------------------------

    public function test_the_sprint_cascade_writes_status_and_stamp_too(): void
    {
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->put("/sprints/{$sprint->id}/status", ['status' => SprintStatus::COMPLETED])
            ->assertRedirect();

        $card->refresh();
        $this->assertSame(Card::STATUS_DONE, $card->status);
        $this->assertTrue((bool) $card->is_completed);
        $this->assertNotNull($card->completed_at, 'kaskad completed_at yazmazsa lead time o kartlarda olculemez');
    }

    public function test_the_sprint_cascade_does_not_overwrite_an_existing_completion_stamp(): void
    {
        $sprint = $this->makeSprint();
        $early = $this->makeCard($sprint);
        $late = $this->makeCard($sprint);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->patch("/tasks/{$early->id}/toggle-completion")->assertRedirect();
        $stamp = $early->fresh()->completed_at;

        $this->travel(3)->days();
        $this->actingAs($admin)
            ->put("/sprints/{$sprint->id}/status", ['status' => SprintStatus::COMPLETED])
            ->assertRedirect();

        $this->assertTrue($stamp->equalTo($early->fresh()->completed_at), 'gercek tamamlanma ani ezilmemeli');
        $this->assertNotNull($late->fresh()->completed_at);
    }

    // ---------------------------------------------------------------
    // 6. Yetki DEĞİŞMEDİ — yeni geçişler de aynı gate'ten geçer
    // ---------------------------------------------------------------

    public function test_a_stranger_cannot_move_a_task_to_in_progress_either(): void
    {
        $sprint = $this->makeSprint();
        $creator = User::factory()->create(['role' => 'user']);
        $stranger = User::factory()->create(['role' => 'user']);
        $card = $this->makeCard($sprint, $creator);

        $this->actingAs($stranger)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_IN_PROGRESS])
            ->assertForbidden();

        $this->assertSame(Card::STATUS_TODO, $card->fresh()->status);
    }

    public function test_an_observer_cannot_move_a_task_to_in_progress_either(): void
    {
        $sprint = $this->makeSprint();
        $observer = User::factory()->create(['role' => 'observer']);
        $card = $this->makeCard($sprint);
        $card->users()->attach($observer->id);

        $this->actingAs($observer)
            ->patch("/tasks/{$card->id}/toggle-completion", ['status' => Card::STATUS_IN_PROGRESS])
            ->assertRedirect(); // ObserverMiddleware gate'ten önce yakalıyor

        $this->assertSame(Card::STATUS_TODO, $card->fresh()->status);
    }
}
