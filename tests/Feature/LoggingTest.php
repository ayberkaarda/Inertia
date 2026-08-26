<?php

namespace Tests\Feature;

use App\Logging\JsonFormatter;
use App\Logging\RequestId;
use App\Logging\RequestIdProcessor;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Mockery;
use Monolog\DateTimeImmutable as MonologDateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

/**
 * Faz 6 — yapılandırılmış loglama ve uçtan uca korelasyon kimliği.
 *
 * Bu testler üç ayrı iddiayı bağlıyor:
 *   1. HTTP sınırında kimlik benimseniyor / üretiliyor / yankılanıyor,
 *   2. yazılan her log satırında görünüyor (JSON'da üst seviye alan olarak),
 *   3. kuyruğa geçiyor — yani iş, kendisini doğuran isteğin izini sürdürüyor.
 */
class LoggingTest extends TestCase
{
    use RefreshDatabase;

    // =====================================================================
    // 1. HTTP sınırı
    // =====================================================================

    public function test_incoming_request_id_is_adopted_and_echoed(): void
    {
        $this->withHeader(RequestId::HEADER, 'trace-abc-123')
            ->get('/')
            ->assertOk()
            ->assertHeader(RequestId::HEADER, 'trace-abc-123');
    }

    public function test_a_request_without_an_id_is_given_one(): void
    {
        $response = $this->get('/')->assertOk();

        $id = $response->headers->get(RequestId::HEADER);

        $this->assertNotNull($id);
        $this->assertNotSame('', $id);
        // Üretilen kimlik uuid; istemcinin bir şey göndermesine gerek yok.
        $this->assertMatchesRegularExpression('/^[0-9a-f\-]{36}$/', (string) $id);
    }

    /**
     * Başlık saldırgan denetiminde ve log akışına giriyor. Yeni satır enjekte
     * edilebilseydi tek bir istek sahte bir ikinci log kaydı uydurabilirdi.
     */
    public function test_a_header_containing_a_newline_is_rejected_not_sanitised(): void
    {
        $forged = "ok-id\nlevel=ERROR message=fake";

        $response = $this->withHeader(RequestId::HEADER, $forged)->get('/')->assertOk();

        $id = (string) $response->headers->get(RequestId::HEADER);

        $this->assertStringNotContainsString("\n", $id);
        $this->assertStringNotContainsString('fake', $id);
    }

    public function test_an_over_long_header_is_rejected_rather_than_truncated(): void
    {
        $tooLong = str_repeat('a', 400);

        $response = $this->withHeader(RequestId::HEADER, $tooLong)->get('/')->assertOk();

        $id = (string) $response->headers->get(RequestId::HEADER);

        // Kırpma YOK: kırpılmış bir kimlik, çağıranın hiç kullanmadığı ve
        // arayamayacağı bir değerdir; yine de başarılı korelasyon gibi görünür.
        $this->assertNotSame(substr($tooLong, 0, 128), $id);
        $this->assertStringNotContainsString('aaaaaaaaaa', $id);
    }

    public function test_blank_and_whitespace_only_headers_fall_back_to_a_generated_id(): void
    {
        foreach (['', '   '] as $blank) {
            $response = $this->withHeader(RequestId::HEADER, $blank)->get('/')->assertOk();

            $this->assertMatchesRegularExpression(
                '/^[0-9a-f\-]{36}$/',
                (string) $response->headers->get(RequestId::HEADER)
            );
        }
    }

    // =====================================================================
    // 2. Log satırının kendisi
    // =====================================================================

    public function test_json_formatter_emits_one_line_with_a_top_level_request_id(): void
    {
        RequestId::set('trace-json-1');

        $line = (new JsonFormatter)->format($this->record('boom', ['user_id' => 7]));

        $this->assertSame(1, substr_count($line, "\n"), 'A JSON log record must be exactly one line.');

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('trace-json-1', $decoded['request_id']);
        $this->assertSame('boom', $decoded['message']);
        $this->assertSame('ERROR', $decoded['level']);
        $this->assertSame('testing', $decoded['logger']);
        $this->assertArrayHasKey('timestamp', $decoded);
        $this->assertSame(['user_id' => 7], $decoded['context']);
    }

    /**
     * Alan adları ai-engine'in app/core/logging.py çıktısıyla AYNI. İki servis
     * tek bir korelasyon kimliğiyle birlikte okunuyor; ayrışan anahtar adları
     * bedeli sorgu zamanında, sonsuza kadar ödetir.
     */
    public function test_json_shape_matches_the_ai_engine_log_shape(): void
    {
        RequestId::set('trace-shape');

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(
            trim((new JsonFormatter)->format($this->record('hello'))),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame(
            ['timestamp', 'level', 'logger', 'request_id', 'message'],
            array_keys($decoded)
        );
    }

    public function test_a_line_written_outside_any_request_still_carries_the_field(): void
    {
        RequestId::forget();

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(
            trim((new JsonFormatter)->format($this->record('startup'))),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // ai-engine ile aynı işaret: alan hep var, tüketici eksik anahtarı
        // ayrıca ele almak zorunda değil.
        $this->assertSame('-', $decoded['request_id']);
    }

    public function test_the_processor_stamps_the_record_for_readable_channels_too(): void
    {
        RequestId::set('trace-text');

        $stamped = (new RequestIdProcessor)($this->record('anything'));

        // Okunabilir "single" kanalı JSON formatlayıcıyı kullanmıyor; kimlik
        // orada da olsun diye processor `extra`ya yazıyor (config/logging.php
        // içindeki `tap`).
        $this->assertSame('trace-text', $stamped->extra['request_id']);
    }

    public function test_context_keys_cannot_overwrite_the_record_envelope(): void
    {
        RequestId::set('trace-envelope');

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(
            trim((new JsonFormatter)->format($this->record('real message', [
                'message' => 'spoofed',
                'level' => 'DEBUG',
                'request_id' => 'spoofed-id',
            ]))),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Çağıranın verdiği bağlam iç içe duruyor; zarfı ezemiyor.
        $this->assertSame('real message', $decoded['message']);
        $this->assertSame('ERROR', $decoded['level']);
        $this->assertSame('trace-envelope', $decoded['request_id']);
        $this->assertSame('spoofed', $decoded['context']['message']);
    }

    // =====================================================================
    // 3. Kuyruk
    // =====================================================================

    /**
     * Asıl iddia: kimlik iş yükünün İÇİNE yazılıyor. Sync sürücüsüyle yapılan
     * bir test bunu kanıtlamazdı — aynı süreçte zaten bağlı olduğu için
     * hiçbir taşıma olmadan da geçerdi. Bu yüzden gerçekten kuyruğa
     * yazdırılıyor ve satırın kendisi okunuyor.
     */
    public function test_the_request_id_is_serialised_into_the_queue_payload(): void
    {
        RequestId::set('trace-queued-99');

        // `sync` DEĞİL: sync sürücüsüyle bu test hiçbir taşıma olmasa da
        // geçerdi. Gerçekten kuyruk tablosuna yazdırılıyor ki incelenen şey
        // satırın kendisi olsun.
        dispatch(function (): void {
            // Gövde önemsiz; incelenen şey iş yükü.
        })->onConnection('database');

        /** @var object{payload: string}|null $row */
        $row = DB::table('jobs')->first();

        $this->assertNotNull($row, 'The job was not written to the queue.');

        /** @var array<string, mixed> $payload */
        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('illuminate:log:context', $payload);
        $this->assertStringContainsString(
            'trace-queued-99',
            (string) json_encode($payload['illuminate:log:context'])
        );
    }

    /**
     * Zamanlayıcıdan veya artisan'dan gelen bir iş devralacak bir kimlik
     * bulamaz. Sonsuza kadar "-" ile loglamak yerine işin kendi uuid'sini
     * alıyor: `failed_jobs` satırındaki değerle aynı olduğu için hata kaydı ve
     * log satırları karşılıklı aranabilir kalıyor.
     */
    public function test_a_job_with_no_inherited_id_adopts_its_own_uuid(): void
    {
        RequestId::forget();

        // Boş bağlam: zamanlayıcıdan/artisan'dan gelen, devralacak kimliği
        // olmayan iş.
        event(new JobProcessing('database', $this->jobWithContext(null)));

        $this->assertSame('job-uuid-4242', RequestId::current());
    }

    /**
     * Taşımanın kendisi. İş yükünden çözülen bağlam, işçi sürecinde kimliği
     * geri getiriyor; kancamız onu EZMİYOR — ezseydi işi tetikleyen istekle
     * olan bağı koparırdı, yani var oluş sebebinin tam tersini yapardı.
     */
    public function test_an_id_serialised_at_dispatch_is_restored_in_the_worker(): void
    {
        RequestId::set('trace-from-the-web');
        $dehydrated = Context::dehydrate();

        // İşçi ayrı bir süreç: dağıtım sırasındaki bellek içi bağlam yok.
        RequestId::forget();
        Context::flush();
        $this->assertNull(RequestId::current());

        event(new JobProcessing('database', $this->jobWithContext($dehydrated)));

        $this->assertSame('trace-from-the-web', RequestId::current());
    }

    /**
     * @param  array<string, mixed>|null  $context
     * @return \Mockery\MockInterface&JobContract
     */
    private function jobWithContext(?array $context)
    {
        /** @var \Mockery\MockInterface&JobContract $job */
        $job = Mockery::mock(JobContract::class);
        $job->shouldReceive('uuid')->andReturn('job-uuid-4242');
        $job->shouldReceive('payload')->andReturn(
            $context === null ? [] : ['illuminate:log:context' => $context]
        );

        return $job;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function record(string $message, array $context = []): LogRecord
    {
        return new LogRecord(
            datetime: new MonologDateTimeImmutable(true),
            channel: 'testing',
            level: Level::Error,
            message: $message,
            context: $context,
            extra: ['request_id' => RequestId::currentOrAbsent()],
        );
    }
}
