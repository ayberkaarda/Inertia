<?php

namespace App\Services\AiEngine;

use App\Logging\RequestId;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * FastAPI öneri motoruna giden TEK giriş noktası.
 *
 * Dayanıklılık katmanları (dıştan içe):
 *   1. Devre kesici — motor düştüğünde çağrıyı hiç kurmadan hızlı başarısız ol.
 *   2. Retry + üstel geri çekilme — YALNIZCA geçici hatalarda (bağlantı/timeout/5xx).
 *   3. Timeout — config('services.ai_engine.timeout').
 *
 * Güvenlik:
 *   - Her istek HMAC-SHA256 ile imzalanır (X-Timestamp + X-Signature).
 *   - Her istek X-Request-Id taşır (gelen istekten devralınır, yoksa üretilir).
 *   - Alt sistem hata mesajları YALNIZCA log'a yazılır; buradan fırlayan
 *     istisna mesajları sunucu tarafı teşhis içindir, istemciye verilmez.
 */
class AiEngineClient
{
    private CircuitBreaker $breaker;

    public function __construct(?CircuitBreaker $breaker = null)
    {
        $this->breaker = $breaker ?? new CircuitBreaker;
    }

    /**
     * Öneri motorundan aday listesi ister.
     *
     * @param  array<string, mixed>  $payload  Faz 3A zengin veri sözleşmesi.
     * @return array<string, mixed>
     *
     * @throws AiEngineException
     */
    public function recommend(array $payload): array
    {
        return $this->send('/api/recommend-user', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws AiEngineException
     */
    private function send(string $path, array $payload): array
    {
        $url = rtrim((string) config('services.ai_engine.url'), '/').$path;
        $requestId = $this->requestId();

        // İMZA GÜVENCESİ: gövde TAM OLARAK BİR KEZ encode edilir. İmzalanan
        // string ile tel üzerinden giden byte'lar aynı $body değişkenidir;
        // Http::withBody() bu string'i yeniden serialize etmeden gönderir.
        // (->post($url, $array) kullanılsaydı Guzzle diziyi kendi JSON
        // ayarlarıyla yeniden encode ederdi ve imza tutmazdı.)
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($this->breaker->isOpen()) {
            Log::warning('AI engine circuit breaker is open; call skipped.', [
                'request_id' => $requestId,
                'url' => $url,
            ]);

            throw new AiEngineUnavailableException('AI engine circuit breaker is open.');
        }

        $attempts = max(1, (int) config('services.ai_engine.retry.times', 3));
        $baseDelayMs = max(0, (int) config('services.ai_engine.retry.base_delay_ms', 200));
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $this->dispatch($url, $body, $requestId);
            } catch (ConnectionException $e) {
                // Bağlantı hatası / timeout: geçici kabul edilir.
                Log::error('AI engine request failed: '.$e->getMessage(), [
                    'request_id' => $requestId,
                    'url' => $url,
                    'attempt' => $attempt,
                    'max_attempts' => $attempts,
                ]);

                $lastError = new AiEngineUnavailableException('AI engine is unreachable.');

                if ($attempt < $attempts) {
                    $this->backoff($attempt, $baseDelayMs);

                    continue;
                }

                break;
            }

            if ($response->successful()) {
                $this->breaker->recordSuccess();

                $decoded = $response->json();

                return is_array($decoded) ? $decoded : [];
            }

            $status = $response->status();

            // 4xx KALICI hatadır (imza reddi, sözleşme uyuşmazlığı, doğrulama).
            // Aynı gövdeyi tekrar göndermek aynı 4xx'i üretir; retry YOK.
            // Devre kesici de beslenmez: cooldown bir yapılandırma hatasını
            // iyileştirmez, yalnızca gerçek nedeni "motor kapalı" gibi gösterir.
            if ($status >= 400 && $status < 500) {
                Log::error('AI engine rejected the request (permanent).', [
                    'request_id' => $requestId,
                    'url' => $url,
                    'status' => $status,
                ]);

                throw new AiEngineBadResponseException("AI engine responded with HTTP {$status}.", $status);
            }

            Log::error('AI engine returned a server error.', [
                'request_id' => $requestId,
                'url' => $url,
                'status' => $status,
                'attempt' => $attempt,
                'max_attempts' => $attempts,
            ]);

            $lastError = new AiEngineBadResponseException("AI engine responded with HTTP {$status}.", $status);

            if ($attempt < $attempts) {
                $this->backoff($attempt, $baseDelayMs);
            }
        }

        // Tüm denemeler geçici bir hatayla tükendi: devre kesiciyi besle.
        // (Buraya yalnızca $lastError atanmış bir yoldan gelinebilir; başarı
        // return eder, 4xx ise döngünün içinden fırlatılır.)
        $this->breaker->recordFailure();

        throw $lastError;
    }

    /**
     * @throws ConnectionException
     */
    private function dispatch(string $url, string $body, string $requestId): Response
    {
        return Http::timeout((int) config('services.ai_engine.timeout', 5))
            ->withHeaders($this->headers($body, $requestId))
            ->withBody($body, 'application/json')
            ->post($url);
    }

    /**
     * HMAC-SHA256 imza sözleşmesi (Python tarafıyla birebir aynı):
     *   X-Timestamp: unix saniye, tam sayı, string
     *   X-Signature: "sha256=" + hex(HMAC-SHA256(secret, "{timestamp}.{rawBody}"))
     * Karşı taraftaki tolerans 300 sn. İmza her denemede yeniden üretilir ki
     * geri çekilme süresi toleransı yemesin.
     *
     * @return array<string, string>
     */
    private function headers(string $body, string $requestId): array
    {
        $headers = [
            'Accept' => 'application/json',
            RequestId::HEADER => $requestId,
        ];

        $secret = (string) config('services.ai_engine.secret', '');

        // Sır tanımlı değilse imza başlıkları GÖNDERİLMEZ. Boş anahtarla
        // üretilmiş "geçerli görünen" bir imza, yapılandırma eksiğini
        // gizlemekten başka işe yaramaz; motor imzasız isteği reddeder.
        if ($secret !== '') {
            $timestamp = (string) now()->getTimestamp();

            $headers['X-Timestamp'] = $timestamp;
            $headers['X-Signature'] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        }

        return $headers;
    }

    /**
     * Üstel geri çekilme + jitter.
     *
     * Jitter olmadan aynı anda hata alan tüm worker'lar aynı milisaniyede
     * geri döner ve toparlanmaya çalışan motoru tekrar devirir.
     */
    private function backoff(int $attempt, int $baseDelayMs): void
    {
        if ($baseDelayMs <= 0) {
            return;
        }

        $delayMs = (int) ($baseDelayMs * (2 ** ($attempt - 1)));
        $delayMs += random_int(0, (int) max(1, $delayMs * 0.25));

        Sleep::usleep($delayMs * 1000);
    }

    /**
     * Dağıtık iz sürme: bu sürecin korelasyon kimliği.
     *
     * Kimlik ARTIK BURADA TÜRETİLMİYOR. Eskiden `request()->header(...)`
     * okunuyordu; bu, kimliği yalnızca giden isteğin başlığına koyuyor ama
     * Laravel'in KENDİ log satırlarına bağlamıyordu — yani FastAPI tarafında
     * görünen id, aynı çağrıyı anlatan Laravel satırlarında yoktu ve iki
     * servis birbirine bağlanamıyordu. Üstelik kuyruk işlerinde HTTP isteği
     * olmadığı için her seferinde YENİ bir uuid üretiliyor, işi tetikleyen
     * isteğin izi kopuyordu.
     *
     * App\Logging\RequestId tek kaynak: middleware'in benimsediği (veya
     * ürettiği) kimliği Context üzerinden okur, kuyrukta iş yüküyle birlikte
     * taşınan aynı değeri döndürür ve hiçbiri yoksa üretip SAKLAR — böylece
     * bu çağrının ardından yazılan log satırları da aynı kimliği taşır.
     */
    private function requestId(): string
    {
        return RequestId::get();
    }
}
