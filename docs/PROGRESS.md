# PROGRESS — Neural Link (Inertia)

> Bu dosya her oturumun başında okunur (bkz. `CLAUDE.md`). Amacı: nerede kalındığını, hangi kararların verildiğini ve hangi engellerin açık olduğunu tek bakışta göstermek.
>
> Son güncelleme: 2026-08-26

---

## Proje

Neural Link, Laravel 13 + React/Inertia.js + FastAPI (AI mikroservisi) + Laravel Reverb (WebSocket) ile yazılmış AI destekli bir proje/yetenek yönetim platformudur. Özellikler: sprint & görev panosu, görev-yetenek eşleştirme, Sprint Vault (dosya kasası), gerçek zamanlı chat, skill decay motoru, growth index hesaplama.

Devam eden çalışma: hobi/portfolyo seviyesindeki kod tabanını production-grade mühendislik standartlarına taşımak. Kapsam ve faz tanımları `inertia-muhendislik-prompt.md`'de, denetim bulguları `docs/AUDIT.md`'de.

---

## Faz durumu

| Faz | Kapsam | Durum |
|---|---|---|
| **-1** | Docker Compose (PHP 8.4, MySQL, Redis, Reverb, ai-engine, Vite), `.env.example` tamamlama, bozuk `config/database.php` düzeltmesi | ✅ tamamlandı |
| **0** | Denetim raporu (`docs/AUDIT.md`) + bu dosya | ✅ tamamlandı |
| **0.5** | Güvenlik hotfix'leri: chat IDOR, vault private disk, sprint/görev yetkileri, `cards.user_id`, rate limit, "Encrypted" dürüstleştirmesi | ✅ tamamlandı |
| **1** | Kalite altyapısı: Pint + Larastan, ESLint + Prettier, ruff + mypy, Pest, Vitest + RTL, Playwright smoke, GitHub Actions CI | ✅ tamamlandı |
| **1.5** | Sürüm yükseltmeleri: Laravel 13, Inertia 3, React 19, Tailwind 4, Vite 8, Python bağımlılık pinleri | ✅ tamamlandı |
| **2** | Mimari refactor: `app/Actions` + `app/Services`, Policy'ler, Scheduler + Job'lar, index'ler, N+1 çözümü, timezone, `withTimestamps()` düzeltmesi, `skill_user` temizliği | ✅ tamamlandı |
| **3A** | Servis iskeleti ve veri sözleşmesi (M) | ✅ tamamlandı |
| **3B** | Değerlendirme altyapısı (M) | ✅ tamamlandı |
| **3C** | Dürüst skorlama çekirdeği (L) | ✅ tamamlandı |
| **3D** | Veri katmanı ve ölçekleme (S) | ✅ tamamlandı |
| **4** | Realtime & chat: read-receipt çift tetikleme, kanal sıkılaştırma | ✅ tamamlandı |
| **5** | Vault: kota, audit log, yetim dosya temizliği, `SprintFile::$fillable`, indirme throttle'ı (`file_type` bir bulgu değildi, geri çekildi — bkz. `docs/AUDIT.md` C-5) | ✅ tamamlandı |
| **6** | Gözlemlenebilirlik: yapılandırılmış JSON loglama + uçtan uca `request_id`, derin health-check ucu, `.env.example` kod-karşı denetimi, prod imaj doğrulaması, hata izleme kararı | ✅ tamamlandı |
| **7** | Dokümantasyon: README (iki dilli) ✅, `docs/adr/` ✅, `docs/ARCHITECTURE.md` ✅ — **açık kalanlar:** API dokümantasyonu, i18n, TypeScript migrasyonunun tamamlanması, bileşen bölme | 🟨 kısmen |

> Faz 6 (Docker + gözlemlenebilirlik) bölündü: Docker kısmı ortam engeli olduğu için Faz -1'e çekildi; loglama / health-check / `.env.example` denetimi Faz 6 başlığıyla ayrıca tamamlandı (bkz. Karar 8).

---

## Faz 3 detayı — AI motoru

Eski "Faz 3 — FastAPI Sertleştirme" iptal edilmedi; beş maddesi (modülerleştirme, HMAC, `AiEngineClient`, `docs/MATCHING.md`, `/healthz`) **3A'nın içine yedirildi**. Faz 3, motorun "sertleştirilmesi"nden ibaret değil — asıl mesele skorlamanın dürüstleştirilmesi ve ölçülebilir hale getirilmesi.

**Sıra zorunlu:** 3A → 3B → 3C. **3C, 3B bitmeden başlamamalı** — ölçemeden değiştirmek, iyileştirme mi bozma mı olduğunu bilinemez kılar.

### Faz 3A — Servis İskeleti ve Veri Sözleşmesi (M)

- Modülerleştirme: `app/core/config.py` (pydantic-settings), `app/schemas`, `app/services/scoring.py`, `app/routers`. Mevcut algoritma **davranışı değişmeden** saf bir fonksiyona taşınır.
- **Asıl iş — istek sözleşmesi zenginleşir.** Düz string listesinden yapılandırılmışa geçilir:
  - `skills: [{id, name, proficiency_level, expires_at, tasks_completed}]`
  - `task: {description, complexity_level, required_skills: [{skill_id, name, min_required_level}]}`
  - Motor bu alanları **henüz kullanmaz**, yalnızca alır. Böylece 3C'de skorlama değiştiğinde Laravel tarafında ikinci bir kırıcı değişiklik gerekmez.
- CORS middleware **tamamen silinir** — tarayıcı bu servisi hiç çağırmıyor, yalnızca Laravel çağırıyor (`allow_origins=["*"]` + `allow_credentials=True` zaten geçersiz bir kombinasyondu).
- HMAC-SHA256 kimlik doğrulaması: `X-Signature`, `X-Timestamp`, ±5 dakika pencere.
- `requirements.txt` sürümleri pinlenir.
- CSV'nin import anında diske yazılması kalkar → dosya yoksa **fail-fast**.
- **Kabul kriteri:** eski ve yeni servis, aynı istek için bit-bit aynı yanıtı verir.

### Faz 3B — Değerlendirme Altyapısı (M)

- Ground truth `card_user` + `cards.is_completed` üzerinden bir artisan komutuyla çıkarılır.
- **Metrikler: hit@3 + MRR.** NDCG kullanılmaz (dereceli relevance verisi yok); precision@k tek pozitifle anlamsız.
- Üç baseline kodlanır: (1) rastgele, (2) en yüksek toplam proficiency, (3) mevcut algoritma dondurulmuş hali.
- Golden davranış testleri — örn. *"java görevi javascript'çiye gitmemeli"*.
- **Zorunlu:** `docs/AUDIT.md` E-8'deki veri sızıntısı burada dışlanmalı. `joinTask` skill'leri otomatik eklediği için etiketler kirli; atama tarihinden sonra kazanılan skill'ler snapshot'tan çıkarılmalı. **Dikkat:** bunun için gereken `user_skill.created_at` damgası bu faz planlanırken hiçbir yazma yolunda doldurulmuyordu (bkz. E-8 tablosu). Faz 2'deki `withTimestamps()` düzeltmesi bu fazın ön koşuluydu ve KARŞILANDI — `User::skills()` yanında `card_user` (atama tarihi) ve `card_skill` de damgalanıyor. Damga yalnızca düzeltmeden SONRAKİ yazmalarda var; geçmiş kayıtlar için geriye dönük üretilemez.
- **Kabul kriteri:** `run_eval.py` üç baseline için metrik tablosu üretir.

### Faz 3C — Dürüst Skorlama Çekirdeği (L)

- Substring eşleşmesi kalkar → alias tablosu + **tam token eşleşmesi** ("java" artık "javascript" ile eşleşmez).
- Skor **konveks kombinasyona** döner:
  `w1·coverage + w2·proficiency_fit + w3·freshness + w4·text_sim`, `Σw = 1`, her bileşen `[0,1]` aralığında.
- `×1.5`, `+25` ve `min(100, ...)` kırpması **tamamen silinir** — skorun doyuma ulaşmasının kaynağı bunlardı.
- TF-IDF `w4 ≈ 0.1` ile tie-breaker seviyesine iner.
- Gerçek açıklanabilirlik: yanıta `explanation` alanı eklenir (hangi bileşen ne kadar katkı verdi).

### Faz 3D — Veri Katmanı ve Ölçekleme (S)

- CSV ve "Kaggle veri seti" iması silinir. Taksonominin tek kaynağı: `skills` tablosu + repo içinde `skill_aliases.yaml`. *(tamamlandı — CSV kaldırıldı.)*
- Roster push modeli korunur; üzerine cache ve `max_candidates` sınırı eklenir.
- Servis **senkron kalır**, batch endpoint eklenmez.

---

## Verilen kararlar

### 1. `cards.user_id` → Seçenek A (nullable creator kolonu)

`AppServiceProvider.php:40-47`'deki `edit-task` / `delete-task` gate'leri var olmayan bir kolona bakıyordu. Karar: `cards` tablosuna **nullable `user_id` (creator)** kolonu eklenir, `storeTask` bunu `Auth::id()` ile doldurur.

**Neden pivot değil:** Yetkilendirmeyi `card_user` pivot'una (atanan kullanıcılar) bağlamak **privilege escalation** yaratırdı — `joinTask` (`SprintController.php:169-206`) gate'siz olduğu için herkes kendini herhangi bir karta ekleyip yetkiyi satın alabilirdi. Ayrıca gate yorumları niyeti zaten "Görevi Oluşturan Kişi" olarak yazıyor.

**Backfill yok:** Creator bilgisi geçmişte hiç kaydedilmediği için doldurulacak kaynak yok. `NULL` = "legacy, yalnızca admin" — bu, bugünkü fiili davranışın aynısı, dolayısıyla regresyon üretmez.

### 2. Sprint Vault → Seçenek B (taşıma script'i yok)

Dosyalar `public` diskten `local` (private) diske geçirilir, indirme yetkilendirilmiş bir endpoint üzerinden yapılır. **Taşıma script'i yazılmaz** çünkü ölçüm sonucu taşınacak veri yok: `storage/app/public/dropbox/` klasörü hiç mevcut değil (0 dosya, 0 byte) ve `sprint_files` tablosu erişilebilir hiçbir veritabanında yok.

`avatars/` (3 dosya) ve `badgets/` (10 dosya) **public kalır** — hassas değiller, anonim görünürlük gerekiyor. `public/storage` symlink'i korunur.

### 3. PHP hedefi: 8.4

Laravel 13 `^8.3`, Pest 4 ve PHPUnit 12 `^8.4`, mevcut `vendor/` `>=8.4` istiyor — 8.4 hepsini karşılar. PHP 8.5.9 mevcut ancak ekosistem gecikmesi riskini şimdi almanın karşılığı yok; Faz 7'de ayrı bir adım olarak değerlendirilir.

### 4. Sürüm yükseltmeleri Faz 1'den sonra

Laravel 13, Inertia 3, React 19 ve Tailwind 4 dört ayrı major sürüm sıçraması. Frontend testi şu an **sıfır**, backend testi yalnızca Breeze auth. Bu yüzden yükseltmeler test altyapısı ve CI kurulduktan sonra, her biri ayrı commit ve yeşil CI ile yapılır. Playwright smoke testleri yükseltmelerden **önce** yazılır.

### 5. Faz sırası değiştirildi

Prompt güvenlik sertleştirmesini Faz 4-5'e koyuyordu. `docs/AUDIT.md`'deki A-1, A-2, A-3, C-1 ve D-1 canlı ve sömürülebilir olduğu için bunlar Faz 0.5'e alındı ve tooling çalışmasının önüne geçirildi.

### 6. ML'e şimdi geçilmiyor

Eşleştirme motoru Faz 3C'de **kural tabanlı ama dürüst** bir skorlamaya taşınır; makine öğrenmesi modeli eğitilmez.

**Gerekçe:** Ground truth üretebilecek tek kaynak `card_user` + `cards.is_completed` ve bu, hobi ölçeğindeki bir projede muhtemelen onlarca satırdır (kesin hacim ölçülemedi — bkz. `docs/AUDIT.md` bölüm 8). Üstelik etiketler **kirli**: E-8'deki sızıntı yüzünden kullanıcının skill profili kısmen hangi görevi aldığının sonucu. Bu hacim ve bu gürültüyle bir model ya ezberler ya da gürültüyü öğrenir; her iki durumda da kural tabanlı bir temel çizgiden daha kötü ve çok daha az açıklanabilir olur.

**ML'in gireceği doğru biçim:** Temiz şekilde ≥ birkaç yüz atama biriktiğinde, 3C'nin dört bileşeni (`coverage`, `proficiency_fit`, `freshness`, `text_sim`) doğrudan **feature** olur ve `w1..w4` ağırlıkları elle seçilmek yerine lojistik regresyon veya learning-to-rank ile öğrenilir. Yani 3C, ML'in alternatifi değil ön hazırlığıdır.

Faz 7'de ADR olarak yazılacak: **"Neden ML değil (henüz)"**.

### 7. Faz 5 — Vault kararları (kota, denetim izi, yetim dosyalar)

Faz 0.5 vault'un **erişimini** kapatmıştı (private disk + yetkilendirilmiş indirme). Faz 5 geriye kalan üç boşluğu kapatıyor: kapasite yok (C-2), denetim izi yok (C-3), yetim dosyalar (C-4).

**7.1 — Denetim izi ayrı bir tabloda, `nullOnDelete` ile.**

`vault_audit_logs`: aktör (`user_id` + denormalize `user_name`), eylem, `sprint_id`, `sprint_file_id`, dosya adı/yolu/boyutu, IP, User-Agent, `created_at` (immutable satır olduğu için `updated_at` yok).

Üç foreign key de **nullable + `nullOnDelete`**; `cascade` bilinçli olarak REDDEDİLDİ. Cascade, kaydı anlattığı şeyle birlikte yok ederdi — kapatılmak istenen boşluk tam olarak buydu. "Hiç foreign key koymamak" da reddedildi: hedef satır yaşadığı sürece işaretçinin geçerli olması (geri dönüştürülmüş bir id'ye sessizce join olmaması) isteniyor. `nullOnDelete`'in doğrudan sonucu olarak dosya adı/yolu/boyutu **denormalize** ediliyor: aksi halde silme kaydı, dosya satırı gidince "biri bir şeyi sildi" demeye indirgenirdi.

Aynı gerekçe aktör için de geçerli: kullanıcı hesabı silinince `user_id` NULL'a düşüyor ama `user_name` duruyor.

**IP ve User-Agent kaydediliyor.** "Kim ne yaptı" tek başına yetmiyor: ele geçirilmiş bir oturum, kaydın geri kalanında meşru sahibiyle birebir aynı görünür. IPv6 için 45 karakter; User-Agent saldırgan kontrolünde olduğu için 512'ye kırpılıyor. İkisi de nullable (kuyruk/konsol bağlamında yok).

**İndirme de loglanıyor** (`vault.audit.log_downloads`, varsayılan açık). Yükleme ve silme "kim koydu"yu yanıtlıyor ama veriyi kimin **okuduğunu** yanıtlamıyor; bu kasanın asıl tehdit modeli ise sızdırma (dosyalar C-1 düzeltilene kadar oturumsuz herkese açıktı). Hacim itirazı gerçek ama sınırlı: indirme ucu dakikada 30 istekle sınırlı ve bir satır ~200 bayt, yani patolojik bir günde 10 bin indirme ~2 MB. Yine de operatöre kapatma anahtarı bırakıldı. Yalnızca **teslim edilen** indirme loglanıyor — 403 ve 404 yolları kaydı hiç görmüyor.

**Log yazımı asıl işlemi bozmuyor.** `VaultAuditLogger` her yazmayı `try/catch Throwable` içine alıp `report()` ediyor — `DashboardCache::flush()` ile aynı karar, aynı gerekçe: kullanıcı eyleminin yan etkisi olarak koşan defter tutma, başarılı bir yüklemeyi 500'e çeviremez. Bedeli açıkça kayda geçiyor: bu log **best-effort**, kurcalamaya karşı kanıt değil. Daha güçlüsü, yazmanın işlemle aynı transaction'a girmesini gerektirirdi — reddedilen bağın ta kendisi.

**7.2 — Kota: sprint başına 500 MB, sprint içinde kullanıcı başına 100 MB.**

500 MB, dosya başına 10 MB tavanıyla 50 dosya demek; sprint çalışma belgeleri için cömert, buna karşılık 40 sprintlik bir proje 20 GB'ın altında kalıyor. Kullanıcı payı ayrıca gerekiyordu çünkü sprint kotası **paylaşılan** bir kaynak: onsuz tek bir dikkatsiz (veya ele geçirilmiş) hesap bütün bütçeyi tüketip takımı kilitleyebilirdi. 100 MB, sprint tavanının beşte biri — sınırı zorlamak için en az beş ayrı yükleyici gerekiyor, tek hesap en fazla %20'sini israf edebiliyor. Kapsam bilerek sprint bazlı: erişim zaten sprint bazlı (`SprintFilePolicy`) ve iki toplam aynı tek sorguda çıkıyor.

Hesap **tek bir DB agregasyonu**: bir düz `SUM` ile bir koşullu `SUM` yan yana, `where sprint_id = ?` mevcut FK index'iyle. Kapsayıcı bir `(sprint_id, file_size)` index'i EKLENMEDİ — en soldaki kolonu FK kolonu olan index, MySQL'i FK'nin kendi index'ini düşürmeye ve rollback'i errno 1553'e sürükleyen şeklin ta kendisi (bkz. Faz 2 index migration'ı). Listeleme ekranı da aynı toplamları `withSum` ile alıyor: sprint sayısı dörde katlandığında `sprint_files`'a giden sorgu sayısı sabit kalıyor (testle bağlandı).

Aşım **`ValidationException`** olarak dönüyor (422 / `file` alanında hata), 500 değil; frontend zaten `errors.file`'ı gösteriyor. Bilinçli olarak **transactional değil**: iki eşzamanlı yükleme aynı "önceki" toplamı okuyup sınırı birkaç megabayt aşabilir. Alternatif, dosya yüklemesi süresince sprint satırlarını kilitlemek olurdu — bir muhasebe defteri değil, kapasite korkuluğu için fazla pahalı. Aşım, dosya tavanı × eşzamanlı yükleme sayısıyla sınırlı.

**Yan düzeltme:** `sprint_files.file_size` `VARCHAR` → `BIGINT UNSIGNED`. Kolon hep bayt sayısı tutuyordu ama kimse aritmetik yapmadığı için string kalmıştı. `SUM(VARCHAR)`, hem MySQL hem SQLite'ta sayısal olmayan bir değeri hata vermeden 0 sayar — yani tek bozuk satır kotayı sessizce eksik hesaplayıp bedava kapasite dağıtırdı.

**7.3 — Yetim dosyalar: ölçüm önce, çözüm sonra.**

**Ölçüldü:** `sprint_files.sprint_id` `cascadeOnDelete` olduğu için `$sprint->delete()` alt satırları **veritabanı** siliyor ve `SprintFile`'ın `deleting`/`deleted` dinleyicileri **sıfır kez** tetikleniyor (satır sayısı 1 → 0, olay sayısı 0). Faz 2'de `belongsToMany` attach/sync için çıkan dersin aynısı: DB seviyesindeki yazma model olayı üretmez. Sonuç: bir `SprintFile` observer'ı bu yolu **göremez**.

Çözüm iki katmanlı, ikisi de observer:

1. `SprintFileObserver` (modelin kendi `#[ObservedBy]` niteliğiyle kayıtlı, provider'a dokunmadan): tek dosya silmelerini karşılıyor. Denetim kaydı `deleting`'de (satır hâlâ okunabilirken), fiziksel silme `deleted`'da (veritabanı silmeyi kabul ettikten SONRA). Ters sıra, başarısız bir DELETE'te satırı var olmayan baytlara işaret eder hâle getirirdi — geri dönüşü olmayan veri kaybı. Bu sırayla en kötü durum diskte bir yetim, ki o kurtarılabilir.
2. `SprintVaultObserver` (Sprint üzerinde, `AppServiceProvider`'da kayıtlı): cascade yolunu karşılıyor. `deleting`'de alt satırlar tek indeksli sorguyla okunup denetim izi yazılıyor; `deleted`'da `dropbox/{id}` klasörünün tamamı siliniyor. Klasör silme güvenli çünkü yol tek değişken segmenti integer birincil anahtar olan `VaultStorage::sprintDirectory()` ile üretiliyor — o klasörde başka sprintin verisi olamaz; üstelik daha önce yetim kalmış dosyaları da geri kazanıyor.

Her iki observer da açık transaction varsa fiziksel silmeyi `DB::afterCommit`'e erteliyor: rollback, baytlar çoktan gitmişken satırı geri getirirdi.

**Yetim tarayıcı (`SweepOrphanVaultFilesJob`) VARSAYILAN OLARAK SİLMİYOR.** İş, birbirinden ayrışabilen iki sistem arasında bir mutabakat aracı ve yanlış bir eşleşme burada bayat bir rapor değil, birinin dosyasının kalıcı kaybı demek (diskten daha eski bir snapshot'tan dönmüş veritabanı, öngörülmeyen bir yol biçimi, bu sorgudaki bir hata). Bu yüzden `$delete` varsayılanı `false`, silme yapıcıya açık bayrak geçmeyi gerektiriyor ve zamanlanmış koşum (günlük 03:15) kuru çalışma. Ayrıca **1 saatlik bekleme penceresi** var: yükleme baytları sprint_files satırından ÖNCE yazdığı için, o pencerede koşan bir tarama sağlam bir yüklemeyi yetim sanardı; genç dosyalar atlanıyor ve rapora ayrı sayaç olarak yazılıyor. Yol eşleştirmesi dosya başına sorgu değil, parça başına tek `whereIn`.

**7.4 — Sertleştirme.**

`SprintFile::$guarded = []` → `$fillable`. Bugün sömürülebilir değildi (controller istek verisini doğrudan geçirmiyor) ama izin listesi bedava ve gelecekteki bir `create($request->all())`'ın başkasının sprint'ine veya adına satır yazmasını yapısal olarak imkânsız kılıyor.

`dropbox.download` üzerine `throttle:30,1`. Yetki "kim indirebilir"i çözüyordu, "ne kadar"ı değil: görevli bir kullanıcı 10 MB'lık dosyaları döngüde çekebiliyordu. Sınır chat ucundaki mevcut desenle aynı; insan kullanımının çok üstünde ama kullanıcı başına en kötü durumu ~300 MB/dakika ile ve denetim tablosunun büyüme hızını dakikada 30 satırla sınırlıyor. Canlı doğrulandı: 45 eşzamanlı indirmede 28 × 200, 17 × 429.

**7.5 — C-5 (`file_type`) bir bulgu DEĞİLMİŞ.**

Denetim, `file_type`'ın "içerik yerine uzantıdan" türetildiğini söylüyordu. Ölçüldü ve doğru değil: `UploadedFile::extension()` → `FileHelpers::extension()` → `guessExtension()` → `MimeTypes::getExtensions($this->getMimeType())`, yani **içerikten sniff edilen** MIME'den türüyor. İstemcinin verdiği uzantı `clientExtension()` olurdu ve o kullanılmıyor. Değişiklik yapılmadı; AUDIT girdisi düzeltilmeli.

### 8. Faz 6 — gözlemlenebilirlik

**8.1 — Korelasyon kimliği tek bir yerde yaşıyor: `Context`.**

Sorun ölçüldü, varsayılmadı: `AiEngineClient` giden isteğe `X-Request-Id` koyuyordu ama kimliği `request()->header(...)`'dan **kendi** türetiyordu. Sonuç, kulağa doğru gelen ama işe yaramayan bir durumdu — FastAPI log'unda görünen kimlik, aynı çağrıyı anlatan Laravel satırlarının hiçbirinde yoktu; kuyrukta ise HTTP isteği olmadığı için her seferinde **yeni** bir uuid üretiliyor, işi doğuran isteğin izi tamamen kopuyordu.

Kimlik artık `App\Logging\RequestId` üzerinden, Laravel'in **Context** deposunda ve **gizli (hidden)** olarak tutuluyor. İki ayrı gerekçe:

- **Gizli, çünkü** Context'in kendi log processor'ı *görünür* veriyi her kaydın `extra`'sına kopyalıyor. Görünür tutsaydık aynı değer hem `extra` içinde hem `RequestIdProcessor`'ın üst seviyeye taşıdığı alanda, yani iki yerde iki kez dururdu ve tüketicinin hangisine güveneceğini söyleyen hiçbir şey olmazdı.
- **Context, çünkü** Laravel'in kuyruk yüküne serileştirip işçide geri çözdüğü tek depo o (`ContextServiceProvider`: `Queue::createPayloadUsing` + `JobProcessing` dinleyicisi), ve gizli veri de görünür veriyle birlikte taşınıyor. Yani **bir web isteğinin dağıttığı iş, o isteğin kimliğiyle koşuyor** ve bunun için tek satır taşıma kodu yazmıyoruz. Depo seçiminin bütün gerekçesi bu bedavalık.

**Kuyruk için ikinci yarı:** devralacak kimliği olmayan iş (scheduler, artisan, yeniden başlatma sonrası retry) sonsuza kadar `-` ile loglardı. `bootstrap/app.php` içindeki `booted` kancası bu durumda işin **kendi uuid'sini** bağlıyor: zaten benzersiz, işin denemeleri boyunca sabit, ve `failed_jobs` satırına yazılan değerin ta kendisi — yani hata kaydıyla log satırları karşılıklı aranabilir hâle geliyor. Kanca `AppServiceProvider`'da değil `booted`'da, çünkü framework'ün kendi `JobProcessing` dinleyicisinden **sonra** koşması şart; önce koşsaydı hydrate işlemi bizim yazdığımızı silerdi.

**HTTP sınırı:** `AssignRequestId` global yığının **başına** ekleniyor (`web` grubuna değil). Grup kapsamlı bir kayıt `/up` ve `/health`'i — yani bir operatörün ilk baktığı istekleri — kimliksiz bırakırdı; ilk sırada koşmak ise oturum, CSRF veya Inertia middleware'i içindeki bir hatanın bile isimlendirilebilir bir isteğe bağlanmasını sağlıyor.

Gelen başlık **onarılmıyor, doğrulanıyor**: yalnızca yazdırılabilir ASCII, boş değil, ≤128 karakter. Uzunluk tavanı ai-engine'in 200'ünün **altında** bilerek: Laravel'in kabul edip ilettiği hiçbir kimlik karşı tarafta reddedilemez, dolayısıyla iki log akışındaki kimlik "biri kabul etti diğeri etmedi" diye ayrışamaz. Uzun bir kimlik **kırpılmıyor, reddediliyor** — kırpılmış bir değer çağıranın hiç kullanmadığı ve arayamayacağı bir şeydir, ama yine de başarılı korelasyon gibi görünür; yenisini üretmek kopukluğu yanıt başlığında görünür kılıyor.

**8.2 — JSON formatı: ai-engine ile AYNI şekil, ama bağlam iç içe.**

`App\Logging\JsonFormatter` satır başına bir JSON nesnesi yazıyor ve anahtarları `ai-engine/app/core/logging.py` ile birebir aynı: `timestamp`, `level`, `logger`, `request_id`, `message`. İki servis tek bir kimlikle birlikte okunuyor; ayrışan anahtar adlarının bedeli sorgu zamanında, sonsuza kadar ödenir.

Bilerek ayrıştığımız tek nokta: ai-engine `extra=` anahtarlarını üst seviyeye düzleştiriyor, biz Laravel `context`'ini `context` altında **iç içe** tutuyoruz. Laravel bağlamı çağıran tarafından veriliyor ve rutin olarak `message`, `level`, `exception` gibi anahtarlar taşıyor; düzleştirmek tek bir `Log::info()` çağrısının kaydın kendi zarfını ezmesine izin verirdi. İç içe olması bunu **yapısal olarak** imkânsız kılıyor (testle bağlandı).

Kanal seçimi ortamdan türüyor: `LOG_FORMAT` yoksa `APP_ENV=production` iken `json`, aksi hâlde `text`. Sabit bir varsayılan iki yönde de sessiz başarısız olur — üretimde okunabilir log, ancak biri sorgulamaya kalkınca; yerelde JSON, ancak biri okumaya kalkınca fark edilir. `LOG_STACK` açıkça yazıldığında kazanıyor, çünkü kanalları doğrudan isimlendiren daha özgül talimat o; konteynerler tam olarak bunu kullanıp **ikisini birden** koşuyor (`single,json`): `docker compose logs` yapılandırılmış akışı okuyor, `storage/logs/laravel.log` insan için okunabilir kalıyor.

`json` kanalı **stderr**'e yazıyor, stdout'a değil: php-fpm işçilerin stdout'unu açılışta kapatıyor (php bug #73886), bu yüzden resmî imajın `docker.conf`'u işçi çıktısını `catch_workers_output = yes` + `decorate_workers_output = no` ile fd 2'ye yönlendiriyor — satırların "child said into stderr:" önekiyle bozulmadan geçmesini sağlayan tam olarak bu ikili.

Okunabilir `single` kanalı `processors` anahtarını okumuyor (o yalnızca `monolog` sürücüsünde var), bu yüzden kimlik oraya bir **`tap`** ile giriyor. Aksi hâlde `request_id` yalnızca JSON'a özgü bir lüks olurdu ve geliştiricinin gerçekten `tail`'lediği dosya, korelasyonu olmayan tek log olarak kalırdı.

**8.3 — Sentry EKLENMEDİ. Gerekçe.**

Karar: `sentry/sentry-laravel` bu projeye **eklenmiyor**. `.env.example`'da yorum satırı hâlinde bir yer tutucu var, kod tarafında hiçbir şey yok.

Değerlendirme:

- **Bugün ne kazandırırdı?** Hiçbir şey. Sağlanmış bir DSN yok, bu depoda bir üretim dağıtım hedefi yok. Sentry'nin somut faydası (gruplanmış istisnalar, sürüm bazlı regresyon takibi, uyarı yönlendirme) yalnızca gerçek bir DSN ve gerçek trafik varken doğuyor.
- **Ne kadara?** Yeni bir birinci seviye bağımlılık ve onun geçişli bağımlılıkları, PHP 8.4 / Symfony 8'e sabitlenmiş ve daha önce kırılmış bir lock dosyasının üstüne. "DSN boşken no-op" iddiası da bedava değil: paket yine keşfediliyor, servis sağlayıcısı yine boot ediliyor, istisna işleyicisi yine sarılıyor. Sıfır fayda karşılığında yeni bir boot yolu ve yeni bir arıza yüzeyi.
- **Boşluk gerçekten var mı?** Hayır. Bu faz sonunda uygulama, iki servisi kapsayan tek bir korelasyon kimliğiyle **yapılandırılmış JSON** üretiyor ve konteyner çalışma zamanı bunu zaten topluyor. Hata *raporlaması* bir yönlendirme problemi; stdout + log toplayıcı onu çözüyor.
- **Yarın pahalıya patlar mı?** Hayır — ve kritik olan bu. Laravel'in `withExceptions(...)` kancası ve log yığını zaten takılabilir dikişler. DSN gerçekten var olduğunda `composer require sentry/sentry-laravel` + tek bir env değişkeni bütün değişiklik. Bu fazda hiçbir şey o kapıyı kapatmıyor.

Yani bu "gerekmiyor" değil, **"henüz karşılığı yok ve ertelemenin maliyeti sıfır"**. Bir DSN sağlandığı gün karar yeniden açılmalı.

**8.4 — `/health`: ayrı bir uç, kimlik doğrulaması yok, gövde redakte.**

Laravel'in `/up`'ına **dokunulmadı**. O bir *liveness* probu ("süreç framework'ü boot edip yanıt verebiliyor mu"), framework onu kendisi kullanıyor, ve veritabanına bağlanan bir liveness probu yeniden başlatma döngüsünün tarifidir.

`/health` farklı soruyu yanıtlıyor: "bu örnek gerçekten trafik karşılayabilir mi". Dört kontrol: `database`, `cache`, `queue`, `ai_engine`.

**Middleware'siz kayıt.** Rota `routes/web.php`'de değil `bootstrap/app.php` içinde tanımlı, çünkü `web` grubunu taşımaması gerekiyor: `web` oturum açıyor, oturum sürücüsü de Redis. Redis'i raporlamak için Redis destekli bir oturum açan uç, sağlık ucu değildir — Redis öldüğü an hiç yanıt vermez ve operatör "redis düştü" yerine "500" öğrenir. Aynı gerekçe `throttle:`'ı da eliyor: hız sınırlayıcı, bu ucun teşhis ettiği cache deposunun üstünde duruyor.

**Kimlik doğrulaması yok — sızıntı kapıda değil KAYNAKTA kapatıldı.** Açık bir sağlık ucuna itiraz gerçek: sağlık çıktısı sürüm, sunucu adı, sürücü adı, tablo/kullanıcı adı geçen istisna metni sızdırır. Ama yanıtı "oturum iste" olamaz, çünkü önemli çağıranların oturumu yok ve hiç olmayacak: konteyner HEALTHCHECK'i, k8s readiness probu, yük dengeleyici, uptime monitörü. Paylaşılan bir token da sorunu yalnızca **taşır** — sağlanacak, döndürülecek ve sızacak bir sır daha, üstelik aceleyle yapılandırılan bir probe'ta ilk atlanan şey odur ve uç yanlış sebeple "sağlıksız" rapor eder.

Bu yüzden gövdede sürüm, sunucu adı, bağlantı dizesi, sürücü adı veya istisna metni **yok**. Kontrol başına yalnızca üç alan: `status`, `critical`, `duration_ms`. Tam teşhis (istisna sınıfı ve mesajı) aynı `request_id` altında **yapılandırılmış loga** yazılıyor: sistemin içindeki operatör okuyabiliyor, internet tarayıcısı okuyamıyor. Geriye kalan tek açıklama "X bileşeni düştü" — ki bu ucun indirgenemez amacı ve iki istek atabilen birinin 200/503 farkından zaten öğrendiğinden fazlası değil.

**Kritiklik.** `database` ve `cache` kritik → 503. `cache` "hız için güzel" olduğundan değil: bu dağıtımda oturum sürücüsü de cache deposu da Redis, yani ölü bir cache arka ucu "kimse giriş yapamaz" demek. `queue` ve `ai_engine` kritik **değil** → 200 + `status: "degraded"`.

`ai_engine` için gerekçe açıkça yazıya geçiyor: `AiEngineClient` motoru zaten opsiyonel muamelesi yapıyor (timeout, retry, devre kesici, önerisiz de render eden arayüz). Motor düştü diye 503 dönmek, yük dengeleyicinin **sapasağlam** web örneklerini bozulan bir **özellik** yüzünden rotasyondan çıkarmasına izin verirdi — özellik kesintisini site kesintisine çeviren tam olarak budur. "Bozulmuş ama hizmet veriyor" durumunun ayrı bir hâl olarak var olmasının bütün sebebi bu.

`queue` kritik değil çünkü işler birikir, senkron istek yolları çalışmaya devam eder; örnekleri rotasyondan çıkarmak birikmiş kuyruğu daha hızlı boşaltmaz, yalnızca kullanıcıya ayrılan kapasiteyi azaltır. (Kuyruk Redis destekli olduğu için gerçek bir Redis kesintisi zaten `cache` üzerinden 503 üretiyor; iki kez saymak yalnızca yanlış isimlendirilmiş bir kuyruk gibi kuyruğa özgü arızalarda 503 tetiklerdi.)

**Zaman bütçesi ve dürüstlük.** Her kontrol kendi `try/catch`'i içinde koşuyor; düşen bir bağımlılık diğerlerinin raporlanmasını engellemiyor — çok kontrollü bir ucun bütün varlık sebebi bu (testle bağlandı, ayrıca canlı doğrulandı). Bütçe sürücü seviyesinde zorlanıyor: veritabanı probu `PDO::ATTR_TIMEOUT` ile **ayrı, kısa ömürlü** bir bağlantı açıyor (uygulamanın bağlantısı bu worker içinde hâlâ açık ve sağlıklı görünürken sunucu gitmiş olabilir), ai-engine çağrısı hem connect hem toplam timeout veriyor.

Bunun **ne kadar sert** olduğu açıkça kayda geçiyor: php-fpm altında bloke olmuş bir soket okuması kesilemez (worker'da pcntl sinyali yok). Sürücünün kendi timeout'unun bulunmadığı yerde bütçe yine ölçülüyor ve aşan kontrol `ok` değil **`timeout`** olarak raporlanıyor — bekleme önlenemese bile yanıt dürüst kalıyor. Canlı ölçüm bunu doğruladı: `docker compose stop redis` sonrası cache 4.1 s, queue 3.9 s sürdü ve ikisi de `timeout` raporlandı; kalan bekleme `REDIS_TIMEOUT` değil, konteyner adının **DNS'te çözülememesi** (`getaddrinfo for redis failed`) — sürücü timeout'unun kapsamadığı tek bileşen. Uç yine de yanıt verdi ve diğer iki kontrolü raporladı.

**Motor probu imzasız.** `/healthz` ai-engine'in `UNSIGNED_PATHS` listesinde ve bu bilinçli: imzalı bir probe "süreç ayakta ama yanlış yapılandırılmış" ile "süreç ölü" durumlarının ikisinde de 401 döner ve bu ayrımı asla yapamaz. Ayrıca motor 200 dönüp `signing_secret_configured: false` raporladığında bunu **down** sayıyoruz — süreç canlı ama her imzalı çağrı 401 alıyor, yani özellik tamamen kapalı; yeşil raporlamak tam bir kesintiyi yeşil bir tikin arkasına saklardı.

**8.5 — `.env.example` koda karşı denetlendi (gözle değil).**

`config/**` altındaki her `env()` çağrısı programatik olarak çıkarıldı ve `.env.example`'daki anahtarlarla diff'lendi. Denetim komutu dosyanın sonuna yazıldı ki tekrarlanabilir olsun.

Sonuç: **201** ayrı anahtar okunuyor, denetim öncesi **71**'i tanımlıydı. Eklenenler (proje boyunca gerçekten kullanılan, ama hiç yazıya geçmemiş olanlar): tüm `VAULT_*` kotaları ve audit anahtarı, `REDIS_TIMEOUT` / `REDIS_QUEUE*` / `REDIS_USERNAME`, `QUEUE_FAILED_DRIVER`, `DB_CHARSET` / `DB_COLLATION` / `MYSQL_ATTR_SSL_CA`, `SESSION_SECURE_COOKIE` / `SESSION_SAME_SITE` / `SESSION_HTTP_ONLY`, `REVERB_SERVER_HOST` / `REVERB_SERVER_PORT` / `REVERB_APP_PING_INTERVAL` / `REVERB_APP_ACTIVITY_TIMEOUT` / `REVERB_SCALING_ENABLED`, `APP_PREVIOUS_KEYS`, `SANCTUM_STATEFUL_DOMAINS`, `INERTIA_*` anahtarları, `LOG_DEPRECATIONS_TRACE` / `LOG_DAILY_DAYS` ve bu fazın kendi `LOG_FORMAT` / `LOG_JSON_STREAM` / `HEALTH_*` anahtarları.

İki anahtar **boş değil, yorumlu** bırakıldı çünkü boş bir değer varsayılanı geri getirmiyor, **eziyor**: `SANCTUM_STATEFUL_DOMAINS=` → `explode(',', '')` → `['']`, yani "hiçbir alan adı stateful değil" ve çerez kimlik doğrulaması sessizce kırılır. `INERTIA_SSR_ENABLED` de aynı sebeple yorumda: projenin henüz vermediği bir kararı dondurmanın anlamı yok.

Kalan **96** anahtar bilerek dışarıda ve bu da dosyaya yazıldı: kullanılmayan sürücülerin (SQS, Beanstalkd, DynamoDB, Pusher, Ably, Postmark, Resend, Papertrail, Memcached detayları, pgsql/sqlsrv bağlantı seçenekleri) ve hiçbir yerde ezilmeyen framework iç ayarlarının anahtarları. Hepsini listelemek, önemli olanları ~100 satır gürültünün altına gömerdi.

**8.6 — Prod imajı doğrulandı.**

`docker build --target prod` başarılı. İmajda dev bağımlılığı **yok** (`pestphp`, `phpunit`, `larastan`, `pint`, `sail`, `breeze`, `mockery`, `collision`, `faker` — hepsi absent; `vendor/bin` yalnızca çalışma zamanı ikilileri barındırıyor), `PHPUnit\Framework\TestCase` autoload'dan **çözülemiyor**, uygulama sınıfları çözülüyor, otomatik yükleyici `--classmap-authoritative` (5787 giriş), `APP_ENV=production` / `APP_DEBUG=false`. Boyut: prod 328 MB, dev 359 MB. Compose'un `dev` hedefine dokunulmadı.


---

## Bilinen engeller

| # | Engel | Durum |
|---|---|---|
| 1 | **PHP sürüm uyuşmazlığı** — yerel 8.2.12, `vendor/` ≥ 8.4 istiyor (Symfony 8.x). `php artisan` hiç çalışmıyor. | ✅ Kapandı — Faz -1: konteyner PHP 8.4; artisan konteyner üzerinden çalışıyor |
| 2 | **`inertia` veritabanı mevcut değil** — `.env` ona işaret ediyor ama MySQL'de yok. `database.sqlite` eski şema, `database.sqlite.bak` bozuk ve kurtarılamaz. | ✅ Kapandı — Faz -1: MySQL konteyneri ayakta ve migration'lar uygulandı (`.bak` kurtarılamadı, kayıp kalıcı) |
| 3 | **`local` diskin `serve => true` ayarı** — `config/filesystems.php`'de tanımlı. Faz 0.5'te indirme endpoint'i yazılırken bu yolun yanlışlıkla yetkisiz erişim açmadığı doğrulanmalı. | Açık |
| 4 | **Başka ortamdaki vault dosyaları** — proje bir sunucuda veya başka makinede canlıysa oradaki `storage/app/public/dropbox/` bu ölçümde görünmez. C-1 düzeltmesi deploy edilmeden önce o ortamda dosya sayımı yapılmalı. | Açık |
| 5 | **`composer.json` php kısıtı yalan** — `^8.2` yazıyor, lock `>=8.4` istiyor. Elle değiştirmek lock content-hash'ini bozar. | ✅ Kapandı — `composer.json:9` artık `"php": "^8.4"` |
| 6 | **Sürüm uyumlulukları test edilmedi** — React 19 ile `@headlessui/react` ve `recharts` peer aralıkları uygun görünüyor ama çalışma zamanında doğrulanmadı. | ✅ Kapandı — Faz 1.5 yükseltmesi yapıldı: `package.json` React `^19.2.8`, `@headlessui/react` `^2.0.0`, `recharts` `^3.10.1` |
| 7 | **`user_skill.created_at` daima NULL** — şemada `timestamps()` var ama `User::skills()` ilişkisi `withTimestamps()` içermiyor ve raw update yolları timestamp'a dokunmuyor (E-8). Faz 3B'nin sızıntı dışlama mekanizması buna bağlı. | ✅ Kapandı — Faz 2: `User::skills()` artık `withTimestamps()` kullanıyor (aynı fazda `card_user` ve `card_skill` de damgalandı). **Geçmiş kayıtlar için damga geriye dönük üretilemez** |
| 8 | **Ground truth hacmi bilinmiyor** — `card_user` + `is_completed`'den kaç tamamlanmış atama çıkacağı ölçülemedi. Bu sayı Faz 3B'nin anlamlılığını ve Karar 6'daki ML eşiğini belirler. | ✅ Ölçüldü — canlı DB sayımları `docs/MATCHING.md` "Data volume" tablosunda; `cards WHERE is_completed = 1` **0**, yani gerçek veriden ground truth hâlâ çıkmıyor |
| 9 | **Denetim izi best-effort** — `VaultAuditLogger` hatayı yutup `report()` ediyor (Karar 7.1). Uygulama içi bir işlemin izsiz kalması mümkün; tabloya doğrudan `DELETE`/`UPDATE` atan biri de engellenmiyor. "Kim neye dokundu"yu yanıtlamak için yeterli, uyumluluk delili olarak değil. | Kabul edilen tasarım; append-only depo gerekirse ayrı karar |
| 10 | **Kota eşzamanlı yüklemede aşılabilir** — kontrol kilitsiz (Karar 7.2). Aşım tavanı: dosya başına sınır × eşzamanlı yükleme. | Kabul edilen tasarım |
| 11 | **Yetim tarayıcı diskteki yolları belleğe alıyor** — `allFiles('dropbox')` tek seferde listeleniyor. 10 MB'lık dosya tavanında bunun sorun olacağı bir vault terabaytlarla ölçülürdü. | Kabul edilen ödünleşim |
| 12 | **Kullanıcı silinince vault dosyaları yetim kalıyor** — `sprint_files.user_id` de `cascadeOnDelete`; `$user->delete()` satırları veritabanı seviyesinde siliyor ve (Karar 7.3'teki ölçümle aynı sebeple) hiçbir model olayı üretmiyor. Sprint yolunun aksine bunun için ebeveyn tarafında bir observer YOK — yalnızca yetim tarayıcı görüyor, o da varsayılan kuru çalışmada. | Açık — `User` modeli bu fazın sahipliği dışında |
| 13 | **`/dropbox` sayfasında vault DIŞI bir N+1** — sayfa yanıtındaki sorgu sayısı sprint sayısıyla artıyor; kaynak kota değil, `User::$appends` (`developer_title`, `talent_score`). Serialize edilen her yükleyici için rozet sorguları atılıyor. Vault agregasyonunun kendisi sabit sorgu sayısında (testle bağlandı). | Açık — `User` modeli geneli ilgilendiriyor |
| 14 | **AUDIT C-5 yanlış bir bulgu** — `file_type` içerikten sniff edilen MIME'den türüyor (Karar 7.5). | ✅ Kapandı — `docs/AUDIT.md` düzeltildi: C-5 maddesinde çürütme + "Düzeltme: Yok — bulgu geri çekildi", ve özet/faz tablolarında LOW sayısı 10 → 9 |
| 15 | **Redis düştüğünde `/health` bütçesini aşıyor** — kalan bekleme sürücü timeout'undan değil, konteyner adının DNS'te çözülememesinden geliyor (`getaddrinfo for redis failed`, ~4 sn). Uç yine yanıt veriyor ve kontrolü dürüstçe `timeout` raporluyor, ama 2 sn'lik bütçe bu yolda zorlanamıyor. PHP-fpm altında bloke soket okumasını kesecek bir mekanizma yok. | Kabul edilen ödünleşim; gerçek çözüm ayrı bir probe süreci olurdu |
| 16 | **`request_id` yalnızca uygulama katmanında** — nginx erişim logu ve Reverb kendi satırlarına bu kimliği koymuyor. Bir isteğin izi Laravel'de başlıyor; nginx tarafındaki 4xx/5xx'ler korele edilemiyor. | Açık — nginx log_format değişikliği gerektirir |
| 17 | **Konsol komutları `-` ile logluyor** — artisan komutları bir iş dağıtmadıkları sürece korelasyon kapsamı açmıyor (ai-engine'in startup satırlarıyla aynı davranış). Kuyruk işleri kapsanıyor, komutlar kapsanmıyor. | Kabul edilen tasarım |
| 18 | **Hata izleme servisi yok** — Sentry bilinçli olarak eklenmedi (Karar 8.3). Bugün istisnalar yalnızca yapılandırılmış logda; gruplama, sürüm bazlı regresyon takibi ve uyarı yönlendirme yok. | Kabul edilen karar; bir DSN sağlandığında yeniden açılmalı |

---

## Açık sorular

Bu liste Faz 3 BAŞLAMADAN ÖNCE yazıldı; 3C o zamandan beri tamamlandığı için "skorlama tasarımı başlamadan önce cevaplansın" koşulu artık geçmiştir. Aşağıda cevaplanmış olanlar satır içinde işaretlendi; işaretsizler hâlâ açık ve bir sonraki skorlama değişikliğinden önce ele alınmalı.

| # | Soru | Neden önemli |
|---|---|---|
| 1 | Skor UI'da **yüzde** olarak mı gösterilsin, yoksa **"uyum endeksi + neden kırılımı"** olarak mı? | Yüzde, olmayan bir kesinlik iması taşıyor. 3C'nin `explanation` alanı ikinci seçeneği mümkün kılıyor. |
| 2 | **Overqualified** cezalandırılsın mı? (level 9 kullanıcı → complexity 2 görev) | `proficiency_fit` bileşeninin monoton mu yoksa tepe noktalı mı olacağını belirler. |
| 3 | **Badge'ler** skill ile aynı ağırlıkta mı sayılsın, decay'e dahil mi? | Şu an badge'lerin skorda rolü belirsiz; ayrı bir bileşen mi yoksa `proficiency_fit` içinde mi olacağı açık değil. |
| 4 | **İş yükü dengesi** (`availability`) bir skor bileşeni olsun mu? | Olursa bu, eşleştirme motorunu bir **atama politikası motoruna** dönüştürür — kapsam genişlemesi, bilinçli karar gerekiyor. |
| 5 | ~~`user_skill` mi `skill_user` mi canlı?~~ **CEVAPLANDI** | `skill_user` Faz 2'de düşürüldü (`2026_08_26_090200_drop_skill_user_table`); canlı şemada tablo yok, yaşayan pivot `user_skill`. |
| 6 | ~~Öneri ekranı AI'ya **serbest metin** mi yoksa `card_id` mi göndersin?~~ **CEVAPLANDI** | İkisi birden: uç `task_description`'ı zorunlu, `card_id`'yi isteğe bağlı alıyor (`AiInsightsController`). `card_id` verildiğinde yapılandırılmış `required_skills` ve `complexity_level` gövdeye giriyor, verilmediğinde sözleşmenin ŞEKLİ korunup alanlar boş gidiyor. |

---

## Çalışma kuralları (bu proje için)

- **Commit'leri kullanıcı atar.** Ajan veya main thread `git add` / `git commit` çalıştırmaz; her faz sonunda komutlar hazır olarak kullanıcıya verilir.
- Commit mesajları Conventional Commits formatında (`feat:`, `fix:`, `refactor:`, `test:`, `chore:`).
- Kod içi yorumlar ve teknik dokümanlar İngilizce; bu ilerleme/denetim belgeleri ve kullanıcıya görünen UI metinleri mevcut dil yapısını korur.
- Her faz sonunda: değişen dosyaların özeti + çalıştırılan testlerin sonucu + kalan riskler.
- Geriye dönük uyumsuz bir değişiklik gerekiyorsa önce sorulur veya açıkça işaretlenir.
