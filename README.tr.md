[English](README.md) | **Türkçe**

# INERTIA

Küçük ekipler için sprint ve görev panosu: yetenek takibi, kural tabanlı bir görev/kişi eşleştirme servisi ve gerçek zamanlı 1:1 sohbet — tüm yığın Docker Compose üzerinde.

[![CI](https://github.com/ayberkaarda/Inertia/actions/workflows/ci.yml/badge.svg)](https://github.com/ayberkaarda/Inertia/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg?style=flat-square)](LICENSE)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white)
![React](https://img.shields.io/badge/React-19-20232A?style=flat-square&logo=react&logoColor=61DAFB)
![Inertia.js](https://img.shields.io/badge/Inertia.js-3-9553E9?style=flat-square&logo=inertia&logoColor=white)
![Tailwind CSS](https://img.shields.io/badge/Tailwind-4-38B2AC?style=flat-square&logo=tailwindcss&logoColor=white)
![Vite](https://img.shields.io/badge/Vite-8-646CFF?style=flat-square&logo=vite&logoColor=white)
![Python](https://img.shields.io/badge/Python-3.13-3776AB?style=flat-square&logo=python&logoColor=white)
![FastAPI](https://img.shields.io/badge/FastAPI-009688?style=flat-square&logo=fastapi&logoColor=white)
![Docker Compose](https://img.shields.io/badge/Docker-Compose-2496ED?style=flat-square&logo=docker&logoColor=white)

## Ekran görüntüleri

| | |
|:---:|:---:|
| <img src="./docs/screenshots/login.png" width="100%" alt="Giriş ekranı"><br>Giriş ekranı — arkasındaki her rotayı koruyan e-posta/parola kimlik doğrulaması. | <img src="./docs/screenshots/dashboard.png" width="100%" alt="Dashboard"><br>Dashboard — eşleşme oranı, aktif sprintler, verimlilik grafiği ve aktif sprintin görev kaydı. |
| <img src="./docs/screenshots/sprint-board.png" width="100%" alt="Sprint panosu"><br>Sprint panosu — aktif sprintin To Do / In Progress / Done kolonları ve görev kartları. | <img src="./docs/screenshots/ai-insights.png" width="100%" alt="AI Insights"><br>AI Insights — kural tabanlı görev/kişi eşleştirici ve yetenek optimizasyon tablosu (bkz. [Dürüstlük notları](#dürüstlük-notları)). |
| <img src="./docs/screenshots/talent-matrix.png" width="100%" alt="Talent Matrix"><br>Talent Matrix — kullanıcının yetenek profili, yetenek skoru ve yetenek zayıflama ("Expiring Soon") geçmişi. | <img src="./docs/screenshots/vault.png" width="100%" alt="Sprint Dropbox"><br>Sprint Dropbox (Vault) — kota ve dosya başına denetim kaydı taşıyan sprint bazlı dosya deposu. |
| <img src="./docs/screenshots/chat-room.png" width="100%" alt="Sohbet odası"><br>Sohbet odası — 1:1 konuşma, okundu bilgisi ve taşıma güvenliği rozeti (bkz. [Dürüstlük notları](#dürüstlük-notları)). | <img src="./docs/screenshots/admin-users.png" width="100%" alt="Yönetici paneli"><br>Yönetici paneli — kullanıcı kaydı, yetenek ve rozet yönetimi. |
| <img src="./docs/screenshots/profile.png" width="100%" alt="Profil ayarları"><br>Profil ayarları — avatar, ad/e-posta ve saat dilimi. | <img src="./docs/screenshots/workspaces.png" width="100%" alt="Workspaces"><br>Workspaces — sprintler genelinde kapasite, yetenek yoğunluğu ve kişi başına iş yükü. |

---

## Nedir

Neural Link, sprintler etrafında kurulmuş küçük ekip çalışma alanıdır. Laravel 13 ile React 19 + Inertia.js 3 tek bir monolit olarak koşar — ayrı bir SPA derlemesi ve aralarında bir REST katmanı yoktur. Yanında görevlere karşı kişileri skorlayan bir FastAPI servisi, WebSocket için Laravel Reverb, önbellek/kuyruk/oturum için Redis ve veri için MySQL bulunur. Hepsi tek bir `docker compose up` ile ayağa kalkar.

Asıl ilginç kısımlar bir özellik listesine sığmayanlardır. Zamana bağlı durum — sprintlerin süresinin dolması, kullanılmayan yeteneklerin zayıflaması — dashboard'u kimin açtığına değil, zamanlanmış ve idempotent kuyruk işlerine bağlıdır. Dosya kasası erişimi role göre değil, sprint içindeki göreve atanmışlığa göre yetkilendirir. Okundu bilgisini yalnızca istemci tetikler; böylece bir prefetch ya da link önizleme botu bir mesajı okundu sayamaz. Bunların her biri bir tasarım kararı olmadan önce bir hataydı ve gerekçesi yazılı.

Devam etmeden önce **[Dürüstlük notları](#dürüstlük-notları)** bölümünü okuyun. Bu projede yanlış anlaşılmaya en açık iki iddia var — "AI motoru" bir makine öğrenmesi modeli değildir ve sohbet uçtan uca şifreli değildir — ve ikisi de orada yumuşatılmadan yazılıdır.

Proje hobi/portfolyo seviyesinden production-grade mühendislik standartlarına fazlar hâlinde taşındı ve bu program bitti: her faz kapandı, `docs/ROADMAP.md`'de kalan planlı iş yok. Açık kalan şey bir sonraki faz değil, kayda geçmiş bulgular listesi — `docs/PROGRESS.md`'nin sonundaki **Bilinen engeller** tablosu; nerede kalındığı ve her kararın gerekçesi de orada. Denetim bulguları `docs/AUDIT.md`'de, katman seviyesindeki mimari `docs/ARCHITECTURE.md`'de, mimari kararlar — **reddedilenler** dâhil — `docs/adr/` altında.

## Özellikler

**Sprint ve görev panosu.** Sprintler `planned` / `active` / `completed` / `expired` durumlarını taşır. Görevlere 1–10 arası bir karmaşıklık derecesi verilir (`complexity_level`, doğrulaması `StoreSprintTaskRequest`'te). Yönetici rolündeki kullanıcılar sprint durumlarını değiştirebilir; yetkilendirme controller'lara dağılmak yerine Policy ve Gate katmanında toplanmıştır.

**Zaman motorları — istek güdümlü değil, zamanlanmış.** Süresi geçen sprintleri `expired`'a çeken iş 15 dakikada bir, kullanılmayan yetenekleri zayıflatan skill decay motoru saatte bir koşar. İkisi de `withoutOverlapping` ve `onOneServer` ile korunmuş, idempotent kuyruk işleridir (`routes/console.php`). Eskiden bu güncellemeler dashboard'a giren isteğin içinde yapılıyordu — kimse girmediğinde hiçbir şey expire olmuyordu.

**Sprint Vault (dosya kasası).** Erişim kural tabanlı: yalnızca o sprintte bir göreve atanmış kullanıcı kasaya erişebilir. Sprint `expired` olduğunda kasa yeni yüklemelere kapanır, arşiv salt-okunur kalır. Dosyalar **private** diskte durur, indirme yetkilendirilmiş bir uçtan geçer ve dakikada 30 istekle sınırlıdır; yükleme, silme ve **indirme** ayrı bir denetim tablosuna yazılır. Kotalar: sprint başına 500 MB, sprint içinde kullanıcı başına 100 MB, dosya başına 10 MB (`config/vault.php`). **Not:** "Vault" adı bir şifreleme iddiası değildir — dosyalar diskte şifresiz durur; korunan şey erişimdir.

**Gerçek zamanlı sohbet (Reverb).** 1:1 doğrudan mesaj. Okundu bilgisi WhatsApp mantığında çalışır: karşı taraf görene kadar tek tik, odaya girdiği anda WebSocket üzerinden çift tik. Okundu işaretini **yalnızca istemci** tetikler, sayfa render'ı asla — aksi hâlde bir prefetch, arka plan sekmesi veya link önizleme botu da "okundu" sayılırdı. Zaman damgaları ham ISO 8601 olarak taşınır ve **istemcide**, kullanıcının kendi saat diliminde render edilir (profildeki timezone alanı, yoksa tarayıcının kendi dilimi).

**Yetenek eşleştirme ve öneri.** Bir görev için aday havuzunu skorlar ve her skoru gerekçesiyle birlikte döndürür. Motorun ne olduğu ve ne olmadığı [Dürüstlük notları](#dürüstlük-notları) bölümünde.

**İki dilli arayüz (TR + EN).** Arayüzün tamamı `react-i18next` üzerinden geçer ve üst çubukta bir dil seçici durur (`resources/js/Components/LanguageSwitcher.jsx`, yerleştiren `Layouts/Partials/HeaderBar.jsx`). Başlangıç dili ayarlanmış değil, algılanmıştır: önce `localStorage`'ta saklanmış bir seçim, sonra tarayıcının kendi dili (`navigator`), geri kalan her durumda `en`'e düşülür — İngilizce paket her anahtarı taşıdığı garanti edilen pakettir. Seçilen dil `localStorage`'a geri yazılır. Çeviriler özellik alanına göre 13 namespace'e bölünmüştür (`common`, `layout`, `sprints`, `chat`, `vault` ve diğerleri); her biri `resources/js/i18n/locales/{en,tr}/` altında tek bir JSON dosyasıdır, böylece farklı alanları çeviren iki kişi aynı dosyaya hiç dokunmaz. Kurallar, anahtar isimlendirmesi ve yeni dil ekleme: **`docs/I18N.md`**.

**Gelişim indeksi (growth).** Kullanıcının son 30 günlük tamamlanan iş hacmini, ondan önceki 30 günle karşılaştırır. **Bilinen kusur:** hesap şu anda `cards.updated_at` üzerinden yapılıyor ve o kolon her düzenlemede eziliyor — yani başlığı bugün düzeltilen eski bir kart "bugün tamamlanmış" sayılabiliyor (`app/Http/Controllers/Api/AiInsightsController.php`). Okuması gereken kolon `cards.completed_at`'tir — bir kart `done`'a İLK girdiğinde tek seferlik damgalanır — ve o kolon artık şemada var; ama hesap henüz ona taşınmadı. Kusur **`docs/PROGRESS.md`, Bilinen engeller #39**'da izleniyor; güncel satır numaraları orada.

## Hızlı başlangıç

Tek gereksinim **Docker** (Compose v2 ile). Yerel PHP, Node veya Python kurulumu gerekmez — ve zaten yeterli olmazdı: `vendor/` PHP ≥ 8.4 istiyor, imaj bunu sağlıyor.

### 1. Ön koşul: `AI_ENGINE_SECRET`

**`docker compose` bu değişken olmadan hiç ayağa kalkmaz.** Compose dosyası onu `${AI_ENGINE_SECRET:?AI_ENGINE_SECRET must be set}` ile zorunlu kılıyor; tanımlı değilken `docker compose config` bile render edilmiyor:

```
error while interpolating x-laravel-env.AI_ENGINE_SECRET: required variable AI_ENGINE_SECRET is missing a value: AI_ENGINE_SECRET must be set
```

Bu bilinçlidir. Sır, Laravel ile FastAPI arasındaki HMAC-SHA256 imzasının paylaşılan anahtarıdır. Boş bırakılsaydı Laravel imza başlıklarını hiç göndermez, motor da her isteğe 401 dönerdi — yani özellik sessizce ölürdü. Bunun yerine yığın hiç başlamıyor (bkz. `docs/adr/0003-ai-servisi-hmac-guvenlik-modeli.md`).

`.env.example`'da anahtar **boş bir yer tutucu** olarak duruyor (`AI_ENGINE_SECRET=`); gerçek sır depoya yazılmaz.

```bash
# 1) .env dosyasını oluştur
cp .env.example .env

# 2) Rastgele bir sır üret ve .env'e yaz (32 bayt, hex)
openssl rand -hex 32
# çıktıyı .env içindeki AI_ENGINE_SECRET= satırının sağına yapıştır
```

`openssl` yoksa aynı işi Docker içindeki PHP de yapar:

```bash
docker run --rm php:8.4-cli php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Aynı değer hem Laravel'e hem `ai-engine`'e gider; Compose ikisini de tek bir `.env` satırından besler, elle iki yerde senkron tutmak gerekmez.

### 2. Yığını başlat

```bash
docker compose up -d
```

İlk açılış bağımlılıkları konteyner içinde kurar ve birkaç dakika sürer. `vendor/`'ü **yalnızca `app` servisi** sağlar (diğer PHP servisleri onu bekler); `node_modules`'ü ise `vite` servisi `npm ci` ile kurar. `node_modules` bilerek anonim bir volume'da tutulur — aksi hâlde host'un Windows için derlenmiş kopyası, Linux için derlenmiş native ikilileri (rollup/esbuild) gölgelerdi.

### 3. Migration'ı çalıştır

**Migration otomatik koşmaz — bilinçli olarak.** MySQL konteyneri `inertia` veritabanını **boş** oluşturur; şemayı siz kurarsınız. Bir konteyner yeniden başlatması şema değiştirmemelidir.

```bash
docker compose exec -T app php artisan key:generate
docker compose exec -T app php artisan migrate
docker compose exec -T app php artisan storage:link
```

> `php artisan key:generate` `.env` dosyasına `APP_KEY` yazar. **Zaten dolu bir kurulumda tekrar çalıştırmayın:** anahtar değişince mevcut oturumlar ve şifrelenmiş değerler çözülemez hâle gelir. Üreteceği değeri yazmadan görmek için `php artisan key:generate --show` kullanın.

### 4. Doğrula

```bash
curl http://localhost:8000/health     # Laravel: database / cache / queue / ai_engine
curl http://localhost:5000/healthz    # ai-engine: taksonomi + signing_secret_configured
```

`/health` dört kontrolü ayrı ayrı raporlar. `database` ve `cache` kritiktir — oturum sürücüsü de Redis'tir, yani ölü bir cache "kimse giriş yapamaz" demektir — ve buradaki bir arıza `503` döner. `queue` ve `ai_engine` kritik değildir: `200` + `status: "degraded"` dönerler.

Uygulama: **http://localhost:8000**

## Servisler ve portlar

Yığın MySQL, Redis, `app` (php-fpm), nginx, Vite, Reverb, bir kuyruk işçisi, bir zamanlayıcı ve FastAPI `ai-engine` servislerini koşturur. PHP servisleri (`app`, `queue`, `scheduler`, `reverb`) tek bir ortam bloğunu paylaşır; böylece bir web isteği, bir kuyruk işi ve zamanlanmış bir komut aynı dünyayı görür.

| Servis | Host | Konteyner | Not |
|---|---|---|---|
| nginx (uygulama) | **8000** | 80 | Tarayıcı buraya bağlanır |
| Vite (dev sunucusu / HMR) | **5174** | 5174 | Host ve konteyner portu bilerek **aynı** |
| Reverb (WebSocket) | **8080** | 8080 | |
| ai-engine (FastAPI) | **5000** | 5000 | |
| MySQL | **3307** | 3306 | |
| Redis | **6380** | 6379 | |

**Portlar neden kaydırılmış?** Varsayılanlar bu geliştirme makinesinde zaten dolu:

- **3306** host'un **XAMPP MySQL**'inde — bu yüzden 3307.
- **6379** yerel bir Redis'te — bu yüzden 6380.
- **5173** başka bir yerel projede (`C:\dev\SIGMA-CRM`) — bu yüzden 5174. Windows'ta `localhost` önce `::1`'e çözüldüğü için, çakışma hâlinde tarayıcı IPv6 yolundan **öteki projenin** dev sunucusuna ulaşır ve bizim `resources/js/app.jsx`'imiz için 404 alır. Teşhisi berbat bir hatadır.

Vite'ta host ve konteyner portunun **aynı** olması da bir zorunluluk: `public/hot`, dev sunucusunun konteyner *içinde* dinlediği portu yazar ve tarayıcı o değeri harfiyen okur. `5174:5173` gibi bir eşleme 5174'te yayın yapıp hot dosyasında 5173 yazardı.

Gerekçelerin tamamı `docker-compose.yml`'in başındaki yorum bloğunda ve `docs/adr/0005-docker-ilk-faz.md`'de.

## Mimari

Servis seviyesinde akış:

```mermaid
flowchart LR
    B["Tarayıcı<br/>React 19 + Inertia 3"]

    subgraph web ["Web katmanı"]
        N["nginx<br/>:8000"]
        P["php-fpm<br/>Laravel 13"]
        V["vite<br/>:5174 HMR"]
        R["reverb<br/>:8080 WebSocket"]
    end

    subgraph workers ["Arka plan"]
        Q["queue<br/>queue:work"]
        S["scheduler<br/>schedule:work"]
    end

    subgraph data ["Veri"]
        M[("MySQL<br/>:3307")]
        C[("Redis<br/>:6380")]
    end

    A["ai-engine<br/>FastAPI :5000"]

    B -->|"HTTP / Inertia"| N
    B -->|"modüller + HMR"| V
    B -->|"WebSocket"| R
    N -->|"FastCGI :9000"| P
    P -->|"broadcast"| R
    P --> M
    P -->|"cache · session · queue"| C
    P -->|"HTTP + HMAC-SHA256"| A
    S -->|"Schedule::job"| C
    Q -->|"iş çeker"| C
    Q --> M
    Q -->|"skill decay · sprint expiry · vault sweep · backup"| M
```

Okuma notları:

- **Tarayıcı hiçbir zaman `ai-engine` ile konuşmaz.** Motoru yalnızca php-fpm çağırır ve her çağrı HMAC-SHA256 ile imzalıdır. Servisteki CORS katmanı bu yüzden daraltılmadı, **silindi** — burada meşru bir tarayıcı origin'i diye bir şey yok.
- **Motor opsiyonel bir bağımlılıktır.** İstemcide jitter'lı retry ve devre kesici var; motor düştüğünde uygulama render etmeye devam eder, öneriler "kullanılamıyor" olarak gösterilir.
- **`scheduler` iş yürütmez, iş kuyruğa atar** (`Schedule::job`); işi `queue` servisi çeker. Zamanlanmış işler: sprint expiry (15 dakikada bir), skill decay (saatlik), yetim vault dosyası taraması (günlük 03:15, **kuru çalışma**) ve veritabanı yedeği (günlük 02:30).
- **Redis üç işi birden yapar** — önbellek, kuyruk ve oturum. İstemci `predis` (saf PHP; `phpredis` eklentisi kurulu değil). Gerekçe: `docs/adr/0001-redis-queue-cache-session.md`.

> Diyagram bilerek **servis seviyesinde** tutulmuştur. Kart durum makinesi ve ölü board katmanının düşürülmesi o zamandan beri indi (`database/migrations/2026_08_26_130000_add_status_and_completed_at_to_cards_table.php` ve `..._140000_drop_dead_board_layer.php`), ama burada yine de tablo/ilişki seviyesinde bir şema anlatılmaz — bir kolon listesi yazıldığı gün bayatlamaya başlar. Şemanın tek güvenilir kaynağı `database/migrations/`'dır; katman seviyesindeki görünüm `docs/ARCHITECTURE.md`'dedir.

## Geliştirme

### Testler

Dört ayrı paket var. E2E dışındakilerin hepsi Docker içinde koşar; E2E host'ta.

```bash
# PHP — Pest / PHPUnit
docker compose exec -T app php artisan test

# JavaScript — Vitest + Testing Library
docker compose exec -T vite npm run test

# Python — pytest
docker compose exec -T ai-engine python -m pytest -q
```

(Bu README yazılırken sayılar sırasıyla 447, 113 ve 126 testti; hepsi yeşil. İş ilerledikçe sayılar oynar.)

**E2E — Playwright.** Host'ta koşar, çünkü gerçek bir tarayıcıya ihtiyacı var. `playwright.config.js`'te bilerek `webServer` girdisi yok: kendi sunucusunu başlatmaz, **zaten ayakta olan yığına** bağlanır.

```bash
npx playwright test
```

(`package.json` aynı iş için `npm run e2e`, etkileşimli mod için `npm run e2e:ui` kısayollarını da tanımlar.)

Ön koşullar:

1. Yığın ayakta olmalı (`docker compose up -d`), uygulama `http://localhost:8000`'de ve Vite `public/hot`'un işaret ettiği portta yanıt vermeli.
2. Testlerin giriş yaptığı **özel bir kullanıcı** veritabanında bulunmalı (`e2e/support/test-user.js` bu kimlik bilgilerinin tek kaynağıdır). Oluşturma komutu ve hangi seeder'ın çalıştırılabilir olduğu **`e2e/README.md`**'de.

İlk koşumda `globalSetup` sayfaları önden ısıtır — Vite dev modunda modülleri istendikçe derliyor ve soğuk önbellekte bu dakikalar sürebiliyor. Bu maliyet bir kez, en başta ödenir.

### Kalite komutları

```bash
# PHP
docker compose exec -T app composer lint        # Pint (--test; hiçbir dosyayı yazmaz)
docker compose exec -T app composer analyse     # PHPStan/Larastan level 5 + baseline

# JavaScript
docker compose exec -T vite npm run typecheck     # tsc --noEmit
docker compose exec -T vite npm run lint          # ESLint
docker compose exec -T vite npm run format:check  # Prettier (yalnızca kontrol)

# Python
docker compose exec -T ai-engine ruff check .
docker compose exec -T ai-engine ruff format --check .
docker compose exec -T ai-engine mypy app
```

Üç JavaScript adımının üçü de CI kapısıdır; sırada ilk olan `typecheck` (`.github/workflows/ci.yml`). Yazan karşılıkları `composer.json` ve `package.json`'da tanımlı: `composer lint:fix` (Pint) ve `npm run format` (Prettier).

### PHPStan'in sonuç önbelleği bayat sonuç oynatabilir

PHPStan bir **sonuç önbelleği** tutar. Bu önbellek bir kez gerçek bir hatayı sakladı: Laravel 13 yükseltmesinden sonra Larastan daha önce çözemediği model özelliklerini çözebilir hâle geldi, bu yüzden baseline girdileri eşleşmeyi bıraktı — ama **yerelde her şey yeşil görünüyordu**, çünkü önbellek yükseltme öncesi sonuçları oynatıyordu. Hata yalnızca CI'da, temiz önbellekle ortaya çıktı (commit `8f318f6`).

Yerel yeşil ile CI kırmızısı ayrıştığında ilk yapılacak şey:

```bash
docker compose exec -T app ./vendor/bin/phpstan clear-result-cache
docker compose exec -T app composer analyse
```

`phpstan.neon`'da `reportUnmatchedIgnoredErrors` açık kalır — bayatlamış bir baseline girdisini yakalayan sinyal tam olarak odur.

## Proje yapısı

| Yol | İçerik |
|---|---|
| `app/Actions/`, `app/Services/` | İş mantığı. Controller'lar ince kalır; her iş tek sorumluluklu bir action ya da servistedir (`AiEngine/`, `Dashboard/`, `Gamification/`, `Sprints/`, `Vault/`). |
| `app/Policies/`, `app/Providers/` | Yetkilendirme. Model bağlı kurallar Policy'de, modelsiz yetenekler Gate'te. |
| `app/Jobs/`, `routes/console.php` | Zaman motorları: sprint expiry, skill decay, yetim dosya taraması, yedekleme. Hepsi zamanlanmış ve idempotent. |
| `app/Events/` | Gerçek zamanlı olaylar (`MessageSent`, `MessagesRead`, `SprintUpdated`). |
| `app/Logging/` | Yapılandırılmış JSON log ve uçtan uca `request_id` korelasyonu. |
| `resources/js/Pages/` | Inertia + React sayfaları (`Sprints/`, `Chat/`, `Dropbox/`, `Admin/`, `Profile/`, `Workspaces/`). Aşırı büyümüş beş sayfa/layout dosyası tek sorumluluklu bileşenlere bölündü; parçalar sayfanın yanında birlikte konumlanan bir `Partials/` dizininde (`Pages/Sprints/Partials/`, `Pages/Admin/Partials/`, `Pages/Profile/Partials/`, `Layouts/Partials/`) ya da yeniden kullanılabilir oldukları yerde `Components/AiInsights/` ve `Components/Dashboard/` altında durur. Öncesi/sonrası tablosu `docs/PROGRESS.md`'de. |
| `resources/js/types/` | Paylaşılan TypeScript tipleri: serileşmiş model şekilleri, Inertia sayfa propları ve JSON uç yanıtları. `tsconfig.json` `.ts` için `strict`; `allowJs` + `checkJs: false` sayesinde `.jsx` dosyaları derlenir ama denetlenmez (`docs/TYPESCRIPT.md`). |
| `resources/js/i18n/` | i18next yapılandırması ve dil paketleri — `locales/en/` ile `locales/tr/` altında namespace başına bir JSON dosyası (`docs/I18N.md`). |
| `ai-engine/` | FastAPI servisi: `app/core/`, `app/schemas/`, `app/services/`, `app/routers/`, `app/middleware/`, `data/skill_aliases.yaml`, `eval/`. |
| `e2e/` | Playwright smoke ve regresyon testleri (host'ta koşar). |
| `docker/`, `Dockerfile`, `docker-compose.yml` | Yığın tanımı. Dockerfile'ın `dev` ve `prod` hedefleri var. |
| `docs/` | Mühendislik belgeleri (aşağıda). |

## Dürüstlük notları

Bu bölüm README'nin en önemli kısmıdır. Aşağıdakiler ürünün kendisi hakkında yanlış anlaşılmaya en açık iki iddiadır. İkisi de ölçülmüştür ve ikisi de yumuşatılmamıştır.

### 1. "AI motoru" bir makine öğrenmesi modeli değildir

`ai-engine/`, kural tabanlı ve **deterministik** bir skorlayıcıdır. Skor dört bileşenin ağırlıklı ortalamasıdır — yetenek kapsamı, seviye uyumu, tazelik ve TF-IDF metin benzerliği — ve ağırlıklar veriden öğrenilmiş değildir. Gerekçelendirilerek elle seçilmişlerdir.

Üretilen sayı bir **olasılık değil, bir uyum endeksidir**. "80 = %80 başarı şansı" gibi bir cümle kurulamaz, çünkü kalibre edilecek tek bir tamamlanmış atama kaydı bile yok. Formülün tamamı, her ağırlığın gerekçesi ve değerlendirme sonuçları: **`docs/MATCHING.md`**. Model neden eğitilmediği ve hangi eşikte eğitileceği: **`docs/adr/0002-kural-tabanli-skorlama-ml-degil.md`**.

### 2. Sohbet uçtan uca şifreli değildir

Mesajlar **taşınırken** TLS ile korunur ve `messages.body` artık **at-rest** şifrelidir — `Message::casts()` Laravel'in `encrypted` cast'ini uygular, yani bir veritabanı dökümü ya da yanlış paylaşılmış bir yedek metni değil, MAC'li bir zarf gösterir. Anahtar `APP_KEY` olduğu için bu koruma yalnızca veritabanına erişip uygulama anahtarına erişemeyen tarafa karşıdır.

Bu **uçtan uca şifreleme değildir** ve iddianın hiçbir yanı yumuşatılmamıştır: sunucu her mesajı düz metin görür, çünkü onu şifreleyen, çözen ve yayına düz metin koyan da sunucudur. Arayüzdeki rozet bu yüzden hâlâ "Encrypted" değil **"TLS Secured"** yazar. E2E şifrelemenin tasarımı, maliyeti ve neden uygulanmadığı: **`docs/E2E-DESIGN.md`** ve **`docs/adr/0004-uctan-uca-sifreleme-yok.md`**.

## Belgeler

| Dosya | İçerik |
|---|---|
| `docs/PROGRESS.md` | Nerede kalındı, hangi kararlar verildi, hangi engeller açık. **Her oturumun başında okunur.** |
| `docs/ROADMAP.md` | Planlı iş kalmadı — faz programı kapandı. Her fazın kapsamının neden öyle çizildiğinin kaydı ve **"Değerlendirildi, yapılmayacak"** tablosu olarak duruyor. |
| `docs/AUDIT.md` | Mühendislik denetim raporu: bulgular, kanıtlar ve faz eşlemesi. |
| `docs/ARCHITECTURE.md` | Bu README'nin bir kademe altı: katmanlar, veri akışı ve her birinin neden öyle olduğu. |
| `docs/API.md` | HTTP yüzeyinin tamamı: rotalar, yetkilendirme modeli, JSON istek/yanıt şekilleri, ai-engine HMAC sözleşmesi, broadcast kanalları, hata biçimleri ve rate limit'ler. |
| `docs/MATCHING.md` | Eşleştirme servisinin sözleşmesi: imzalama protokolü, skorlama formülü, ağırlıkların gerekçesi, değerlendirme sonuçları. |
| `docs/TYPESCRIPT.md` | Bugün ne tipli, ne bilinçli olarak tipsiz ve geri kalanın göç planı. |
| `docs/I18N.md` | i18n kuralları: namespace'ler, anahtar isimlendirmesi ve yeni dil ekleme. |
| `docs/E2E-DESIGN.md` | Uçtan uca şifreleme tasarımı, maliyeti ve **uygulanmama** tavsiyesi. |
| `docs/adr/` | Mimari karar kayıtları — kabul edilenler **ve reddedilenler**. |
| `e2e/README.md` | Playwright ön koşulları ve test kullanıcısının oluşturulması. |

## Katkı rehberi

- **Commit formatı: [Conventional Commits](https://www.conventionalcommits.org/).** `feat:`, `fix:`, `refactor:`, `test:`, `chore:`, `docs:`, `style:`, `ci:`. Commit gövdesi *ne* değiştiğini değil **neden** değiştiğini anlatır — bu depodaki faz commit'leri örnek alınabilir.
- **Kod içi yorumlar İngilizce.** Sınıf/metot docblock'ları, satır içi açıklamalar, test adları — hepsi İngilizce.
- **Dokümantasyon Türkçe.** `docs/` altındaki belgeler, ADR'ler ve bu README'nin Türkçe hâli Türkçe yazılır. İstisna: `docs/MATCHING.md` bir **servis sözleşmesi** olduğu için İngilizce.
- **Kullanıcıya görünen UI metinleri** mevcut dil yapısını korur.
- Geriye dönük uyumsuz bir değişiklik gerekiyorsa önce sorulur veya açıkça işaretlenir.
- **Mimari bir karar verdiyseniz `docs/adr/` altına yazın** — özellikle bir fikri **reddettiyseniz**. Gerekçesi kaybolan bir ret, altı ay sonra "yeni fikir" olarak geri gelir.

## Lisans

MIT — bkz. [`LICENSE`](LICENSE).
