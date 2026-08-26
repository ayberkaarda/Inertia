<?php

namespace Tests\Feature;

use App\Logging\RequestId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Faz 6 — /up (liveness) ve /health (readiness).
 *
 * Sağlık ucunun sözleşmesi üç iddiada:
 *   1. kritik bir bağımlılık düştüğünde 503, düşmediğinde 200,
 *   2. yavaş/ölü bir bağımlılık DİĞER kontrollerin raporlanmasını engellemiyor,
 *   3. gövde iç yapıyı sızdırmıyor — teşhis loga gidiyor, tele değil.
 */
class HealthCheckTest extends TestCase
{
    use RefreshDatabase;

    private const BROKEN_DB_PATH = '/var/lib/definitely-not-a-database.sqlite';

    /**
     * Laravel'in kendi ucu DOKUNULMADI. Framework onu kendisi kullanıyor;
     * basit ve bağımlılıksız kalması gerekiyor — bir liveness probe'unun
     * veritabanına bağlanması, yeniden başlatma döngüsünün tarifidir.
     */
    public function test_the_builtin_liveness_endpoint_still_answers(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_everything_healthy_returns_200_and_reports_every_component(): void
    {
        $this->fakeEngine();

        $response = $this->getJson('/health')->assertOk();

        $response->assertJsonPath('status', 'ok');

        foreach (['database', 'cache', 'queue', 'ai_engine'] as $component) {
            $response->assertJsonPath("checks.{$component}.status", 'ok');
        }
    }

    public function test_the_response_is_never_cached(): void
    {
        $this->fakeEngine();

        // Zaman damgası taşıyan önbelleklenmiş bir sağlık yanıtı yalandır.
        $cacheControl = (string) $this->getJson('/health')->assertOk()
            ->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
    }

    // =====================================================================
    // Kritiklik
    // =====================================================================

    /**
     * AI motoru düştü: uygulama ÇALIŞMAYA DEVAM EDİYOR, dolayısıyla 200.
     *
     * 503 dönmek, bozulan bir ÖZELLİK yüzünden yük dengeleyicinin sapasağlam
     * web örneklerini rotasyondan çıkarmasına izin verirdi — özellik
     * kesintisini site kesintisine çeviren tam olarak budur.
     */
    public function test_the_ai_engine_being_down_is_degraded_not_a_503(): void
    {
        Http::fake(['*/healthz' => Http::response(['detail' => 'boom'], 500)]);

        $this->getJson('/health')
            ->assertOk()
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.ai_engine.status', 'down')
            ->assertJsonPath('checks.ai_engine.critical', false);
    }

    /**
     * Motor ayakta ama imzalama sırrı yok: her imzalı çağrı 401 dönüyor, yani
     * özellik tamamen kapalı. Yeşil raporlamak bunu gizlerdi.
     */
    public function test_an_engine_without_a_signing_secret_is_reported_as_down(): void
    {
        Http::fake(['*/healthz' => Http::response([
            'status' => 'ok',
            'signing_secret_configured' => false,
        ], 200)]);

        $this->getJson('/health')
            ->assertOk()
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.ai_engine.status', 'down');
    }

    public function test_a_critical_dependency_being_down_returns_503(): void
    {
        $this->fakeEngine();
        $this->breakTheDatabase();

        $this->getJson('/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'down')
            ->assertJsonPath('checks.database.status', 'down')
            ->assertJsonPath('checks.database.critical', true);
    }

    /**
     * Bir bağımlılığın düşmesi diğerlerinin raporlanmasını ENGELLEMİYOR — çok
     * kontrollü bir ucun bütün varlık sebebi bu.
     */
    public function test_one_failing_check_does_not_suppress_the_others(): void
    {
        $this->breakTheDatabase();
        Http::fake(['*/healthz' => Http::response([], 503)]);

        $response = $this->getJson('/health')->assertStatus(503);

        $response->assertJsonPath('checks.database.status', 'down');
        $response->assertJsonPath('checks.ai_engine.status', 'down');
        // Sağlam olanlar hâlâ ölçülmüş ve raporlanmış durumda.
        $response->assertJsonPath('checks.cache.status', 'ok');
        $response->assertJsonPath('checks.queue.status', 'ok');
        $this->assertGreaterThanOrEqual(0, $response->json('checks.cache.duration_ms'));
    }

    // =====================================================================
    // Sızıntı yüzeyi
    // =====================================================================

    /**
     * Uç kimlik doğrulaması İSTEMİYOR (bir orchestrator probe'unun oturumu
     * yoktur), bu yüzden sızıntı kapının arkasında değil KAYNAĞINDA
     * kapatılıyor: gövdede sürüm, sunucu adı, sürücü adı veya istisna metni
     * yok. Teşhis, aynı korelasyon kimliğiyle loga yazılıyor.
     */
    public function test_the_body_carries_no_diagnostics(): void
    {
        $this->fakeEngine();
        $this->breakTheDatabase();

        $response = $this->getJson('/health')->assertStatus(503);

        /** @var array<string, mixed> $body */
        $body = $response->json();

        $this->assertSame(['status', 'request_id', 'checks'], array_keys($body));

        $raw = (string) json_encode($body);

        foreach (['Exception', 'PDO', 'sqlite', 'mysql', 'password', self::BROKEN_DB_PATH] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $raw);
        }

        // Kontrol başına yalnızca şu üç alan.
        $this->assertSame(
            ['status', 'critical', 'duration_ms'],
            array_keys($response->json('checks.database'))
        );
    }

    public function test_the_health_response_is_correlatable(): void
    {
        $this->fakeEngine();

        $this->withHeader(RequestId::HEADER, 'trace-health-1')
            ->getJson('/health')
            ->assertOk()
            // Gövdenin bilerek atladığı teşhisi taşıyan log satırlarına
            // buradan atlanıyor.
            ->assertJsonPath('request_id', 'trace-health-1')
            ->assertHeader(RequestId::HEADER, 'trace-health-1');
    }

    // =====================================================================
    // Motor sözleşmesi
    // =====================================================================

    /**
     * /healthz ai-engine'in UNSIGNED_PATHS listesinde. İmzalı bir probe iki
     * ayrı arızada da 401 döner ve "süreç ayakta ama yanlış yapılandırılmış"
     * ile "süreç ölü" ayrımını asla yapamaz — ucun var oluş sebebi tam olarak
     * o ayrım.
     */
    public function test_the_engine_probe_is_unsigned_and_carries_the_correlation_id(): void
    {
        $this->fakeEngine();
        config(['services.ai_engine.secret' => 'a-secret-that-must-not-be-used']);

        $this->withHeader(RequestId::HEADER, 'trace-health-2')->getJson('/health')->assertOk();

        Http::assertSent(function (ClientRequest $request): bool {
            $this->assertStringEndsWith('/healthz', $request->url());
            $this->assertFalse($request->hasHeader('X-Signature'));
            $this->assertFalse($request->hasHeader('X-Timestamp'));
            $this->assertSame('trace-health-2', $request->header(RequestId::HEADER)[0] ?? null);

            return true;
        });
    }

    /**
     * Varsayılan bağlantının YAPILANDIRMASINI bozar, `database.default`
     * anahtarını DEĞİL: sağlık probu yapılandırmayı okuyup kendi kısa ömürlü
     * bağlantısını açtığı için bu yeterli, ve testin kendi açık transaction'ı
     * (RefreshDatabase) hâlâ sağlam bağlantının üstünde durduğu için teardown
     * kırılmıyor.
     */
    private function breakTheDatabase(): void
    {
        config(['database.connections.'.config('database.default').'.database' => self::BROKEN_DB_PATH]);
    }

    private function fakeEngine(): void
    {
        Http::fake(['*/healthz' => Http::response([
            'status' => 'ok',
            'engine' => 'test',
            'signing_secret_configured' => true,
        ], 200)]);
    }
}
