# ADR-0008 — `spatie/laravel-data` DTO katmanı

**Durum:** reddedildi (Faz 2; katmanlı mimari kurulurken değerlendirildi ve
bilinçli olarak alınmadı)

> **Kaynak notu — bu ADR birincil kayıttır.**
> Karar Faz 2'de gerçekten verildi ve gerekçesi o oturumun çalışma raporunda
> üretildi, ama **hiçbir kalıcı belgeye yazılmamıştı**: ne `docs/PROGRESS.md`'nin
> "Verilen kararlar" bölümünde, ne `docs/ROADMAP.md`'nin "Değerlendirildi,
> yapılmayacak" tablosunda, ne de Faz 2 commit gövdelerinde (`071c9a6`,
> `8f318f6`) geçiyor. Gerekçe buraya oturum kaydından aktarıldı; kod tabanında
> doğrulanabilen kısımlar `dosya:satır` ile bağlandı. Yani bu ADR bir özet
> değil, **kararın tek kalıcı kaydıdır** — bir daha kaybolmaması buranın
> korunmasına bağlı.

## Bağlam

DTO katmanı iki yerde açıkça **istenmişti**:

- `inertia-muhendislik-prompt.md:42` — "Katmanlı mimari: Controller →
  FormRequest → Action/Service → Model. ... DTO'lar için `spatie/laravel-data`
  kullan."
- `docs/AUDIT.md:697` (bulgu K — fat controller) — "**Düzeltme:**
  `app/Actions/` + `app/Services/` katmanı, `spatie/laravel-data` DTO'ları.
  → **Faz 2**"

Yani paket, fazın tanımına yazılmış somut bir talimattı. Faz 2 katmanı kurdu,
paketi kurmadı. **Bu, prompt'tan bilinçli bir sapmadır** ve altının çizilmesi
gereken şey de budur: talimat unutulmadı, değerlendirildi ve reddedildi.

Reddin dayandığı asıl olgu, bu kod tabanında Action girdilerinin **1-3
skalerden ibaret** olmasıdır. Örnek, bugünkü hâliyle en tipik yol:

```php
// app/Http/Controllers/SprintController.php:119-128
public function storeTask(StoreSprintTaskRequest $request, Sprint $sprint, CreateSprintTaskAction $createTask)
{
    Gate::authorize('create-task');
    $creator = $request->user();
    $createTask($sprint, $request->title(), $request->complexityLevel(), $creator);
    ...
}

// app/Actions/Tasks/CreateSprintTaskAction.php:54
public function __invoke(Sprint $sprint, string $title, int $complexityLevel, ?User $creator = null): Card
```

Aradaki sınır bir `TaskData` nesnesi değil, **tipli bir imza** ve onu besleyen
**tipli accessor'lar**.

## Karar

**`spatie/laravel-data` eklenmez.** Aynı güvence sıfır bağımlılıkla üretilir:
**tipli Action imzaları + FormRequest üzerinde küçük tipli accessor'lar.**

Gerekçe dört maddede:

1. **Yükler küçük.** Bu kod tabanındaki Action girdileri 1-3 skaler:
   `title`, `complexity_level`, `user_id`, `status`, `end_date`,
   `required_skill`. Bir DTO katmanı bu boyuttaki bir yapıya, kendi taşıma
   maliyetinden fazlasını **getirmiyor**. DTO'nun asıl kazandırdığı şey, çok
   alanlı ve iç içe geçmiş bir yükün şeklini tek bir yerde sabitlemektir; burada
   sabitlenecek bir şekil yok, dört tane skaler var.

2. **DTO'nun vaat ettiği şey zaten sağlandı.** Vaat, derleme zamanında denetlenen
   ve kendini belgeleyen bir sınırdı. Bugün elde olan tam olarak o:
   - `StoreSprintTaskRequest::title(): string` ve `::complexityLevel(): int`
     (`:32-40`),
   - `AssignUserToTaskRequest::userId(): int` (`:28`),
   - `UpdateSprintStatusRequest::status(): string` (`:33`),
   - `StoreSprintRequest::endDate(): string` ve `::requiredSkill(): ?string`
     (`:43`, `:52`),
   - ve bunları alan `CreateSprintTaskAction::__invoke(Sprint, string, int, ?User): Card`
     (`:54`).

   `validated('complexity_level')`'in `mixed` dönüşü accessor'da bir kez `int`'e
   daraltılıyor; ondan sonrası statik analize açık. PHPStan level 5 bu sınırı
   denetliyor ve `composer analyse` yeşil.

3. **Bedeli somut ve üç kalemden ibaret:** yeni bir birinci seviye bağımlılık;
   istek ile Action arasına ek bir **eşleme adımı**; ve bir alanı değiştirmek
   için **ikinci bir yer** — bugün kural `rules()`'ta, tip accessor'da; DTO ile
   bunlara bir de sınıfın kendi property'si eklenirdi.

4. **Reddedilen alternatif değil, ertelenen bir karar.** Bu bir "DTO kötüdür"
   hükmü değil; bu ölçekte karşılığının olmadığı tespitidir.

## Sonuçlar

- **Fat controller bulgusu (AUDIT K) paketsiz kapatıldı.** `app/Actions/` ve
  `app/Services/` katmanları kuruldu ve dolu: `AiEngine/`, `Dashboard/`,
  `Gamification/`, `Sprints/`, `Vault/`. Bulgunun kendisi çözüldü; çözülmeden
  kalan hiçbir şey bu ADR'ye bağlı değil.
- **Sınır tipli ama ince.** Tip güvencesi accessor'ın döndüğü noktada başlıyor;
  `rules()` ile accessor'ın dönüş tipinin **birbirine uyduğunu** garanti eden bir
  mekanizma yok. Bugün bu ikisini insan hizada tutuyor. DTO'nun kapatacağı tek
  gerçek boşluk budur ve büyüklüğü iki satırlıktır.
- **Alan eklemenin maliyeti kayıtlı:** `rules()` + accessor + Action imzası, üç
  yer. DTO ile de üç yer olurdu (property + eşleme + imza), bu yüzden kazanç
  sıfıra yakın — reddin sayısal özeti bu.
- **En ağır sözleşme zaten paketin kapsamı dışında.** Çok alanlı tek yük
  ai-engine'e giden istektir ve o, elle yazılmış bir builder ile kuruluyor:
  `app/Services/AiEngine/RecommendationPayloadBuilder.php`, her alanın hangi
  pivot kolonuna karşılık geldiğini docblock'unda belgeleyerek. Şeklin
  otoritesi `docs/MATCHING.md` ve karşı tarafta pydantic şemaları; bir PHP DTO'su
  bunların yerine geçmez, **üçüncü bir tanım** olurdu.
- **Kararın yeniden açılma koşulu — iki tanesi, açıkça:**
  1. **Yükler iç içe geçmeye başlarsa** (bir Action'ın girdisi skaler listesi
     olmaktan çıkıp yapı taşımaya başlarsa),
  2. **Aynı yapı web ve API katmanları arasında paylaşılırsa** (aynı şekli iki
     giriş noktası kurmaya başladığı an, tek bir tanım gerçek bir kazanç olur).

  Bu koşullardan biri gerçekleştiğinde karar yeniden değerlendirilmeli ve
  sonucu **yeni bir ADR** olarak yazılmalıdır. O güne kadar "daha önce
  reddedildi" demek yeterlidir — çünkü artık gerekçesi de burada.
