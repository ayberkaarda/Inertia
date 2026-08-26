# ROADMAP — Neural Link (Inertia)

> **Bu dosya yalnızca HENÜZ BAŞLANMAMIŞ planlı işleri tutar.**
> Yürütme durumu burada değil, `docs/PROGRESS.md`'dedir: tamamlanan fazlar
> (-1, 0, 0.5, 1, 1.5, 2, 3A–3D, 4, 5) ve Faz 6'nın bölünme kararı orada
> kayıtlıdır. Bir faz başladığında durumu PROGRESS'e taşınır; burada yalnızca
> kapsam tanımı kalır.
>
> Faz 7 (dokümantasyon, ADR, TS migrasyonu) zaten `docs/PROGRESS.md`'de
> "bekliyor" olarak izleniyor, bu yüzden burada tekrar tanımlanmadı.
>
> Aşağıdaki her iddia bu depodaki koda `dosya:satır` ile bağlıdır. Bir keşif
> taramasından gelip **kodda doğrulanamayan** maddeler "Doğrulama notları"
> bölümünde düzeltilmiş hâliyle listelendi.
>
> **DİKKAT — bu belge yazılırken kapsamının bir kısmı paralel bir çalışmada
> uygulandı.** Faz 6.5'in 1. maddesi ve Faz 10'un beş maddesinden dördü
> çalışma ağacına indi. Bunlar aşağıda `✅ UYGULANDI` işaretiyle **duruyor**
> (silinmediler, çünkü gerekçeleri ve `dosya:satır` kanıtları hâlâ geçerli),
> ama artık planlanmış iş değiller: yürütme kaydı `docs/PROGRESS.md`'ye
> aittir ve oraya o dosyanın sahibi tarafından yazılmalıdır. Kalan işler
> `⬜` ile işaretli.
>
> Son güncelleme: 2026-08-26 (durum anlık görüntüsü; paralel çalışma sürüyordu)

---

## Faz 6.5 — Operasyonel güvenlik ağı (S)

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

2. **Admin "parola sıfırla" aksiyonu.** · `⬜`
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

3. **Veritabanı yedeği.** · `⬜`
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
- Admin panelinden bir kullanıcının parolası sıfırlanabilir ve o kullanıcı yeni
  parolayla giriş yapabilir (feature test).
- Yedek işi bir dump dosyası üretir, saklama penceresi eski dosyaları siler ve
  README'deki restore adımı boş bir veritabanında çalıştırılıp doğrulanır.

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

## Faz 8 — Kanban dürüstleştirme (M)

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

2. **KRİTİK ÖN KOŞUL — `done → in_progress` geçişi, yan etkiler telafi
   edilebilir olmadan AÇILAMAZ.**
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

3. **Sprint kartı UI'ında üç kolon.** Görevler `todo` / `in_progress` / `done`
   kolonlarında gösterilir; geçiş **tıklamayla** yapılır. Sürükle-bırak
   YOK — bkz. "Değerlendirildi, yapılmayacak". Bugünkü UI tek bir onay kutusu
   (`resources/js/Pages/Sprints/Index.jsx`, `is_completed` koşullu sınıflar).

4. **Ölü board katmanı düşürülür.** `workspaces`, `boards`, `lists` (model adı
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
   - "Workspaces" sayfası (`resources/js/Pages/Workspaces/Index.jsx`,
     `routes/web.php:38`) yeniden adlandırılır veya Dashboard'a katılır;
     içeriği zaten sprint istatistiği — `Api\WorkspaceController` sprint ve kart
     agregasyonları döndürüyor, tek bir board satırı okumuyor.

5. **Kazanç.** `completed_at` gelmeden lead time ve cycle time hesaplanamaz:
   bugün tamamlanma anının tek izi `cards.updated_at` ve o kolon her düzenlemede
   eziliyor. Bu, mevcut kodda ölçülebilir bir hata olarak duruyor —
   `AiInsightsController.php:80,97,102` son 30/60 günlük "gelişim" hesabını
   `cards.updated_at` üzerinden yapıyor, yani başlığı düzeltilen eski bir kart
   bugün tamamlanmış gibi sayılıyor.

### Tamamlanma kriteri

- `cards.status` ve `cards.completed_at` migration'ı çalışır; mevcut satırlar
  `is_completed`'dan doğru şekilde geriye doldurulur (`true → done`).
- `is_completed` referansı yalnızca geriye dönük uyumluluk katmanında kalır;
  yukarıdaki tablodaki 22 dosyanın tamamı taranmış olur.
- Sprint ekranında bir görev tıklamayla `todo → in_progress → done` yürür ve
  `done → in_progress` **kapalıdır** (madde 2 karşılanana kadar 403 / disabled).
- `workspaces`, `boards`, `lists`, `board_user` tabloları migration ile
  düşürülür; `grep -r "BoardList\|Workspace" app/ resources/ routes/` **boş**
  döner.
- Bir kart için `completed_at - created_at` sorgulanabilir ve bunu doğrulayan
  bir test vardır.
- `php artisan test` yeşil kalır; `DatabaseIntegrityTest`'in index beklentileri
  yeni şemaya göre güncellenmiştir.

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

## Faz 9 — Öneri döngüsü ve veri toplama (M)

### Amaç

Öneri motorunu bir demo ekranından **kapalı bir döngüye** çevirmek: gerçek kart
seç → öneri al → ata → ne olduğunu kaydet. Faz 3'ün dört alt fazı ve tüm
değerlendirme altyapısı bugün **sıfır gerçek kayıtla** boşta duruyor
(`docs/MATCHING.md:1001-1024`, "Data volume": `cards WHERE is_completed = 1` →
**0**). Bu faz, o veriyi üretecek akıştır.

### İş kalemleri

1. **AiInsights ekranına gerçek kart seçici.**
   Backend `card_id`'yi zaten kabul ediyor
   (`app/Http/Controllers/Api/AiInsightsController.php:315-319` doğrulama,
   `:343-346` kartın yüklenmesi) ve kart geldiğinde motora yapılandırılmış
   `required_skills` + `complexity_level` gidiyor. Frontend ise yalnızca serbest
   metin gönderiyor: `resources/js/Pages/AiInsights.jsx:33-35` gövdede sadece
   `task_description` var. Yani sözleşmenin zengin yarısı üretimde hiç
   kullanılmıyor. Bu, `docs/PROGRESS.md` "Açık sorular" tablosundaki 6. sorunun
   (serbest metin mi `card_id` mi) uygulama tarafındaki cevabıdır.

2. **Öneri kartında "ata" butonu.**
   Uç hazır: `routes/web.php:54` → `SprintController::assignUserToTask`
   (`:151-160`), `assign-tasks` gate'i `AppServiceProvider.php:84`'te tanımlı ve
   controller'da çağrılıyor. Eksik olan tek şey öneri sonucundan bu uca giden
   düğme.

3. **`recommendation_events` tablosu.**
   Kaydedilecekler: hangi kart, hangi istek gövdesi (veya özeti), kimlere hangi
   skorlar gösterildi, kim seçildi, seçim öneri sırasının kaçıncısıydı, ne zaman.
   Bu tablo "öneri kabul oranı" sorusunu **ilk kez sorulabilir** kılar; bugün
   böyle bir soruyu cevaplayacak hiçbir kayıt yok.

4. **Kart başına yetenek / seviye küratörlüğü UI'ı.**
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

- AiInsights ekranından bir kart seçilip öneri alındığında istek gövdesinde
  `card_id` gider (frontend testi + sözleşme kontrolü).
- Öneri kartındaki "ata" düğmesi `tasks.assign` ucunu çağırır ve `card_user`'a
  damgalı bir satır yazar.
- Her öneri gösterimi ve her seçim `recommendation_events`'e bir satır düşürür;
  "kabul oranı" tek bir sorguyla hesaplanabilir.
- En az bir kartta `min_required_level > 1` UI üzerinden ayarlanabilir ve bu
  değer motora giden gövdede görünür.
- Eval export çıktısı **sıfırdan büyük** sayıda `clean` kayıt içerir (demo veri
  hariç, bkz. Faz 6.5).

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

## Faz 10 — Sahte metrik dürüstleştirme ve şema tamamlama (S/M) · büyük ölçüde UYGULANDI

> **Durum:** bu belge yazılırken paralel bir çalışma bu fazın beş maddesinden
> dördünü uyguladı. Aşağıda hepsi duruyor — gerekçeler ve kanıtlar hâlâ
> geçerli — ama yalnızca `⬜` işaretli olan hâlâ planlanmış iştir. Yürütme
> kaydı `docs/PROGRESS.md`'ye aittir.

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
   · `✅ ŞEMA + MODEL` / `⬜ KALAN İŞ VAR`
   **Yapıldı:** migration indi
   (`2026_08_26_120000_add_creator_and_start_date_to_sprints_table.php`;
   `user_id` nullable + `nullOnDelete`, `start_date` nullable, backfill
   **bilinçli olarak yok**) ve model tarafı tamamlandı — `Sprint::$fillable`'a
   `user_id` + `start_date`, `$casts`'a iki tarih ucu için `date`, ve bir
   `creator()` ilişkisi (`app/Models/Sprint.php:25-48`).
   Yazma yolu da indi: `SprintController::store()` (`:69-74`) artık
   `$request->user()?->id`'yi geçiriyor ve `CreateSprintAction`
   `sprints.user_id`'yi yazıyor — yeni açılan her sprint dolu sahiple doğuyor.
   **⬜ Kalan iki şey:**
   (a) **`start_date` hâlâ hiçbir yerde yazılmıyor.** `StoreSprintRequest::rules()`
   (`:31-35`) yalnızca `name`, `end_date`, `required_skill` alıyor; kolon var,
   dolduran yok. "Sprint'in %60'ı geçti" türü her ifade hâlâ imkânsız.
   (b) **Yetki kuralı hâlâ sahipliği kullanmıyor.** Migration docblock'u bunu
   **bilerek** ertelemiş, çünkü ürün kararı: "sprint'i açan kişi kendi
   sprint'ini düzenleyebilir mi?". Karar verilene kadar
   `Gate::define('create-sprint', ...)` (`AppServiceProvider.php:79`) salt admin
   kalır ve kolonun açtığı imkân kullanılmamış olur.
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
- **⬜ Yeni açılan bir sprint'te `start_date` dolu.** Bugün hâlâ NULL — kolon
  var, yazan yol yok.
- **⬜ Sprint yetkisi sahiplik üzerinden ifade edilebilir hâle gelir** (ürün
  kararı; migration docblock'unda bilinçli olarak ertelendi).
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

**6.5 (kalan) → 8 → 9 → 10 (kalan)**

Not: Faz 6.5'in 1. maddesi ve Faz 10'un dört maddesi paralel çalışmada zaten
indiği için sıradaki gerçek iş **6.5'in admin-reset ve yedek maddeleridir**;
Faz 10'dan geriye tek bir küçük iş kalıyor (sprint sahipliğinin yazılması ve
yetki kararı) ve o iş artık herhangi bir fazın içinde alınabilir.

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
| 2 | **`board_user.role`'ü canlandırmak** | `board_user` üç rollü bir yetki modeli tanımlıyor (`..._175730_create_board_user_table.php:18`) ama hiçbir kod okumuyor. Canlandırmak, `users.role` (`admin` / `user` / `observer`) ile yan yana duran **ikinci bir yetki modeli** demek — Faz 0.5'te kapatılan belirsizliğin yeni sürümü. Faz 8'de tablo düşürülüyor. |
| 3 | **KVKK/GDPR export/silme takımı** | Bu ölçekte uyumluluk tiyatrosu. Gerçek ve tek somut eksik: kullanıcı silindiğinde `sprint_files.user_id` `cascadeOnDelete` (`2026_05_18_120102_create_sprint_files_table.php:14`) satırları **veritabanı** seviyesinde siliyor, model olayı üretmiyor, dolayısıyla `SprintFileObserver`'ın unlink'i çalışmıyor ve baytlar diskte yetim kalıyor. Bu, `SprintVaultObserver`'ın sprint silme için yaptığının kullanıcı karşılığı — bir observer'lık iş, bir uyumluluk programı değil. |
| 4 | **ML modeli / embedding tabanlı eşleştirme** | `docs/PROGRESS.md` Karar 6'da zaten reddedildi. `docs/MATCHING.md:1001-1024`: tamamlanmış atama sayısı **0**. Etiketsiz bir problemde model eğitmek tanımsızdır. Faz 9 veri üretene kadar bu kapı kapalı. |
| 5 | **Prometheus / Grafana / OpenTelemetry** | Tek konteyner kümesi, tek kullanıcı, ölçülecek trafik yok. Gözlemlenebilirliğin faydalı yarısı (yapılandırılmış log + `/healthz`) zaten var (`tests/Feature/LoggingTest.php`, `tests/Feature/HealthCheckTest.php`). |
| 6 | **Uçtan uca şifreli chat** | `docs/E2E-DESIGN.md` bilinçli olarak **uygulanmadı**: tasarım yazıldı, maliyeti ve anahtar yönetimi sorumluluğu görüldü, uygulanmaması karar olarak kaydedildi. |
| 7 | **dnd-kit ile başlamak** | Sürükle-bırak bir durum makinesinin **arayüz şekeridir**, kendisi değil. Bugün `todo` / `in_progress` diye bir durum yok (`cards.is_completed` iki değerli). Önce durum makinesi (Faz 8), sürükle-bırak en son — ve ancak tıklamayla geçiş yetersiz kaldığında. `lists.position` kolonunun yorumu ("Sürükle-bırak sırası") bu sıralamanın tersini deneyen bir kod tabanının nasıl göründüğünü zaten gösteriyor: sıra kolonu var, sürükleyecek arayüz hiç olmadı. |
| 8 | **v1'de CFD / akış analitiği ve WIP limitleri** | Geçiş günlüğü yok, gerçek kullanım yok. Bu ikisi olmadan üretilecek her eğri, `complexity * 4.8` kurgusunun (`DashboardStatsService.php:161`) kanban kılıklı tekrarı olur. Faz 8 `completed_at`'i getirdikten ve Faz 9 gerçek akışı ürettikten sonra yeniden değerlendirilir. |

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
