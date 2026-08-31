# ADR-0013 — Workspaces yeniden adlandırılması

**Durum:** reddedildi (Faz 8, madde a). Kozmetik bir yeniden adlandırma; yalnızca
rota başka bir gerekçeyle zaten değişiyorsa aynı commit'e binebilir.

## Bağlam

Faz 8 madde 4, ölü board katmanını (`workspaces`, `boards`, `lists`,
`board_user` tabloları, `Workspace`/`Board`/`BoardList` modelleri) düşürdü
(`database/migrations/2026_08_26_140000_drop_dead_board_layer.php`). Bu işin
"tabloları/modelleri kaldır" kısmı tam; geriye tek bir kozmetik iş kaldı:
`WorkspaceController`, `resources/js/Pages/Workspaces/Index.jsx` ve
`/workspaces` rotası (`routes/web.php:57`:
`Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');`)
board döneminden kalma adı taşımaya devam ediyor — `docs/PROGRESS.md` Karar 11
bunu açık madde olarak listeliyor.

Controller'ın kendisi bu durumu zaten belgeliyor
(`app/Http/Controllers/Api/WorkspaceController.php:41-45`):

> "Bu liste HİÇBİR ZAMAN board okumadı — kaynağı baştan beri
> `Sprint::whereIn('status', ...)`. 'Board' adlandırması ölü board katmanından
> kalma bir yanlış etiketti ve o katmanla birlikte düştü. Rota adı
> (`workspaces.index`) ve sayfa bileşeni adı DEĞİŞMEDİ: ikisi de
> `routes/web.php`'ye bağlı, o dosya kapsam dışı."

Yani controller bugün yalnızca sprint/kart agregasyonu döndürüyor
(`app/Http/Controllers/Api/WorkspaceController.php:14-138`: üst stat kartları, aktif sprint listesi,
yazar/iş yükü tablosu) — hiçbir board/list/workspace veri modeline dokunmuyor.
Ad ("Workspaces") davranışla artık örtüşmüyor; bu bir tasarım hatası değil,
tarihsel bir kalıntı.

Adı taşıyan yerler yalnızca controller ve rota ile sınırlı değil, Faz 7'nin
i18n çalışmasıyla genişledi:

- `resources/js/i18n/locales/en/workspaces.json` ve
  `resources/js/i18n/locales/tr/workspaces.json` — `workspaces` isimli ayrı
  bir çeviri namespace'i.
- `resources/js/i18n/types/workspaces.d.ts` — bu namespace'i
  `ResourceNamespaceMap`'e kaydeden tip dosyası.
- Sayfa bileşeni bu paketten `workspaces:sprints.columns.*` biçimli anahtarlar
  okuyor: `resources/js/Pages/Workspaces/Index.jsx:54,57,60` (örn.
  `t('workspaces:sprints.columns.balance')`).
- İki feature test doğrudan bu sayfanın kaynağına ve rota adına bağlı:
  `tests/Feature/MetricHonestyTest.php:120,146,155,164,180` (`route('workspaces.index')`
  çağırıyor, `resources/js/Pages/Workspaces/Index.jsx` kaynağını okuyup
  `workspaces:sprints.columns.balance` dizesini arıyor) ve
  `tests/Feature/QueryEfficiencyTest.php:411,415` (`route('workspaces.index')`
  ve `->component('Workspaces/Index')` doğrulaması).

Faz 10 madde 1 zaten bu ekranın "AI Match" adını "Complexity Balance" olarak
dürüstleştirdi (`app/Http/Controllers/Api/WorkspaceController.php:48-64`) — yani ekranın **içindeki**
bir isim sorunu daha önce çözüldü; geriye ekranın **kendi** adı kaldı.

## Karar

**Workspaces adı DEĞİŞTİRİLMEZ.** `WorkspaceController`, `Workspaces/Index.jsx`,
`/workspaces` rotası, `workspaces.index` rota adı ve `workspaces` i18n
namespace'i olduğu gibi kalır.

Gerekçe:

1. **Bu iş kozmetiktir, davranış değil.** Controller'ın döndürdüğü veri, testleri
   ve davranışı doğru — `WorkspaceController.php` hiçbir board/list okumuyor,
   yalnızca `Sprint`/`Card`/`User` agregasyonu yapıyor (`:19-128`). Değişecek
   olan tek şey bir isim.

2. **`/workspaces` canlı, kullanıcıya görünür bir URL'dir.** Rotayı yeniden
   adlandırmak (`routes/web.php:57`) mevcut yer imlerini ve harici bağlantıları
   kırar; karşılığında hiçbir işlevsel kazanç yok.

3. **Maliyet Faz 7'de arttı ve bunu somut söylemek gerekir.** i18n çalışması
   ayrı bir `workspaces` çeviri namespace'i yarattı
   (`resources/js/i18n/locales/{en,tr}/workspaces.json`), bunun için bir tip
   kaydı açtı (`resources/js/i18n/types/workspaces.d.ts`) ve sayfadan
   `workspaces:sprints.columns.*` biçiminde anahtarlar referanslandı
   (`resources/js/Pages/Workspaces/Index.jsx:54,57,60`). Bugün bir yeniden adlandırma; rota adını,
   controller'ı, sayfa bileşenini, bu i18n namespace'ini/tip dosyasını **ve**
   o sayfanın kaynağına dosya yolu ve rota adıyla bağlı iki feature testini
   (`tests/Feature/MetricHonestyTest.php:120,146,155,164,180`,
   `tests/Feature/QueryEfficiencyTest.php:411,415`) birlikte etkiler. Tek bir
   isim değişikliği artık altı ayrı yere dokunan bir değişiklik.

4. **Bu, Faz 10'da benzer bir karar verme biçimiyle kapatılan bir örnekle
   aynı desendedir.** ADR-0012 sahiplik tabanlı sprint yetkisini, kolonun
   kendisi geçerliyken (köken kaydı olarak) kuralı **yazmamayı** seçerek
   reddetti; burada da adın kendisi tarihsel kalsa da davranış zaten doğru
   olduğu için değişikliği **yapmamak** tercih ediliyor.

Dürüstçe belirtmek gerekir: **"Workspaces" bugünkü davranışı anlatan bir ad
değil** ve alternatif (ör. "Overview", "SprintBoard" veya benzeri) gerçekten
daha iyi bir ad olurdu. Bu ADR'nin itirazı daha iyi adın kendisine değil,
onun için **bugün, tek başına** ödenecek maliyete.

## Sonuçlar

- `WorkspaceController`, `resources/js/Pages/Workspaces/Index.jsx`,
  `/workspaces` rotası (`routes/web.php:57`), `workspaces.index` rota adı ve
  `workspaces` i18n namespace'i (`resources/js/i18n/locales/{en,tr}/workspaces.json`,
  `resources/js/i18n/types/workspaces.d.ts`) **değiştirilmez**.
- `docs/PROGRESS.md` Karar 11'in Faz 8 madde (a) açık maddesi bu kararla
  kapanır (yapılmayarak).
- **Yeniden açılma koşulu nettir ve dardır:** rota başka bir gerekçeyle zaten
  değişiyorsa — bir URL yeniden yapılandırması, versiyonlu bir frontend rota
  şeması gibi — yeniden adlandırma o değişikliğe biner, kendi başına ayrı bir
  commit olmaz. İtiraz bedava değişebilecekken hiçbir işlevsel kazanç
  getirmeyen bir kozmetik değişikliğe **bugün tek başına** ödenecek maliyete;
  rota zaten değişecekse aynı commit'te adı düzeltmenin ek maliyeti neredeyse
  sıfırdır.
