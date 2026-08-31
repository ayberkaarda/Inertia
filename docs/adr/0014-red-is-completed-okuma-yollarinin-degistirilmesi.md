# ADR-0014 — `is_completed` okuma yollarının `status`'a çevrilmesi

**Durum:** reddedildi (Faz 8, Karar 11'in ikinci açık maddesi). Maddenin
kendisi kapanıyor ama **yapılmayarak**: hedeflenen okumalar tam olarak modelin
"dokunmayın" dediği okumalar. Maddenin gerçek kalıntısı — belgelenmiş ama
zorlanmamış bir değişmez — `tests/Feature/CardStatusInvariantTest.php` ile
kapatıldı. Yeniden açılma koşulu aşağıda **Sonuçlar**'da yazılı.

## Bağlam

`docs/PROGRESS.md:127`, Faz 8'in iki açık maddesinden birini şöyle tanımlıyor:
"`is_completed`'in `AiInsightsController`, `TalentMatrixController`,
`DashboardStatsService` içinde hâlâ doğrudan sorgulanması" — yani bu üç
çağrı noktası `status = 'done'`'a çevrilmeli, `is_completed` yalnızca geriye
dönük uyumluluk katmanına inmeliydi.

Madde yazıldığında bugünkü sözleşme henüz yoktu. O tarihten sonra iki şey
eklendi ve maddenin dayandığı zemini ortadan kaldırdı:

1. **İki yönlü senkron kancası.** `app/Models/Card.php:105-130`'daki
   `saving()` kancası `status`, `is_completed` ve `completed_at`'i tek bir
   değişmezde bağlıyor: `status === 'done'` <=> `is_completed === true` <=>
   `completed_at !== null` (`app/Models/Card.php:86-104`). `status`
   verilmişse o kazanıyor; yalnızca eski bayrak verilmişse `status` ona
   uyduruluyor. Yani bayrak artık bağımsız bir gerçek değil, aynı gerçeğin
   iki değerli izdüşümü.

2. **Yazılı bir ham-SQL sınırı.** Aynı docblock'un son paragrafı
   (`app/Models/Card.php:99-103`) sınırı açıkça çiziyor: `DB::table('cards')`
   üzerinden yazılan satırlarda kanca çalışmaz, dolayısıyla `status` DB
   varsayılanında (`todo`) kalırken `is_completed = 1` olabilir. Sonuç cümlesi
   maddenin tersini söylüyor: **"SQL seviyesindeki 'bitti mi' okumalarının bu
   yüzden `is_completed` üzerinde kalması gerekiyor; `status` alan seviyesinin
   görünümüdür."** Aynı gerekçe migration docblock'unda da yazılı
   (`database/migrations/2026_08_26_130000_add_status_and_completed_at_to_cards_table.php:22-30`),
   ve orada "okumaları `status`'a çevirmek o yolları sessizce bozardı" diye
   isim isim uyarılıyor.

Maddenin hedeflediği çağrı noktalarının hepsi tam da bu sınırın altında
kalıyor — üçü de sorgu kurucu (query builder) okuması, hiçbiri model
katmanından geçmiyor:

- `app/Http/Controllers/Api/AiInsightsController.php:93,144,242`
- `app/Http/Controllers/Api/TalentMatrixController.php:49`
- `app/Services/Dashboard/DashboardStatsService.php:79,86,117,190` — sonuncusu
  bir `DB::raw('SUM(CASE WHEN is_completed = 1 ...)')`, yani düpedüz SQL.

Maddede adı geçmeyen ama aynı sınıfa giren dördüncü bir okuma daha var ve
kritikliği diğer üçünün toplamından fazla:
`app/Console/Commands/ExportEvalDatasetCommand.php:210` — eşleştirme
değerlendirmesinin ground truth kapısı.

Yazma tarafında da değişmezi bozan bir yol kalmamış. Kancayı atlayan tek
toplu yazma, sprint kapanış kaskadı
(`app/Actions/Sprints/ChangeSprintStatusAction.php:33-39`) ve o kaskad üç
kolonu da **elle** yazıyor; kodun kendi yorumu neden böyle olduğunu söylüyor
(`:25-28`: "üç kolonu da elle yazmak zorundayız, yoksa kaskad sessizce
`is_completed = 1` ama `status = todo` satırları bırakırdı") ve zaten `done`
olan kartların dışarıda tutulmasının gerekçesini de yazıyor (`:30-32`:
gerçek tamamlanma anı ezilirse lead time bozulur).

## Karar

**Bu okumalar `status`'a ÇEVRİLMEZ ve `is_completed` bir uyumluluk katmanına
indirgenmez.** Dört çağrı noktası da olduğu gibi kalır.

Gerekçe:

1. **Madde, modelin yazılı talimatıyla doğrudan çelişiyor.** İstenen değişiklik
   `app/Models/Card.php:99-103`'ün "SQL seviyesindeki okumalar `is_completed`
   üzerinde kalmalı" cümlesinin tam tersi. İki belgeden biri yanlış olmak
   zorunda; yanlış olan, sözleşme yazılmadan önce tanımlanmış madde.

2. **Davranış değişmezdi, risk değişirdi.** Değişmez tuttuğu sürece
   `is_completed = true` ile `status = 'done'` aynı satır kümesini döndürür —
   yani rewrite sıfır davranış farkı üretir. Fark yalnızca bozulma anında
   ortaya çıkar: kancayı atlayan bir satırda `is_completed = 1` yazılıp
   `status` varsayılanda kalırsa, bugünkü okumalar o kartı bitmiş sayar
   (doğru olan), `status` tabanlı okumalar saymaz. Yani rewrite, sessiz
   veri kaybı riskini artırır, azaltmaz.

3. **`is_completed`'in ikinci bir rolü daha var ve o rol okuma değil, bekçilik.**
   `app/Actions/Tasks/CompleteTaskAction.php:50` ödülleri "done'a İLK giriş"
   koşuluna bağlarken hem `completed_at`'e hem `is_completed`'e bakıyor;
   ikinci bekçi tam olarak ham SQL ile yazılmış, damgası hiç oluşmamış eski
   satırların ikinci kez XP/rozet üretmesini engellemek için orada. Bayrağı
   "yalnızca geriye dönük uyumluluk" ilan etmek bu bekçiyi de kozmetik
   göstermiş olurdu.

4. **Kolonun düşürülmesinin sırası zaten yazılı.** Migration docblock'u
   (`:30`) `is_completed`'in düşürülmesini "`status`'un tek yazan yol olduğu
   kanıtlandıktan sonraki bir iş" olarak tanımlıyor. Okumaları önden çevirmek,
   o kanıtın önüne geçmek olurdu — ve kanıt bugün yok: `ChangeSprintStatusAction`
   hâlâ üç kolona birden yazan bir toplu UPDATE.

**Maddenin gerçek kalıntısı** şuydu: değişmez üç ayrı docblock'ta yazılıydı ama
hiçbir yerde bütün olarak zorlanmıyordu. Parçalı bekçiler vardı
(`tests/Feature/CardStatusTransitionTest.php` HTTP ucundan,
`tests/Feature/SeederSafetyTest.php` yalnızca seeder çıktısı üzerinden), fakat
yarın bir toplu UPDATE, migration ya da seeder bir kolonu yazıp diğer ikisini
unutsa hiçbir test kırılmıyordu. Değeri olan iş buydu ve yapıldı:
`tests/Feature/CardStatusInvariantTest.php` bugün var olan her yazma yolunu
(doğum, `status` yazan yol, yalnızca bayrak yazan eski yol, damganın ilk
girişte yazılıp bir daha tazelenmemesi, model üzerinden zorlanmış `done`
çıkışı, sprint kaskadı) model seviyesinde kilitliyor ve sonunda tabloyu **tek
bir ihlal sorgusuyla** tarıyor — böylece yeni bir yazma yolu için ayrıca test
yazılmasa bile, o yol tabloya tutarsız bir satır bıraktığı anda yakalanıyor.

## Sonuçlar

- Dört okuma noktası (`AiInsightsController`, `TalentMatrixController`,
  `DashboardStatsService`, `ExportEvalDatasetCommand`) değişmedi. Doğrulukları
  artık bir varsayıma değil, testle mühürlü bir değişmeze dayanıyor.
- `docs/PROGRESS.md` Karar 11'in bu maddesi kapandı: yapılarak değil,
  reddedilerek. Kararın gerekçesi bu dosyadır; madde metni tek başına
  okunursa hâlâ "yapılacak iş" gibi görünür, oysa değildir.
- Test dosyası aynı zamanda bir **belgeleyici bulgu** kaydediyor:
  `Card::ALLOWED_TRANSITIONS`'ta `done` terminal (`app/Models/Card.php:59-63`)
  ama bu tabloyu zorlayan tek yer `app/Actions/Tasks/ChangeTaskStatusAction.php:45`.
  Model katmanı kapıyı kendisi kilitlemiyor — doğrudan bir `save()` `done`'dan
  çıkabilir. Çıkışta değişmez yine korunuyor (bayrak da damga da geri alınıyor)
  ama damga geri dönülemez biçimde kayboluyor. Bu bir hata olarak
  **düzeltilmedi**; kapı bilerek eylem katmanında duruyor ve artık testte
  yazılı.
- Değişmez, `is_completed`'in `status`'un sadık bir izdüşümü olmasına
  dayanıyor. **Bu karar şu anda yeniden açılır:** `status` bir gün
  `is_completed`'ten TÜRETİLEMEYEN bir değer kazanırsa — dördüncü bir durum
  (ör. `blocked`, `cancelled`), kolon başına durum geçmişi, ya da kısmi
  tamamlanma kavramı — iki değerli bayrak o gerçeği taşıyamaz hale gelir ve
  okumaların `status`'a taşınması zorunlu olur. Aynı gün
  `CardStatusInvariantTest`'in "done değilse bayrak false" iddiası da
  yeniden tanımlanmak zorundadır: yeni durum "bitmiş" mi sayılacak, sorusu
  önce yanıtlanmalıdır.
- İkinci bir yeniden açılma kapısı: `ChangeSprintStatusAction` (kancayı atlayan
  son toplu yazma yolu) bir gün model katmanından geçirilirse, "`status` tek
  yazan yoldur" kanıtı oluşur ve migration docblock'unun (`:30`) tarif ettiği
  asıl iş — kolonun düşürülmesi — sırasını almış olur. Okumaların çevrilmesi o
  işin bir parçası olarak yeniden değerlendirilir.
- ADR'ler yazıldıktan sonra **düzenlenmez** (`docs/adr/README.md:19-20`). Bu
  karar yukarıdaki koşullardan biriyle yeniden açılırsa bu dosya olduğu gibi
  kalır; yeni bir ADR yazılır ve buranın durumu `değiştirildi (ADR-XXXX ile)`
  olarak güncellenir.
