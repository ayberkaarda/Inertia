# Mimari

Bu belge README'nin bir kademe altında durur. README servis seviyesinde bir
diyagram taşır ("hangi konteyner var, hangi porttan konuşuyor"); burada
**katmanlar**, **veri akışı** ve **neden öyle olduğu** anlatılır.

Belgenin geç yazılması bilinçliydi: kart durumu iki değerli `is_completed`
bayrağından üç durumlu bir durum makinesine taşınırken ve ölü board katmanı
düşerken veri modeli hareket hâlindeydi. O faz indi
(`database/migrations/2026_08_26_130000_add_status_and_completed_at_to_cards_table.php`,
`2026_08_26_140000_drop_dead_board_layer.php`), model oturdu, belge şimdi
yazılabilir.

**Tekrar etmediği yerler — oraya bakın:**

| Konu | Kaynak |
|---|---|
| Şema (tablolar, kolonlar, indeksler) | `database/migrations/` — **tek gerçek kaynak**. Burada kolon listesi yok; bir kolon listesi yazıldığı gün bayatlamaya başlar. |
| Skorlama formülü, imza protokolü, değerlendirme sonuçları | `docs/MATCHING.md` |
| Uçtan uca şifreleme tasarımı ve neden yapılmadığı | `docs/E2E-DESIGN.md`, `docs/adr/0004-uctan-uca-sifreleme-yok.md` |
| Kararlar (kabul edilenler **ve reddedilenler**) | `docs/adr/` |
| Denetim bulguları ve kanıtları | `docs/AUDIT.md` |
| Kurulum, portlar, komutlar | `README.md` / `README.tr.md` |

**Dürüstlük notu (README'deki ile aynı, yumuşatılmadan):** `ai-engine` bir
makine öğrenmesi modeli **değildir**, kural tabanlı deterministik bir
skorlayıcıdır; sohbet uçtan uca şifreli **değildir** — sunucu her mesajı düz
metin olarak işler. `messages.body` bunun dışında durağan hâlde (at-rest)
`APP_KEY` altında şifrelidir (`app/Models/Message.php:59-65` — `casts()`'te
`'body' => 'encrypted'`); bu, uçtan uca şifrelemenin yerini tutmaz (bkz. §6.2).
Bu belge bu gerçeklerin üzerine bir mimari kurmaz.

---

## 1. Servis topolojisi

Dokuz konteyner. README hangisinin hangi porta baktığını anlatıyor; buradaki
fark **bağımlılık yönü** ve **kritiklik**: hangisi düşerse ne olur.

Kritiklik uydurma bir sınıflandırma değil, `/health` ucunun fiilen uyguladığı
ayrımdır (`config/health.php:87-92`): kritik bir bağımlılık düşerse uç `503`,
kritik olmayan düşerse `200` + `status: "degraded"` döner
(`app/Http/Controllers/HealthController.php:94`, `:106`).

| Servis | Ne yapar | Neye bağımlı | Düşerse |
|---|---|---|---|
| `mysql` | Kalıcı veri | — | **Toplam kesinti.** `/health` `database` → **kritik** (`config/health.php:88`). Oturum açmış hiçbir sayfa render edilemez. |
| `redis` | Cache + queue + session (üçü birden) | — | **Toplam kesinti.** `/health` `cache` → **kritik** (`config/health.php:89`). Session sürücüsü de Redis olduğu için "yavaşlarız" değil, "kimse giriş yapamaz" demektir; gerekçe `config/health.php:56-68`, karar `docs/adr/0001-redis-queue-cache-session.md`. |
| `app` (php-fpm) | Laravel: HTTP + Inertia + JSON API | mysql (healthy), redis (healthy) | Site erişilemez. Ayrıca ilk açılışta `vendor/`'ü sağlayan **tek** servistir (`docker-compose.yml:182-189`, `COMPOSER_INSTALL_ON_BOOT`), diğer PHP servisleri onu bekler. |
| `nginx` | HTTP ön uç, FastCGI :9000 | app (`depends_on`, `docker-compose.yml:201-202`) | Site erişilemez. Kendi durumu `/health`'te ölçülmez — ölçen zaten odur. |
| `vite` | Dev sunucusu / HMR | — (Laravel'e bağımlı değil) | **Yalnızca geliştirmede.** `public/hot` bir porta işaret ederken dev sunucusu yoksa varlıklar yüklenmez; prod imajında derlenmiş varlıklar kullanılır. Uygulama mantığının hiçbiri buradan geçmez. |
| `reverb` | WebSocket sunucusu | mysql, redis, app (`docker-compose.yml:261-267`) | **Kısmi bozulma.** Sayfalar açılır, veriler doğrudur; canlı güncelleme durur. Kullanıcı elle yenileyerek aynı veriyi görür — çünkü yayınlar veri değil **tetikleyici** taşır (bkz. §4). `/health`'te ölçülmez. |
| `queue` | `queue:work` | mysql, redis, app | **Kısmi bozulma.** Zaman motorları (sprint expiry, skill decay, yetim tarama, yedek) işlemez; senkron istek yollarının tamamı çalışır. `/health` `queue` → **kritik değil** (`config/health.php:90`): örnekleri rotasyondan çıkarmak birikmiş kuyruğu daha hızlı boşaltmaz, yalnızca kullanıcıya kalan kapasiteyi düşürür. |
| `scheduler` | `schedule:work` | mysql, redis, app | Yukarıdakinin tetikleyicisi. **İş yapmaz, iş kuyruğa atar** (`Schedule::job`, `routes/console.php:35-60`); işi `queue` yürütür. |
| `ai-engine` | FastAPI öneri servisi | — (Laravel'e bağımlı **değil**; bağımlılık tek yönlü) | **Özellik kesintisi, site kesintisi değil.** `/health` `ai_engine` → **kritik değil** (`config/health.php:91`). Gerekçe `config/health.php:79-85`: bir özellik arızası yüzünden `503` dönmek, yük dengeleyicinin bütün sağlıklı web örneklerini boşaltmasına yol açar ve özellik kesintisini site kesintisine çevirir. |

Okuma notları:

- **Bağımlılık tek yönlüdür: Laravel → ai-engine.** Motor Laravel'i hiç
  çağırmaz, veritabanını görmez. `docker-compose.yml:104` yalnızca
  `AI_ENGINE_URL` tanımlar; ters yönde bir adres yoktur. Tarayıcı da motora
  hiç bağlanmaz — bu yüzden serviste CORS katmanı daraltılmadı, **silindi**.
- **`AI_ENGINE_SECRET` compose seviyesinde zorunludur** (`:?` ile,
  `docker-compose.yml:112` ve `:317`): iki uca da aynı `.env` satırından
  beslenir. Boş bırakılırsa Laravel imza başlıklarını hiç göndermez ve her
  çağrı 401 alır — yani özellik sessizce ölürdü. Bunun yerine yığın hiç
  ayağa kalkmaz. Karar: `docs/adr/0003-ai-servisi-hmac-guvenlik-modeli.md`.
- **`/health` uca `web` middleware yığınını taşımaz** (`bootstrap/app.php:31-48`).
  `web` bir oturum açar, oturum sürücüsü Redis'tir; Redis öldüğü anda uç
  cevap veremez hâle gelir ve operatör "redis down" yerine "500" öğrenir.
  Aynı gerekçeyle `throttle:` de yoktur: hız sınırlayıcı, teşhis edilmek
  istenen cache deposunun üzerinde durur. Laravel'in kendi `/up`'ı
  (`bootstrap/app.php:18`) dokunulmadan bırakıldı — o bir **liveness**
  probu, `/health` bir **readiness** probudur.
- **`ai_engine` probu bilerek imzasızdır** (`HealthController.php:264-273`):
  motorun `/healthz` yolu `UNSIGNED_PATHS` içindedir
  (`ai-engine/app/core/constants.py:25`). İmzalı bir prob "süreç ayakta ama
  yanlış yapılandırılmış" ile "süreç yok" durumlarının ikisinde de 401
  döner ve bu ayrımı asla yapamaz. Prob ayrıca `signing_secret_configured`
  alanına bakar (`HealthController.php:294-296`): motor ayakta ama sırrı
  yoksa her imzalı çağrı 401 alıyordur, bunu yeşil raporlamak tam bir
  özellik kesintisini gizlerdi.

---

## 2. Laravel içindeki katmanlar

Zincir: **Controller → FormRequest → Action/Service → Model**, kenarda
**Policy/Gate**, **Observer**, **Job**.

Kuralın nerede yaşadığı rastgele değil; her katmanın tek bir sorusu var:

| Katman | Cevapladığı soru | Örnek |
|---|---|---|
| Middleware | "Bu istek genel olarak geçebilir mi?" | `ObserverMiddleware:11-33` — observer rolü GET dışına çıkamaz (logout ve `chat.store` istisna). `AssignRequestId:32` — her isteğe korelasyon kimliği, global yığında **ilk** (`bootstrap/app.php:55`). |
| Controller | "Yetki → doğrulama → hangi Action → hangi yanıt?" | `SprintController` docblock'u kuralı yazıyor: `app/Http/Controllers/SprintController.php:31` — *"Controller'ın tek işi kaldı: YETKİ -> DOĞRULAMA -> ACTION -> YANIT."* |
| Policy / Gate | "Bu kullanıcı bu **kayda** ne yapabilir?" | `CardPolicy:44-56`, `SprintFilePolicy:31-34` |
| FormRequest | "Girdi şekli geçerli mi?" | `StoreSprintTaskRequest:24-30` |
| Action | "İşin kendisi" — dallanma, birden çok yazma, aggregate dışına taşan yan etki | `app/Actions/Tasks/CompleteTaskAction.php` |
| Service | Yeniden kullanılan alan mantığı ve dış sistem adaptörleri | `app/Services/Gamification/`, `app/Services/AiEngine/`, `app/Services/Vault/` |
| Model | Değişmezler (invariant) — modelden geçen her yazmada doğru kalması gereken şeyler | `app/Models/Card.php:105-130` |
| Observer | "Bu yazma olduğunda başka nerede iş var?" — çağıranı bilmeyen yan etkiler | `app/Observers/DashboardCacheObserver.php:34` |
| Job | Zaman motorları ve uzun süren iş | `app/Jobs/` + `routes/console.php` |

### Yetkilendirme Policy'lerde

Model'e bağlı her kural Policy'dedir; Gate yalnızca **argümansız**, salt rol
kontrolü olan yetkiler için kaldı — çünkü Laravel Policy çözümlemesini
ability'nin ilk argümanındaki modele göre yapar, argüman yoksa bir Policy'ye
karşılık gelemez (`app/Providers/AppServiceProvider.php:42-49`).

- `create-sprint`, `assign-tasks`, `manage-users`, `create-task` → Gate
  (`AppServiceProvider.php:78-97`). Hiçbiri Eloquent örneği almaz.
- `edit-task`, `delete-task`, `complete-task` → `CardPolicy`. Gate ability
  adını camelCase'e çevirip Policy'yi bulduğu için controller'daki
  `Gate::authorize('edit-task', $card)` çağrıları değişmedi
  (`AppServiceProvider.php:99-105`).
- Tek istisna kayıt altında: `complete-task` **argümansız** da
  çağrılabildiği için Gate tanımı korundu, ama kuralı kendisi taşımıyor —
  doğrudan Policy'ye devrediyor (`AppServiceProvider.php:111-113`). Mantık
  tek yerde.
- `CardPolicy::completeTask()` (`:44-56`) tamamlamayı ödül motoruna bağlı
  olduğu için dar tutar: observer asla, admin her zaman, diğerleri yalnızca
  karta atanmışsa **veya** kartı kendisi oluşturmuşsa.
- Vault yetkisi bir **sorgu** olarak tanımlı: `SprintFilePolicy::accessibleSprints()`
  (`:31-34`) bir `Builder` döndürür. Sebep listelemedir — `index()` satır
  satır Policy çağıramaz, ama `view()`/`create()` aynı sorguyu tek sprint'e
  daraltarak kullanır, böylece "yalnızca sprint'in görevlerinde yer alan
  kullanıcı erişir" kuralının üç ayrı yazımı tek yazıma indi.
- Kanal yetkilendirmesi de kuralı tekrar etmez: `routes/channels.php:19`
  `Gate::forUser($user)->allows('view', $conversation)` ile aynı
  `ConversationPolicy::view()`'a (`:25`) gider.

### İş mantığı Action'larda

Action ölçütü controller docblock'unda yazılı (`SprintController.php:37-41`):
**dallanma, birden çok yazma ya da aggregate dışına taşan yan etki.** Tek
satırlık saf CRUD (`update`, `destroy`, `assign`) controller'da kaldı — onlar
için Action yalnızca dolaylılık olurdu.

Action'larda **yetkilendirme yoktur**, ve bu bilinçlidir
(`CompleteTaskAction.php:20-22`): gate controller'da çağrılır, böylece
Action'ı çağıran her yer (job, konsol komutu, test) yetki kararını kendi
bağlamında verir.

İki Action'ın iş bölümü, durum makinesinin nasıl yaşadığını gösteriyor:

- `ChangeTaskStatusAction` (`:35-59`) yalnızca **geçişin meşru olup
  olmadığına** bakar: aynı duruma geçiş sessiz no-op (`:41`, çift tıklama
  403 üretmemeli), izinsiz geçiş `HttpException(403)` (`:45-47`).
- `done`'a giden yol `CompleteTaskAction`'a devredilir (`:49-51`): rozet +
  XP + broadcast'in **tek sahibi** orasıdır.
- `done` terminaldir (`Card::ALLOWED_TRANSITIONS`, `app/Models/Card.php:59-63`).
  Gerekçe kozmetik değil: XP motoru monotondur ve rozet her çağrıda
  `expires_at` tazeler; telafi fonksiyonu olmadan geri geçiş bir XP pompası
  olurdu.

### Değişmezler Model'de

`Card::booted()` (`app/Models/Card.php:105-130`) tek bir sözleşmeyi korur:

> `status === done` ⟺ `is_completed === true` ⟺ `completed_at !== null`

`status` verilmişse o kazanır, yalnızca `is_completed` verilmişse eski yol
kabul edilir ve `status` ona uydurulur (`:111-120`). `completed_at` yalnızca
`done`'a **ilk** girişte damgalanır, zaten doluysa asla tazelenmez
(`:122-128`) — ve bilerek `fillable` **değildir** (`:77-79`), çünkü dışarıdan
enjekte edilebilseydi lead time ölçümü ilk günden yalan olurdu.

### Zaman motorları Job'larda

Bu işlerin üçü de eskiden **istek güdümlüydü** — `SprintController::index` ve
`Api\DashboardController::index` içinde kopyalanmış hâlde her GET'te
çalışıyordu; kimse o sayfaları açmazsa hiçbir sprint expire olmuyordu
(`app/Jobs/ExpireSprintsJob.php:12-17`). Artık scheduler tetikler
(`routes/console.php:35-60`), `queue` yürütür.

| Job | Sıklık | İdempotenlik nasıl sağlanıyor |
|---|---|---|
| `ExpireSprintsJob` | 15 dk (`routes/console.php:35-38`) | Koşullu UPDATE: `whereIn('status', EXPIRABLE_STATUSES)` koşulu hem seçimde hem UPDATE'te tekrarlanır (`:76-88`), bir kez `expired` olan satır ikinci koşumda hiç eşleşmez. |
| `ApplySkillDecayJob` | Saatlik (`:43-46`) | Satır satır **compare-and-swap**: okunan `proficiency_level` ve "expires_at hâlâ geçmiş mi" koşulu WHERE'e eklenir, böylece araya giren bir level-up yazması ezilmez (`ApplySkillDecayJob.php:20-41`). `WithoutOverlapping` yalnızca yük azaltma katmanıdır, doğruluk garantisi değildir. |
| `SweepOrphanVaultFilesJob` | Günlük 03:15, **kuru çalışma** (`:57-60`) | Varsayılan `$delete = false`: zamanlanmış koşum hiçbir şey silmez, log'a rapor yazar. Silme bilinçli bir insan kararıdır. |
| `BackupDatabaseJob` | Günlük 02:30 | Yedek her zaman tarayıcıdan **önce** koşar (`routes/console.php:72-77`, `:90-91`). |

Her ikisi de `->onOneServer()` taşır: global yazma yapıyorlar ve çok sunuculu
kurulumda aynı dakikada yalnızca biri tetiklemeli. Kilit atomik cache sürücüsü
ister; bu projede `CACHE_STORE=redis` olduğu için uygun (`routes/console.php:24-27`).

Kuyruğa atılan iş korelasyon kimliğini kaybetmez: `Context` iş yüküyle
serileşir, hiçbir şey devralınmadıysa işin kendi uuid'si kimlik olur
(`bootstrap/app.php:85-109`) — bu değer `failed_jobs` tablosuna yazılan
değerin aynısıdır, yani bir hata satırı ile log satırları karşılıklı
aranabilir.

---

## 3. Veri akışları

### 3.1 Görev tamamlama

Bu akış birden çok fazın kesiştiği yer: durum makinesi (Faz 8), oyunlaştırma,
önbellek geçersizleştirme (Faz 2) ve gerçek zamanlı yayın (Faz 4) aynı
istekte buluşuyor.

```mermaid
sequenceDiagram
    autonumber
    actor U as Tarayici (React)
    participant C as SprintController
    participant P as CardPolicy
    participant A as ChangeTaskStatusAction
    participant T as CompleteTaskAction
    participant M as Card (Eloquent)
    participant S as Badge + Skill servisleri
    participant D as Onbellek dinleyicileri
    participant R as Reverb

    U->>C: PATCH /tasks/:card/toggle-completion
    C->>P: Gate::authorize('complete-task', card)
    P-->>C: izin
    C->>A: invoke(card, hedef)
    A->>A: Card::canTransitionTo(mevcut, hedef)

    alt hedef = done
        A->>T: invoke(card)
        T->>T: completed_at != null veya is_completed ?
        Note over T: ILK giris degilse false doner —<br/>hicbir odul dagitilmaz, yayin yapilmaz
        T->>M: update(status = done)
        M->>M: saving(): is_completed = true,<br/>completed_at damgalanir (bir kez)
        T->>S: awardForCompletedTask (badge_user)
        T->>S: recordTaskCompletion (user_skill)
        S-->>D: pivot yazmasi -> Dashboard + Roster flush
        T->>D: SprintUpdated::dispatch()
    else todo <-> in_progress
        A->>M: update(status = hedef)
        A->>D: SprintUpdated::dispatch()
    end

    D->>D: DashboardCache::flush() (tag flush, tum kullanicilar)
    D->>R: ShouldBroadcastNow -> Channel('sprints')
    R-->>U: SprintUpdated (bos govde)
    U->>C: yeniden veri cekme istegi (router.reload / fetch)
```

Diyagramın gizlemediği yerler:

1. **Ödüllerin tek bekçisi tek bir koşuldur** (`CompleteTaskAction.php:50`):
   `$card->completed_at !== null || $card->is_completed`. Ölçüt "kart done mı"
   değil, **"daha önce hiç done olmuş mu"**dur; kalıcı izi `completed_at`
   damgasıdır. `is_completed` de kontrol edilir çünkü modeli atlayarak ham SQL
   ile yazılmış satırlarda damga hiç oluşmamış olabilir.
2. **Sıra sabittir** (`CompleteTaskAction.php:56-76`): tamamlama → rozetler →
   yetenekler → broadcast. `SprintUpdated` en sonda atılır; önce atılsaydı
   dinleyici henüz yazılmamış veriyi okuyabilirdi.
3. **XP kaynağı görevin kendi `requiredSkills`'i değil, SPRINT'in
   `required_skill` serbest metnidir** (`CompleteTaskAction.php:68-70` →
   `SprintRequirementResolver::skillIds()`). Bu, taşınan koddan devralınan bir
   davranıştır ve öyle kaldı.
4. **Rozet ve XP yazmaları pivot tablolara gider**
   (`BadgeAwardService.php:39` → `badge_user`,
   `SkillProgressionService.php:128-135` → `user_skill`). Her ikisi de
   `RosterCache`'in dinlediği tablolar arasındadır (`RosterCache.php:193`) —
   yani görev tamamlamak **roster önbelleğini de düşürür**, ama kart yazması
   üzerinden değil, yetenek/rozet yazması üzerinden. Ayrım önemli: yalnızca
   `todo ↔ in_progress` geçen bir kart roster'a dokunmaz.
5. **Yayın veri taşımaz** (`app/Events/SprintUpdated.php:20-26`): kanal
   `sprints`, gövde boş. Ön uç olayı alınca veriyi HTTP üzerinden yeniden
   çeker — sprint tahtası kısmi bir Inertia yenilemesiyle
   (`router.reload({ only: ['initialSprints'] })`,
   `resources/js/Pages/Sprints/Index.jsx:89-94`), dashboard ise kendi
   istatistik isteğini tekrarlayarak (`fetchDashboardStats()`,
   `resources/js/Pages/Dashboard.jsx:46-49`). Gerekçe §4'te.

### 3.2 AI önerisi

```mermaid
sequenceDiagram
    autonumber
    participant U as Tarayici
    participant C as AiInsightsController
    participant RC as RosterCache
    participant B as RecommendationPayloadBuilder
    participant CL as AiEngineClient
    participant CB as CircuitBreaker
    participant F as ai-engine (FastAPI)

    U->>C: POST /api/v1/ai/recommendations
    C->>C: validate: task_description, card_id?, max_candidates?
    C->>RC: remember(ai:roster:v1, 300 sn)

    alt onbellek soguk
        RC->>B: roster(User::with(skills, badges)->get())
        B-->>RC: saf dizi (Eloquent nesnesi degil)
    end

    RC-->>C: roster
    C->>C: prefilter — yalnizca havuz > 150 VE card_skill dolu ise
    C->>B: build(gorev metni, roster, card, max)
    C->>CL: recommend(payload)
    CL->>CB: isOpen()

    alt devre acik
        CB-->>CL: evet
        CL-->>C: AiEngineUnavailableException
        C-->>U: HTTP 500 — AI Server Down
    else devre kapali
        CL->>CL: json_encode TAM OLARAK BIR KEZ
        CL->>CL: X-Timestamp + X-Signature = sha256=HMAC(secret, ts + "." + body)
        CL->>F: POST /api/recommend-user
        F->>F: HMAC dogrulamasi, 300 sn tolerans, compare_digest

        alt imza gecersiz
            F-->>CL: 401 — govde yalnizca "Unauthorized"
            CL-->>C: BadResponse (4xx kalici: retry YOK, devre beslenmez)
            C-->>U: HTTP 502
        else imza gecerli
            F->>F: normalize + skorla (coverage/proficiency/freshness/text_sim)
            F-->>CL: recommendations[] + score + matched_skills + explanation
            CL->>CB: recordSuccess() — durum tamamen sifirlanir
            CL-->>C: dizi
            C->>C: rozetleri roster'dan ekle (ikinci sorgu yok)
            C-->>U: AiRecommendationResource
        end
    end
```

Akışın karar noktaları:

- **Roster önbelleği kimlik taşımaz** (`RosterCache.php:84` → `ai:roster:v1`)
  ve bu bir varsayım değil, doğrulanabilir bir olgudur: aday havuzu
  `User::with(['skills','badges'])->get()` ile kurulur
  (`AiInsightsController.php:360`) — ne `where`, ne workspace kapsamı, ne
  `auth()->id()`. İsteyen kim olursa olsun gövde birebir aynıdır. Havuz bir
  gün daraltılırsa bu anahtar şeması **o an IDOR'a döner**; `RosterCacheTest`
  o varsayımı kilitliyor ve test kırmızıya dönerse çözüm testi gevşetmek
  değil, anahtara kapsam eklemektir (`RosterCache.php:52-56`).
- **Ön filtre bir optimizasyondur, iş kuralı değil**
  (`AiInsightsController.php:265-303`). Üç koşul birden gerekir: havuz
  `PREFILTER_THRESHOLD = 150`'yi aşacak (`:56`), görevin küratre edilmiş bir
  `card_skill` listesi olacak, ve sonuç motordan beklenen aday sayısını
  karşılayacak. Karşılamıyorsa **tam havuza geri dönülür** (`:302`) — "kimse
  tam uymuyor ama en yakınları bunlar" cevabı, "cevap yok"tan iyidir.
  Eşiğin 150 olması ölçümle belirlendi, sezgiyle değil (`:41-55`,
  `docs/MATCHING.md` "Performance").
- **Gövde tam olarak bir kez encode edilir** (`AiEngineClient.php:59-64`).
  İmzalanan string ile tel üzerinden giden byte'lar aynı `$body`
  değişkenidir; `->post($url, $array)` kullanılsaydı Guzzle diziyi kendi
  JSON ayarlarıyla yeniden encode eder ve imza tutmazdı.
- **Sır yoksa imza başlıkları hiç gönderilmez** (`AiEngineClient.php:176-186`).
  Boş anahtarla üretilmiş "geçerli görünen" bir imza yalnızca yapılandırma
  eksiğini gizlerdi.
- **4xx kalıcı hatadır** (`AiEngineClient.php:112-124`): aynı gövdeyi tekrar
  göndermek aynı 4xx'i üretir, retry yoktur ve **devre kesici beslenmez** —
  cooldown bir yapılandırma hatasını iyileştirmez, yalnızca gerçek nedeni
  "motor kapalı" gibi gösterir. 5xx ve bağlantı hataları geçicidir: üstel
  geri çekilme + jitter (`:197-207`), jitter olmadan aynı anda hata alan tüm
  worker'lar aynı milisaniyede geri döner ve toparlanan motoru tekrar devirir.
- **Devre kesici durumu tek cache anahtarında** (`CircuitBreaker.php:26`):
  kapalı → art arda `threshold` geçici hata → açık → `cooldown` boyunca
  hiç çağrı kurulmaz (`:53-62`) → yarı-açık tek deneme; başarı durumu
  tamamen sıfırlar (`:67-70`), başarısızlık eşiği beklemeden yeniden açar
  (`:83-89`).
- **Graceful degradation controller'da bitiyor**
  (`AiInsightsController.php:371-379`): motora ulaşıldı ama kullanılabilir
  yanıt vermediyse `502`, hiç ulaşılamadıysa ya da devre açıksa `500`. Alt
  sistemden gelen istisna mesajı istemciye **sızdırılmaz**, yalnızca log'a
  yazılır. Uygulama çökmez; arayüz önerileri "kullanılamıyor" olarak
  gösterir.
- **`matched_skills` ve `explanation` motordan geldiği gibi geçer**
  (`AiInsightsController.php:384-396`). Eskiden Laravel bu alanı kullanıcının
  tüm yetenek listesiyle eziyordu; motor gerçek kesişimi döndürmeye
  başladıktan sonra ezmek, arayüzdeki gerekçeyi skorun hesaplandığı veriden
  koparırdı. Laravel yalnızca rozet ekler, çünkü rozetler eşleşmenin değil
  profilin parçasıdır ve motor onları ayrı döndürmez.

---

## 4. Gerçek zamanlı katman

Dört olay var, hepsi `ShouldBroadcastNow` — yani kuyruğa girmeden, isteğin
içinde yayınlanır.

| Olay | Kanal | Tip | Not |
|---|---|---|---|
| `SprintUpdated` | `sprints` | **Public** | Gövde boş (`app/Events/SprintUpdated.php:20-26`). |
| `MessageSent` | `chat.{id}` | Private | Mesaj `sender` ile birlikte yüklenir (`MessageSent.php:18-21`). |
| `MessagesRead` | `chat.{id}` | Private | Okundu damgasını **taşır** (`MessagesRead.php:37-42`). |
| `NewNotification` | `user.{id}` | Private | `broadcastAs` ile takma ad (`NewNotification.php:30`). |

### Kanal yetkilendirmesi

`routes/channels.php:8` — `Broadcast::routes(['middleware' => ['web']])`:
yetkilendirme ucu oturum çerezini görebilmek zorunda.

- `chat.{conversationId}` (`:10-20`): önce `null` kontrolü (olmayan bir id ile
  500 değil, ret dönmeli), sonra kural `ConversationPolicy::view()`'dan gelir —
  üyelik kuralı burada tekrar edilmez.
- `user.{id}` (`:35-37`): karşılaştırma bilerek **string** üzerinden yapılır.
  `(int)` dönüşümü `user.12abc` gibi bir kanal adını `12`'ye indirger ve
  kullanıcı 12'ye o aboneliği açardı. O kanala kimse yayın yapmadığı için veri
  sızmazdı, ama yetkilendirme kanal adını birebir doğrulamalıdır
  (`tests/Feature/ChatRealtimeTest.php` bunu kilitliyor).
- Burada Policy yoktur ve bu bilinçlidir (`routes/channels.php:22-28`):
  korunan bir model kaydı değil, kullanıcının kimliğinin kendisidir. Kuralı
  bir `UserPolicy`'ye taşımak tek gerçek kaynağı bölmekten başka bir şey
  kazandırmazdı.

### Neden `sprints` public ve neden gövdesiz

`SprintUpdated` gövde taşımaz, yalnızca "bir şey değişti" der. Ön uç olayı
alınca veriyi HTTP üzerinden yeniden çeker
(`resources/js/Pages/Sprints/Index.jsx:89-94`, `resources/js/Pages/Dashboard.jsx:46-49`).
Bunun sonucu: **kanalın public olması bir veri sızıntısı değildir**, çünkü
kanalda görülecek veri yoktur; asıl yetkilendirme veriyi getiren HTTP
isteğinde yapılır. Bedeli, her yayının bir HTTP turu tetiklemesidir.

### Okundu bilgisi neden tek yazarlı

`ChatController::markAsRead()` (`:104-143`) okundu bilgisinin **tek
sahibidir**. Gerekçe metodun başında yazılı (`:90-103`):

- **Sunucu değil istemci tetikler.** "Okundu" bir görüntülenme olayıdır, bir
  HTTP GET değil. `show()` HTML'i ürettiği anda işaretlemek; prefetch'i, arka
  plan sekmesini, link önizleme botunu ve hızlıca kapatılan sayfayı da okundu
  sayardı. Odanın gerçekten ekranda olduğunu yalnızca istemci bilir.
- **Tek tetikleyici = tek UPDATE, tek yayın, tek yetki kapısı.** Eskiden
  `show()` de işaretliyor, `Room.jsx` de mount'ta `POST /chat/{id}/read`
  çağırıyordu: aynı iş iki kez, iki ayrı yayın (`ChatController.php:71-78`).
- **Yayın yalnızca gerçekten bir şey değiştiyse yapılır**: `update()` etkilenen
  satır sayısını döndürür, `0` ise haber verilecek bir şey yoktur
  (`:122-128`). İstemci debounce'una rağmen geçen fazla istekler yayına
  dönüşmez.
- **Damga sunucudan gelir** (`:110-114`, `:133`): `now()->startOfSecond()` ile
  saniyeye yuvarlanır, çünkü `read_at` kolonu saniye hassasiyetindedir.
  Yuvarlanmasaydı yayınlanan damga mikrosaniye taşır, veritabanındaki
  taşımazdı — aynı okuma iki farklı damga olarak görünürdü. Aynı değer hem
  UPDATE'e hem olaya girer (`MessagesRead.php:16-25`), böylece karşı taraf
  kendi saatiyle bir zaman uydurmak zorunda kalmaz.
- `->toOthers()` (`:133`): okuyan kişinin kendi istemcisi zaten biliyor.

---

## 5. Önbellek ve invalidation

İki önbellek var, ikisi de aynı deseni kullanıyor — **tag'li store, olay bazlı
geçersizleştirme, emniyet ağı TTL'i** — ve tek bilinçli farkları anahtar
şeması:

| | `DashboardCache` | `RosterCache` |
|---|---|---|
| Tag | `dashboard` (`:72`) | `ai-roster` (`:82`) |
| Anahtar | `dashboard:stats:user:{id}` (`:74`) | `ai:roster:v1` (`:84`) — kimlik **yok** |
| TTL (emniyet ağı) | 60 sn (`:88`) | 300 sn (`:97`) |
| Neden bu anahtar | Gövde kullanıcıdan kullanıcıya **değişir** (`smart_suggestion`, `skill_match_rate`, `notifications`); tek global anahtar yatay yetki ihlali (IDOR) olurdu (`:22-38`) | Gövde **değişmez** (§3.2); kullanıcı bazlı anahtar aynı gövdenin N kopyasını tutup önbelleğin varlık sebebini yok ederdi (`:24-56`) |

Ortak kararlar:

- **Neden tag?** Geçersizleştirme olay bazlı ve kullanıcıdan bağımsız: bir kart
  tamamlandığında yalnızca o kartı görenin değil, herkesin dashboard'u bayatlar
  (`global_synergy`, `avg_complexity`... hepsi ortak veri). Kullanıcı
  kimliklerini tek tek gezmeden hepsini düşürmenin tek temiz yolu tag flush
  (`DashboardCache.php:32-40`).
- **Neden ayrı tag?** Tetikleyicilerin bir kısmı ortaktır ama ortak tag her
  kart kaydında roster'ı da düşürerek önbelleği fiilen devre dışı bırakırdı
  (`RosterCache.php:60-67`).
- **Store tag desteklemiyorsa önbellek tamamen kapanır**, patlamaz
  (`DashboardCache.php:137-144`, `RosterCache.php:205-212`): her istek taze
  hesaplar. Yavaşlarız ama asla bayat veri dönmeyiz. Canlıda `redis`, testte
  `array` — ikisi de taggable.
- **Önbelleğe nesne değil, saf dizi girer.** `config/cache.php`'de
  `serializable_classes => false`; Laravel bunu
  `unserialize($v, ['allowed_classes' => false])` olarak uygular, yani
  önbellekten okunan hiçbir nesne canlanmaz. Ham Eloquent modellerini
  önbelleğe koymak redis'te sessizce bozuk gövde üretirdi — ve testler `array`
  store kullandığı için CI'da hiç görünmezdi. `DashboardCache::normalize()`
  (`:150-161`) hesabı `json_encode`/`json_decode` turundan geçirir;
  `RosterCache` ise zaten gövdenin kendisini saklar
  (`RecommendationPayloadBuilder::roster()`).
- **`flush()` asla yazmayı patlatmaz** (`DashboardCache.php:120-127`):
  invalidation artık her kart kaydında çalışan bir yan etki ve redis'in
  tökezlemesi "görev kaydedilemedi" hatasına dönüşmemeli. Hata `report()`
  edilir, bayatlık TTL ile sınırlı kalır.

### Üç katmanlı invalidation ve `belongsToMany` dersi

Laravel'de tek bir kanca bütün yazmaları göremez. Bu proje bunu **üç kez**
öğrendi, o yüzden yazılı duruyor.

```mermaid
flowchart TB
    subgraph L1 ["Katman 1 — Alan olayi"]
        E["SprintUpdated"]
    end
    subgraph L2 ["Katman 2 — Model observer"]
        O["Card / Sprint / User / Skill / Badge / Notification<br/>saved · deleted · restored · forceDeleted"]
    end
    subgraph L3 ["Katman 3 — Pivot yazma dinleyicisi"]
        Q["DB::listen(QueryExecuted)<br/>card_user · card_skill · badge_user · badge_card · user_skill"]
    end
    subgraph GAP ["Hicbir katmanin goremedigi"]
        X["Toplu UPDATE (ExpireSprintsJob)<br/>Uygulama disi ham SQL<br/>flush sirasinda redis erisilemez"]
    end

    E --> FL["DashboardCache::flush()"]
    O --> FL
    Q --> FL
    X -.->|"kapatilamaz"| TTL["TTL_SECONDS = 60<br/>emniyet agi"]
    TTL -.-> FL

    A1["attach / sync / detach"] -->|"model olayi URETMEZ"| Q
    A2["ApplySkillDecayJob<br/>ham query builder"] -->|"observer GOREMEZ"| Q
```

Kayıt noktası `AppServiceProvider::registerDashboardCacheInvalidation()`
(`:167-190`); gerekçe aynı metodun docblock'unda (`:131-166`).

- **Katman 1 — `SprintUpdated`** (`:172-174`). Sprint/görev yazan bütün uçlar
  zaten bunu atıyor. Niyeti en açık ifade eden katman.
- **Katman 2 — Model observer'ları** (`:177-182`). `SprintUpdated` atmayan
  Eloquent yazmalarını yakalar: kullanıcı kaydı/silinmesi, bildirim
  oluşturma, skill/badge tanımları, sprint akışı dışında oluşturulan kartlar.
- **Katman 3 — Pivot yazma dinleyicisi** (`:185-189`).
  **`belongsToMany` attach/sync/detach hiçbir model olayı üretmez.** Bir
  kullanıcıya yetenek/rozet verilmesi (`Admin\UserManagementController`
  sync'leri) ya da bir karta kullanıcı bağlanması Katman 2'ye **yapısal
  olarak** görünmez — pivot satırının bir modeli yoktur, dolayısıyla
  gözlenecek bir model olayı da yoktur. Bu tabloları Eloquent üzerinden
  gözlemlemek mümkün olmadığı için tek çare yazma sorgusunu dinlemektir.
  Bedava gelen kazanç: `ApplySkillDecayJob` `user_skill`'e **ham query
  builder** ile yazıyor (bu yüzden observer'lar onu da göremiyordu) — bu
  katman onu da kapsıyor.

Sorgu ayrıştırması bilerek naiftir (`AppServiceProvider.php:201-216`): tablo
adı SQL'den parse edilmez (sürücüye göre değişen bir gramer yeniden yazmak
kırılgan olurdu), yalnızca "yazma fiili + tırnaklanmış tablo adı" aranır —
MySQL backtick, SQLite çift tırnak kullanır. Yanlış pozitif yalnızca fazladan
bir flush demektir; davranışsal olarak zararsızdır.

`RosterCache` aynı dersi iki katmanda uygular (`:161-174`): model observer'ları
+ `user_skill` / `badge_user` pivot dinleyicisi (`:193`). Kart tabloları
bilinçli olarak dinlenmez — roster gövdesinde kart verisi yoktur; görev tarafı
her istekte taze okunur.

---

## 6. Sınırlar ve bilinen kısıtlar

Bunların hiçbiri sürpriz değil; her biri kodda kayıtlı ve bilerek burada.

### 6.1 Toplu UPDATE observer tetiklemez

`ExpireSprintsJob` `Sprint::query()->...->update(['status' => 'expired'])` ile
toplu güncelleme yapar (`:76-88`). Toplu güncelleme model örneği
oluşturmadığı için Eloquent olayı üretmez, ve `sprints` bir pivot tablo
olmadığı için Katman 3 de görmez. **Bu yol yalnızca TTL emniyet ağıyla
kapanır**: dashboard en fazla 60 saniye bayat kalır
(`AppServiceProvider.php:161-165`, `DashboardCache.php:76-88`). Bilinen ve
kabul edilmiş bir boşluktur.

Aynı sınıf sorun ham SQL için de geçerlidir: `DB::table('cards')->update(...)`
`Card::booted()` kancasını atlar, dolayısıyla `status` DB varsayılanında
(`todo`) kalırken `is_completed = 1` olabilir (`app/Models/Card.php:99-103`).

### 6.2 `APP_KEY`'in kapsamı

`APP_KEY` bu projede **oturum/çerez şifrelemesi, imzalı URL'ler ve mesaj
gövdelerinin durağan hâldeki (at-rest) şifrelemesi** için kullanılır
(`config/app.php:100`; imzalı rota örneği `routes/auth.php:37`).

**Mesaj gövdeleri artık kapsamda.** `messages.body`, `Message` modelinin
`casts()`'inde `'body' => 'encrypted'` ile durağan hâlde şifrelenir
(`app/Models/Message.php:59-65`). Geçmişte düz metin yazılmış satırlar tek
seferlik, idempotent bir komutla geri dönüştürüldü
(`app/Console/Commands/EncryptMessageBodiesCommand.php`); şifreli zarfın düz
metinden uzun olması nedeniyle kolon `mediumtext`'e genişletildi
(`database/migrations/2026_08_26_150000_widen_messages_body_to_mediumtext.php`).
Kapsam: `tests/Feature/MessageEncryptionTest.php`. `config/backup.php:111-113`'te
geçen *"APP_KEY … mesaj gövdesi şifrelemesi için ayrılmıştır"* ifadesi artık
mevcut durumun doğru bir tarifi.

Bunun **uçtan uca şifreleme olmadığına** dikkat: anahtarı uygulamanın kendisi
tutuyor, dolayısıyla bu koruma yalnızca **veritabanına erişip `APP_KEY`'e
erişemeyen** tarafa karşı işler (çalınmış bir döküm, yanlış paylaşılmış bir
yedek, ele geçirilmiş bir replika) — uygulamayı çalıştıran süreci ele geçiren
biri için (anahtar da elinde olduğundan) hiçbir şey değiştirmez. Arayüz rozeti
bu yüzden hâlâ ve doğru biçimde **"TLS Secured"** der, "Encrypted" değil.
Tasarım ve neden E2E yapılmadığı: `docs/E2E-DESIGN.md`,
`docs/adr/0004-uctan-uca-sifreleme-yok.md` (bu ADR artık başında bir **durum
notu** taşıyor: **Bağlam** tablosu ADR'nin yazıldığı andaki durumu tarif eder,
bugünküyü değil — güncel tablo `docs/E2E-DESIGN.md` §1).

Kapsamına **girmeyen** iki şey var, ve ikisi de bilerek:

- **Vault dosyaları.** Diskte şifrelenmemiş dururlar; korunan şey **erişim**tir
  (private disk + `SprintFilePolicy` + audit log). "Vault" adı bir şifreleme
  iddiası değildir.
- **Yedekler.** Yedekler `age` ile ve **asimetrik** olarak şifrelenir; `APP_KEY`
  bilerek yeniden kullanılmaz (`app/Jobs/BackupDatabaseJob.php:59-61`,
  `config/backup.php:104-114`): anahtar, koruduğunu iddia ettiği yedeklerin
  yanındaki `.env`'de duruyorsa koruma tiyatrodur; üstelik tek anahtarın iki
  rolü üstlenmesi tek bir anahtar kaybını iki ayrı felakete çevirir.

Ayrıca: `SESSION_ENCRYPT` varsayılanı `false`'tur (`config/session.php:50`),
yani Redis'te duran oturum gövdesi de şifreli değildir.

### 6.3 `is_completed` neden hâlâ duruyor

Kart durumu üçe çıktı ama `is_completed` kolonu **düşürülmedi**, ve bu bir
unutma değil, yazılı bir geçiş dönemi sözleşmesidir
(`database/migrations/2026_08_26_130000_add_status_and_completed_at_to_cards_table.php`,
"GEÇİŞ DÖNEMİ SÖZLEŞMESİ" bölümü):

- SQL seviyesinde "bitti mi" sorusunun fiziksel cevabı hâlâ `is_completed`'dır;
  `status` aynı gerçeğin alan seviyesindeki üç durumlu görünümüdür.
- İkisi `Card::booted()`'ın `saving` kancasında **iki yönlü** senkron tutulur
  (`app/Models/Card.php:105-130`), böylece yalnızca `is_completed` yazan eski
  çağrı yolları ve mevcut testler tek satır değişmeden çalışmaya devam eder.
- `cards` tablosuna modeli atlayarak ham SQL ile yazan çağrı yolları hâlâ var
  (ör. `tests/Feature/EvalDatasetExportTest`). Kolonu bugün düşürmek ya da
  okumaları `status`'a çevirmek o yolları **sessizce** bozardı.
- Bu yüzden `cards_sprint_id_is_completed_index` de yerinde bırakıldı.

Kolonun düşürülmesi, `status`'un tek yazan yol olduğu kanıtlandıktan sonraki
bir iştir.

### 6.4 Diğer kayıtlı sınırlar

- **Growth index yanlış kolonu okuyor.** `AiInsightsController::index()` hâlâ
  `cards.updated_at` üzerinden 30/60 günlük pencere hesaplıyor
  (`:76-102`); o kolon her düzenlemede eziliyor, yani başlığı bugün
  düzeltilmiş eski bir kart "bugün tamamlandı" sayılabiliyor. Gerçek çözüm
  `cards.completed_at`'tir ve kolon artık **var**; hesabı ona taşımak açık iş
  (`docs/ROADMAP.md`, Faz 8).
- **Aynı metodun zaman penceresi mutasyon zinciri taşıyor**
  (`AiInsightsController.php:67-72`): `$now->subDays(30)` `$now`'ı mutasyona
  uğrattığı için ikinci `subDays(60)` aslında "now − 90 gün" üretiyor.
  Davranış taşınan koddan birebir korunuyor ve kodda açıkça not edilmiş.
- **Devre kesicide süreçler arası yarış kabul edilmiştir**
  (`CircuitBreaker.php:21-22`): iki worker aynı anda yarı-açık denemeyi
  geçirebilir. Kesicinin amacı mutlak serileştirme değil, yük atmaktır.
- **`Model::preventLazyLoading()` yalnızca production dışında açıktır**
  (`AppServiceProvider.php:58`): gizli N+1 geliştirme ve testte görünür hataya
  dönüşür, canlıda ise bir eager-load unutmak kullanıcıya 500 döndürmez —
  orada yavaşlamak patlamaktan iyidir.
- **`/api/v1/*` bilinçli olarak `web` yığınına bağlıdır**
  (`bootstrap/app.php:20-29`, `routes/api.php:18-21`): bu bir SPA değil,
  kimlik doğrulama oturum çerezine dayanıyor ve uçlar aynı origin üzerinden
  çağrılıyor. Durumsuz `api` yığını oturumu göremez, her isteği reddederdi.
  RFC 7807 problem+json dönüşümü de yalnızca gerçek JSON API isteklerine
  uygulanır — yol `/api/v1/*` olacak **ve** istek `X-Inertia` başlığı
  taşımayacak (`bootstrap/app.php:65-83`), aksi hâlde Inertia'nın kendi hata
  protokolü kırılırdı.
- **Sürümsüz `POST /api/ai/recommendations` kullanımdan kaldırıldı ama
  yaşıyor** (`AiInsightsController.php:196-216`): zarfsız eski gövde ve eski
  hata şekli (`{"error": "..."}`) geriye dönük uyumluluk için birebir
  korunuyor, yanıta `Deprecation` ve `Link: rel="successor-version"`
  başlıkları ekleniyor (`:29-32`).
