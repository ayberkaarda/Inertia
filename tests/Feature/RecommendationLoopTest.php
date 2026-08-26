<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\RecommendationEvent;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Services\AiEngine\RecommendationEventLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Faz 9 — öneri döngüsünün kapanışı: kart seç -> öneri al -> ata -> kaydet.
 *
 * Buradaki testlerin ortak iddiası tek: DÖNGÜNÜN HER ADIMI VERİ BIRAKIYOR.
 * Öncesinde ekran çıkmaz sokaktı — serbest metin gidiyor, liste geliyor,
 * hiçbir şey kaydedilmiyordu; bu yüzden "öneri kabul oranı" sorusu
 * sorulamıyordu.
 */
class RecommendationLoopTest extends TestCase
{
    use RefreshDatabase;

    private function makeSprint(string $status = 'active'): Sprint
    {
        return Sprint::create([
            'name' => 'Loop Sprint',
            'status' => $status,
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
        ]);
    }

    private function makeCard(Sprint $sprint, string $title = 'Build the matcher'): Card
    {
        return Card::create([
            'sprint_id' => $sprint->id,
            'title' => $title,
            'description' => '',
            'position' => 0,
            'complexity_level' => 7,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $recommendations
     */
    private function fakeAiEngine(array $recommendations): void
    {
        Http::fake([
            '*/api/recommend-user' => Http::response(['recommendations' => $recommendations]),
        ]);
    }

    // =====================================================================
    // 1. KART SEÇİCİ — sözleşmenin zengin yarısı motora GERÇEKTEN gidiyor
    // =====================================================================

    public function test_card_id_sends_complexity_and_curated_skill_levels_to_the_engine(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);

        $skill = Skill::create(['name' => 'Rust', 'category' => 'hard']);
        $card->requiredSkills()->attach($skill->id, ['min_required_level' => 4]);

        $this->fakeAiEngine([]);

        $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'A memory safe rewrite',
            'card_id' => $card->id,
        ])->assertOk();

        Http::assertSent(function ($request) {
            $task = $request->data()['task'] ?? [];

            return ($task['complexity_level'] ?? null) === 7
                && ($task['required_skills'][0]['name'] ?? null) === 'Rust'
                && ($task['required_skills'][0]['min_required_level'] ?? null) === 4;
        });
    }

    /**
     * GERİYE DÖNÜK UYUM: `card_id` göndermeyen eski istemci hiçbir şey
     * kaybetmiyor. Gövdenin ŞEKLİ aynı kalır, görev tarafı null/boş gider.
     */
    public function test_free_text_path_still_works_without_a_card(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->fakeAiEngine([]);

        $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Something entirely unstructured',
        ])->assertOk();

        Http::assertSent(function ($request) {
            $task = $request->data()['task'] ?? [];

            return ($task['description'] ?? null) === 'Something entirely unstructured'
                && array_key_exists('complexity_level', $task)
                && $task['complexity_level'] === null
                && ($task['required_skills'] ?? null) === [];
        });
    }

    public function test_ai_insights_page_exposes_assignable_cards_and_assign_permission(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);

        $skill = Skill::create(['name' => 'Go', 'category' => 'hard']);
        $card->requiredSkills()->attach($skill->id, ['min_required_level' => 3]);

        $response = $this->actingAs($admin)->get(route('ai.index'));

        $response->assertOk();

        $cards = $response->inertiaProps('assignableCards');
        $this->assertCount(1, $cards);
        $this->assertSame($card->id, $cards[0]['id']);
        $this->assertSame(7, $cards[0]['complexity_level']);
        $this->assertSame('Go', $cards[0]['required_skills'][0]['name']);
        $this->assertSame(3, $cards[0]['required_skills'][0]['min_required_level']);

        $this->assertTrue($response->inertiaProps('canAssign'));
    }

    public function test_card_picker_hides_completed_cards_and_finished_sprints(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $active = $this->makeSprint('active');
        $open = $this->makeCard($active, 'Still open');
        $done = $this->makeCard($active, 'Already finished');
        $done->update(['is_completed' => true]);

        $expired = $this->makeSprint('expired');
        $this->makeCard($expired, 'Dead sprint task');

        $cards = $this->actingAs($admin)
            ->get(route('ai.index'))
            ->inertiaProps('assignableCards');

        $this->assertSame([$open->id], array_column($cards, 'id'));
    }

    public function test_non_admin_does_not_get_the_assign_permission(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $this->assertFalse(
            $this->actingAs($user)->get(route('ai.index'))->inertiaProps('canAssign')
        );
    }

    // =====================================================================
    // 2. GÖSTERİM KAYDI
    // =====================================================================

    public function test_a_recommendation_response_writes_one_impression_row(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $candidate = User::factory()->create(['name' => 'Ada']);
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);

        $this->fakeAiEngine([
            [
                'user_id' => $candidate->id,
                'name' => 'Ada',
                'match_score' => 82,
                'explanation' => ['components' => ['coverage' => 0.75]],
            ],
        ]);

        $response = $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'A memory safe rewrite',
            'card_id' => $card->id,
        ])->assertOk();

        $recommendationId = $response->json('data.recommendation_id');
        $this->assertNotNull($recommendationId);

        $event = RecommendationEvent::query()->impressions()->sole();

        $this->assertSame($recommendationId, $event->recommendation_id);
        $this->assertSame($card->id, $event->card_id);
        $this->assertSame($card->title, $event->card_title);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('A memory safe rewrite', $event->task_description);
        $this->assertSame(1, $event->candidate_count);

        // Skorlar JSON'da, sıra bilgisiyle birlikte donduruldu.
        $this->assertSame(1, $event->candidates[0]['rank']);
        $this->assertSame($candidate->id, $event->candidates[0]['user_id']);
        $this->assertSame('Ada', $event->candidates[0]['name']);
        $this->assertSame(82, $event->candidates[0]['match_score']);
        $this->assertSame(['coverage' => 0.75], $event->candidates[0]['components']);
    }

    /**
     * Kayıt EN İYİ ÇABA: defter tutma işlemi bozmaz (VaultAuditLogger deseni).
     * Tablo düşürülerek yazma kasten patlatılıyor; öneri yine 200 dönmeli ve
     * `recommendation_id` null olmalı — bağlanacak bir gösterim yok.
     */
    public function test_a_failing_impression_write_does_not_break_the_recommendation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->fakeAiEngine([]);

        DB::statement('DROP TABLE recommendation_events');

        $response = $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Engine keeps answering even when logging cannot',
        ]);

        $response->assertOk();
        $this->assertNull($response->json('data.recommendation_id'));
    }

    public function test_stored_candidate_list_is_capped_but_the_real_count_is_not(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $recommendations = [];
        for ($i = 1; $i <= RecommendationEventLogger::MAX_STORED_CANDIDATES + 5; $i++) {
            $recommendations[] = ['user_id' => $i, 'name' => "User {$i}", 'match_score' => 50];
        }

        $this->fakeAiEngine($recommendations);

        $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'A very crowded candidate pool',
        ])->assertOk();

        $event = RecommendationEvent::query()->impressions()->sole();

        $this->assertCount(RecommendationEventLogger::MAX_STORED_CANDIDATES, $event->candidates);
        $this->assertSame(
            RecommendationEventLogger::MAX_STORED_CANDIDATES + 5,
            $event->candidate_count,
            'Kırpma SESSİZ olmamalı: gerçek aday sayısı candidate_count`ta durmalı.'
        );
    }

    // =====================================================================
    // 3. SEÇİM KAYDI — "ata" düğmesinin arkasındaki uç
    // =====================================================================

    public function test_assigning_from_a_recommendation_writes_a_selection_row_with_the_shown_rank(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $first = User::factory()->create(['name' => 'First']);
        $second = User::factory()->create(['name' => 'Second']);
        $sprint = $this->makeSprint();
        $card = $this->makeCard($sprint);

        $this->fakeAiEngine([
            ['user_id' => $first->id, 'name' => 'First', 'match_score' => 91],
            ['user_id' => $second->id, 'name' => 'Second', 'match_score' => 64],
        ]);

        $recommendationId = $this->actingAs($admin)
            ->postJson('/api/v1/ai/recommendations', [
                'task_description' => 'Pick someone',
                'card_id' => $card->id,
            ])
            ->json('data.recommendation_id');

        // İkinci sıradaki kişi seçiliyor — sıra bilgisi anlamlı olsun diye.
        $this->actingAs($admin)
            ->post(route('tasks.assign', $card->id), [
                'user_id' => $second->id,
                'recommendation_id' => $recommendationId,
            ])
            ->assertRedirect();

        $this->assertTrue($card->users()->whereKey($second->id)->exists());

        $selection = RecommendationEvent::query()->selections()->sole();

        $this->assertSame($recommendationId, $selection->recommendation_id);
        $this->assertSame($card->id, $selection->card_id);
        $this->assertSame($second->id, $selection->selected_user_id);
        $this->assertSame('Second', $selection->selected_user_name);
        $this->assertSame(2, $selection->selected_rank);
        $this->assertSame(64, $selection->selected_score);
        $this->assertSame($admin->id, $selection->actor_id);
    }

    /**
     * Sıra ve skor İSTEMCİDEN ALINMAZ. İstemci yalnızca "hangi gösterimden
     * geldiğimi" söyleyebilir; kimin kaçıncı sırada durduğunu sunucu kendi
     * kaydından okur. Burada istemci uydurma bir sıra/puan göndermeye
     * çalışıyor ve kayda YANSIMIYOR.
     */
    public function test_rank_and_score_come_from_the_server_snapshot_not_the_client(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $top = User::factory()->create(['name' => 'Top']);
        $tail = User::factory()->create(['name' => 'Tail']);
        $card = $this->makeCard($this->makeSprint());

        $this->fakeAiEngine([
            ['user_id' => $top->id, 'name' => 'Top', 'match_score' => 99],
            ['user_id' => $tail->id, 'name' => 'Tail', 'match_score' => 12],
        ]);

        $recommendationId = $this->actingAs($admin)
            ->postJson('/api/v1/ai/recommendations', [
                'task_description' => 'Pick someone',
                'card_id' => $card->id,
            ])
            ->json('data.recommendation_id');

        $this->actingAs($admin)->post(route('tasks.assign', $card->id), [
            'user_id' => $tail->id,
            'recommendation_id' => $recommendationId,
            // Uydurma alanlar — doğrulamadan geçmemeli, kayda hiç girmemeli.
            'selected_rank' => 1,
            'selected_score' => 100,
        ])->assertRedirect();

        $selection = RecommendationEvent::query()->selections()->sole();

        $this->assertSame(2, $selection->selected_rank);
        $this->assertSame(12, $selection->selected_score);
    }

    /**
     * Panodan yapılan düz atama da kaydediliyor, ama korelasyonsuz. Bu bilinçli:
     * "atamaların kaçta kaçı motordan geçti" sorusu ancak öteki yarı da
     * kaydedilirse cevaplanabilir.
     */
    public function test_an_assignment_without_a_recommendation_is_recorded_with_a_null_correlation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $assignee = User::factory()->create(['name' => 'Board Pick']);
        $card = $this->makeCard($this->makeSprint());

        $this->actingAs($admin)
            ->post(route('tasks.assign', $card->id), ['user_id' => $assignee->id])
            ->assertRedirect();

        $selection = RecommendationEvent::query()->selections()->sole();

        $this->assertNull($selection->recommendation_id);
        $this->assertNull($selection->selected_rank);
        $this->assertSame($assignee->id, $selection->selected_user_id);
    }

    public function test_assignment_still_requires_the_assign_tasks_gate(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $assignee = User::factory()->create();
        $card = $this->makeCard($this->makeSprint());

        $this->actingAs($user)
            ->post(route('tasks.assign', $card->id), ['user_id' => $assignee->id])
            ->assertForbidden();

        $this->assertFalse($card->users()->whereKey($assignee->id)->exists());
        $this->assertSame(0, RecommendationEvent::query()->selections()->count());
    }

    /**
     * Yazma patlarsa ATAMA BOZULMAZ. Tablo düşürülüyor; atama yine de
     * gerçekleşmeli, çünkü defter tutma asıl işlemi bozamaz.
     */
    public function test_a_failing_selection_write_does_not_break_the_assignment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $assignee = User::factory()->create();
        $card = $this->makeCard($this->makeSprint());

        DB::statement('DROP TABLE recommendation_events');

        $this->actingAs($admin)
            ->post(route('tasks.assign', $card->id), ['user_id' => $assignee->id])
            ->assertRedirect();

        $this->assertTrue($card->users()->whereKey($assignee->id)->exists());
    }

    /**
     * Atama pivotu DAMGALI yazılmalı: değerlendirme veri setinin sızıntı
     * hijyeni tam olarak bu `created_at`'e dayanıyor. Damgasız bir satır
     * `leakage: unknown` olur ve metrik onu skorlamaz.
     */
    public function test_the_assignment_pivot_row_is_timestamped(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $assignee = User::factory()->create();
        $card = $this->makeCard($this->makeSprint());

        $this->actingAs($admin)
            ->post(route('tasks.assign', $card->id), ['user_id' => $assignee->id])
            ->assertRedirect();

        $this->assertNotNull(
            DB::table('card_user')
                ->where('card_id', $card->id)
                ->where('user_id', $assignee->id)
                ->value('created_at')
        );
    }

    // =====================================================================
    // 4. KABUL ORANI — bu tablonun var olma sebebi olan soru
    // =====================================================================

    public function test_acceptance_rate_is_answerable_from_a_single_query(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $picked = User::factory()->create();
        $other = User::factory()->create();
        $sprint = $this->makeSprint();
        $cardA = $this->makeCard($sprint, 'Card A');
        $cardB = $this->makeCard($sprint, 'Card B');

        $this->fakeAiEngine([
            ['user_id' => $picked->id, 'name' => 'Picked', 'match_score' => 70],
            ['user_id' => $other->id, 'name' => 'Other', 'match_score' => 30],
        ]);

        // İki gösterim; yalnızca birinden atama çıkıyor.
        $accepted = $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'First list',
            'card_id' => $cardA->id,
        ])->json('data.recommendation_id');

        $this->actingAs($admin)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Second list',
            'card_id' => $cardB->id,
        ])->assertOk();

        // Aynı gösterimden İKİ kişi atanıyor: oran 2/2 değil 1/2 olmalı.
        foreach ([$picked, $other] as $assignee) {
            $this->actingAs($admin)->post(route('tasks.assign', $cardA->id), [
                'user_id' => $assignee->id,
                'recommendation_id' => $accepted,
            ])->assertRedirect();
        }

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $rate = RecommendationEvent::acceptanceRate();

        $this->assertSame(1, $queries, 'Kabul oranı TEK sorguyla hesaplanabilmeli.');
        $this->assertSame(2, $rate['impressions']);
        $this->assertSame(1, $rate['accepted']);
        $this->assertSame(0.5, $rate['rate']);
    }

    public function test_acceptance_rate_reports_no_measurement_instead_of_zero(): void
    {
        $rate = RecommendationEvent::acceptanceRate();

        $this->assertSame(0, $rate['impressions']);
        $this->assertNull($rate['rate'], 'Ölçüm yokken 0.0 döndürmek "hiç kabul edilmedi" yalanı olurdu.');
    }

    // =====================================================================
    // 5. KULLANICI SİLİNİRSE — kayıt hayatta kalır
    // =====================================================================

    public function test_deleting_a_user_blanks_the_pointer_but_keeps_the_record_readable(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $assignee = User::factory()->create(['name' => 'Gone Soon']);
        $card = $this->makeCard($this->makeSprint(), 'Card that outlives them');

        $this->actingAs($admin)
            ->post(route('tasks.assign', $card->id), ['user_id' => $assignee->id])
            ->assertRedirect();

        $assignee->delete();

        $selection = RecommendationEvent::query()->selections()->sole();

        $this->assertNull($selection->selected_user_id, 'FK nullOnDelete olmalı, cascade DEĞİL.');
        $this->assertSame('Gone Soon', $selection->selected_user_name);
        $this->assertSame('Card that outlives them', $selection->card_title);
    }

    public function test_deleting_a_card_blanks_the_pointer_but_keeps_the_title(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $assignee = User::factory()->create();
        $card = $this->makeCard($this->makeSprint(), 'Doomed card');

        $this->actingAs($admin)
            ->post(route('tasks.assign', $card->id), ['user_id' => $assignee->id])
            ->assertRedirect();

        $card->delete();

        $selection = RecommendationEvent::query()->selections()->sole();

        $this->assertNull($selection->card_id);
        $this->assertSame('Doomed card', $selection->card_title);
    }
}
