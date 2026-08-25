<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Sürümlenmiş JSON API'nin sözleşme testleri.
 *
 * Bu uygulama bir SPA değil, bir Inertia uygulaması. Bu yüzden buradaki en
 * kritik test, "Inertia isteklerinin hata formatı DEĞİŞMEDİ" regresyonudur:
 * RFC 7807 yalnızca /api/v1/* altındaki gerçek JSON uçlarına uygulanır.
 */
class ApiContractTest extends TestCase
{
    use RefreshDatabase;

    private function fakeAiEngine(int $status = 200): void
    {
        Http::fake([
            '*/api/recommend-user' => Http::response([
                'recommendations' => [
                    ['user_id' => 1, 'score' => 0.91],
                ],
            ], $status),
        ]);
    }

    // =====================================================================
    // 1. Sürümlenmiş rotalar auth ile 200 dönüyor + Resource zarfı tutarlı
    // =====================================================================

    public function test_versioned_dashboard_endpoint_returns_ok_for_authenticated_user(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                'skill_match_rate',
                'avg_complexity',
                'bottleneck_alerts',
                'global_synergy',
                'skill_balance',
                'efficiency_data',
                'tasks',
                'active_sprints',
                'search_workspaces',
                'search_tasks',
                'search_users',
                'search_sprints',
            ],
        ]);

        // Zarf tutarlılığı: gövdenin kökünde SADECE "data" var, yük hep
        // onun altında. (Eski düz şekil sürümlenmiş uçta yaşamıyor.)
        $this->assertSame(['data'], array_keys($response->json()));
    }

    public function test_versioned_ai_recommendations_endpoint_returns_ok_with_same_envelope(): void
    {
        $user = User::factory()->create();
        $this->fakeAiEngine();

        $response = $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Build a responsive React dashboard',
        ]);

        $response->assertOk();
        $response->assertJsonStructure(['data' => ['recommendations']]);
        $this->assertSame(['data'], array_keys($response->json()));
    }

    public function test_versioned_ai_endpoint_uses_the_configured_ai_engine_url(): void
    {
        // Faz 0.5 regresyonu: motorun adresi config('services.ai_engine.url')
        // üzerinden okunmalı, koda gömülü olmamalı.
        config(['services.ai_engine.url' => 'http://ai-engine.test:9999']);

        $user = User::factory()->create();
        $this->fakeAiEngine();

        $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Build a responsive React dashboard',
        ])->assertOk();

        Http::assertSent(function ($request) {
            return $request->url() === 'http://ai-engine.test:9999/api/recommend-user';
        });
    }

    // =====================================================================
    // 2. Gerçek API isteklerinde hata formatı RFC 7807
    // =====================================================================

    public function test_api_validation_error_is_rfc7807_problem_json(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'x',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'application/problem+json',
            (string) $response->headers->get('Content-Type')
        );

        $body = $response->json();
        $this->assertArrayHasKey('type', $body);
        $this->assertArrayHasKey('title', $body);
        $this->assertArrayHasKey('status', $body);
        $this->assertArrayHasKey('detail', $body);
        $this->assertSame(422, $body['status']);
        $this->assertSame('Unprocessable Content', $body['title']);
        $this->assertSame('/api/v1/ai/recommendations', $body['instance']);
        $this->assertArrayHasKey('task_description', $body['errors']);
    }

    public function test_api_unauthenticated_request_is_rfc7807_problem_json(): void
    {
        $response = $this->getJson('/api/v1/dashboard');

        $response->assertStatus(401);
        $this->assertStringContainsString(
            'application/problem+json',
            (string) $response->headers->get('Content-Type')
        );
        $response->assertJson([
            'title' => 'Unauthorized',
            'status' => 401,
            'detail' => 'Unauthenticated.',
        ]);
    }

    public function test_api_upstream_failure_is_rfc7807_problem_json_without_leaking_internals(): void
    {
        $user = User::factory()->create();
        $this->fakeAiEngine(503);

        $response = $this->actingAs($user)->postJson('/api/v1/ai/recommendations', [
            'task_description' => 'Build a responsive React dashboard',
        ]);

        $response->assertStatus(502);
        $this->assertStringContainsString(
            'application/problem+json',
            (string) $response->headers->get('Content-Type')
        );
        $response->assertJson([
            'title' => 'Bad Gateway',
            'status' => 502,
            'detail' => 'FastAPI server is not responding.',
        ]);
    }

    // =====================================================================
    // 3. KRİTİK REGRESYON — Inertia isteklerinin hata formatı DEĞİŞMEDİ
    // =====================================================================

    public function test_inertia_validation_error_still_uses_the_inertia_protocol(): void
    {
        // Inertia doğrulama hatasını 302 + session errors olarak bekler.
        // Bu yanıt problem+json'a çevrilirse arayüzün hata gösterimi kırılır
        // (Playwright'ın "geçersiz giriş -> validation hatası" testi).
        $response = $this->withHeaders(['X-Inertia' => 'true'])->post('/login', [
            'email' => 'nobody@example.test',
            'password' => 'definitely-wrong-password',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors('email');
        $this->assertStringNotContainsString(
            'problem+json',
            (string) $response->headers->get('Content-Type')
        );
    }

    public function test_inertia_unauthenticated_page_visit_still_redirects_to_login(): void
    {
        $response = $this->withHeaders(['X-Inertia' => 'true'])->get('/dashboard');

        $response->assertRedirect('/login');
        $this->assertStringNotContainsString(
            'problem+json',
            (string) $response->headers->get('Content-Type')
        );
    }

    public function test_plain_web_404_is_not_converted_to_problem_json(): void
    {
        $response = $this->get('/definitely-not-a-route');

        $response->assertNotFound();
        $this->assertStringNotContainsString(
            'problem+json',
            (string) $response->headers->get('Content-Type')
        );
    }

    // =====================================================================
    // 4. Geriye dönük uyumluluk: sürümsüz uçlar eski şekliyle yaşıyor
    // =====================================================================

    public function test_deprecated_dashboard_alias_keeps_its_flat_body(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/dashboard-stats');

        $response->assertOk();
        $response->assertHeader('Deprecation', 'true');
        // Eski istemciler yükü kökten okuyor; zarf EKLENMEMELİ.
        $this->assertArrayNotHasKey('data', $response->json());
        $this->assertArrayHasKey('skill_match_rate', $response->json());
    }

    public function test_deprecated_ai_alias_keeps_its_legacy_error_shape(): void
    {
        $user = User::factory()->create();
        $this->fakeAiEngine(503);

        $response = $this->actingAs($user)->postJson('/api/ai/recommendations', [
            'task_description' => 'Build a responsive React dashboard',
        ]);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'FastAPI server is not responding.']);
        $this->assertStringNotContainsString(
            'problem+json',
            (string) $response->headers->get('Content-Type')
        );
    }
}
