<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Skill;
use App\Models\User;
use App\Services\AiEngine\AiEngineBadResponseException;
use App\Services\AiEngine\AiEngineClient;
use App\Services\AiEngine\AiEngineUnavailableException;
use App\Services\AiEngine\CircuitBreaker;
use App\Services\AiEngine\RosterCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Faz 3A — AI motoru istemcisinin dayanıklılık ve güvenlik sözleşmesi.
 *
 * Testlerin TAMAMI Http::fake() üzerinde çalışır; çalışan bir FastAPI
 * konteynerine bağımlı değildir.
 */
class AiEngineClientTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-shared-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ai_engine.url' => 'http://ai-engine.test:5000',
            'services.ai_engine.timeout' => 5,
            'services.ai_engine.secret' => self::SECRET,
            'services.ai_engine.retry.times' => 3,
            'services.ai_engine.retry.base_delay_ms' => 200,
            'services.ai_engine.circuit_breaker.enabled' => true,
            'services.ai_engine.circuit_breaker.threshold' => 5,
            'services.ai_engine.circuit_breaker.cooldown' => 30,
        ]);

        // Geri çekilme gerçekten uyumasın; süreler yine de doğrulanabilir.
        Sleep::fake();

        (new CircuitBreaker)->reset();
    }

    private function client(): AiEngineClient
    {
        return app(AiEngineClient::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'task' => ['description' => 'Build the billing screen', 'complexity_level' => null, 'required_skills' => []],
            'users' => [],
            'max_candidates' => null,
        ];
    }

    private function fakeOk(): void
    {
        Http::fake([
            '*/api/recommend-user' => Http::response(['recommendations' => []], 200),
        ]);
    }

    // =====================================================================
    // 1. HMAC imzalama sözleşmesi
    // =====================================================================

    public function test_request_is_signed_with_hmac_over_the_exact_body_that_was_sent(): void
    {
        $this->fakeOk();

        $this->client()->recommend($this->payload());

        Http::assertSent(function (ClientRequest $request): bool {
            $timestamp = $request->header('X-Timestamp')[0] ?? null;
            $signature = $request->header('X-Signature')[0] ?? null;

            $this->assertNotNull($timestamp, 'X-Timestamp başlığı gönderilmemiş.');
            $this->assertNotNull($signature, 'X-Signature başlığı gönderilmemiş.');

            // Unix saniye: tam sayı, string olarak taşınıyor.
            $this->assertMatchesRegularExpression('/^\d+$/', (string) $timestamp);
            $this->assertEqualsWithDelta(now()->getTimestamp(), (int) $timestamp, 5);

            // sha256=<64 haneli hex>
            $this->assertMatchesRegularExpression('/^sha256=[0-9a-f]{64}$/', (string) $signature);

            // ASIL İDDİA: imza, GÖNDERİLEN ham gövdenin ta kendisiyle uyuşuyor.
            // Gövde bir kez encode edilmemiş olsaydı (dizi tekrar serialize
            // edilseydi) bu yeniden hesaplama tutmazdı.
            $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->body(), self::SECRET);
            $this->assertSame($expected, $signature);

            // Ve gövde gerçekten geçerli JSON olarak gitmiş olmalı.
            $this->assertIsArray(json_decode($request->body(), true));

            return true;
        });
    }

    public function test_signature_headers_are_omitted_when_no_secret_is_configured(): void
    {
        config(['services.ai_engine.secret' => '']);
        $this->fakeOk();

        $this->client()->recommend($this->payload());

        Http::assertSent(fn (ClientRequest $request): bool => ! $request->hasHeader('X-Signature')
            && ! $request->hasHeader('X-Timestamp'));
    }

    public function test_every_request_carries_a_request_id(): void
    {
        $this->fakeOk();

        $this->client()->recommend($this->payload());

        Http::assertSent(function (ClientRequest $request): bool {
            $id = $request->header('X-Request-Id')[0] ?? '';
            $this->assertNotSame('', $id);

            return true;
        });
    }

    public function test_incoming_request_id_is_propagated_to_the_engine(): void
    {
        $this->fakeOk();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withHeader('X-Request-Id', 'trace-abc-123')
            ->postJson('/api/v1/ai/recommendations', ['task_description' => 'Ship the invoice export'])
            ->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => ($request->header('X-Request-Id')[0] ?? null) === 'trace-abc-123');
    }

    // =====================================================================
    // 2. Retry — yalnızca geçici hatalarda
    // =====================================================================

    public function test_server_errors_are_retried_and_can_still_succeed(): void
    {
        Http::fakeSequence('*/api/recommend-user')
            ->push(['detail' => 'boom'], 500)
            ->push(['detail' => 'boom'], 503)
            ->push(['recommendations' => [['user_id' => 1]]], 200);

        $result = $this->client()->recommend($this->payload());

        $this->assertSame([['user_id' => 1]], $result['recommendations']);
        Http::assertSentCount(3);

        // Üstel geri çekilme: iki başarısız denemeden sonra iki bekleme.
        Sleep::assertSleptTimes(2);
    }

    public function test_client_errors_are_not_retried(): void
    {
        // 401 = imza reddi. Aynı gövdeyi tekrar göndermek aynı 401'i üretir.
        Http::fake(['*/api/recommend-user' => Http::response(['detail' => 'invalid signature'], 401)]);

        try {
            $this->client()->recommend($this->payload());
            $this->fail('4xx yanıtında istisna bekleniyordu.');
        } catch (AiEngineBadResponseException $e) {
            $this->assertSame(401, $e->statusCode());
        }

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_client_errors_do_not_trip_the_circuit_breaker(): void
    {
        config(['services.ai_engine.circuit_breaker.threshold' => 1]);
        Http::fake(['*/api/recommend-user' => Http::response(['detail' => 'bad request'], 422)]);

        try {
            $this->client()->recommend($this->payload());
        } catch (AiEngineBadResponseException) {
            // beklenen
        }

        $this->assertFalse((new CircuitBreaker)->isOpen());
    }

    public function test_connection_failures_are_retried_until_attempts_are_exhausted(): void
    {
        Http::fake(['*/api/recommend-user' => Http::failedConnection('Connection refused')]);

        $this->expectException(AiEngineUnavailableException::class);

        try {
            $this->client()->recommend($this->payload());
        } finally {
            Http::assertSentCount(3);
            Sleep::assertSleptTimes(2);
        }
    }

    // =====================================================================
    // 3. Devre kesici
    // =====================================================================

    public function test_circuit_breaker_opens_after_the_threshold_and_then_fails_fast(): void
    {
        config([
            'services.ai_engine.retry.times' => 1,
            'services.ai_engine.circuit_breaker.threshold' => 2,
        ]);

        Http::fake(['*/api/recommend-user' => Http::response(['detail' => 'down'], 500)]);

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->client()->recommend($this->payload());
            } catch (AiEngineBadResponseException) {
                // beklenen
            }
        }

        Http::assertSentCount(2);
        $this->assertTrue((new CircuitBreaker)->isOpen());

        // Devre açık: üçüncü çağrı HİÇ HTTP isteği kurmadan hızlı başarısız olur.
        try {
            $this->client()->recommend($this->payload());
            $this->fail('Devre açıkken istisna bekleniyordu.');
        } catch (AiEngineUnavailableException) {
            // beklenen
        }

        Http::assertSentCount(2);
    }

    public function test_circuit_breaker_allows_a_probe_after_the_cooldown_and_closes_on_success(): void
    {
        config([
            'services.ai_engine.retry.times' => 1,
            'services.ai_engine.circuit_breaker.threshold' => 1,
            'services.ai_engine.circuit_breaker.cooldown' => 30,
        ]);

        // Önce motor çöker, sonra ayağa kalkar.
        Http::fakeSequence('*/api/recommend-user')
            ->push(['detail' => 'down'], 500)
            ->push(['recommendations' => []], 200);

        try {
            $this->client()->recommend($this->payload());
        } catch (AiEngineBadResponseException) {
            // beklenen
        }

        $this->assertTrue((new CircuitBreaker)->isOpen());

        // Soğuma süresi dolar → yarı-açık: tek bir deneme geçirilir.
        $this->travel(31)->seconds();
        $this->assertFalse((new CircuitBreaker)->isOpen());

        $this->client()->recommend($this->payload());

        // Başarılı deneme devreyi tamamen kapatır (sayaç sıfırlanır).
        $this->assertFalse((new CircuitBreaker)->isOpen());
        $this->assertSame(0, (new CircuitBreaker)->state()['failures']);
    }

    public function test_failed_half_open_probe_reopens_the_circuit_immediately(): void
    {
        config([
            'services.ai_engine.retry.times' => 1,
            'services.ai_engine.circuit_breaker.threshold' => 5,
            'services.ai_engine.circuit_breaker.cooldown' => 30,
        ]);

        Http::fake(['*/api/recommend-user' => Http::response(['detail' => 'down'], 500)]);

        for ($i = 0; $i < 5; $i++) {
            try {
                $this->client()->recommend($this->payload());
            } catch (AiEngineBadResponseException) {
                // beklenen
            }
        }

        $this->assertTrue((new CircuitBreaker)->isOpen());

        $this->travel(31)->seconds();

        // Yarı-açık deneme başarısız olur: eşiği yeniden beklemeden AÇILIR.
        try {
            $this->client()->recommend($this->payload());
        } catch (AiEngineBadResponseException) {
            // beklenen
        }

        $this->assertTrue((new CircuitBreaker)->isOpen());
    }

    // =====================================================================
    // 4. Zarif bozulma (graceful degradation) ve sızıntı yok
    // =====================================================================

    public function test_controller_does_not_crash_when_the_engine_is_unreachable(): void
    {
        Http::fake([
            '*/api/recommend-user' => Http::failedConnection('Connection refused to ai-engine:5000 (secret=hunter2)'),
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Refactor the payment gateway',
        ]);

        // Uygulama ayakta: 500 ile "öneri kullanılamıyor" durumu döner.
        $response->assertStatus(500);
        $response->assertJson(['detail' => 'AI Server Down.']);

        // Alt sistem mesajı istemciye SIZMAZ.
        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringNotContainsString('Connection refused', $body);
        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertStringNotContainsString('ConnectionException', $body);
    }

    public function test_engine_rejection_does_not_leak_its_message_to_the_client(): void
    {
        Http::fake(['*/api/recommend-user' => Http::response(['detail' => 'invalid signature for secret hunter2'], 401)]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Refactor the payment gateway',
        ]);

        $response->assertStatus(502);
        $response->assertJson(['detail' => 'FastAPI server is not responding.']);

        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertStringNotContainsString('invalid signature', $body);
    }

    public function test_open_circuit_degrades_gracefully_at_the_http_layer(): void
    {
        config([
            'services.ai_engine.retry.times' => 1,
            'services.ai_engine.circuit_breaker.threshold' => 1,
        ]);

        Http::fake(['*/api/recommend-user' => Http::response(['detail' => 'down'], 500)]);

        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Refactor the payment gateway',
        ])->assertStatus(502);

        Http::assertSentCount(1);

        // Devre artık açık: ikinci istek motora hiç gitmeden bozulur.
        $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Refactor the payment gateway',
        ])->assertStatus(500)->assertJson(['detail' => 'AI Server Down.']);

        Http::assertSentCount(1);
    }

    // =====================================================================
    // 5. Zengin veri sözleşmesi
    // =====================================================================

    public function test_request_body_matches_the_rich_phase_3a_contract(): void
    {
        $this->fakeOk();

        $user = User::factory()->create(['name' => 'Ada']);

        $skillId = DB::table('skills')->insertGetId([
            'name' => 'react',
            'category' => 'hard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skillId,
            'proficiency_level' => 3,
            'tasks_completed' => 2,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $badgeId = DB::table('badges')->insertGetId([
            'name' => 'React',
            'category' => 'frontend',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('badge_user')->insert([
            'user_id' => $user->id,
            'badge_id' => $badgeId,
            'last_earned_at' => now()->subDay(),
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $card = $this->makeCard(complexityLevel: 4);
        DB::table('card_skill')->insert([
            'card_id' => $card->id,
            'skill_id' => $skillId,
            'min_required_level' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Build the billing screen',
            'card_id' => $card->id,
            'max_candidates' => 3,
        ])->assertOk();

        Http::assertSent(function (ClientRequest $request) use ($user, $skillId): bool {
            /** @var array<string, mixed> $body */
            $body = json_decode($request->body(), true);

            // --- task ---
            $this->assertSame('Build the billing screen', $body['task']['description']);
            $this->assertSame(4, $body['task']['complexity_level']);          // cards.complexity_level
            $this->assertCount(1, $body['task']['required_skills']);
            $this->assertSame(
                ['skill_id' => $skillId, 'name' => 'react', 'min_required_level' => 2], // card_skill.min_required_level
                $body['task']['required_skills'][0]
            );

            // --- users ---
            $this->assertArrayHasKey('users', $body);
            $sent = collect($body['users'])->firstWhere('id', $user->id);
            $this->assertNotNull($sent);
            $this->assertSame('Ada', $sent['name']);

            $this->assertSame(
                [
                    'id' => $skillId,
                    'name' => 'react',
                    'proficiency_level' => 3,   // user_skill.proficiency_level
                    'expires_at' => null,       // user_skill.expires_at
                    'tasks_completed' => 2,     // user_skill.tasks_completed
                ],
                $sent['skills'][0]
            );

            $this->assertSame(
                ['name' => 'React', 'expires_at' => null], // badge_user.expires_at
                $sent['badges'][0]
            );

            // --- kök ---
            $this->assertSame(3, $body['max_candidates']);

            // Eski düz sözleşme ARTIK GÖNDERİLMİYOR.
            $this->assertArrayNotHasKey('task_description', $body);

            return true;
        });
    }

    public function test_contract_shape_is_stable_without_a_card_context(): void
    {
        $this->fakeOk();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Build the billing screen',
        ])->assertOk();

        Http::assertSent(function (ClientRequest $request): bool {
            /** @var array<string, mixed> $body */
            $body = json_decode($request->body(), true);

            $this->assertSame(
                ['description', 'complexity_level', 'required_skills'],
                array_keys($body['task'])
            );
            $this->assertNull($body['task']['complexity_level']);
            $this->assertSame([], $body['task']['required_skills']);
            $this->assertNull($body['max_candidates']);

            return true;
        });
    }

    public function test_expiring_skill_and_badge_timestamps_are_sent_verbatim(): void
    {
        $this->fakeOk();

        $user = User::factory()->create();
        $expiry = now()->addDays(10)->startOfSecond();

        $skillId = DB::table('skills')->insertGetId([
            'name' => 'kubernetes',
            'category' => 'hard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('user_skill')->insert([
            'user_id' => $user->id,
            'skill_id' => $skillId,
            'proficiency_level' => 7,
            'tasks_completed' => 0,
            'expires_at' => $expiry,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Migrate the cluster',
        ])->assertOk();

        Http::assertSent(function (ClientRequest $request) use ($user, $expiry): bool {
            /** @var array<string, mixed> $body */
            $body = json_decode($request->body(), true);
            $sent = collect($body['users'])->firstWhere('id', $user->id);

            $this->assertNotNull($sent['skills'][0]['expires_at']);
            $this->assertSame(
                $expiry->toIso8601String(),
                $sent['skills'][0]['expires_at']
            );

            return true;
        });
    }

    // =====================================================================
    // 6. N+1 koruması
    // =====================================================================

    public function test_recommendation_query_count_does_not_grow_with_user_count(): void
    {
        $this->fakeOk();

        $caller = User::factory()->create();
        $skillId = DB::table('skills')->insertGetId([
            'name' => 'go',
            'category' => 'hard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $badgeId = DB::table('badges')->insertGetId([
            'name' => 'Go',
            'category' => 'backend',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $seedUsers = function (int $count) use ($skillId, $badgeId): void {
            for ($i = 0; $i < $count; $i++) {
                $u = User::factory()->create();
                DB::table('user_skill')->insert([
                    'user_id' => $u->id,
                    'skill_id' => $skillId,
                    'proficiency_level' => 4,
                    'tasks_completed' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('badge_user')->insert([
                    'user_id' => $u->id,
                    'badge_id' => $badgeId,
                    'last_earned_at' => now(),
                    'expires_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        };

        $measure = function () use ($caller): int {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $this->actingAs($caller)->postJson('/api/v1/ai/recommendations', [
                'task_description' => 'Write the ingestion worker',
            ])->assertOk();

            $count = count(DB::getQueryLog());
            DB::flushQueryLog();

            return $count;
        };

        $seedUsers(3);
        $withThree = $measure();

        $seedUsers(6);
        $withNine = $measure();

        $this->assertSame(
            $withThree,
            $withNine,
            "Öneri gövdesi kurulurken sorgu sayısı kullanıcı sayısıyla büyümemeli (N+1). 3 kullanıcı: {$withThree}, 9 kullanıcı: {$withNine}."
        );

        // Üst sınır: kullanıcılar (1) + user_skill/skills (1) + badge_user/badges (1)
        // + oturum/kimlik sorguları. İkinci bir "önerilen kullanıcıları yeniden
        // çek" sorgusu ARTIK YOK; dönen zenginleştirme aynı koleksiyondan yapılıyor.
        $this->assertLessThanOrEqual(7, $withNine, "Beklenenden fazla sorgu: {$withNine}.");
    }

    // =====================================================================
    // 7. Roster önbelleği ve ön filtre (Faz 3D)
    // =====================================================================

    /**
     * Global anahtar şemasının DAYANDIĞI VARSAYIM, test hâline getirilmiş.
     *
     * RosterCache anahtarı kullanıcı kimliği TAŞIMIYOR ve bu yalnızca aday
     * havuzu isteği atana göre değişmediği sürece doğru. Havuz bir gün
     * workspace'e, role ya da görünürlüğe göre daraltılırsa bu test kırmızıya
     * döner — ve o an yapılacak şey testi gevşetmek değil, anahtara kapsamı
     * eklemektir, yoksa ilk çağıranın gördüğü liste herkese servis edilir.
     */
    public function test_the_roster_is_identical_regardless_of_who_asks(): void
    {
        $this->seedCandidates(3);

        $alice = User::factory()->create(['role' => 'user']);
        $bob = User::factory()->create(['role' => 'admin']);

        $bodies = [];
        foreach ([$alice, $bob] as $caller) {
            $this->flushRoster();
            $this->fakeOk();

            $this->actingAs($caller)->postJson('/api/v1/ai/recommendations', [
                'task_description' => 'Write the ingestion worker',
            ])->assertOk();

            Http::assertSent(function (ClientRequest $request) use (&$bodies): bool {
                $decoded = json_decode($request->body(), true);
                $bodies[] = $decoded['users'];

                return true;
            });
        }

        $this->assertSame(
            $bodies[0],
            $bodies[1],
            'Aday listesi isteği atana göre DEĞİŞMEMELİ; değişiyorsa RosterCache anahtarı kullanıcı bazlı olmak zorunda.'
        );
    }

    public function test_a_second_recommendation_serves_the_roster_from_cache(): void
    {
        $this->fakeOk();
        $this->seedCandidates(5);
        $caller = User::factory()->create();

        $this->flushRoster();

        $cold = $this->measureQueries($caller);
        $warm = $this->measureQueries($caller);

        // Düşen üç sorgu: users + user_skill/skills + badge_user/badges.
        $this->assertSame(
            3,
            $cold - $warm,
            "Önbellek tam olarak üç sorgu düşürmeli (users, user_skill/skills, badge_user/badges). Soğuk: {$cold}, sıcak: {$warm}."
        );
    }

    public function test_granting_a_skill_invalidates_the_roster(): void
    {
        $this->fakeOk();
        [$skillId] = $this->seedCandidates(3);
        $caller = User::factory()->create();

        $this->flushRoster();
        $cold = $this->measureQueries($caller);
        $warm = $this->measureQueries($caller);
        $this->assertLessThan($cold, $warm, 'Önbellek hiç ısınmamış; testin geri kalanı anlamsız.');

        // Pivot yazması: HİÇBİR Eloquent model olayı üretmez, yalnızca
        // RosterCache'teki DB::listen katmanı görebilir.
        $newcomer = User::factory()->create();
        DB::table('user_skill')->insert([
            'user_id' => $newcomer->id,
            'skill_id' => $skillId,
            'proficiency_level' => 3,
            'tasks_completed' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $afterGrant = $this->measureQueries($caller);

        $this->assertGreaterThan(
            $warm,
            $afterGrant,
            'Yetenek atandıktan sonraki istek SOĞUK olmalı; pivot yazması önbelleği düşürmemiş.'
        );
    }

    public function test_renaming_a_skill_invalidates_the_roster(): void
    {
        $this->fakeOk();
        [$skillId] = $this->seedCandidates(3);
        $caller = User::factory()->create();

        $this->flushRoster();
        $cold = $this->measureQueries($caller);
        $warm = $this->measureQueries($caller);
        $this->assertLessThan($cold, $warm, 'Önbellek hiç ısınmamış; testin geri kalanı anlamsız.');

        // Model yazması: observer katmanının kapsadığı yol. Yetenek adı
        // gövdeye birebir gittiği için bu gerçekten bayatlatır.
        Skill::query()->findOrFail($skillId)->update(['name' => 'golang']);

        $afterRename = $this->measureQueries($caller);

        $this->assertGreaterThan(
            $warm,
            $afterRename,
            'Yetenek adı değiştikten sonraki istek SOĞUK olmalı; observer önbelleği düşürmemiş.'
        );
    }

    public function test_below_the_threshold_every_candidate_is_sent(): void
    {
        $this->fakeOk();
        $this->seedCandidates(3);

        // Gerekli yeteneği KİMSE tutmuyor; eşiğin altında olduğumuz için
        // yine de herkes gitmeli — ön filtre bu ölçekte hiç devreye girmez.
        $card = $this->makeCard();
        $cobolId = DB::table('skills')->insertGetId([
            'name' => 'cobol', 'category' => 'hard', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('card_skill')->insert([
            'card_id' => $card->id, 'skill_id' => $cobolId,
            'min_required_level' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $caller = User::factory()->create();
        $this->flushRoster();

        $this->actingAs($caller)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Maintain the mainframe',
            'card_id' => $card->id,
        ])->assertOk();

        Http::assertSent(function (ClientRequest $request): bool {
            $sent = json_decode($request->body(), true)['users'];
            $this->assertGreaterThan(3, count($sent), 'Eşiğin altında hiçbir aday elenmemeli.');

            return true;
        });
    }

    public function test_above_the_threshold_only_candidates_holding_a_required_skill_are_sent(): void
    {
        $this->fakeOk();

        $wanted = DB::table('skills')->insertGetId([
            'name' => 'rust', 'category' => 'hard', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unwanted = DB::table('skills')->insertGetId([
            'name' => 'cobol', 'category' => 'hard', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Eşiğin (150) ÜSTÜNE çıkacak kadar aday; yalnızca 5'i aranan
        // yeteneği tutuyor.
        $rows = [];
        foreach ($this->bulkUsers(160) as $index => $userId) {
            $rows[] = [
                'user_id' => $userId,
                'skill_id' => $index < 5 ? $wanted : $unwanted,
                'proficiency_level' => 4,
                'tasks_completed' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('user_skill')->insert($rows);

        $card = $this->makeCard();
        DB::table('card_skill')->insert([
            'card_id' => $card->id, 'skill_id' => $wanted,
            'min_required_level' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $caller = User::factory()->create();
        $this->flushRoster();

        $this->actingAs($caller)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Port the parser to Rust',
            'card_id' => $card->id,
            'max_candidates' => 5,
        ])->assertOk();

        Http::assertSent(function (ClientRequest $request): bool {
            $sent = json_decode($request->body(), true)['users'];

            $this->assertCount(5, $sent, 'Yalnızca aranan yeteneği tutan adaylar gönderilmeliydi.');
            foreach ($sent as $entry) {
                $names = array_column($entry['skills'], 'name');
                $this->assertContains('rust', $names);
            }

            return true;
        });
    }

    public function test_the_prefilter_falls_back_to_the_full_pool_when_nobody_matches(): void
    {
        $this->fakeOk();

        $unwanted = DB::table('skills')->insertGetId([
            'name' => 'cobol', 'category' => 'hard', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $wanted = DB::table('skills')->insertGetId([
            'name' => 'rust', 'category' => 'hard', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Eşiğin üstünde aday var ama HİÇBİRİ aranan yeteneği tutmuyor.
        $rows = [];
        foreach ($this->bulkUsers(160) as $userId) {
            $rows[] = [
                'user_id' => $userId, 'skill_id' => $unwanted,
                'proficiency_level' => 4, 'tasks_completed' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('user_skill')->insert($rows);

        $card = $this->makeCard();
        DB::table('card_skill')->insert([
            'card_id' => $card->id, 'skill_id' => $wanted,
            'min_required_level' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $caller = User::factory()->create();
        $this->flushRoster();

        $this->actingAs($caller)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Port the parser to Rust',
            'card_id' => $card->id,
        ])->assertOk();

        Http::assertSent(function (ClientRequest $request): bool {
            $sent = json_decode($request->body(), true)['users'];

            // "Kimse tam uymuyor ama en yakınları bunlar" cevabı, boş
            // listeden iyidir: ön filtre bir optimizasyon, iş kuralı değil.
            $this->assertGreaterThan(150, count($sent), 'Hiç eşleşme yoksa tam havuza dönülmeliydi.');

            return true;
        });
    }

    // ---------------------------------------------------------------------
    // Roster testlerinin yardımcıları
    // ---------------------------------------------------------------------

    private function flushRoster(): void
    {
        app(RosterCache::class)->flush();
    }

    /**
     * Tek sorguda N kullanıcı. Factory döngüsü 160 kullanıcıda testi
     * saniyelerce yavaşlatırdı ve burada ölçülen şey kullanıcı oluşturma
     * değil, gövdenin nasıl daraltıldığı.
     *
     * @return list<int>
     */
    private function bulkUsers(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'name' => 'Bulk '.$i,
                'email' => 'bulk-'.$i.'-'.uniqid().'@example.test',
                'password' => bcrypt('secret'),
                'role' => 'user',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('users')->insert($rows);

        /** @var list<int> $ids */
        $ids = DB::table('users')->where('name', 'like', 'Bulk %')->pluck('id')->all();

        return $ids;
    }

    /**
     * @return array{0:int,1:int} [skillId, badgeId]
     */
    private function seedCandidates(int $count): array
    {
        $skillId = DB::table('skills')->insertGetId([
            'name' => 'go', 'category' => 'hard', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $badgeId = DB::table('badges')->insertGetId([
            'name' => 'Go', 'category' => 'backend', 'created_at' => now(), 'updated_at' => now(),
        ]);

        for ($i = 0; $i < $count; $i++) {
            $u = User::factory()->create();
            DB::table('user_skill')->insert([
                'user_id' => $u->id, 'skill_id' => $skillId,
                'proficiency_level' => 4, 'tasks_completed' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('badge_user')->insert([
                'user_id' => $u->id, 'badge_id' => $badgeId,
                'last_earned_at' => now(), 'expires_at' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [$skillId, $badgeId];
    }

    private function measureQueries(User $caller): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($caller)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Write the ingestion worker',
        ])->assertOk();

        $count = count(DB::getQueryLog());
        DB::flushQueryLog();

        return $count;
    }

    /**
     * Card modelinin factory'si yok; diğer feature testleriyle aynı desen.
     */
    private function makeCard(int $complexityLevel = 3): Card
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'AI Workspace',
            'slug' => 'ai-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'AI Board',
            'color' => '#ffffff',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $listId = DB::table('lists')->insertGetId([
            'board_id' => $boardId,
            'title' => 'Backlog',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Card::create([
            'list_id' => $listId,
            'title' => 'Billing screen',
            'description' => '',
            'position' => 0,
            'complexity_level' => $complexityLevel,
            'estimated_hours' => 8,
            'is_completed' => false,
        ]);
    }
}
