# ADR-0012 — Sahiplik tabanlı sprint yetkisi

**Durum:** reddedildi (Faz 10, madde 4b). `sprints.user_id` salt köken/audit
kaydıdır; sprint yönetimi admin işlevi olarak kalır. Takım modeli değişirse
(sprint planlama gerçekten admin dışına dağıtılmak istenirse) **yeniden
açılmalıdır** — kolon dolu, kapı açık.

## Bağlam

Faz 10 madde 4, `sprints` tablosuna `user_id` (creator, nullable,
`nullOnDelete`) kolonunu ekledi
(`database/migrations/2026_08_26_120000_add_creator_and_start_date_to_sprints_table.php`)
ve yazma yolunu bağladı: yeni açılan her sprint dolu sahiple doğuyor
(`app/Actions/Sprints/CreateSprintAction.php`). Migration docblock'u yetki
kararını **bilerek** erteledi: "sprint'i açan kişi kendi sprint'ini
düzenleyebilir mi?" bir ürün kararıdır ve kolonun eklenmesiyle birlikte
verilmemeliydi.

Karar anındaki durum:

- Sprint yönetiminin dört ucu — `store`, `update`, `destroy`, `updateStatus`
  (`app/Http/Controllers/SprintController.php:93,108,122,138`) — **tek**
  gate'ten geçiyor: `create-sprint`
  (`app/Providers/AppServiceProvider.php:93`), salt admin. Bulgunun kendisi:
  adı "create" olan bir gate dört farklı soruyu yanıtlıyor. Bu bir tasarım
  hatası değil, tek bir kuralın dört çağrı noktası — "sprint yönetimi bir
  admin işlevidir" — ama ad bunu söylemiyor; ad tarihseldir ve bu ADR'yle
  kayda geçirilmiştir.
- Kart tarafında sahiplik zaten yaşıyor: `cards.user_id` +
  `CardPolicy::editTask/deleteTask` (admin VEYA oluşturan, observer hariç,
  `app/Policies/CardPolicy.php:21-34,62-66`). Yani "creator kolonu + Policy"
  deseni bu projede kurulu ve kanıtlı.
- Vault erişimi üçüncü bir eksende tanımlı: `SprintFilePolicy` sprint'e
  erişimi **görev atamasına** bağlıyor (`accessibleSprints`,
  `app/Policies/SprintFilePolicy.php:31-37`), silmeyi ise **yalnızca
  yükleyene** veriyor (`:73-83`).
- Geçmiş satırlarda `user_id` NULL: backfill yapılmadı, `cards.user_id` ile
  aynı desen (`docs/PROGRESS.md` Karar 1 — uydurulacak kaynak yok).

Seçenek uzayı: (A) sahip kendi sprint'ini yönetir (`create-sprint` admin
dışına açılır, düzenleme/silme/durum "sahip veya admin" olur), (B) salt admin
kalır ve kolon köken kaydı olur, (C) arası (ör. sahip durum değiştirir ama
silemez).

## Karar

**Sprint yetkisi sahiplik üzerinden İFADE EDİLMEZ.** `create-sprint` salt
admin kalır, `SprintPolicy` yazılmaz, `sprints.user_id` hiçbir yetki
kontrolünde okunmaz. Kolonun kalan değeri köken/audit kaydıdır ("bu sprint'i
kim açtı") ve ileride bir UI etiketinden ibaret kalabilir.

Gerekçe:

1. **Sahiplik ancak sprint açma admin dışına çıkarsa anlam kazanır — ve asıl
   ürün değişikliği odur.** Sprint açma admin'de kaldığı sürece her sprintin
   sahibi bir admin'dir ve "sahip veya admin" kuralı ölü koda iner (tek
   istisna, sonradan yetkisi düşürülmüş eski bir admin — o da sahipliğin
   gerekçesi değil, kazara açılmış bir arka kapı olurdu). Yani seçenek A'nın
   gerçek içeriği bir yetki refactor'ı değil, "her kullanıcı sprint açabilir"
   ürün kararıdır.

2. **Sprint açmayı açmak, üç yerleşik kuralla çelişir.** `create-sprint`
   gate'inin dört çağrı noktası dört bağımsız soru değildir; sahiplik kuralı
   yazılsaydı en tehlikeli iki eylem sahibe geçerdi:
   - `updateStatus` → `ChangeSprintStatusAction`
     (`app/Actions/Sprints/ChangeSprintStatusAction.php:33-39`) sprint
     `completed` olduğunda içindeki bitmemiş **tüm** kartları toplu UPDATE ile
     kapatıyor — başkalarının kartları dahil. Kart seviyesinde tam bu eylem
     alakasız kullanıcıya kapalı (`CardPolicy::completeTask`,
     `app/Policies/CardPolicy.php:44-58`): tamamlama ödül motoruna dokunduğu
     için yalnızca admin, atanan veya oluşturan tamamlayabilir. Sahip-admin
     olmayan birine sprint kapanışı vermek, kart politikasının tek tek
     reddettiğini toptan vermek olurdu. Üstelik her toplu kapanış
     `is_completed = 1` satırları üretir — yani eval export'un ground-truth
     kaynağı (`docs/MATCHING.md`, `ExportEvalDatasetCommand`). Faz 6.5 madde
     1'in bütün mücadelesi sahte "clean" kayıtların bu havuza karışmasını
     durdurmaktı; admin olmayan ellerle üretilebilen toplu kapanış aynı
     kirliliği başka kapıdan geri getirirdi.
   - `destroy` → `sprint_files.sprint_id` `cascadeOnDelete`
     (`database/migrations/2026_05_18_120102_create_sprint_files_table.php:13`)
     ve `SprintVaultObserver` sprint silinince vault klasörünün tamamını
     diskten siliyor. `SprintFilePolicy` ise dosya silmeyi **yalnızca
     yükleyene** ve yalnızca aktif sprintte veriyor
     (`app/Policies/SprintFilePolicy.php:73-83`); vault'a erişim bile görev
     atamasına bağlı (`:31-37`). Sprint sahibi o sprint'te görevli olmak
     zorunda dahi değil — sahibe silme vermek, vault'un kendi tek-kaynak
     kuralını sprint kapısından delerdi.
   - `assign-tasks` admin'de (`app/Providers/AppServiceProvider.php:98`):
     planlama katmanı bilerek merkezî. Kullanıcının açtığı sprint,
     sahibinin kimseyi atayamadığı bir konteyner olurdu — yarım açılmış bir
     akış; atamayı da açmak ise kimsenin istemediği çok daha büyük bir ürün
     değişikliği.

3. **NULL creator sorunu B'de kendiliğinden çözülüyor.** `docs/ROADMAP.md`
   Faz 10 risk satırı, yetki kuralı NULL'ı ele almazsa eski sprintlerin
   "kimseye ait olmayan ama herkese kapalı" kayıtlara döneceği konusunda
   uyarıyordu. Yetki kolona hiç bakmayınca NULL ile dolu satır arasında
   davranış farkı yok: eski ve yeni sprintler birebir aynı kurala tabi
   (admin), sessizce herkese açılan da, kilitli kalan da yok. Bu,
   `tests/Feature/SprintAuthorizationTest.php`'de testle mühürlü.

4. **İkinci yetki modeli riski.** Seçenek A, `board_user.role`'ü
   (`docs/ROADMAP.md` "Değerlendirildi, yapılmayacak" #2 — Faz 8'de düşürülen
   ikinci yetki modeli) harfiyen geri getirmezdi; creator sahipliği kurulu
   kart deseninin kendisi. Ama admin küratörlüğü varsayan bir araçta
   (atama, öneri döngüsü, dashboard metrikleri) `users.role`'ün yanına
   ikinci bir **planlama otoritesi** koyardı. Kart ile sprint arasındaki
   fark desen değil **irtifa** farkı: kart sahibinin patlama yarıçapı tek
   kart; sprint sahibininki sprintin bütün kartları, bütün vault dosyaları
   ve metrik/eval akışı. Aynı desen farklı irtifada farklı karardır.

Seçenek C (sahip durum değiştirir ama silemez) ayrıca reddedildi: durum
değiştirme, yukarıdaki analizde **en** tehlikeli eylem (toplu kapanış +
ground-truth üretimi). C, A'nın en riskli parçasını tutup en zararsızını
kısıtlayan bir orta yol — orta yolun tersi.

## Sonuçlar

- `sprints.user_id` koddaki tek rolü köken kaydı; bu, kolonun yanına yazıldı
  (`app/Models/Sprint.php` `creator()` docblock'u + `@property` satırı,
  `app/Providers/AppServiceProvider.php:78-92` gate yorumu). `cards.user_id`
  ile aynı adı taşıyıp farklı rol oynaması bilinen bir asimetri ve artık
  her iki uçta da açıkça belgelendi.
- `create-sprint` adı **değiştirilmedi** (dört çağrı noktası + iki test onu
  string olarak tanıyor); adının tarihsel olduğu ve gerçek kuralın "sprint
  yönetimi" olduğu gate tanımının ve `SprintController` docblock'unun üstünde
  yazılı. İleride bir refactor `manage-sprints` olarak yeniden adlandırırsa
  bu ADR engel değil — kural aynı kaldığı sürece ad kozmetiktir.
- Davranış testle mühürlü (`tests/Feature/SprintAuthorizationTest.php`,
  "ADR-0012" bölümü): admin olmayan bir kullanıcı **kendi user_id'sini
  taşıyan** sprint'i bile güncelleyemez/silemez/durumunu değiştiremez; NULL
  creator'lı legacy sprint admin için dolu-creator'lı sprint ile birebir aynı
  davranır.
- `docs/ROADMAP.md` Faz 10 tamamlanma kriteri "sahiplik üzerinden ifade
  edilebilir hâle gelir" maddesi bu kararla kapandı (yapılmayarak) ve konu
  "Değerlendirildi, yapılmayacak" tablosuna taşındı.
- **Yeniden açılma koşulu nettir:** sprint planlamanın gerçekten admin dışına
  dağıtılması istenirse (ör. takım liderleri), karar yeniden açılır. O gün
  yazılacak şey bir `SprintPolicy`'dir ve zemin hazırdır: kolon var, yazma
  yolu dolu, `CardPolicy` deseni örnek. Ama o kararın önce yukarıdaki üç
  çelişkiyi çözmesi gerekir — özellikle toplu kapanışın eval verisine etkisi
  ve vault kaskadı.
