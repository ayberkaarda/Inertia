# ADR-0001 — Kuyruk, önbellek ve oturum için Redis; istemci olarak `predis`

**Durum:** kabul edildi (Faz -1'de kondu, Faz 2 ve Faz 6'da üstüne inşa edildi)

## Bağlam

`.env.example` üçünü de `database` sürücüsüne bağlıyordu — `SESSION_DRIVER=database`
(`.env.example:70`), `QUEUE_CONNECTION=database` (`:86`), `CACHE_STORE=database`
(`:95`). Bu, hiçbir ek servis gerektirmediği için makul bir varsayılan; ama üç işi
de uygulamanın **birincil veritabanına** yüklüyor:

- Her istekte oturum okuma/yazma → her istek en az bir ekstra `sessions` yazması.
- Kuyruk yoklaması → boşta bile saniyede bir `SELECT ... FOR UPDATE`.
- Önbellek → tam olarak yükünü hafifletmesi beklenen tablonun yanına bir tablo daha.

Faz -1 yığını konteynerleştirirken zaten bir servis kümesi kuruluyordu; Faz 2 ise
dashboard'u kullanıcı başına önbelleğe alıp (`app/Services/Dashboard/DashboardCache.php`)
zaman motorlarını zamanlanmış işlere taşıdı — yani hem gerçek bir önbellek hem
gerçek bir kuyruk tüketicisi ortaya çıktı (`docker-compose.yml`'de ayrı `queue` ve
`scheduler` servisleri).

## Karar

**Konteyner içinde üçü de Redis'e bağlanır**, tek bir yerde:

```yaml
# docker-compose.yml:34-40  (x-laravel-env, app/queue/scheduler/reverb'e aynen uygulanır)
REDIS_CLIENT: predis        # pure PHP — deliberately no phpredis extension
REDIS_HOST: redis
REDIS_PORT: '6379'
CACHE_STORE: redis
QUEUE_CONNECTION: redis
SESSION_DRIVER: redis
```

`.env.example` dosyadaki `database` varsayılanlarını **korur**. Bu bir tutarsızlık
değil, bilinçli bir iş bölümü: Compose'un `environment:` bloğu gerçek bir süreç
ortam değişkeni yazar ve phpDotenv'in `safeLoad()`'u immutable repository'ye karşı
çalıştığı için süreç değişkeni dosyadan **her zaman** üstündür
(`docker-compose.yml:14-19`). Böylece kullanıcının `.env`'i yerel `php artisan`
kullanımı için `127.0.0.1` demeye devam ederken konteynerler servis adlarını görür
ve `.env`'e hiçbir şey yazılmaz.

**İstemci `predis`, `phpredis` değil.** Gerekçe kodun kendi yorumunda duruyor:

```php
// config/database.php:147
'client' => env('REDIS_CLIENT', 'predis'), // 'predis' bilinçli bir seçim: predis/predis paketi kurulu, phpredis eklentisi yok
```

`predis/predis` `composer.json:15`'te birinci seviye bağımlılık. `phpredis` ise bir
**PHP eklentisi**: `pecl install redis` gerektirir, imaja ayrı bir derleme adımı
ekler ve geliştiricinin yerel PHP'sinde bulunmaz — yani konteyner ile host arasında
"aynı komut iki yerde farklı davranır" farkı yaratırdı. `.env.example:100-102` bu
takası açıkça yazıyor ve geçişin ön koşulunu (`pecl install redis`) not ediyor.

## Sonuçlar

- **Redis kritik bir bağımlılık hâline geldi ve bu `/health` ucunda açıkça kayıtlı.**
  `cache` kontrolü **kritik** işaretlidir çünkü oturum sürücüsü de aynı Redis'tir:
  ölü bir cache arka ucu "kimse giriş yapamaz" demektir (`docs/PROGRESS.md`,
  Karar 8.4). `queue` ise kritik **değil** — işler birikir, senkron istek yolları
  çalışmaya devam eder; ayrıca kuyruk zaten Redis destekli olduğu için gerçek bir
  Redis kesintisi `cache` üzerinden 503 üretiyor, iki kez saymanın anlamı yok.
- **Ölçülmüş bir arıza kipi var.** `docker compose stop redis` sonrası `/health`
  cache 4.1 s, queue 3.9 s sürdü ve ikisi de dürüstçe `timeout` raporlandı; kalan
  bekleme `REDIS_TIMEOUT` değil, konteyner adının DNS'te çözülememesi
  (`getaddrinfo for redis failed`) — sürücü timeout'unun kapsamadığı tek bileşen
  (`docs/PROGRESS.md`, bilinen engel 15).
- **`predis` saf PHP olduğu için `phpredis`'ten yavaştır.** Bu ölçekte ölçülebilir
  bir sorun değil; olduğu gün karar `REDIS_CLIENT` env değişkeniyle tek satırda geri
  açılabilir — kapı bilerek açık bırakıldı.
- **Host portu 6379 değil 6380** (`docker-compose.yml:149`). Sebep ADR-0005'te.
- Dashboard önbelleği **kullanıcı başına** anahtarlanır; paylaşılan bir anahtar
  yatay erişim sızıntısı olurdu (`8f318f6` commit gövdesi). Redis'e geçiş bu kararı
  değiştirmez, yalnızca deposunu değiştirir.
