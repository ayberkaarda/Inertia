# ROADMAP — Neural Link (Inertia)

> **Bu dosya yalnızca HENÜZ BAŞLANMAMIŞ planlı işleri tutar.**
> Yürütme durumu burada değil, `docs/PROGRESS.md`'dedir: tamamlanan fazlar
> (-1, 0, 0.5, 1, 1.5, 2, 3A–3D, 4, 5, 6, 6.5, 7, 8, 9, 10) ve Faz 6'nın
> bölünme kararı orada kayıtlıdır. Faz 7 tamamen kapandı — dört karar
> maddesinin (TypeScript çekirdek dilimi, i18n, API dokümantasyonu, bileşen
> bölme) tamamı koda indi (`docs/PROGRESS.md:117`, "Faz 7 kapandı"). Faz
> 8'in geriye kalan iki açık maddesi de artık kapalı — ikisi de "yapılarak"
> değil **karar verilerek**: (a) Workspaces yeniden adlandırması reddedildi
> (ADR-0013 — kozmetik, `/workspaces` canlı bir URL, i18n `workspaces`
> namespace'i ve iki feature test buna bağlı), (b) `is_completed`'ın iş
> mantığı katmanından çekilip yalnızca geriye dönük uyumluluk katmanına
> indirgenmesi reddedildi, alttaki değişmezlik yeni bir regresyon testiyle
> sabitlendi (ADR-0014). Bir faz başladığında durumu PROGRESS'e taşınır;
> burada yalnızca kapsam tanımı kalır.
>
> **Bu belgede bugün itibarıyla planlanmış, henüz başlanmamış hiçbir iş
> kalmadı.** Aşağıdaki bölümler — Faz 6.5, 8, 9, 10 ve "Fazlar arası
> sıralama önerisi" — tarihsel kayıt olarak duruyor: gerekçeleri ve
> `dosya:satır` kanıtları hâlâ geçerli, çünkü "neden böyle yapıldı / neden
> böyle karar verildi" sorusunun cevabı burada. Ama hiçbiri artık açık bir
> görev tanımlamıyor; yürütme kaydı `docs/PROGRESS.md`'ye aittir.
>
> Aşağıdaki her iddia bu depodaki koda `dosya:satır` ile bağlıdır. Bir keşif
> taramasından gelip **kodda doğrulanamayan** maddeler "Doğrulama notları"
> bölümünde düzeltilmiş hâliyle listelendi.
>
> **DİKKAT — bu belgenin kapsamının büyük bölümü paralel çalışmalarla
> uygulandı.** Faz 6.5'in tamamı (üç madde de), Faz 7'nin tamamı, Faz 8'in
> beş maddesi (üçü doğrudan koda inerek, ikisinin kalan açığı karar ile
> kapanarak), Faz 9'un beş maddesi ve Faz 10'un beş maddesi tam çalışma
> ağacına indi. Bunlar aşağıda `✅ UYGULANDI` (uygulanan) veya
> `✅ KARAR VERİLDİ` (reddedilerek kapanan) işaretiyle **duruyor**
> (silinmediler, çünkü gerekçeleri ve `dosya:satır` kanıtları hâlâ
> geçerli), ama artık planlanmış iş değiller: yürütme kaydı
> `docs/PROGRESS.md`'ye aittir ve oraya o dosyanın sahibi tarafından
> yazılmalıdır. Faz 10'un `start_date` yazma yolu ve sprint sahiplik yetki
> kararı bu belge ilk yazılırken hâlâ paralel bir çalışmada yürütülüyordu;
> ikisi de o zamandan beri kapandı — sahiplik kararı reddedilerek
> (ADR-0012, bkz. Faz 10 madde 4b ve "Değerlendirildi, yapılmayacak" #9),
> `start_date` yazma yolu uygulanarak (bkz. Faz 10 madde 4a ve
> `docs/PROGRESS.md` Karar 15). Aynı şekilde Faz 8'in son iki açık maddesi
> de bu belge güncellenirken paralel bir çalışmada kapandı — ikisi de
> reddedilerek (ADR-0013, ADR-0014).
>
> Son güncelleme: 2026-08-31 (Faz 7 ve Faz 8 tamamen kapandı; Faz 8'in son
> iki açık maddesi ADR-0013 ve ADR-0014 ile reddedilerek kapatıldı — bu
> belgede artık başlanmamış planlı iş kalmadı)
---

## Faz 6.5 — Operasyonel güvenlik ağı (S) · tamamen UYGULANDI

### Amaç

Üç ayrı "sistem kendi kendini yaralayabiliyor" boşluğunu kapatmak: sahte veri
gerçek veri setine karışıyor, kilitlenen kullanıcının çıkış yolu yok, veri
kaybının geri dönüşü yok. Üçü de kod tabanının kalitesiyle değil, işletme
güvenliğiyle ilgili — bu yüzden ürün fazlarının (8, 9, 10) önüne konuyor.

### İş kalemleri

1. **Seeder ayrımı — acil olan buydu.** · `✅ UYGULANDI`
   **Durum:** `DatabaseSeeder` artık yalnızca skills + badges + admin kuruyor
   (`firstOrCreate`, hiçbir truncate yok); demo verisi `DemoSeeder`'a taşındı ve
   yalnızca açıkça `--class=Database\Seeders\DemoSeeder` ile çalışıyor, üretim
   ortamında çalışmayı reddediyor, sildiği tek şey kendi demo sprint'inin
   kartları. Eval exporter tarafındaki dışlama da indi:
   `ExportEvalDatasetCommand::DEMO_SPRINT_NAME` (`:75`) — şema değişikliği
   gerektirmeyen, veride taşınan bir işaret. Bekçi test:
   `tests/Feature/SeederSafetyTest.php`.
   Aşağıdaki gerekçe, **neden acil olduğunun** kaydı olarak duruyor:

   `database/seeders/DatabaseSeeder.php:30-31` her seed'de `Card::truncate()`
   ve `card_user` truncate çalıştırıyor; ardından `:51-63` altı adet
   `is_completed => true` (`:59`) kart üretip `:63`'te `$card->users()->attach()`
   ile admin'e atıyordu. `Card::users()` ilişkisine Faz 2'de `withTimestamps()`
   eklendiği için (`app/Models/Card.php:73`) bu satırlar artık
   `card_user.created_at` damgası **taşıyor**.
   Sonuç: `ExportEvalDatasetCommand` bu kayıtları `leakage => 'clean'` olarak
   dışa aktarır (`app/Console/Commands/ExportEvalDatasetCommand.php:308` —
   `reasons` boşsa clean). Faz 3B'nin sızıntı bayrakları bunu **yakalayamaz**,
   çünkü veri teknik olarak kusursuz: atama tarihi var, kullanıcı kayıt tarihi
   var, yetenek damgası sorunu yok (admin'in yeteneği yok). Tek sorunu uydurma
   olması — başlık alanı bile `'Archived Task System Log #'.rand(100, 999)`
   idi. Ayrıca `db:seed`'in üretimde bir kez çalıştırılması **tüm kartların ve
   tüm atamaların silinmesi** demekti.

2. **Admin "parola sıfırla" aksiyonu.** · `✅ UYGULANDI`
   **Durum:** `UserManagementController::resetPassword()`
   (`app/Http/Controllers/Admin/UserManagementController.php:265-317`),
   `manage-users` gate'i + `throttle:10,1` ile `routes/web.php:106-108`'de
   kayıtlı; 20 karakterlik rastgele geçici parola bir kez flash session'la
   gösteriliyor, `remember_token` rotasyonu ve oturum hash kontrolüyle tüm
   canlı oturumlar kapanıyor. Bekçi test: `tests/Feature/AdminPasswordResetTest.php`
   (gerçek `/login` round-trip dahil 12 test).
   `.env.example:126` `MAIL_MAILER=log`. Parola sıfırlama rotaları var ve
   çalışır durumda (`routes/auth.php:19-29`), sıfırlama e-postasının gövdesi de
   özelleştirilmiş (`app/Providers/AppServiceProvider.php:116-129`), ama posta
   kimseye ulaşmıyor — `storage/logs`'a yazılıyor. Admin panelinde de parola
   sıfırlama yok: `UserManagementController` kullanıcı **oluştururken** parola
   alıyor (`app/Http/Controllers/Admin/UserManagementController.php:44,56`) ama
   sonrasında parolaya dokunan hiçbir aksiyon sunmuyor (`updateRole`,
   `syncBadges`, `syncSkills`, `destroy`). Yani parolasını unutan kullanıcının
   hiçbir çıkış yolu yok.
   - `manage-users` gate'i altında bir "parolayı sıfırla" aksiyonu eklenir;
     admin yeni parolayı belirler veya sistem üretir ve **bir kez** gösterir.
   - Gerekçe: SMTP kurmak (davet e-postası, doğrulama, bounce yönetimi) bu
     ölçekte tek kullanıcılı bir sorunu çözmek için fazla büyük bir bağımlılık.
     Gerçek SMTP "Koşullu" bölümünde duruyor.

3. **Veritabanı yedeği.** · `✅ UYGULANDI`
   **Durum:** `routes/console.php:90-93` günlük 02:30'da `BackupDatabaseJob`
   çalıştırıyor (`app/Jobs/BackupDatabaseJob.php`, mysqldump + vault tar,
   `-- Dump completed` doğrulaması + atomik rename); saklama penceresi
   `config/backup.php:62` (`BACKUP_RETENTION_DAYS`, varsayılan 7 gün);
   `age` ile fail-closed şifreleme. Testler: `tests/Feature/BackupTest.php`,
   `tests/Feature/BackupEncryptionTest.php`. Restore adımı `e2e/README.md:78`'de
   yazılı ve `e2e/README.md:464-501`'de gerçekten çalıştırılmış bir provayla
   belgelenmiş.
   `docs/AUDIT.md:59-63`: `database/database.sqlite` eski/farklı şemaya ait,
   `database/database.sqlite.bak` **bozuk** ("database disk image is malformed")
   ve kurtarılamaz; `docs/PROGRESS.md` "Bilinen engeller" tablosunda 2 numaralı
   engel olarak da kayıtlı. Bu proje veri kaybını bir kez yaşadı.
   - Zamanlanmış `mysqldump` (mevcut scheduler altyapısı kullanılır;
     `routes/console.php` zaten zamanlanmış işler barındırıyor).
   - Saklama penceresi tanımlanır (ör. günlük 7, haftalık 4).
   - README'ye **restore adımı** yazılır. Test edilmemiş yedek yedek değildir;
     kabul kriteri bir kez geri yüklemeyi çalıştırmaktır.

### Tamamlanma kriteri

- ~~`php artisan db:seed` boş bir veritabanında yalnızca skills + badges + admin
  üretir; `cards` ve `card_user` tablolarında **0 satır** kalır.~~ ✅
- ~~Eval export komutu, demo seeder çalıştırılmış bir veritabanında demo
  kayıtlarını dışarıda bırakır.~~ ✅ (`DEMO_SPRINT_NAME`)
- ~~Admin panelinden bir kullanıcının parolası sıfırlanabilir ve o kullanıcı yeni
  parolayla giriş yapabilir (feature test).~~ ✅ (`AdminPasswordResetTest.php`)
- ~~Yedek işi bir dump dosyası üretir, saklama penceresi eski dosyaları siler ve
  README'deki restore adımı boş bir veritabanında çalıştırılıp doğrulanır.~~ ✅
  (`BackupTest.php`, `BackupEncryptionTest.php`, `e2e/README.md:464-501`)

### Büyüklük: S · Bağımlılıklar: yok (hemen başlanabilir)

### Riskler

- Truncate'in kaldırılması, demo veriye alışmış geliştirme veritabanlarında
  dashboard grafiklerini boşaltır. Bu bir gerileme değil, gerçeğin görünür
  olması — ama beklenmezse "bozuldu" sanılır.
- Admin parola sıfırlama, admin hesabı ele geçirilirse tam hesap devralma
  demektir. `destroy` / `updateRole` içindeki `inertia@test.com` koruması
  (`UserManagementController.php:123,154`) ile aynı hizada bir koruma
  düşünülmeli.

---

## Faz 8 — Kanban dürüstleştirme (M) · tamamen kapandı

> **Durum:** beş iş kaleminin tamamı kapandı. Üçü (2, 3, 5) doğrudan koda
> indi. Kalan ikisinin (1, 4) asıl gövdesi de koda indi; geriye kalan açık
> kuyruk ise **karar olarak** kapatıldı: madde 1'in `is_completed`'ı geriye
> dönük uyumluluk katmanına indirgeme kuyruğu reddedildi, değişmez kural
> yeni bir regresyon testiyle sabitlendi (ADR-0014); madde 4'ün
> "Workspaces" sayfasını yeniden adlandırma kuyruğu reddedildi (ADR-0013).
> Aşağıda hepsi duruyor — gerekçeler ve `dosya:satır` kanıtları hâlâ
> geçerli — ama yürütme kaydı `docs/PROGRESS.md`'ye aittir (bkz. Karar 11).

### Amaç

Görev durumunu iki değerli bir bayraktan (`is_completed`) üç durumlu bir durum
makinesine taşımak ve ölü board katmanını depodan kaldırmak. Ölçülebilir kazanç:
`completed_at` gelince lead time ve cycle time ilk kez hesaplanabilir olur.

### Bağlam (git ile doğrulandı)

Board katmanı depoya **ölü geldi**. `86b9c0a` ("Initial Commit - Ready for
Production", deponun ilk kod commit'i) `workspaces`, `boards`, `lists`,
`board_user` migration'larını ve `Board`, `BoardList`, `Workspace` modellerini
birlikte getiriyor; aynı commit'te **hiçbir** board controller'ı, board route'u
veya board sayfası yok. `git log -S"BoardController"` bugüne kadar hiç eşleşme
vermiyor. `routes/web.php`'de board/list ile ilgili tek bir satır yok;
`workspaces` adını taşıyan tek rota (`routes/web.php:38`) aslında
`Api\WorkspaceController::index`'e gidiyor ve içeriği sprint istatistiği.

Şema tam Trello hiyerarşisi kurmuş: `lists.position` kolonunun yorumu bugün
hâlâ "Sürükle-bırak sırası"
(`database/migrations/2026_02_16_175334_create_board_lists_table.php:18`),
`board_user` üç rollü bir yetki modeli tanımlıyor
(`..._175730_create_board_user_table.php:18`). Sprint modeli iki ay sonraki
migration damgasıyla (`2026_04_19_123530_create_sprints_table.php`) bu
hiyerarşinin üstüne cıvatalanmış. "kanban" kelimesi kodda, dokümanda ve
rotalarda **hiç** geçmiyor.

### İş kalemleri

1. **`cards.status` enum (`todo` / `in_progress` / `done`) + `cards.completed_at`.**
   · `✅ UYGULANDI`
   **Durum:** `STATUS_TODO`/`STATUS_IN_PROGRESS`/`STATUS_DONE` sabitleri ve
   `ALLOWED_TRANSITIONS` (`app/Models/Card.php:33-63`, `done` terminal —
   boş dizi), `status` `$fillable`'da (`:68`), `is_completed`/`completed_at`
   senkronu `booted()`'ın `saving` kancasında (`:105-130`). Migration
   `2026_08_26_130000_add_status_and_completed_at_to_cards_table.php:39-54`
   mevcut satırları `is_completed=1 → status='done'` olarak geriye dolduruyor.
   **Kısmi kalan:** `is_completed` hâlâ iş mantığı katmanında doğrudan
   sorgulanıyor — `AiInsightsController.php:93,144,242`,
   `TalentMatrixController.php:49`, `DashboardStatsService.php:79,86,117,190`
   — yalnızca geriye dönük uyumluluk katmanına indirgenmedi (migration'ın
   kendi yorum satırı bunu geçiş dönemi için bilinçli tutuyor).
   Geçiş sırasında `is_completed` senkron tutulur (yazan tek yer durum
   geçişidir), sonra ondan türetilir ve nihayetinde düşürülür.
   **`is_completed`'a bağımlı dosyalar (tespit edildi, 24 dosya):**

   | Katman | Dosya |
   |---|---|
   | Actions | `app/Actions/Tasks/CompleteTaskAction.php:39,44` · `app/Actions/Sprints/ChangeSprintStatusAction.php:24` |
   | Controller / Service | `app/Http/Controllers/Api/AiInsightsController.php:79,130` · `app/Http/Controllers/Api/TalentMatrixController.php` · `app/Http/Controllers/UserController.php` (2 sayım + 1 UI etiketi) · `app/Services/Dashboard/DashboardStatsService.php:70,78,110,161` |
   | Konsol | `app/Console/Commands/ExportEvalDatasetCommand.php` |
   | Model | `app/Models/Card.php:35,40` |
   | Migration | `2026_04_19_140240_add_is_completed_to_cards_table.php` · `2026_08_26_090000_add_performance_indexes.php` (bileşik index'in ikinci kolonu) |
   | Seeder | `database/seeders/DemoSeeder.php` (Faz 6.5'te ayrıldı) |
   | Frontend | `resources/js/Pages/Dashboard.jsx` · `resources/js/Pages/Sprints/Index.jsx` |
   | Test | `AiEngineClientTest` · `DashboardCacheTest` · `DatabaseIntegrityTest` (index adı!) · `EvalDatasetExportTest` · `MetricHonestyTest` · `QueryEfficiencyTest` · `SeederSafetyTest` · `SprintAuthorizationTest` · `SprintEndpointsTest` · `Sprints/Index.test.jsx` · `Unit/Actions/CompleteTaskActionTest` |

   Dikkat: `DatabaseIntegrityTest` index **adını** (`..._is_completed_index`)
   doğruluyor; kolon düşürülürse index migration'ı ve bu test birlikte
   güncellenmelidir.

   ~~Kısmi kalan: `is_completed` iş mantığı katmanından çekilip yalnızca
   geriye dönük uyumluluk katmanına indirgenecekti.~~ ✅ **KARAR VERİLDİ —
   indirgenmeyecek** (ADR-0014, reddedildi). Yukarıdaki tablodaki dosyalar
   olduğu gibi kalıyor; `is_completed` iş mantığı katmanında doğrudan
   okunmaya devam ediyor. Karar altındaki değişmezlik (`status` ile
   `is_completed` arasındaki senkron) yeni bir regresyon testiyle sabitlendi.
   Gerekçe ve yeniden açılma koşulu
   `docs/adr/0014-red-is-completed-okuma-yollarinin-degistirilmesi.md`.

2. **KRİTİK ÖN KOŞUL — `done → in_progress` geçişi, yan etkiler telafi
   edilebilir olmadan AÇILAMAZ.** · `✅ UYGULANDI` (geçiş kapalı tutularak)
   **Durum:** yan etkiler telafi edilebilir hâle getirilmedi; onun yerine
   `done` geçişi kalıcı olarak terminal yapıldı —
   `ALLOWED_TRANSITIONS['done'] = []` (`Card.php:62`),
   `ChangeTaskStatusAction` `canTransitionTo` başarısız olunca 403 fırlatıyor,
   `CompleteTaskAction.php:47` zaten tamamlanmış kartta erken dönerek çifte
   ödülü ayrıca engelliyor. Test: `tests/Feature/CardStatusTransitionTest.php`
   (`done→in_progress` ve `done→todo` yasağı `:218-250`). Bu, önkoşulun
   "yan etkileri telafi edilebilir yap" kısmını değil, "geri geçişi açma"
   kısmını sonsuza kadar erteleyerek çözen meşru bir tasarım kararı.
   Bugün "tamamlama" tek yönlüdür ve bu tesadüf değil, korumadır:
   `CompleteTaskAction.php:39-41` zaten tamamlanmış kartta erken döner, hiçbir
   ödül ikinci kez dağıtılmaz. Rota adı `toggle-completion`
   (`routes/web.php:53`) ama davranış toggle değil
   (`SprintController.php:172-180` yalnızca `CompleteTaskAction` çağırıyor).
   Done'a girişin yan etkileri:
   - **XP / level:** `SkillProgressionService::recordTaskCompletion()`
     (`:113-135`) `tasks_completed`'ı artırır, eşiği geçince sayacı sıfırlar,
     `proficiency_level`'ı bir artırır ve `expires_at`'i uzatır. **Monoton ve
     geri alınamaz** — telafi fonksiyonu yok.
   - **Rozet:** `BadgeAwardService::awardForCompletedTask()` (`:38-45`)
     `syncWithoutDetaching` kullandığı için üyelik idempotent, ama her çağrıda
     `last_earned_at` ve `expires_at` tazelenir; tekrarlı done geçişi rozeti
     süresiz canlı tutar.

   Bu yüzden sıralama zorunludur: **önce yan etkileri idempotent veya telafi
   edilebilir hâle getir, sonra geri geçişi aç.** Aksi hâlde durum makinesi bir
   XP pompasına dönüşür.

3. **Sprint kartı UI'ında üç kolon.** · `✅ UYGULANDI`
   **Durum:** `TASK_COLUMNS` (`resources/js/Pages/Sprints/Index.jsx:7-10`),
   üç kolonlu render (`:1088-1120`), geçiş tıklamalı butonlarla ("START" /
   "BACK TO DO", `:715-733`); `done` kolonunda geçiş kontrolü yok (terminal).
   Sürükle-bırak yok.
   Görevler `todo` / `in_progress` / `done`
   kolonlarında gösterilir; geçiş **tıklamayla** yapılır. Sürükle-bırak
   YOK — bkz. "Değerlendirildi, yapılmayacak". Bugünkü UI tek bir onay kutusu
   (`resources/js/Pages/Sprints/Index.jsx`, `is_completed` koşullu sınıflar).

4. **Ölü board katmanı düşürülür.** · `✅ UYGULANDI` (tablolar/modeller) /
   `✅ KARAR VERİLDİ` (sayfa adı — ADR-0013, reddedildi)
   **Durum:** `2026_08_26_140000_drop_dead_board_layer.php:36-44`
   `cards.list_id` FK'sini, ardından `board_user`, `lists`, `boards`,
   `workspaces` tablolarını düşürüyor. `app/Models/{Workspace,Board,BoardList}.php`
   **yok**. `CreateSprintTaskAction.php`'de `DEFAULT_BOARD_LIST_ID` /
   `resolveBoardListId()` **yok** — kaldırılmış. `AppServiceProvider.php`'de
   `Workspace::observe(...)` **yok**; `DashboardStatsService.php:32`'deki
   yorum `search_workspaces` alanının kaldırıldığını doğruluyor.
   ~~**Kalan iş:**~~ `WorkspaceController.php` (`app/Http/Controllers/Api/`),
   `resources/js/Pages/Workspaces/Index.jsx` sayfası ve `routes/web.php:57`'deki
   `/workspaces` rotası **hâlâ bu adla duruyor** — içerik zaten yalnızca
   sprint/kart agregasyonu döndürüyor ama isim yeniden adlandırılmadı/Dashboard'a
   katılmadı.
   Sonuç: `grep -r "BoardList\|Workspace" app/ resources/ routes/` **boş
   dönmüyor** (yalnızca isim eşleşmesi; board/list veri modeli tamamen gitti).
   `workspaces`, `boards`, `lists` (model adı
   `BoardList`, tablo adı `lists`), `board_user` tabloları ve
   `app/Models/{Workspace,Board,BoardList}.php` kaldırılır. Bununla birlikte:
   - `cards.list_id` FK'si (`..._175528_create_cards_table.php:17`) kalkar.
   - `CreateSprintTaskAction::DEFAULT_BOARD_LIST_ID`
     (`app/Actions/Tasks/CreateSprintTaskAction.php:38`) ve onun etrafındaki
     `resolveBoardListId()` savunması (`:87-100`) tamamen gereksizleşir. Bu
     sabit bugün gerçek bir hata kaynağı: `lists.id=1` yoksa sprint görevi
     hiç açılamıyor.
   - `DashboardStatsService.php:90` `search_workspaces` alanı ve
     `AppServiceProvider.php:183` `Workspace::observe(...)` kaydı kalkar.
   - ~~"Workspaces" sayfası (`resources/js/Pages/Workspaces/Index.jsx`,
     `routes/web.php:38`) yeniden adlandırılır veya Dashboard'a katılır;
     içeriği zaten sprint istatistiği — `Api\WorkspaceController` sprint ve kart
     agregasyonları döndürüyor, tek bir board satırı okumuyor.~~ ✅ **KARAR
     VERİLDİ — yeniden adlandırılmayacak** (ADR-0013, reddedildi). Kozmetik
     bir değişiklik: `/workspaces` canlı bir URL, Faz 7'nin i18n çalışması
     ayrı bir `workspaces` namespace'i açtı
     (`resources/js/i18n/locales/{en,tr}/workspaces.json`,
     `resources/js/i18n/types/workspaces.d.ts`) ve sayfa bu paketten
     `workspaces:sprints.columns.*` anahtarları okuyor
     (`resources/js/Pages/Workspaces/Index.jsx:54,57,60`); iki feature test de isme ve rota
     adına bağlı (`tests/Feature/MetricHonestyTest.php`,
     `tests/Feature/QueryEfficiencyTest.php`). Rota başka bir gerekçeyle
     (URL yeniden yapılandırması, versiyonlu rota şeması) zaten değişirse
     yeniden adlandırma o değişikliğe biner. Gerekçe ve yeniden açılma
     koşulu `docs/adr/0013-red-workspaces-yeniden-adlandirma.md`.

5. **Kazanç.** · `✅ UYGULANDI` — `completed_at` artık şemada var ve
   `CardStatusTransitionTest.php:122-144`'te `completed_at - created_at`
   sorgulanabilirliği test ediliyor. Özgün gerekçe kaydı olarak duruyor:
   `completed_at` gelmeden lead time ve cycle time hesaplanamaz:
   bugün tamamlanma anının tek izi `cards.updated_at` ve o kolon her düzenlemede
   eziliyor. Bu, mevcut kodda ölçülebilir bir hata olarak duruyor —
   `AiInsightsController.php:80,97,102` son 30/60 günlük "gelişim" hesabını
   `cards.updated_at` üzerinden yapıyor, yani başlığı düzeltilen eski bir kart
   bugün tamamlanmış gibi sayılıyor.

### Tamamlanma kriteri

- ~~`cards.status` ve `cards.completed_at` migration'ı çalışır; mevcut satırlar
  `is_completed`'dan doğru şekilde geriye doldurulur (`true → done`).~~ ✅
- ~~`is_completed` referansı yalnızca geriye dönük uyumluluk katmanında
  kalır; yukarıdaki tablodaki dosyaların tamamı taranmış olur.~~ ✅ **Karar
  verildi: kalmayacak** (ADR-0014, reddedildi).
  `AiInsightsController.php:93,144,242`, `TalentMatrixController.php:49`,
  `DashboardStatsService.php:79,86,117,190` hâlâ `is_completed`'ı doğrudan
  okuyor ve bu kalıcı — değişmezlik yeni bir regresyon testiyle sabitlendi.
- ~~Sprint ekranında bir görev tıklamayla `todo → in_progress → done` yürür ve
  `done → in_progress` **kapalıdır** (madde 2 karşılanana kadar 403 /
  disabled).~~ ✅ (`CardStatusTransitionTest.php:218-250`)
- ~~`workspaces`, `boards`, `lists`, `board_user` tabloları migration ile
  düşürülür; `grep -r "BoardList\|Workspace" app/ resources/ routes/` boş
  döner.~~ ✅ **Tablolar düşürüldü, isim karar verilerek kaldı**
  (`2026_08_26_140000_drop_dead_board_layer.php`; isim — ADR-0013,
  reddedildi). `WorkspaceController.php`, `Workspaces/Index.jsx` ve
  `/workspaces` rotası bilerek bu adla kalıyor (veri modeli tamamen gitti,
  bkz. madde 4).
- ~~Bir kart için `completed_at - created_at` sorgulanabilir ve bunu
  doğrulayan bir test vardır.~~ ✅ (`CardStatusTransitionTest.php:122-144`)
- `php artisan test` yeşil kalır; `DatabaseIntegrityTest`'in index beklentileri
  yeni şemaya göre güncellenmiştir. — index adı (`..._is_completed_index`)
  **bilinçli olarak** değiştirilmedi; migration'ın kendi yorum satırı
  `is_completed`'ın geçiş boyunca SQL seviyesinde fiziksel doğruluk kaynağı
  kaldığını açıklıyor (`DatabaseIntegrityTest.php:76`).

### Büyüklük: M · Bağımlılıklar: Faz 6.5 (seeder ayrımı — durum geçişi eklenirken sahte kartların migration'da `done` olarak damgalanmaması için)

### Riskler

- Tablo düşürme geri alınamaz. Faz 6.5'in yedek işi bu fazın **ön koşuludur**;
  sıralama bu yüzden 6.5 → 8.
- `cards.list_id` NOT NULL bir FK. Kolonu düşürmek MySQL'de FK index'iyle
  birlikte ele alınmalı — `docs/PROGRESS.md`'de errno 1553 ile ilgili kayıtlı
  bir ders var, aynı tuzak burada da geçerli.
- `ChangeSprintStatusAction.php:24` sprint completed olunca **toplu UPDATE** ile
  tüm görevleri kapatıyor; bu yol `CompleteTaskAction`'ı çalıştırmıyor, yani
  yeni durum makinesinde `status` ve `completed_at`'i de elle set etmesi gerekir
  (ve model olayı üretmediği için observer'lara görünmez).

---

## Faz 9 — Öneri döngüsü ve veri toplama (M) · tamamen UYGULANDI

> **Durum:** beş iş kaleminin tamamı ve tamamlanma kriterinin ilk dördü
> koda indi. Beşinci kriter ("eval export sıfırdan büyük `clean` kayıt
> üretir") bir çalışma zamanı olgusu — kod tarafı hazır ama gerçek DB'de kaç
> satır çıktığı yalnızca komut çalıştırılarak doğrulanabilir. Aşağıda hepsi
> duruyor — gerekçeler ve `dosya:satır` kanıtları hâlâ geçerli — ama yürütme
> kaydı `docs/PROGRESS.md`'ye aittir (bkz. Karar 12).

### Amaç

Öneri motorunu bir demo ekranından **kapalı bir döngüye** çevirmek: gerçek kart
seç → öneri al → ata → ne olduğunu kaydet. Faz 3'ün dört alt fazı ve tüm
değerlendirme altyapısı bugün **sıfır gerçek kayıtla** boşta duruyor
(`docs/MATCHING.md:1001-1024`, "Data volume": `cards WHERE is_completed = 1` →
**0**). Bu faz, o veriyi üretecek akıştır.

### İş kalemleri

1. **AiInsights ekranına gerçek kart seçici.** · `✅ UYGULANDI`
   **Durum:** `resources/js/Pages/AiInsights.jsx:181-229` gerçek bir kart
   seçici render ediyor; `card_id` seçildiğinde gövdeye ekleniyor
   (`AiInsights.jsx:88-91`), motora yapılandırılmış `required_skills` +
   `complexity_level` gidiyor (`RecommendationPayloadBuilder.php:72-96`).
   Sözleşme testi: `tests/Feature/RecommendationLoopTest.php:63-86`.
   Backend `card_id`'yi zaten kabul ediyor
   (`app/Http/Controllers/Api/AiInsightsController.php:315-319` doğrulama,
   `:343-346` kartın yüklenmesi) ve kart geldiğinde motora yapılandırılmış
   `required_skills` + `complexity_level` gidiyor. Frontend ise yalnızca serbest
   metin gönderiyor: `resources/js/Pages/AiInsights.jsx:33-35` gövdede sadece
   `task_description` var. Yani sözleşmenin zengin yarısı üretimde hiç
   kullanılmıyor. Bu, `docs/PROGRESS.md` "Açık sorular" tablosundaki 6. sorunun
   (serbest metin mi `card_id` mi) uygulama tarafındaki cevabıdır.

2. **Öneri kartında "ata" butonu.** · `✅ UYGULANDI`
   **Durum:** `AiInsights.jsx:425-452` "ata" butonu `tasks.assign` ucunu
   çağırıyor (`:120-137`); `SprintController.php:182-198` artık
   `AssignUserToTaskAction`'a devrediyor, o da `card_user`'a
   `syncWithoutDetaching` ile damgalı satır yazıyor (`AssignUserToTaskAction.php:46-62`).
   `assign-tasks` gate'i korunuyor.
   Uç hazır: `routes/web.php:54` → `SprintController::assignUserToTask`
   (`:151-160`), `assign-tasks` gate'i `AppServiceProvider.php:84`'te tanımlı ve
   controller'da çağrılıyor. Eksik olan tek şey öneri sonucundan bu uca giden
   düğme.

3. **`recommendation_events` tablosu.** · `✅ UYGULANDI`
   **Durum:** Migration `2026_08_26_160000_create_recommendation_events_table.php:109-157`
   kart, aday listesi + skorlar (JSON), seçilen kullanıcı, seçim sırası
   (`selected_rank`) ve zaman damgasını tutuyor. `RecommendationEventLogger::impression()`
   gösterim anında (`AiInsightsController.php:518-523`), `::selection()`
   atama anında (`AssignUserToTaskAction.php:59`) satır yazıyor;
   `RecommendationEvent::acceptanceRate()` tek sorguda hesaplıyor
   (`RecommendationEvent.php:162-180`, testle sayılmış:
   `RecommendationLoopTest.php:452-459`).
   Kaydedilecekler: hangi kart, hangi istek gövdesi (veya özeti), kimlere hangi
   skorlar gösterildi, kim seçildi, seçim öneri sırasının kaçıncısıydı, ne zaman.
   Bu tablo "öneri kabul oranı" sorusunu **ilk kez sorulabilir** kılar; bugün
   böyle bir soruyu cevaplayacak hiçbir kayıt yok.

4. **Kart başına yetenek / seviye küratörlüğü UI'ı.** · `✅ UYGULANDI`
   **Durum:** Yeni yazma yolu `app/Actions/Tasks/UpdateTaskSkillsAction.php` +
   `app/Http/Requests/Sprints/UpdateTaskSkillsRequest.php`,
   `SprintController::updateTaskSkills()` (`:215-218`, `edit-task` gate'i
   altında), UI `resources/js/Pages/Sprints/Index.jsx:49-57,270,604-610`. Test:
   `tests/Feature/TaskSkillCurationTest.php` (seviye yükseltme, engine
   payload'a yansıması, yetkilendirme, sınır doğrulama dahil).
   `card_skill.min_required_level` gerçek kartlarda **her zaman 1**: onu yazan
   tek yol `CreateSprintTaskAction.php:72`, değer
   `DEFAULT_MIN_REQUIRED_SKILL_LEVEL = 1` (`:43`) ve uygulamada bunu değiştiren
   başka bir yazma yolu yok (`grep -rn min_required_level app/ resources/` →
   yalnızca okuma tarafları). Sonuç: 3C'nin dört skor bileşeninden biri olan
   `proficiency_fit` gerçek veride hiçbir şeyi ayırt edemiyor — sabit bir eşiğe
   göre hesaplanan bir bileşen ölü doğuyor (`docs/MATCHING.md:497`, "The four
   components"). UI, kart oluşturulduktan sonra yetenek listesini ve her birinin
   asgari seviyesini düzenleyebilmeli.

5. **Neden önemli.** Faz 3A–3D bittiğinde elde kalan şey ölçülemeyen bir
   motordur. `docs/MATCHING.md:1144-1160` sıradaki fazdan tam olarak bunu
   istiyor: "Re-export and re-run once real assignments exist". O "gerçek
   atamalar" ancak bu fazın akışı kullanıldığında oluşur.

### Tamamlanma kriteri

- ~~AiInsights ekranından bir kart seçilip öneri alındığında istek gövdesinde
  `card_id` gider (frontend testi + sözleşme kontrolü).~~ ✅ (`RecommendationLoopTest.php:63-86`)
- ~~Öneri kartındaki "ata" düğmesi `tasks.assign` ucunu çağırır ve `card_user`'a
  damgalı bir satır yazar.~~ ✅ (`RecommendationLoopTest.php:397-413`)
- ~~Her öneri gösterimi ve her seçim `recommendation_events`'e bir satır düşürür;
  "kabul oranı" tek bir sorguyla hesaplanabilir.~~ ✅ (`RecommendationLoopTest.php:452-459`)
- ~~En az bir kartta `min_required_level > 1` UI üzerinden ayarlanabilir ve bu
  değer motora giden gövdede görünür.~~ ✅ (`TaskSkillCurationTest.php:121-148`)
- **⬜ Çalışma zamanında doğrulanmalı:** Eval export çıktısı **sıfırdan
  büyük** sayıda `clean` kayıt içerir (demo veri hariç, bkz. Faz 6.5). Kod
  tarafı hazır (`ExportEvalDatasetCommand.php` demo sprint'i dışlıyor,
  `clean === 0` durumunda uyarıyor) ama gerçek satır sayısı yalnızca komutu
  çalıştırarak doğrulanabilir — statik okumayla teyit edilemez.

### Büyüklük: M · Bağımlılıklar: Faz 6.5 (madde 1 — aksi hâlde toplanan gerçek kayıtlar sahte kayıtlarla aynı havuzda birikir)

### Riskler

- `recommendation_events` bir kişisel veri kaydıdır (kim kime önerildi). Saklama
  süresi baştan tanımlanmazsa sonradan tanımlanması zorlaşır.
- Öneri gösterimini kaydetmek sıcak yola bir yazma ekler; `RosterCache`'in
  kazandırdığı sorgu tasarrufunun bir kısmı geri verilir. Ölçülmeli.
- `min_required_level` küratörlüğü, `Card::calculateMatchScore()`
  (`app/Models/Card.php:103-120`) içindeki bölme işlemini gerçek veriyle ilk kez
  sınayacak; bugün payda daima 1.

---

## Faz 10 — Sahte metrik dürüstleştirme ve şema tamamlama (S/M) · tamamen UYGULANDI

> **Durum:** beş iş kaleminin tamamı koda indi; madde 4'ün iki alt parçası da
> kapandı — (a) `start_date` yazma yolu uygulandı, (b) sahiplik tabanlı yetki
> kararı reddedilerek (ADR-0012) "yapılmayarak" kapatıldı. Aşağıda hepsi
> duruyor — gerekçeler ve `dosya:satır` kanıtları hâlâ geçerli — ama yürütme
> kaydı `docs/PROGRESS.md`'ye aittir (bkz. Karar 15).

### Amaç

Kullanıcıya **ölçülmemiş şeyi ölçülmüş gibi göstermeyi** bırakmak ve veri
modelindeki üç eksiği (sprint sahibi, sprint başlangıcı, ölü cast) kapatmak.
Bu, Faz 0.5'teki "Encrypted" rozetinin ve prompt'taki "Kaggle" ifadesinin
dürüstleştirilmesiyle **aynı ilkedir**; `docs/AUDIT.md:701` ("Encrypted
iddiasının dürüst değerlendirmesi") o işin kaydıdır.

### İş kalemleri

1. **"AI Match Skoru" kaldırılır veya adı dürüstleştirilir.** · `✅ UYGULANDI`
   **Durum:** metrik duruyor, adı gerçeğe uyduruldu — "Complexity Balance";
   yanıt anahtarı da `match` → `balance` oldu (`WorkspaceController.php:48-63`,
   `resources/js/Pages/Workspaces/Index.jsx`). Özgün bulgu:
   `app/Http/Controllers/Api/WorkspaceController.php:50`:
   `$matchScore = max(0, 100 - (abs($avgSprintComplexity - 7) * 10));`
   Yorumu "Gerçek veriden türetilir" diyor (`:48-49`) ve UI'da "AI Match" olarak
   görünüyor. İçinde ne yapay zekâ var, ne eşleştirme: yalnızca sprint'in
   ortalama zorluğunun 7'ye uzaklığı, ve 7 sabiti hiçbir yerde
   gerekçelendirilmiş değil. Ya kaldırılır ya da adı ne ölçtüğünü söyler
   (ör. "Zorluk sapması").

2. **"Gerçekleşen" verim grafiği.** · `✅ UYGULANDI`
   **Durum:** `actual` serisi kaldırıldı; yerine aynı ölçülmüş kolondan
   (`complexity_level * 5`) türeyen `completed` serisi kondu, yani grafik artık
   "planlanan hacim vs. bitmiş hacim" (burn-up) anlatıyor ve UI'da birimin
   ölçülmüş saat OLMADIĞI yazılı (`DashboardStatsService::getEfficiencyData()`
   docblock'u ve `:183`). Özgün bulgu:
   `app/Services/Dashboard/DashboardStatsService.php:161`:
   `SUM(CASE WHEN is_completed = 1 THEN complexity_level * 4.8 ELSE 0 END) as actual`
   Grafikte "estimated" ile yan yana duran "actual" serisi bir ölçüm değil,
   `complexity * 4.8`. Gerçek ölçüm için var olan kolon `cards.actual_hours`
   (`2026_05_02_151842_add_actual_hours_to_cards_table.php:16`) ve bu kolona
   uygulama kodunda **hiçbir yol yazmıyor** — grep sonucu yalnızca model
   `$fillable` (`Card.php:35`), PHPDoc (`:18`) ve seeder
   (`DatabaseSeeder.php:58`). Seçenek: seriyi grafikten çıkar, ya da "tahmini"
   olarak etiketle. Üçüncü seçenek (`actual_hours`'u gerçekten toplamak) bir
   ürün kararıdır ve bu fazın kapsamında değil.

3. **Render anında rastgele üretilen etiketler (AUDIT I-4).** · `✅ UYGULANDI`
   **Durum:** seçim deterministik oldu (`pool.slice(0, 2)`), React key'i de
   index yerine öğe kimliği. `grep -rn "Math.random" resources/js/` artık
   yalnızca bunu anlatan yoruma denk geliyor. Özgün bulgu:
   `resources/js/Pages/Dashboard.jsx:440-447`:
   `[...pool].sort(() => 0.5 - Math.random()).slice(0, 2)` — her render'da farklı
   etiket gösteriyor. Sabit bir kural (ör. ilk iki yetenek, veya alfabetik) ile
   değiştirilir. Not: AUDIT I-4'ün ikinci yarısı
   (`TalentMatrixController` içinde `rand(100,999)` ile ID üretimi) artık
   geçerli değil — bkz. "Doğrulama notları".

4. **`sprints.user_id` (creator) + `sprints.start_date`; `end_date`'e `date` cast'i.**
   · `✅ UYGULANDI`
   **Yapıldı:** migration indi
   (`2026_08_26_120000_add_creator_and_start_date_to_sprints_table.php`;
   `user_id` nullable + `nullOnDelete`, `start_date` nullable, backfill
   **bilinçli olarak yok**) ve model tarafı tamamlandı — `Sprint::$fillable`'a
   `user_id` + `start_date`, `$casts`'a iki tarih ucu için `date`, ve bir
   `creator()` ilişkisi (`app/Models/Sprint.php:25-48`).
   Yazma yolu da indi: `SprintController::store()` (`:69-74`) artık
   `$request->user()?->id`'yi geçiriyor ve `CreateSprintAction`
   `sprints.user_id`'yi yazıyor — yeni açılan her sprint dolu sahiple doğuyor.
   **Kalan iki madde de kapandı:**
   (a) ✅ **UYGULANDI — `start_date` artık yazılıyor.** `StoreSprintRequest::rules()`
   (`app/Http/Requests/Sprints/StoreSprintRequest.php:34`) `'start_date' =>
   'nullable|date|before_or_equal:end_date'` alıyor (tek yönlü kural bilinçli:
   `end_date`'e `after_or_equal:start_date` eklemek alan gönderilmediğinde
   geçerli istekleri 422 yapardı) ve bir `startDate(): ?string` erişimcisi
   sunuyor (`:49-54`). `CreateSprintAction::__invoke()`
   (`app/Actions/Sprints/CreateSprintAction.php:34,40`) beşinci argüman olarak
   `?string $startDate` alıyor ve `'start_date' => $startDate ??
   now()->toDateString()` yazıyor — istemci belirtmezse sprint'in başlangıcı
   açıldığı gün olur; geçmiş satırlar backfill edilmedi (`user_id` ile aynı
   desen). `SprintController::store()` (`:100`) `$request->startDate()`'i
   geçiriyor, UI'da opsiyonel bir "Başlangıç Tarihi" alanı var
   (`resources/js/Pages/Sprints/Index.jsx:395-402`). Test:
   `tests/Feature/SprintEndpointsTest.php` üç senaryo — alan boşken bugüne eşit,
   açık değer aynen kaydediliyor, `start_date > end_date` → 422 (hata
   `start_date` alanında). Bkz. Karar 15.
   (b) ~~Yetki kuralı hâlâ sahipliği kullanmıyor.~~ ✅ **KARAR VERİLDİ —
   kullanmayacak** (ADR-0012, reddedildi). Migration docblock'unun bilerek
   ertelediği ürün kararı verildi: sprint yönetimi admin işlevi kalır,
   `sprints.user_id` salt köken/audit kaydıdır ve hiçbir yetki kontrolünde
   okunmaz (`AppServiceProvider.php:93` gate yorumu, `app/Models/Sprint.php`
   `creator()` docblock'u; testle mühürlü —
   `tests/Feature/SprintAuthorizationTest.php` "ADR-0012" bölümü: admin
   olmayan kullanıcı kendi `user_id`'sini taşıyan sprint'i bile yönetemez,
   NULL creator'lı legacy sprint dolu satırla birebir aynı davranır).
   Gerekçe ve seçenek analizi
   `docs/adr/0012-red-sahiplik-tabanli-sprint-yetkisi.md`; konu
   "Değerlendirildi, yapılmayacak" #9'a taşındı.
   Özgün bulgu: `sprints` tablosunda sahip kolonu yoktu
   (`2026_04_19_123530_create_sprints_table.php:14-21`: yalnızca `name`,
   `status`, `end_date`, `required_skill`). Sprint'in sahibi ifade edilemediği
   için sprint yetkileri sonsuza dek "yalnızca admin" kalmaya mahkûm:
   `Gate::define('create-sprint', ...)` (`AppServiceProvider.php:79`) ve onu
   çağıran `SprintController::updateStatus` (`:110`), `store`, `destroy` başka
   bir kural ifade edemez. `start_date` yokluğu ayrıca sprint süresini
   hesaplanamaz kılıyordu.

5. **`Card::$casts`'taki `due_date` ölü cast.** · `✅ UYGULANDI`
   **Durum:** kaldırıldı; yerine kolonun neden hiç var olmadığını ve eklenirse
   cast'in geri geleceğini anlatan bir not kondu (`app/Models/Card.php:38-45`).
   Özgün bulgu: `'due_date' => 'date'`. `cards` tablosunda böyle bir kolon yok — ne ilk migration'da
   (`2026_02_16_175528_create_cards_table.php`), ne de sonraki hiçbir
   `add_*_to_cards` migration'ında.
   `grep -rn due_date app/ database/ resources/ tests/` **tek** eşleşme veriyor:
   bu satırın kendisi. Kaldırılır.

6. **İlke.** Bu fazın maddeleri birbirinden bağımsız küçük işler; ortak yanları
   şu: her biri kullanıcıya ölçülmemiş bir sayıyı ölçülmüş gibi sunuyor ya da
   şemada olmayan bir alanı varmış gibi gösteriyor.

### Tamamlanma kriteri

- ~~"AI Match" adı ya kaldırılmış ya da formülünün ölçtüğü şeye karşılık gelen
  bir adla değiştirilmiş.~~ ✅
- ~~Dashboard verim grafiğinde ölçülmemiş hiçbir seri "actual / gerçekleşen"
  olarak etiketlenmiyor.~~ ✅
- ~~`grep -rn "Math.random" resources/js/` → yalnızca açıklayıcı yorum.~~ ✅
- ~~`sprints` tablosunda `user_id` ve `start_date` var; `Sprint::$casts` iki
  tarih ucunu da `date` yapıyor.~~ ✅
- ~~Yeni açılan bir sprint'te `user_id` dolu.~~ ✅
- ~~Yeni açılan bir sprint'te `start_date` dolu.~~ ✅ Canlı doğrulama: dev
  veritabanındaki yeni sprint `start_date = 2026-08-16` ile doğdu (NULL
  değil).
- ~~Sprint yetkisi sahiplik üzerinden ifade edilebilir hâle gelir (ürün
  kararı; migration docblock'unda bilinçli olarak ertelendi).~~ ✅ **Karar
  verildi: edilmez.** Sahiplik tabanlı sprint yetkisi reddedildi (ADR-0012);
  `create-sprint` salt admin kalır, `sprints.user_id` salt köken kaydı olur
  ve NULL creator'lı legacy satırlar dolu satırlarla birebir aynı davranır
  (`tests/Feature/SprintAuthorizationTest.php`, "ADR-0012" bölümü). Kriter
  "yapılarak" değil "karar verilerek" kapandı — bkz. "Değerlendirildi,
  yapılmayacak" #9.
- ~~`grep -rn "due_date" app/` → boş.~~ ✅

### Büyüklük: S/M · Bağımlılıklar: yok (10.4'ün faydası Faz 8 ile birlikte artar; zorunlu değil)

### Riskler

- Grafik serisinin kaldırılması "dashboard boşaldı" olarak algılanabilir.
  Değişikliğin gerekçesi UI'da veya sürüm notunda görünür olmalı.
- `sprints.user_id` mevcut satırlarda NULL kalır (`cards.user_id` ile aynı
  desen — `docs/PROGRESS.md` Karar 1). Yetki kuralı NULL creator'ı ele almalı,
  yoksa eski sprintler kimseye ait olmayan ama herkese kapalı kayıtlara döner.
- `end_date`'e cast eklemek, bugün ham string bekleyen frontend/karşılaştırma
  kodunu kırabilir (`Sprints/Index.jsx` içindeki `isSprintOver` hesabı).

---

## Fazlar arası sıralama önerisi

> **Güncelleme (2026-08-31):** bu bölümdeki sıralama, aşağıdaki gerekçeler
> hâlâ geçerli olduğu için **tarihsel kayıt olarak** duruyor, ama fiilen
> geride kaldı: 6.5, 7, 8, 9 ve 10 artık tamamen kapandı (bkz. yukarıdaki
> durum kutuları). Faz 8'in son iki küçük açığı da karar olarak kapandı —
> Workspaces sayfasının yeniden adlandırılması reddedildi (ADR-0013),
> `is_completed`'ın compat katmanına indirgenmesi reddedildi (ADR-0014) —
> tıpkı Faz 10'un sprint sahiplik yetki kararının ADR-0012 ile
> "yapılmayarak" kapanması gibi (bkz. "Değerlendirildi, yapılmayacak" #9).
> Bu belgede artık başlanmamış planlı iş kalmadı.

**6.5 (kalan) → 8 → 9 → 10 (kalan)** *(özgün öneri, aşağıda korunuyor)*

Gerekçe:

1. **6.5 önce, çünkü diğer üç faz veriye dokunuyor.** Yedeği olmayan bir
   veritabanında tablo düşürmek (Faz 8) ve sahte kayıtları gerçek kayıtlardan
   ayırmadan veri toplamaya başlamak (Faz 9) geri alınamaz. Seeder maddesi
   **her koşumda büyüyen** bir borçtu (her `db:seed` altı sahte "clean"
   ground-truth kaydı daha üretiyordu) — bu yüzden ilk kapatılan o oldu. Geriye
   kalan yedek maddesi hâlâ Faz 8'in ön koşuludur.
2. **8, 9'dan önce, çünkü 9'un topladığı veri 8'in şemasına yazılır.** `status`
   ve `completed_at` geldikten sonra toplanan atamalar cycle time bilgisini de
   taşır; önce 9 yapılırsa aynı kayıtlar bu boyuttan yoksun toplanır ve geriye
   dönük üretilemez — `user_skill.created_at` damgasında bir kez yaşanan hatanın
   aynısı (`docs/PROGRESS.md`, engel 7).
3. **9, 10'dan önce, çünkü 10 bir temizlik fazı; 9 ise fazların tamamını anlamlı
   kılan veriyi üretiyor.** Faz 3'ün tüm yatırımı 9 gelene kadar ölçülemez
   durumda kalıyor. Sahte metrikleri temizlemek önemlidir ama hiçbir şeyin
   kilidini açmaz.
4. **10'un kalanı 8'den sonra ucuzlar.** `10.4`'ün geri kalanı bir yetki
   kararıdır ve o karar, board katmanı kalkıp `board_user.role` ile birlikte
   "ikinci yetki modeli" belirsizliği ortadan kalktıktan sonra tek bir model
   üzerinde verilir.

Sıralamayı bozmaya değecek istisna türü şudur: tek satırlık dürüstlük
düzeltmeleri (Faz 10'un 3. ve 5. maddeleri gibi) hiçbir fazı beklemez, fırsat
buldukça alınır — nitekim öyle de oldu.

---

## Değerlendirildi, yapılmayacak

Bu bölüm fazlar kadar önemlidir: aşağıdakiler unutulduğu için değil, **bakıldığı
ve reddedildiği** için burada.

| # | Konu | Neden hayır |
|---|---|---|
| 1 | **Çok-kiracılılık / workspace scoping** | `RosterCache`'in tüm anahtar şeması "aday havuzu isteği atana göre değişmez" olgusuna dayanıyor ve bu bir varsayım değil, `tests/Feature/AiEngineClientTest.php:642-675`'te testle mühürlü bir olgu. `AiInsightsController::recommend()` havuzu `User::with(['skills','badges'])->get()` ile kuruyor — ne `where`, ne kapsam. Kiracılık o anahtar şemasını (aksi hâlde IDOR'a döner; sınıfın kendi docblock'unda yazılı), tüm Policy katmanını ve dashboard agregasyonlarını yeniden açar. Tek kurumlu, tek takımlı bir araç için karşılığı yok. |
| 2 | **`board_user.role`'ü canlandırmak** | `board_user` üç rollü bir yetki modeli tanımlıyordu (`..._175730_create_board_user_table.php:18`) ama hiçbir kod okumuyordu. Canlandırmak, `users.role` (`admin` / `user` / `observer`) ile yan yana duran **ikinci bir yetki modeli** demekti — Faz 0.5'te kapatılan belirsizliğin yeni sürümü. Faz 8'de tablo düşürüldü (`2026_08_26_140000_drop_dead_board_layer.php`); soru artık geçersiz. |
| 3 | **KVKK/GDPR export/silme takımı** | Bu ölçekte uyumluluk tiyatrosu. Gerçek ve tek somut eksik: kullanıcı silindiğinde `sprint_files.user_id` `cascadeOnDelete` (`2026_05_18_120102_create_sprint_files_table.php:14`) satırları **veritabanı** seviyesinde siliyor, model olayı üretmiyor, dolayısıyla `SprintFileObserver`'ın unlink'i çalışmıyor ve baytlar diskte yetim kalıyor. Bu, `SprintVaultObserver`'ın sprint silme için yaptığının kullanıcı karşılığı — bir observer'lık iş, bir uyumluluk programı değil. |
| 4 | **ML modeli / embedding tabanlı eşleştirme** | `docs/PROGRESS.md` Karar 6'da zaten reddedildi. `docs/MATCHING.md:1001-1024`: tamamlanmış atama sayısı **0**. Etiketsiz bir problemde model eğitmek tanımsızdır. Faz 9 veri üretene kadar bu kapı kapalı. |
| 5 | **Prometheus / Grafana / OpenTelemetry** | Tek konteyner kümesi, tek kullanıcı, ölçülecek trafik yok. Gözlemlenebilirliğin faydalı yarısı (yapılandırılmış log + `/healthz`) zaten var (`tests/Feature/LoggingTest.php`, `tests/Feature/HealthCheckTest.php`). |
| 6 | **Uçtan uca şifreli chat** | `docs/E2E-DESIGN.md` bilinçli olarak **uygulanmadı**: tasarım yazıldı, maliyeti ve anahtar yönetimi sorumluluğu görüldü, uygulanmaması karar olarak kaydedildi. |
| 7 | **dnd-kit ile başlamak** | Sürükle-bırak bir durum makinesinin **arayüz şekeridir**, kendisi değil. Karar hâlâ geçerli: Faz 8 durum makinesini tıklamalı geçişle getirdi (`resources/js/Pages/Sprints/Index.jsx:715-733`), sürükle-bırak eklenmedi — ve eklenmeyecek, çünkü tıklamalı geçiş yetersiz kalmadı. `lists.position` kolonunun yorumu ("Sürükle-bırak sırası") bu sıralamanın tersini deneyen bir kod tabanının nasıl göründüğünü zaten gösteriyor: sıra kolonu var, sürükleyecek arayüz hiç olmadı; o kolon Faz 8'de board katmanıyla birlikte düşürüldü. |
| 8 | **v1'de CFD / akış analitiği ve WIP limitleri** | Geçiş günlüğü yok, gerçek kullanım yok. Bu ikisi olmadan üretilecek her eğri, `complexity * 4.8` kurgusunun (`DashboardStatsService.php:161`) kanban kılıklı tekrarı olur. **Yeniden değerlendirme koşulu artık karşılandı** — Faz 8 `completed_at`'i getirdi, Faz 9 gerçek atama akışını üretti — ama bu yalnızca koşulun karşılandığını gösterir, kararın kendisini değiştirmez; CFD/WIP hâlâ v1 kapsamı dışında ve ayrı bir değerlendirme gerektirir. |
| 9 | **Sahiplik tabanlı sprint yetkisi (`sprints.user_id`)** | Faz 10 madde 4b'nin ürün kararı (ADR-0012). Sahipliğin anlam kazanması için sprint açmanın admin dışına çıkması gerekirdi; bu üç yerleşik kuralla çelişiyordu: (1) `assign-tasks` admin — sahip, kendi sprint'ine kimseyi atayamazdı; (2) `updateStatus` toplu kapanışı (`ChangeSprintStatusAction.php:33-39`) başkalarının kartlarını kapatır (kart seviyesinde `CardPolicy::completeTask`'ın alakasız kullanıcıya reddettiği eylemin toptan hâli) ve `is_completed=1` üzerinden eval ground-truth havuzunu kirletirdi — Faz 6.5 madde 1'in kapattığı borcun başka kapıdan dönüşü; (3) `destroy` vault kaskadı, `SprintFilePolicy`'nin "yalnızca yükleyen siler" kuralını (`SprintFilePolicy.php:73-83`) sprint kapısından delerdi. `cards.user_id` deseniyle fark desen değil **irtifa**: kartın patlama yarıçapı tek kart, sprintinki tüm kartlar + vault + metrik/eval akışı. Kolon salt köken/audit kaydı olarak kalıyor; takım modeli değişirse (sprint planlama gerçekten dağıtılırsa) ADR-0012 yeniden açılır — zemin hazır. |

---

## Koşullu (belki)

| # | İş | Koşul |
|---|---|---|
| 1 | **`sprints.required_skill` virgüllü stringinin pivota taşınması** — bugün tek bir `string` kolonu (`2026_04_19_123530_create_sprints_table.php:19`, yorumu: "Basitçe yeteneği string tutalım") ve `SprintRequirementResolver` bunu metinden çözümlüyor. | Yetenek **yeniden adlandırma** gerçek bir kullanım hâline gelirse (bugün string eşleşmesi sessizce kopar), **veya** Faz 9'un 4. maddesinde sprint/görev yetenek formu zaten elden geçiyorsa — o zaman ayrı bir migration değil, o işin parçası olur. |
| 2 | **Sprint bazlı grup sohbeti** | Araç gerçekten çok kişili bir ekipte kullanılmaya başlarsa. Bugün chat yalnızca 1:1 DM ve şema bunu **iki kişiye** sabitliyor: `conversations.user_one_id` / `user_two_id` + `unique(['user_one_id','user_two_id'])` (`2026_05_06_195311_create_conversations_table.php:13-18`). Grup sohbeti bu tabloyu bir katılımcı pivotuna dönüştürmek demek — küçük bir özellik değil. |
| 3 | **Gerçek SMTP + davet e-postası** | Faz 6.5'teki admin-reset yetmez hâle gelirse (kullanıcı sayısı adminin elle parola dağıtamayacağı kadar artarsa, veya self-servis kayıt açılırsa). Altyapı hazır bekliyor: rotalar (`routes/auth.php:19-29`) ve özelleştirilmiş e-posta gövdesi (`AppServiceProvider.php:116-129`) var; eksik olan tek şey `MAIL_MAILER` (`.env.example:126`). |

---

## Doğrulama notları

Bu belge yazılırken keşif bulgularının tamamı kodda teyit edildi. Aşağıdakiler
**yanlış çıktı veya düzeltildi**; belgede düzeltilmiş hâlleri kullanıldı.

1. **`SprintPolicy` diye bir dosya yok.** `app/Policies/` altında `CardPolicy`,
   `ConversationPolicy`, `NotificationPolicy`, `SprintFilePolicy` var. Sprint
   yetkileri Gate tabanlı (`AppServiceProvider.php:79` `create-sprint`, salt
   admin). İddianın **özü** doğru — sprint sahibi ifade edilemediği için kural
   "yalnızca admin"den öteye gidemiyor — ama yeri Policy değil, Gate.
2. **"kanban" kelimesi repoda hiç geçmiyor" — neredeyse doğru.** Kodda,
   dokümanda, rotada ve migration'da hiç geçmiyor; tek eşleşme
   `storage/app/datasets/extended_skill_task_assignment.csv` (bir veri dosyası,
   uygulama kodu değil).
3. **"İlk commit'te board şeması var" — düzeltildi.** Deponun ilk commit'i
   (`d6f114c`) yalnızca `LICENSE`, `.gitignore`, `.gitattributes` içeriyor.
   Board şeması ilk **kod** commit'inde (`86b9c0a`). Ayrıca "sprint modeli iki
   ay sonra cıvatalandı" tespitindeki iki aylık fark **migration dosya
   adlarındadır** (`2026_02_16` vs `2026_04_19`); git geçmişinde ikisi de aynı
   commit'te geldiği için commit tarihleriyle doğrulanamaz. Doğrulanan asıl
   olgu şu: board katmanı için **hiçbir zaman** controller, route veya sayfa
   yazılmadı (`git log -S"BoardController"` boş).
4. **AUDIT I-4'ün yarısı artık geçerli değil.** Bulgu iki parçaydı;
   `TalentMatrixController`'daki `rand(100,999)` ile ID üretimi **düzeltilmiş**
   (`grep -rn "rand(" app/` boş döndü). Geriye yalnızca frontend tarafı kaldı ve
   onun da satır numarası kaymış: AUDIT `Dashboard.jsx:205` diyor, gerçek yer
   `Dashboard.jsx:440-447`.
5. **Bayat dokümantasyon notu (bu belgenin kapsamı dışında, kayıt için).**
   `docs/MATCHING.md:1146` ve
   `app/Console/Commands/ExportEvalDatasetCommand.php`'nin sınıf docblock'u
   ("KISIT" paragrafı) hâlâ
   "`Card::users()` ilişkisinde `withTimestamps()` yok" diyor; Faz 2'de eklendi
   (`app/Models/Card.php:73`). Bu bayatlık zararsız değil — Faz 6.5'in birinci
   maddesinin **aciliyeti tam olarak buradan** geliyor: damga artık var,
   dolayısıyla sahte seeder kayıtları bugün "clean" olarak dışa aktarılıyor.
   Aynı sınıfın `RosterCache` docblock'undaki `RosterCacheTest` referansı da
   bayat; o test `tests/Feature/AiEngineClientTest.php:642-675` içinde yaşıyor.
