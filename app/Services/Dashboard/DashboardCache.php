<?php

namespace App\Services\Dashboard;

use Closure;
use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Dashboard istatistiklerinin önbellek katmanı.
 *
 * ---------------------------------------------------------------------------
 * 1. ANAHTAR ŞEMASI — KULLANICIYA ÖZEL (GÜVENLİK)
 * ---------------------------------------------------------------------------
 * Gövde kullanıcıdan kullanıcıya DEĞİŞİR: smart_suggestion kullanıcının
 * yetenek/rozetlerine, skill_match_rate ve skill_balance kişisel pivot
 * satırlarına, notifications ise doğrudan o kullanıcının bildirimlerine
 * bakıyor. Tek bir global anahtar kullanmak, ilk isteği atan kullanıcının
 * kişisel verisini sonraki TÜM kullanıcılara servis etmek demekti — bir
 * performans iyileştirmesi değil, yatay yetki ihlali (IDOR) olurdu.
 * Bu yüzden anahtar her zaman kullanıcı kimliğini taşır:
 *
 *     dashboard:stats:user:{id}
 *
 * (Tag'li store'da gerçek anahtar sha1(tag-namespace) ile öneklenir; yukarıdaki
 * ek hâlâ anahtarın içinde durur, bu yüzden redis-cli KEYS "*dashboard*" ile
 * görünür.) Regresyonu DashboardCacheTest'teki kullanıcı izolasyonu testi
 * kilitliyor.
 *
 * ---------------------------------------------------------------------------
 * 2. NEDEN TAG?
 * ---------------------------------------------------------------------------
 * Geçersiz kılma OLAY BAZLI ve kullanıcıdan bağımsız: bir kart tamamlandığında
 * SADECE o kartı gören kullanıcının değil, herkesin dashboard'u bayatlar
 * (global_synergy, avg_complexity, tasks, dbTalent... hepsi ortak veri).
 * Kullanıcı kimliklerini tek tek gezmeden hepsini birden düşürmenin tek temiz
 * yolu tag flush.
 *
 * Tag desteği store'a bağlı: array, redis ve memcached taggable; file ve
 * database DEĞİL. Bu uygulamada CACHE_STORE canlıda redis, testte (phpunit.xml)
 * array — İKİSİ DE taggable, dolayısıyla phpunit.xml'e dokunmaya gerek kalmadı.
 * Yine de store taggable değilse (ör. biri CACHE_STORE=file yaparsa)
 * BadMethodCallException ile patlamak yerine önbellek tamamen devre dışı kalır:
 * her istek taze hesaplar. Yavaşlarız ama asla yanlış/bayat veri dönmeyiz.
 *
 * ---------------------------------------------------------------------------
 * 3. NEDEN JSON'A NORMALİZE EDİLİYOR?
 * ---------------------------------------------------------------------------
 * config/cache.php'de 'serializable_classes' => false. Laravel bunu doğrudan
 * unserialize($v, ['allowed_classes' => false]) olarak uyguluyor: önbellekten
 * okunan HİÇBİR nesne canlanmaz, __PHP_Incomplete_Class'a dönerdi. Yani ham
 * Eloquent modellerini önbelleğe koymak (tasks, notifications, search_* ...)
 * redis'te sessizce bozuk gövde üretirdi — testler array store kullandığı için
 * (orada 'serialize' => false) bu CI'da hiç görünmezdi.
 *
 * Çözüm: hesap sonucu önbelleğe girmeden ÖNCE json_encode/json_decode ile saf
 * skaler+dizi yapısına indiriliyor. Bu dönüşüm gövdeyi değiştirmez: her iki
 * uçta da yanıt aynı json_encode'dan geçiyor ve Model::jsonSerialize()
 * zaten toArray() döndürüyor; float -> int daralması (5.0 -> 5) da nihai
 * encoder'ın kendisinin yapacağı daralmanın aynısı. Normalizasyon SOĞUK yolda
 * da uygulanıyor, böylece "soğuk gövde == sıcak gövde" yapısal olarak garanti;
 * kanıtı DashboardCacheTest'te. Yan fayda: önbellekte hiç nesne tutulmadığı
 * için serializable_classes sertleştirmesi olduğu gibi korunuyor.
 */
class DashboardCache
{
    /**
     * Tüm dashboard girdilerinin ortak etiketi; geçersiz kılma bunu flush'lar.
     */
    public const TAG = 'dashboard';

    public const KEY_PREFIX = 'dashboard:stats:user:';

    /**
     * EMNİYET AĞI TTL'i (saniye).
     *
     * Asıl mekanizma olay bazlı invalidation (bkz. AppServiceProvider). TTL
     * yalnızca hiçbir olayın göremediği yazmalar için bir üst sınır koyuyor:
     *  - ExpireSprintsJob, Sprint::query()->update() ile TOPLU güncelleme
     *    yapıyor; toplu güncellemeler Eloquent model olaylarını tetiklemez,
     *    dolayısıyla observer bu yazmayı GÖREMEZ.
     *  - Uygulama dışından (elle SQL, başka bir servis) gelen yazmalar.
     *  - flush() sırasında cache store'a ulaşılamazsa (aşağıdaki catch).
     * Bu durumlarda bayatlık en fazla 60 saniye sürer.
     */
    public const TTL_SECONDS = 60;

    /**
     * @param  Closure(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    public function remember(int $userId, Closure $callback): array
    {
        $cache = $this->repository();

        if ($cache === null) {
            return $this->normalize($callback());
        }

        /** @var array<string, mixed> $stats */
        $stats = $cache->remember(
            $this->key($userId),
            self::TTL_SECONDS,
            fn (): array => $this->normalize($callback()),
        );

        return $stats;
    }

    /**
     * Tüm kullanıcıların dashboard girdilerini düşürür.
     *
     * Önbellek deposuna ulaşılamazsa yazma işlemini PATLATMAYIZ: invalidation
     * artık her kart kaydında çalışan bir yan etki ve redis'in tökezlemesi
     * "görev kaydedilemedi" hatasına dönüşmemeli. Hata raporlanır, bayatlık
     * TTL_SECONDS ile sınırlı kalır.
     */
    public function flush(): void
    {
        try {
            $this->repository()?->flush();
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function key(int $userId): string
    {
        return self::KEY_PREFIX.$userId;
    }

    /**
     * Tag'li repository; store tag desteklemiyorsa null (önbellek kapalı).
     */
    private function repository(): ?TaggedCache
    {
        if (! Cache::getStore() instanceof TaggableStore) {
            return null;
        }

        return Cache::tags([self::TAG]);
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    private function normalize(array $stats): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(
            json_encode($stats, JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        return $decoded;
    }
}
