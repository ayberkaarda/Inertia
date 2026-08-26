# ADR-0005 — Docker Compose, her şeyden önce gelen faz (Faz -1)

**Durum:** kabul edildi (commit `99b8a01`; `docs/PROGRESS.md` Faz -1)

## Bağlam

Denetim, tek satır kod okunmadan önce **bloke edici** bir ortam engeliyle karşılaştı
(`docs/AUDIT.md` bölüm 2):

- **2.1 — PHP sürüm uyuşmazlığı.** Yerel PHP **8.2.12**, ama `vendor/` Symfony 8.x
  üzerinden **≥ 8.4** istiyordu. Composer'ın platform kontrolü yüzünden
  `php artisan` **hiç çalışmıyordu** — ne migration, ne tinker, ne test.
  `composer.json` ayrıca yalan söylüyordu: `^8.2` yazıyor, lock `>=8.4` istiyordu
  (`docs/PROGRESS.md`, engel 5).
- **2.2 — Veritabanı yok.** `.env` `DB_DATABASE=inertia` diyordu ama MySQL'de öyle
  bir veritabanı yoktu. `database/database.sqlite` **eski bir şemaya** aitti
  (boards/cards/lists/workspaces; `sprints` ve `sprint_files` yok),
  `database.sqlite.bak` ise **bozuk ve kurtarılamaz** ("database disk image is
  malformed").
- **2.3 — Çalışma ağacında bozuk konfigürasyon.** `config/database.php` redis
  dizisinde `'default'` anahtarını **iki kez** tanımlıyor ve `'options'` bloğunu
  kaybetmişti — yani Redis anahtar öneki düşüyordu.

Yani proje **çalışmıyordu**. Bu durumda güvenlik düzeltmesi yazmak, test altyapısı
kurmak veya algoritma değiştirmek anlamsızdı: hiçbir değişikliğin doğru olup
olmadığı çalıştırılarak görülemezdi.

## Karar

**Docker Compose'la tam yığın, diğer her şeyden önce.** Faz numarası bu yüzden
`-1`: prompt'un tanımladığı faz sırasının **öncesine** eklendi.

Konteyner PHP **8.4**'e sabitlendi. Gerekçe (`docs/PROGRESS.md`, Karar 3): Laravel 13
`^8.3`, Pest 5 ve PHPUnit 13 `^8.4`, mevcut `vendor/` `>=8.4` istiyor — 8.4 hepsini
karşılıyor. PHP 8.5.9 mevcuttu ama ekosistem gecikmesi riskini **şimdi** almanın
karşılığı yoktu.

Servisler: `mysql 8.4`, `redis`, `php-fpm (app)`, `nginx`, `vite`, `reverb`,
`queue`, `scheduler`, `ai-engine`.

**Host portları kaydırıldı** (`docker-compose.yml:1-12`), çünkü geliştirme makinesinde
çakışan başka şeyler koşuyor:

| Servis | Host portu | Sebep |
|---|---|---|
| nginx | **8000** | — |
| vite | **5174** | 5173'ü başka bir yerel proje (`C:\dev\SIGMA-CRM`) tutuyor |
| reverb | **8080** | — |
| ai-engine | **5000** | — |
| mysql | **3307** | 3306 host'un XAMPP MySQL'inde |
| redis | **6380** | 6379 yerel bir redis'te |

Vite'ta host ve konteyner portu **bilerek aynı** (`5174:5174`): `public/hot` dosyası
dev sunucusunun konteyner **içinde** dinlediği portu yazıyor ve tarayıcı o değeri
harfiyen okuyor — `5174:5173` gibi bir eşleme 5174'te yayın yapıp hot dosyasında
5173 yazardı (`docker-compose.yml:169-179`).

**`.env` düzenlenmedi; `environment:` bloğu kullanıldı.** Laravel `.env`'i phpDotenv
`safeLoad()` ile **immutable** repository'ye karşı okuyor, yani gerçek bir süreç
ortam değişkeni dosyadakini her zaman yener. Böylece kullanıcının `.env`'i yerel
kullanım için `127.0.0.1` demeye devam ederken konteynerler servis adlarını görüyor
ve **hiçbir şey `.env`'e yazmıyor** (`docker-compose.yml:14-19`).

## Sonuçlar

Konteynerleştirme sırasında, yalnızca yığını ayağa kaldırmaya çalışırken üç sessiz
hata daha ortaya çıktı ve aynı commit'te düzeltildi (`99b8a01`):

- **php-fpm işçi ortamını varsayılan olarak temizliyor**, bu da Compose'un env
  override'larını sessizce etkisiz kılıyordu → `clear_env = no`.
- **`phpunit.xml` gerçek ortam değişkenlerini ezmiyordu**, yani testler
  **geliştirme veritabanına** karşı koşuyor ve `RefreshDatabase` her koşumda onu
  siliyordu. Laravel `env()`'i `$_ENV`'den önce `$_SERVER`'dan çözdüğü için
  `force="true"` tek başına yetmedi; `server` girdileri gerekti.
- **`.env.example` 16 anahtar eksikti**, aralarında **her** `REVERB_*` değişkeni —
  yani temiz bir checkout WebSocket'leri hiç başlatamazdı.

Ayrıca `vite --host` bayrağının `laravel-vite-plugin`'in `sailHost` mantığını
bozduğu ve `public/hot`'a erişilemez bir adres yazdığı ölçülerek tespit edildi;
`docker-compose.yml:180-196` bu kuralı satır numaralarıyla birlikte kayda geçiriyor
ki "temizlik" adına geri konmasın.

**Doğrudan sonuçlar:**

- **Yerel `php artisan` hâlâ çalışmaz** (host PHP 8.2), ve çalışması beklenmiyor.
  Bütün komutlar `docker compose exec` üzerinden koşar. README bunu tek kurulum
  yolu olarak anlatır.
- **Migration elle çalıştırılır.** MySQL konteyneri `inertia` veritabanını boş
  oluşturur; şema `php artisan migrate` ile kurulur (`docs/PROGRESS.md`, engel 2).
  Otomatik migration bilerek yok — bir konteyner yeniden başlatması şema
  değiştirmemeli.
- **Kaydırılmış portlar bir tercih değil, bir kısıt.** `docker-compose.yml` bunu
  yorumda "Do not 'tidy' this back to 5173" diye yazıyor; sebebi bilinmeden geri
  alındığında ortaya çıkan hata (tarayıcının IPv6 yolundan **başka bir projenin**
  dev sunucusuna ulaşması) teşhis edilmesi zor bir hatadır.
- Prod imajı ayrıca doğrulandı: `--target prod` ile dev bağımlılığı içermeyen,
  `--classmap-authoritative` autoloader'lı bir imaj çıkıyor (`docs/PROGRESS.md`,
  Karar 8.6).
