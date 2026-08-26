<?php

namespace App\Services\AiEngine;

use Illuminate\Support\Facades\Cache;

/**
 * AI motoru için cache tabanlı devre kesici (circuit breaker).
 *
 * NEDEN: motor (uvicorn konteyneri) düştüğünde her kullanıcı isteği
 * timeout * deneme_sayısı kadar php-fpm worker'ı meşgul ediyordu. Devre
 * açıkken çağrı hiç kurulmaz, milisaniyeler içinde "kullanılamıyor" dönülür.
 *
 * DURUM MAKİNESİ (tek bir cache anahtarında tutulur; Redis mevcut):
 *   KAPALI  → art arda `threshold` geçici hata → AÇIK
 *   AÇIK    → `cooldown` saniye boyunca hiçbir çağrı yapılmaz
 *   YARI-AÇIK (cooldown dolduğunda) → tek bir deneme geçirilir.
 *              Başarılı ise durum tamamen sıfırlanır (KAPALI),
 *              başarısız ise sayaç beklenmeden hemen yeniden AÇILIR.
 *
 * Süreçler arası yarış: iki worker aynı anda yarı-açık denemeyi geçirebilir.
 * Bu kabul edilebilir — kesicinin amacı mutlak serileştirme değil, yük atmak.
 */
class CircuitBreaker
{
    public const CACHE_KEY = 'ai_engine:circuit_breaker';

    /**
     * Durumu okur.
     *
     * @return array{failures: int, opened_at: int|null}
     */
    public function state(): array
    {
        /** @var mixed $raw */
        $raw = Cache::get(self::CACHE_KEY);

        if (! is_array($raw)) {
            return ['failures' => 0, 'opened_at' => null];
        }

        $openedAt = $raw['opened_at'] ?? null;

        return [
            'failures' => (int) ($raw['failures'] ?? 0),
            'opened_at' => is_numeric($openedAt) ? (int) $openedAt : null,
        ];
    }

    /**
     * Devre şu anda açık mı? (Açıksa çağrı KURULMAZ, hızlı başarısız olunur.)
     */
    public function isOpen(): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $openedAt = $this->state()['opened_at'];

        return $openedAt !== null && (now()->getTimestamp() - $openedAt) < $this->cooldown();
    }

    /**
     * Başarılı çağrı: durumu tamamen sıfırla (YARI-AÇIK → KAPALI).
     */
    public function recordSuccess(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Geçici hata: sayacı artır, eşiğe ulaşıldıysa devreyi aç.
     */
    public function recordFailure(): void
    {
        if (! $this->enabled()) {
            return;
        }

        $state = $this->state();

        // Devre daha önce açılmıştı ve cooldown dolduğu için bu çağrı
        // yarı-açık denemeydi: eşiği yeniden beklemeden hemen kapat.
        if ($state['opened_at'] !== null) {
            $this->save($state['failures'], now()->getTimestamp());

            return;
        }

        $failures = $state['failures'] + 1;

        $this->save($failures, $failures >= $this->threshold() ? now()->getTimestamp() : null);
    }

    /**
     * Devreyi elle sıfırlar (test ve operasyonel müdahale için).
     */
    public function reset(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function save(int $failures, ?int $openedAt): void
    {
        // TTL, hata sayacının "art arda" anlamını korur: seyrek dağılmış
        // hatalar pencere dolduğunda unutulur ve devre boşuna açılmaz.
        Cache::put(
            self::CACHE_KEY,
            ['failures' => $failures, 'opened_at' => $openedAt],
            max($this->cooldown(), 60) * 2
        );
    }

    private function enabled(): bool
    {
        return (bool) config('services.ai_engine.circuit_breaker.enabled', true)
            && $this->threshold() > 0;
    }

    private function threshold(): int
    {
        return (int) config('services.ai_engine.circuit_breaker.threshold', 5);
    }

    private function cooldown(): int
    {
        return max(1, (int) config('services.ai_engine.circuit_breaker.cooldown', 30));
    }
}
