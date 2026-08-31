# PROGRESS — Neural Link (Inertia)

> Bu dosya her oturumun başında okunur (bkz. `CLAUDE.md`). Amacı: nerede kalındığını, hangi kararların verildiğini ve hangi engellerin açık olduğunu tek bakışta göstermek.
>
> Son güncelleme: 2026-08-31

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
| **6.5** | Operasyonel güvenlik ağı: seeder ayrımı, admin parola sıfırlama, veritabanı yedeği (mysqldump + saklama penceresi + şifreleme + restore provası) | ✅ tamamlandı |
| **8** | Kanban dürüstleştirme: `cards.status` + `completed_at`, üç kolonlu tıklamalı UI, `done` geri dönüşü kapalı, ölü board katmanı düşürüldü | ✅ tamamlandı — iki açık madde de yapılarak değil ADR ile reddedilerek kapandı (ADR-0013, ADR-0014), bkz. Karar 11 ve Karar 19 |
| **9** | Öneri döngüsü ve veri toplama: gerçek kart seçici, "ata" butonu, `recommendation_events`, yetenek/seviye küratörlüğü UI'ı | ✅ tamamlandı — bkz. Karar 12 (bir kriter yalnızca çalışma zamanında doğrulanabilir) |
| **10** | Sahte metrik dürüstleştirme ve şema tamamlama: 5 maddenin 5'i tamamlandı; sahiplik yetki kararı ADR-0012 ile reddedilerek kapandı (Karar 14), `sprints.start_date` yazma yolu indi (Karar 15) | ✅ tamamlandı |
| **7** | Dokümantasyon: README (iki dilli) ✅, `docs/adr/` ✅, `docs/ARCHITECTURE.md` ✅, `docs/API.md` ✅ (Dalga 1), bileşen bölme ✅ (Dalga 1), TypeScript çekirdek dilimi ✅ (Dalga 2), i18n TR+EN ✅ (Dalga 3) | ✅ tamamlandı |

> Faz 6 (Docker + gözlemlenebilirlik) bölündü: Docker kısmı ortam engeli olduğu için Faz -1'e çekildi; loglama / health-check / `.env.example` denetimi Faz 6 başlığıyla ayrıca tamamlandı (bkz. Karar 8).
>
> İki güvenlik sertleştirmesi hiçbir fazın kapsamında resmi olarak tanımlı değildi ama tamamlandı ve bir faz numarasına bağlanmadı: chat mesaj gövdelerinin at-rest şifrelenmesi ve WebSocket trafiğinin uygulamanın kendi origin'i üzerinden geçmesi (bkz. Karar 13).
>
> **Proje kapsamı artık tamamlandı:** Faz -1'den Faz 10'a kadar her faz kapandı, `docs/ROADMAP.md`'de kalan planlı iş yok. Geriye kalan açık maddeler bir sonraki faz değil, aşağıdaki Bilinen engeller tablosundaki bulgulardır (bkz. Karar 20).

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

## Faz 7 — yürütme planı

Faz durumu tablosundaki açık kalanlar (API dokümantasyonu, i18n, TypeScript migrasyonunun tamamlanması, bileşen bölme) için dört karar netleşti ve bir yürütme sırası belirlendi. Bu bölüm bir sonraki oturumun kaldığı yerden devam edebilmesi için yazıldı.

### Verilen kararlar

1. **TypeScript: çekirdek dilim, tam migrasyon değil.** TS aracı kurulur (`tsconfig.json`, ESLint TS desteği, Vite tarafı); paylaşılan yüzey tiplenir — Inertia sayfa prop'ları, model tipleri, hook'lar ve util'ler `.ts` olur. Sayfa bileşenleri `.jsx` kalır ama tipli prop alır. Kalan dosyalar için açık bir göç planı yazılır. **Dalga 1 sonrası durum:** `resources/js` altında **0** `.ts`/`.tsx`, 43 → **77** `.jsx` (beş bölmenin ürettiği 34 yeni bileşen — bkz. Karar 16). **Faz kapanışında (Dalga 2 + Dalga 3 sonrası, bu oturumda diskten doğrulandı):** **22** `.ts` dosyası (0 `.tsx`) ve **78** `.jsx` dosyası (71'i test-dışı, 7'si `.test.jsx`) var — bkz. Karar 17 ve Karar 18. Faz planlanırken (Dalga 1 öncesi) durum 0 `.ts` / 43 `.jsx`'ti; bugünkü 22 `.ts` / 78 `.jsx`'e giden fark tamamen açıklanıyor: `.ts` tarafı Dalga 2'nin `types/*.ts` + `datetime.ts` dönüşümü ve Dalga 3'ün `i18n/index.ts` + namespace başına `i18n/types/*.d.ts` dosyalarından geliyor; `.jsx` tarafı Dalga 1'in beş bölmesinin ürettiği 34 yeni dosya (77'ye çıkış) artı Dalga 3'ün tek yeni bileşeni `LanguageSwitcher.jsx` (77 → 78) — geriye açıklanmamış hiçbir dosya kalmıyor.
2. **i18n: iki dilli altyapı (TR + EN).** `react-i18next` kurulur, tüm arayüz metinleri çeviri dosyalarına çıkarılır, dil seçici eklenir. Gerekçe: README'ler zaten iki dilli, arayüz ise bugün Türkçe/İngilizce karışık (aynı ekranda "Sprint Task Board" ile "Başlangıç Tarihi" yan yana).
3. **API dokümantasyonu: `docs/API.md`.** Elle yazılmış, kodla doğrulanmış markdown — rota tablosu, yetki modeli, JSON uçlarının istek/yanıt şekilleri, ai-engine HMAC sözleşmesi, hata biçimleri, rate limit'ler. OpenAPI/Swagger yapılmayacak; gerekçe: uygulama ağırlıklı olarak Inertia, gerçek JSON uçları az sayıda, spec'in büyük kısmı HTML dönen rotaları tarif etmeye çalışırdı.
4. **Bileşen bölme** dördüncü madde olarak duruyor.

### Yürütme sırası

- **Dalga 1 — ✅ tamamlandı (paralel, dosya çakışması olmadı):**
  - `docs/API.md` yazımı — tamamen bağımsız, yalnızca rotaları/controller'ları okudu.
  - **Bileşen bölme** — bugünkü büyük dosyalar (satır sayıları bu oturumda kodda teyit edildi):
    - `resources/js/Pages/Sprints/Index.jsx` — **1188** satır
    - `resources/js/Pages/Admin/UserManagement.jsx` — **707** satır
    - `resources/js/Pages/AiInsights.jsx` — **677** satır
    - `resources/js/Pages/Dashboard.jsx` — **616** satır
    - `resources/js/Layouts/SidebarHeaderLayout.jsx` — **487** satır

  Sonuçlar, doğrulama yöntemi ve bu dalgada oturan import kuralı: bkz. Karar 16.
- **Dalga 2 — ✅ tamamlandı:** TypeScript çekirdek dilimi. Sonuçlar, `typescript` pin kararı ve `docs/API.md` düzeltmesi: bkz. Karar 17.
- **Dalga 3 — ✅ tamamlandı:** i18n (TR + EN, dil seçici). Sonuçlar, verifikasyon yöntemi ve bulgular: bkz. Karar 18.

**Faz 7 kapandı** — dört karar maddesinin (TypeScript çekirdek dilimi, i18n, API dokümantasyonu, bileşen bölme) tamamı koda indi.

**Sıralamanın gerekçesi:**

- Bileşen bölme ile i18n **aynı dosyalara** dokunuyor. 1188 satırlık bir bileşeni parçalara ayırırken aynı anda metinlerini çeviri anahtarlarına çıkarmak çakışır; çıkarma işi küçük ve tek sorumluluklu dosyalarda hem daha kolay hem daha az hata üretir. Bu yüzden **önce bölme, sonra i18n**.
- TypeScript çekirdek dilimi paylaşılan `utils`/`hooks` dosyalarını `.ts`'e çevirdiği için sayfa import'larını değiştiriyor; bu da bölmeden **sonra** gelmeli.
- API dokümantasyonu hiçbir frontend dosyasına dokunmadığı için Dalga 1'de bölmeyle paralel koşabilir.

### Ayrıca kaydedilecek açık maddeler

- **Faz 8'in iki açık maddesi** Faz 7'nin parçası değil ama hâlâ açık, unutulmasın: bkz. Karar 11 — `WorkspaceController` / `Workspaces/Index.jsx` / `/workspaces` rotasının board döneminden kalma adlandırması, ve `is_completed`'in `AiInsightsController`, `TalentMatrixController`, `DashboardStatsService` içinde hâlâ doğrudan sorgulanması.
- **Sahipsiz bir kusur, bu oturumda tespit edildi, düzeltilmedi:** bkz. Bilinen engeller #19.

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

### 9. Faz 6.5 madde 2 — Admin parola sıfırlama

`UserManagementController::resetPassword()` (`app/Http/Controllers/Admin/UserManagementController.php:265-317`), `manage-users` gate'i altında, `routes/web.php:106-108`'de `throttle:10,1` ile kayıtlı. 20 karakterlik, karışmayan karakterleri (0/O, 1/l/I) dışlayan bir alfabeden `random_int()` ile üretilen geçici parola bir kez flash session'la gösteriliyor (`PASSWORD_RESET_FLASH`), hiçbir yere kalıcı yazılmıyor. `remember_token` rotasyonu + `auth.session` middleware'inin parola hash'i karşılaştırması sayesinde tüm canlı oturumlar da kapanıyor. Observer rolü hem gate hem de metod içinde ayrıca engelleniyor; kendi kendine sıfırlama engelli. Owner hesabı (`inertia@test.com`) **bilinçli olarak** bu korumanın dışında — gerekçe docblock'ta (`:207-235`): reset kurtarma yoludur, owner'ı ondan muaf tutmak owner'ı kalıcı olarak kilitli bırakırdı. Test: `tests/Feature/AdminPasswordResetTest.php` (12 test, gerçek `/login` round-trip dahil).

### 10. Faz 6.5 madde 3 — Veritabanı yedeği

Zamanlama `routes/console.php:90-93`: `Schedule::job(new BackupDatabaseJob)->dailyAt('02:30')->withoutOverlapping()->onOneServer()`. `app/Jobs/BackupDatabaseJob.php` `mysqldump` çıktısını gzip'e stream edip `-- Dump completed` kuyruğunu doğruladıktan sonra `.part` → atomik rename ile commit ediyor; sprint vault'u da tar'lıyor. Saklama penceresi `config/backup.php:62` (`BACKUP_RETENTION_DAYS`, varsayılan 7 gün), silme yalnızca kendi ürettiği dosya adı deseniyle eşleşenlere uygulanıyor. Şifreleme `age` ile asimetrik anahtara karşı, yapılandırılmamışsa **fail-closed** (`config/backup.php:155-192`). Depolama: `storage/app/private/backups` (git'e girmiyor). Testler: `tests/Feature/BackupTest.php`, `tests/Feature/BackupEncryptionTest.php`. Restore adımı `e2e/README.md:78`'den başlıyor ve `inertia_restore_probe` izole şemasına gerçekten çalıştırılmış bir provayı, öncesi/sonrası satır sayılarıyla belgeliyor (`e2e/README.md:464-501`).

### 11. Faz 8 — Kanban dürüstleştirme

`Card` modelinde `STATUS_TODO`/`STATUS_IN_PROGRESS`/`STATUS_DONE` sabitleri ve `ALLOWED_TRANSITIONS` (`app/Models/Card.php:33-63`) — `done` **terminal** (boş dizi), geri dönüş kapalı. `status` `$fillable`'da (`:68`), `is_completed`/`completed_at` senkronu `booted()`'ın `saving` kancasında (`:105-130`). Migration `2026_08_26_130000_add_status_and_completed_at_to_cards_table.php:39-54` `is_completed=1` satırlarını `status='done'`e geriye dolduruyor. Board katmanı `2026_08_26_140000_drop_dead_board_layer.php:36-44` ile düşürüldü; `Workspace`/`Board`/`BoardList` modelleri, `CreateSprintTaskAction`'daki `DEFAULT_BOARD_LIST_ID`/`resolveBoardListId()`, `AppServiceProvider`'daki `Workspace::observe(...)` hepsi kalktı. UI üç kolonlu ve tıklamalı (`resources/js/Pages/Sprints/Index.jsx:7-10,1088-1120`), sürükle-bırak yok. `done → in_progress` geçişi 403 ile kapalı — bu, XP/rozet yan etkilerini telafi edilebilir yapmak yerine geçişi kapalı tutarak çözüldü (`CompleteTaskAction.php:47` çift tetiklemeyi ayrıca engelliyor). Test: `tests/Feature/CardStatusTransitionTest.php` (417 satır; `done→in_progress` ve `done→todo` yasağı `:218-250`).

**Açık kalan iki madde:** (a) `WorkspaceController`, `Workspaces/Index.jsx` sayfası ve `routes/web.php:57`'deki `/workspaces` rotası **yeniden adlandırılmadı/birleştirilmedi** — controller artık yalnızca sprint/kart agregasyonu döndürüyor ama isim board döneminden kalma. (b) `is_completed` yalnızca geriye dönük uyumluluk katmanında değil, iş mantığı katmanında da doğrudan sorgulanıyor: `AiInsightsController.php:93,144,242`, `TalentMatrixController.php:49`, `DashboardStatsService.php:79,86,117,190`. Migration'ın kendi yorum satırı bunu geçiş dönemi için bilinçli tutuyor, ama tamamlanma kriterindeki "yalnızca geriye dönük uyumluluk katmanında kalır" şartı henüz karşılanmadı.

**Kapanış:** Bu iki madde de sonradan **reddedilerek** kapandı — (a) ADR-0013, (b) ADR-0014. Ayrıntı ve gerekçe: bkz. Karar 19.

### 12. Faz 9 — Öneri döngüsü

Dört iş kalemi de koda indi. Gerçek kart seçici: `resources/js/Pages/AiInsights.jsx:181-229` (seçim), `:88-91` (`card_id` gövdede), motora giden yapılandırılmış `required_skills`/`complexity_level` `RecommendationPayloadBuilder.php:72-96`'da. "Ata" butonu: `AiInsights.jsx:425-452` → `tasks.assign` → `SprintController.php:182-198` → `AssignUserToTaskAction.php:46-62` (`card_user`'a `syncWithoutDetaching`). `recommendation_events` tablosu (`2026_08_26_160000_create_recommendation_events_table.php:109-157`) kart, aday listesi + skorlar, seçilen kullanıcı, seçim sırası ve zaman damgasını tutuyor; `RecommendationEventLogger::impression()` gösterim anında (`AiInsightsController.php:518-523`), `::selection()` atama anında (`AssignUserToTaskAction.php:59`) yazıyor; `RecommendationEvent::acceptanceRate()` tek sorguda (`:162-180`). Yetenek/seviye küratörlüğü: `UpdateTaskSkillsAction` + `UpdateTaskSkillsRequest`, `SprintController::updateTaskSkills()` (`:215-218`, `edit-task` gate'i altında), UI `Sprints/Index.jsx:49-57,270,604-610`. Testler: `tests/Feature/RecommendationLoopTest.php`, `tests/Feature/TaskSkillCurationTest.php`.

**Doğrulanamayan tek kriter:** "eval export çıktısı sıfırdan büyük `clean` kayıt içerir" bir çalışma zamanı olgusu — kod tarafı hazır (`ExportEvalDatasetCommand.php` demo hariç tutuyor, `clean===0` durumunda uyarıyor) ama gerçek DB'de kaç satır çıktığı yalnızca komut çalıştırılarak doğrulanabilir, statik okumayla değil.

### 13. Chat şifreleme + WebSocket origin sertleştirmesi

Hiçbir fazın kapsamında resmi olarak tanımlı değildi; ikisi de tamamlandı. Mesaj gövdeleri artık at-rest şifreli: `Message::casts()` `'body' => 'encrypted'` (`app/Models/Message.php:59-65`), geçmiş düz metin satırları için tek seferlik, idempotent bir geri dönüştürme komutu var (`app/Console/Commands/EncryptMessageBodiesCommand.php`, round-trip doğrulamalı, `--dry-run`/`--force` destekli). Test: `tests/Feature/MessageEncryptionTest.php` (10 test). WebSocket trafiği artık uygulamanın kendi origin'i üzerinden geçiyor: nginx `/app/` yolunu Reverb'e proxy'liyor (`docker/nginx/default.conf`, `Upgrade`/`Connection` başlıklarıyla), istemci `bootstrap.js:42-62`'de host/port/scheme'i `window.location`'dan türetiyor, `.env.example`'daki `VITE_REVERB_*` (`:204-206`) varsayılan olarak yorumlu bırakılmış. Test: `tests/Feature/BroadcastTransportTest.php`.

### 14. Faz 10 — sprint yetkisi sahipliğe bağlanmadı (ADR-0012)

`sprints.user_id` (creator) kolonu Faz 10'da eklendi ve yazma yolu dolduruldu
(`CreateSprintAction` — yeni her sprint dolu sahiple doğuyor), ama migration
docblock'u yetki kararını bilerek ertelemişti. Karar: **sahiplik tabanlı
sprint yetkisi reddedildi.** `create-sprint` salt admin kalır (dört uç birden:
`SprintController::store/update/destroy/updateStatus`, `:93,108,122,138`),
`SprintPolicy` yazılmaz, kolon salt köken/audit kaydıdır ve hiçbir yetki
kontrolünde okunmaz.

**Neden:** sahipliğin anlam kazanması için sprint açmanın admin dışına çıkması
gerekirdi (aksi hâlde her sahip zaten admin ve kural ölü kod); o da üç
yerleşik kuralla çelişiyordu. (1) `assign-tasks` admin — sahip kendi
sprint'ine kimseyi atayamazdı, yarım açılmış bir akış. (2) `updateStatus`
toplu kapanışı (`ChangeSprintStatusAction.php:33-39`) başkalarının kartlarını
kapatır — kart seviyesinde `CardPolicy::completeTask`'ın alakasız kullanıcıya
tek tek reddettiği eylemin toptan hâli — ve `is_completed=1` üzerinden eval
ground-truth havuzunu kirletirdi: Faz 6.5 madde 1'in kapattığı "sahte clean
kayıt" borcunun başka kapıdan dönüşü. (3) `destroy` vault kaskadı
(`sprint_files.sprint_id` cascade + `SprintVaultObserver`), `SprintFilePolicy`'nin
"yalnızca yükleyen siler" kuralını sprint kapısından delerdi — sahip o
sprint'te görevli olmak zorunda bile değil. `cards.user_id` (Karar 1) ile fark
desen değil **irtifa**: kartın patlama yarıçapı tek kart, sprintinki tüm
kartlar + vault + metrik/eval akışı.

**NULL creator'lı legacy satırlar:** yetki kolona hiç bakmadığı için NULL ile
dolu satır birebir aynı davranır — ne sessizce herkese açılan var, ne kilitli
kalan (ROADMAP'in "kimseye ait olmayan ama herkese kapalı kayıt" riski
kendiliğinden çözüldü). Testle mühürlü: `SprintAuthorizationTest.php`
"ADR-0012" bölümü — admin olmayan kullanıcı kendi `user_id`'sini taşıyan
sprint'i bile yönetemez.

**Yan bulgu (kayda geçti):** `create-sprint` adı tarihsel — tek kural dört
soruyu yanıtlıyor ("sprint yönetimi bir admin işlevidir"). Ad değiştirilmedi
(dört çağrı noktası + iki test onu string olarak tanıyor); gerçek kural gate
tanımının yorumunda ve ADR-0012'de yazılı.

### 15. Faz 10 madde 4a — `sprints.start_date` yazma yolu

`StoreSprintRequest::rules()` `'start_date' => 'nullable|date|before_or_equal:end_date'` aldı (`app/Http/Requests/Sprints/StoreSprintRequest.php:34`); `end_date`'e karşı yön (`after_or_equal:start_date`) eklenmedi çünkü `start_date` gönderilmediğinde geçerli isteği 422 yapardı. `CreateSprintAction` beşinci argüman olarak `?string $startDate` alıyor ve `'start_date' => $startDate ?? now()->toDateString()` yazıyor (`app/Actions/Sprints/CreateSprintAction.php:34,40`). **Varsayılan bugün:** istemci belirtmezse sprint'in başlangıcı doğal olarak açıldığı gündür; NULL bırakmak kolonu var olmadığı duruma geri döndürür ve süre hesabını yine imkânsız kılardı. **Backfill yok:** `user_id` (Karar 1) ile aynı desen — kolon eklenmeden önceki sprintlerde bu bilgi hiç kaydedilmedi. `SprintController::store()` beşinci argüman olarak geçiriyor (`:100`), UI'da opsiyonel "Başlangıç Tarihi" alanı var (`resources/js/Pages/Sprints/Index.jsx:395-402`). Test: `tests/Feature/SprintEndpointsTest.php` üç senaryo. Canlı doğrulama: dev veritabanındaki yeni sprint `start_date = 2026-08-16` ile doğdu.

### 16. Faz 7 Dalga 1 — API dokümantasyonu ve bileşen bölme

**API dokümantasyonu.** `docs/API.md` yazıldı — 898 satır, elle yazılmış ve kodla doğrulanmış, OpenAPI/Swagger yok (Karar 3 ile tutarlı). 62 rota belgeleniyor (16 Inertia + 1 koşullu, 9 JSON, 35 redirect, 1 dosya indirme), yanında yetkilendirme modeli, JSON istek/yanıt şekilleri, ai-engine HMAC sözleşmesi, broadcast kanalları, hata biçimleri ve rate limit'ler. Dosyadaki 109 benzersiz `file:line` atıfının tamamı bağımsız doğrulandı: her biri gerçek bir dosyaya ve aralık içindeki bir satıra çözülüyor, rate-limit iddiaları `routes/*.php` ile birebir eşleşiyor.

**Bileşen bölme.** Beş monolitik dosya, hepsi davranış değişikliği sıfır saf refactor:

| Dosya | Önce | Sonra | Yeni dosya sayısı | Nereye |
|---|---:|---:|---:|---|
| `resources/js/Pages/Sprints/Index.jsx` | 1188 | 318 | 10 | `Sprints/Partials/` |
| `resources/js/Pages/Admin/UserManagement.jsx` | 707 | 318 | 7 | `Admin/Partials/` |
| `resources/js/Pages/AiInsights.jsx` | 677 | 191 | 9 | `Components/AiInsights/` |
| `resources/js/Pages/Dashboard.jsx` | 616 | 110 | 6 | `Components/Dashboard/` |
| `resources/js/Layouts/SidebarHeaderLayout.jsx` | 487 | 169 | 5 | `Layouts/Partials/` |

**Doğrulama yöntemi (tekrar kullanılabilir olduğu için kayda geçti):** her bölme için `git show HEAD:<dosya>`'daki ve sonuç dosyalarının birleşiminden çıkarılan tüm string literaller iki küme olarak çıkarıldı ve farkı alındı. Beşinde de yeni import specifier'ları dışında kümeler birebir aynıydı — her Tailwind class'ı, UI string'i ve route adı hayatta kaldı. Dalga sonrası kapılar: `npm run lint` 0 hata / 19 uyarı (değişmeyen taban), `npm run test` 60/60, `npm run build` başarılı, `npm run format:check` bilinen `vercel.json` CRLF yanlış pozitifi dışında temiz (bkz. Bilinen engeller #20).

**Bu dalgada oturan kural:** birlikte konumlanan bir `Partials/` alt dizini **göreli** import edilir (`./Partials/X`, kardeşler arası `./X`) — bu, önceden var olan `resources/js/Pages/Profile/Edit.jsx:6-8` deseniyle örtüşüyor. `@/` alias'ı yalnızca gerçekten dizinler arası import'lar için kullanılıyor. Dalga 1'in tüm çıktısı bu kuralı izliyor.

**Dalga sonrası toplam:** beş bölme `resources/js` altında toplam 34 yeni `.jsx` dosyası üretti (tablodaki "Yeni dosya sayısı" toplamı 37'den `boardHelpers.js`, `formatters.js`, `searchFilters.js` yardımcı `.js` dosyaları düşülünce 34 kalıyor). Dalga 1 öncesi **43** `.jsx` olan `resources/js`, Dalga 1 sonrasında **77** `.jsx`'e çıktı (43 → 77).

`docs/API.md` yazılırken görülen, düzeltilmeyen kod bulguları: bkz. Bilinen engeller #24-27 (bir tanesi, #28, incelenip açık OLMADIĞI kaydedilen bir bulgu). Dalga 1'de ortaya çıkan yeni build/tooling bulguları: bkz. Bilinen engeller #21-23. Bileşen bölme sırasında görülen, bilinçli olarak düzeltilmeyen küçük kod kalitesi kusurları: bkz. Bilinen engeller #29.

### 17. Faz 7 Dalga 2 — TypeScript çekirdek dilimi

Karar 1'i (çekirdek dilim, tam migrasyon değil) uyguluyor.

**Araç zinciri.** `tsconfig.json` eklendi, `jsconfig.json` **silindi** (ikisi çakışıyor; tsconfig önceliklidir — diskte doğrulandı, `jsconfig.json` artık yok). `strict: true`, `noEmit: true`, `allowJs: true`, `checkJs: false` — yani `.jsx` denetimsiz kalırken `.ts` strict. `forceConsistentCasingInFileNames: true`, bilinen #22'yi doğrudan koruyor. Path mapping `baseUrl` olmadan taşındı (TS 7 `baseUrl`'i kaldırdı): `"@/*": ["./resources/js/*"]`. Yeni `typecheck` script'i (`tsc --noEmit`), `eslint.config.js`'te `resources/js/**/*.{ts,tsx}`'e taranmış bir `typescript-eslint` bloğu (mevcut `.js/.jsx` bloğuna dokunulmadı), `vitest.config.js` include/coverage kalıpları `ts`/`tsx`'e genişletildi, `.github/workflows/ci.yml`'deki `js` job'ına bir typecheck adımı eklendi.

**Yazılan tipler**, hepsi koddan türetildi (hiçbir yerde `any` yok) — bu oturumda diskten doğrulandı: `resources/js/types/models.ts` (379 satır), `pages.ts` (480), `api.ts` (270), `inertia.ts` (103), `index.ts` (23). `resources/js/utils/datetime.js` → `datetime.ts` (200 satır); testi dokunulmadan geçmeye devam ediyor. `docs/TYPESCRIPT.md` migrasyon planını kayıt altına alıyor — **350 satır** (bu oturumda diskten doğrulandı; girdi 353 diyordu, dosyayla çelişiyor, dosyaya güvenildi).

**Karar olarak kayda geçen madde — `typescript` sürümü bilerek `~6.0.3`, `^6.0.3` DEĞİL.** `typescript-eslint@8.68.0`'ın peer aralığı `>=4.8.4 <6.1.0`; caret TypeScript 6.1'in girmesine izin verir ve `npm run lint`'i kırardı, üstelik `.npmrc`'nin `legacy-peer-deps=true`'su npm'in bunu **sessizce** kabul etmesine yol açar (ERESOLVE yok). Lockfile değil, manifest aralığı belirleyici artefakt. Aralığı genişletmek aynı commit'te `typescript-eslint`'in de yükseltilmesini gerektiriyor. (`.npmrc`'nin kendi yorumu zaten legacy-peer-deps'in gerçek peer çakışmalarını yuttuğunu uyarıyor; bu tam olarak o durum.) Diskte doğrulandı: `package.json` `"typescript": "~6.0.3"`, `"typescript-eslint": "^8.68.0"`.

**`docs/API.md` §5.1 ve §5.2 yanlış bulunup bu dalgada düzeltildi.** Sürümlü JSON uçlarının `data` zarfı olmadığını iddia ediyorlardı. Var — `JsonResource::$wrap` varsayılanı `'data'` ve tekil resource'a uygulanıyor, `tests/Feature/ApiContractTest.php:61` ve `:74-75` ile sabitlenmiş, `resources/js/Pages/Dashboard.jsx` zaten `response.data.data` okuyor. Deprecated uçlar (§5.3, §5.4) gerçekten zarfsız; o kısım doğruydu. `docs/API.md` artık **941 satır**, 119 doğrulanmış `file:line` atıfıyla — bu oturumda diskten doğrulandı (satır sayısı Karar 16'daki 898'den bu düzeltmeyle büyüdü).

**İki küçük bulgu, tip işi sırasında ortaya çıktı, ikisi de Açık:**

- **Paylaşılan `flash` prop'u yok.** `HandleInertiaRequests::share()` oturum flash bag'ini hiç paylaşmıyor (bu oturumda `app/Http/Middleware/HandleInertiaRequests.php` okunarak doğrulandı), ama birçok controller `->with('message'|'error'|'success', ...)` ile yönlendiriyor. Bu değerler istemciye prop olarak hiç ulaşmıyor. Tek istisna admin parola sıfırlama akışı — kendi session anahtarını okuyup açık bir `passwordReset` prop'u geçiyor. `resources/js/types/inertia.ts` bilerek `flash` alanı taşımıyor (dosyada bunu açıklayan bir yorum var, doğrulandı).
- **`UserController::index()` ölü kod değil, bir tuzak** (mevcut #25'i netleştiriyor): routed controller'la aynı `AiInsights` sayfa bileşenini render ediyor ama materyal olarak farklı bir `dbTalent` şekliyle (`avatar` yok; yetenekler badge adlarından türüyor) ve `dbProjects`/`assignableCards`/`canAssign`'ı atlıyor. Sayfa, eksik prop'lar için varsayılan değerlere sahip olduğundan, rotayı yeniden bağlamak çökme yerine sessizce yanlış yetenek verisi render eder.

### 18. Faz 7 Dalga 3 — i18n (TR + EN)

Karar 2'yi (`react-i18next` ile iki dilli altyapı) uyguluyor.

**Altyapı.** `resources/js/i18n/index.ts` (120 satır, bu oturumda doğrulandı) `i18next`, `react-i18next`, `i18next-browser-languagedetector`'ı bağlıyor. **Varsayılan dil tarayıcıdan algılanıyor** (`localStorage` → `navigator`), fallback `en`, seçim `localStorage`'a önbelleğe alınıyor; Türkçe tarayıcılı biri Türkçe görüyor, başka kimsenin arayüzü sürpriz şekilde değişmiyor. `<html lang>` senkron tutuluyor. Yerel dosyalar özellik başına ad alanına ayrılmış (`resources/js/i18n/locales/{en,tr}/<ns>.json`) ve eager bir `import.meta.glob` ile toplanıyor, yani yeni bir ad alanı eklemek yapılandırma değişikliği gerektirmiyor — beş ajanın aynı anda çakışmadan yerel dosya yazabilmesinin sebebi de bu. Header'da bir `LanguageSwitcher` bileşeni var (`resources/js/Components/LanguageSwitcher.jsx`, diskte doğrulandı). `docs/I18N.md` kuralları kayda geçiriyor — **319 satır** (bu oturumda diskten doğrulandı, girdiyle birebir uyuşuyor).

Oluşturulan ad alanları (13, `resources/js/i18n/locales/en/` altında diskten doğrulandı): `common`, `layout`, `sprints`, `admin`, `dashboard`, `aiInsights`, `talent`, `workspaces`, `auth`, `profile`, `chat`, `vault`, `welcome`.

**Belirleyici kural, dalgayı doğrulanabilir kılan sebep olarak kayda geçiyor:** her `en` değeri mevcut literal'i bayt bayt aynı şekilde üretiyor — aynı büyük/küçük harf, noktalama, sondaki boşluk, emoji. Türkçe olan string'ler `tr`'de aynen kalıyor ve yeni bir İngilizce çevirisi kazanıyor. Yani İngilizce yerelli bir kullanıcı hiçbir metin değişikliği görmüyor, mevcut testler (İngilizce arayüz metnine göre assert eden, hiç düzenlenmeyen) geçmeye devam ediyor. `resources/js/test/setup.js` testlerde `t()`'nin gerçek İngilizceye çözülmesi için `en` paketiyle gerçek bir i18next örneği kuruyor.

**Doğrulama yöntemi (Dalga 1'inkiyle aynı ruhta):** dönüştürülen her alan için refactor-öncesi dosyadaki string literal kümesi, mevcut kod + yerel paketlerin birleşiminden çıkarılan kümeyle karşılaştırıldı. Tüm alanlarda **sıfır** kayıp string çıktı; tek fark, meşru şekilde `{{placeholder}}` interpolasyonuna dönüşen template-literal parçalarıydı. Dalga sonrası kapılar: lint 0 hata / 14 uyarı (19'dan düştü — çıkarma birkaç `react/no-unescaped-entities` hitini kaldırdı), typecheck temiz, test 60/60, build başarılı.

**Dalga 3 notları:**

- **Çıkarma sırasında gerçek bir hata yakalanıp düzeltildi.** `Components/Dashboard/ActiveLogsPanel.jsx` `t`'yi bir `.filter`/`.map` callback parametresi olarak kullanıyordu; `const { t } = useTranslation()` bunu gölgeleyip çalışma zamanında patlardı. `task` olarak yeniden adlandırıldı (saf rename) — bu oturumda dosyadan doğrulandı: `useTranslation()`'dan gelen `t` artık `.filter((task) => ...)` / `.map((task, i) => ...)` ile çakışmıyor.
- **`Pages/Profile/Edit.jsx` gerçek bir refactor gerektirdi — mekanik çıkarmadan tek sapma.** Avatar yükleme, gösterilen İngilizce mesajı **state içinde** tutup `.includes('loading')` / `.includes('failed')` / `.includes('❌')` ile dallanıyordu — çeviriye hayatta kalamayacak bir mantık. Artık metnin türetildiği bir durum türü tutuyor (`'invalidType' | 'tooLarge' | 'loading' | 'success' | 'failed' | ''`), sunucu hata metni için ayrı bir state var. İngilizce çıktı bayt-bayt aynı. İki sonuç: `.includes('Uploading')` dalı erişilemez olduğu için düşürüldü (doğrulandı — atanan hiçbir literal bu alt diziyi içermiyordu), ve "failed"/"❌" içermeyen bir sunucu hata mesajı artık kazara yeşil değil kırmızı render ediyor.
- **`Layouts/Partials/searchFilters.js` ve `Pages/Sprints/Partials/boardHelpers.js` `t`'yi parametre olarak alıyor**, i18next singleton'ını import etmek yerine — React'siz düz modüller oldukları için. `TASK_COLUMNS`, `getTaskColumns(t)` oldu. Kolon **anahtarları** (`todo`, `in_progress`, `done`) backend durum değerleri ve dokunulmadı; yalnızca görünen etiketler çevrildi.
- **Satır içi stilli `<span>` parçaları taşıyan cümleler** (örn. `BottleneckAlertPanel.jsx`) `<Trans>` yerine parça başına ayrı `t()` çağrılarına bölündü, İngilizce DOM'u bayt-bayt aynı tutmak için. Bu TR+EN için çalışıyor çünkü Türkçe metin sabit parça sırasına oturacak şekilde seçildi, ama üçüncü bir dil için kırılgan — bilinen bir sınırlama olarak kayda geçiyor, **Kabul edilen ödünleşim**.
- **Yeni küçük bulgu, Açık:** arayüz AI Insights etiketinde tutarsız — sidebar `Ai Insights` diyor, sayfa başlığı `AI Insights` diyor. Bayt-bayt kuralı ikisini de olduğu gibi koruyor, sessizce birleştirmiyor. Düzeltmek bilinçli bir metin değişikliği ve kullanıcıya bırakıldı.

**Faz kapanış kapıları:** PHP 432 test geçti, pint 215 dosya temiz, phpstan level 5 sıfır hata, JS 113 test geçti, eslint 0 hata / 14 uyarı, typecheck temiz, build başarılı.

**Dürüstlük notu:** fazın kendi kapanış doğrulaması PHP kapılarını ilk turda "bu fazda hiçbir PHP dosyası değişmedi" gerekçesiyle atlamıştı — Bilinen engeller #34'ü CI'ye kadar geçirmiş olan tam olarak bu gerekçeydi, çünkü iki PHP testi frontend `.jsx` kaynağını grep'liyordu. Bir sonraki oturum dosya-türü gerekçesiyle hiçbir test gate'ini atlamamalı; PHP testleri frontend metnine bağlı olabilir.

### 19. Faz 8 kapanışı — iki açık madde ADR ile reddedilerek kapandı

Karar 11'in iki açık maddesi de kapandı, ikisi de **reddedilerek artı hedefli bir alternatifle**:

**(a) `/workspaces` yeniden adlandırması → reddedildi, ADR-0013** (`docs/adr/0013-red-workspaces-yeniden-adlandirma.md`). İş kozmetik; `/workspaces` canlı, kullanıcıya görünür bir URL; ve Faz 7'nin i18n çalışması maliyeti artırdı — bugün bir yeniden adlandırma `workspaces` çeviri namespace'ine, onun tip kaydına, sayfanın okuduğu `workspaces:sprints.columns.*` anahtarlarına, rota adına, controller'a, sayfa bileşenine ve iki feature testine (`MetricHonestyTest.php`, `QueryEfficiencyTest.php`) birden dokunuyor. **Yeniden açılma koşulu dar:** rota başka bir gerekçeyle zaten değişiyorsa, adlandırma o değişikliğe biner.

**(b) `is_completed` okuma yollarının `status`'a çevrilmesi → reddedildi, ADR-0014** (`docs/adr/0014-red-is-completed-okuma-yollarinin-degistirilmesi.md`). Bu maddenin önermesi zaman içinde geçersizleşmiş:
- `app/Models/Card.php:86-104` bilinçli bir sözleşme belgeliyor — `saving()` kancası `status` ⟺ `is_completed` ⟺ `completed_at`'i eşitliyor ve SQL seviyesindeki "bitti mi" okumalarının, ham SQL modeli atladığı için `is_completed` üzerinde KALMASI gerektiğini açıkça yazıyor; `status` yalnızca alan seviyesinin görünümü.
- Maddenin adını verdiği her çağrı noktası tam olarak bu docblock'un "dokunmayın" dediği bir sorgu kurucu (query builder) okuması.
- Kancayı atlayan tek toplu-UPDATE yolu, `app/Actions/Sprints/ChangeSprintStatusAction.php:33-39`, üç kolonu da elle yazıyor — değişmez orada bozulmuyor.
- Yani rewrite sıfır davranış değiştirecek ve modelin kendi yazılı talimatıyla çelişecekti.
- **Değerli kalıntı** — değişmez belgeliydi ama bütün olarak zorlanmıyordu — yeni bir regresyon testiyle kapatıldı: `tests/Feature/CardStatusInvariantTest.php` (7 test, 65 iddia, ilk koşumda hepsi yeşil): doğum varsayılanları, her durumun model `save()`'i üzerinden geçişi, eski bayrağın iki yönü, damganın bir kez yazılıp bir daha tazelenmemesi, `done`'dan zorlanmış bir çıkış, orijinal damgası korunan karışık bir sprint üzerinden sprint kaskadı, ve yeni yazma yolları eklendikçe çalışmaya devam eden bir tüm-tablo tarama sorgusu.

İki şey dürüstçe kayda geçiyor:
- **Çerçeveleme kısmen yanlıştı.** Zorlama tamamen yok değildi — `tests/Feature/CardStatusTransitionTest.php` doğum/eski-bayrak/durum-yazma/kaskadı zaten **HTTP uçları üzerinden** kapsıyordu, `SeederSafetyTest::test_no_seeded_card_has_a_status_is_completed_mismatch` de **seeder çıktısı üzerinde** iki yönlü bir uyuşmazlık sorgusu koşuyordu. Gerçekten yeni olan: HTTP yığınından bağımsız model katmanı kapsamı, zorlanmış-çıkış vakası, `ChangeSprintStatusAction`'ın doğrudan çağrısı ve tüm-tablo tarama. 7 vakadan 3'ünde bilinçli örtüşme var.
- **Maddenin hiç adlandırmadığı dördüncü bir okuma yeri var:** `app/Console/Commands/ExportEvalDatasetCommand.php:210`, eşleştirme değerlendirmesinin eval ground-truth kapısı.

Faz durumu tablosundaki Faz 8 satırı bu kararla **✅ tamamlandı**'ya çekildi.

### 20. Kapanış kapıları ve proje kapsamının tamamlanması

Bu oturumda kayıtlı son doğrulama: PHP 447 test geçti (443'ten, #36'nın `AdminSkillCreationTest.php`'i dahil), pint 218 dosya üzerinde temiz (217'den), phpstan level 5 sıfır hata, JS 113 test geçti, eslint 0 hata / 14 uyarı, typecheck temiz, build başarılı ve hiçbir test chunk'ı yayınlanmıyor (Bilinen engeller #21'in kapanışıyla tutarlı).

Projenin başta planlanan kapsamı artık tamamlandı: Faz -1'den Faz 10'a kadar her faz kapandı ve `docs/ROADMAP.md`'de kalan planlı iş yok. Geriye kalan açık maddeler bir faz değil, aşağıdaki Bilinen engeller tablosundaki bulgulardır.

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
| 19 | **`/workspaces` sayfasında biçimlendirme kusuru** — Authors Table'da bazı satırlar "h estimated" gösteriyor, sayı yok. Kaynağı `app/Http/Controllers/Api/WorkspaceController.php:121`: `'workload' => $workload.'h estimated'`; `$workload`, `SUM(cards.estimated_hours)` sonucudur ve kullanıcının kartları var ama hepsinin `estimated_hours`'ı NULL ise SQL `SUM` **NULL** döner (grup satırı var olduğu için `->get($id, 0)`'daki varsayılan 0 devreye girmiyor) — PHP'de `null.'h estimated'` → `'h estimated'`. `:126`'daki sıralama da aynı string'e `str_replace` uyguluyor, yani bu satırlar sıralamada `0` gibi davranıyor. Bu oturumda tespit edildi, düzeltilmedi. | Açık |
| 20 | **`vercel.json` yerelde `prettier --check` tarafından hatalı bildirilir, CI hatası DEĞİLDİR.** Commit'teki blob LF satır sonlarıyla; Windows'ta `core.autocrlf=true` olduğu için çalışma kopyası CRLF görünüyor. CI (Linux) LF görür ve geçer. Bu dosyayı "düzeltmek" gereksiz bir gerçek değişiklik üretir. **Ayrıca:** CI kapıları yalnızca `pint` + `eslint`ten ibaret değil — `npm run format:check` (prettier) ve `composer analyse` (phpstan level 5) de var; bir önceki oturumda CI tam olarak bu ikisinden kırmızıya düşmüştü çünkü ajanlar yalnızca pint/eslint koşturmuştu. | Bilgi notu — davranışsal düzeltme gerekmiyor |
| 21 | **Test bundle'ları prod'a gidiyor** — `resources/js/app.jsx:13`'teki `import.meta.glob('./Pages/**/*.jsx')` deseni `*.test.jsx` dosyalarını da eşliyor; `npm run build` bu yüzden `public/build/assets/` altına test chunk'ları basıyor (`AiInsights.test-*.js` ~60 kB, `@testing-library`'yi de sürüklüyor). Lazy chunk oldukları için çalışma zamanında yüklenmiyorlar ama indirilebilir statik varlık olarak yayınlanıyorlar — saf ölü ağırlık. Faz 7'den önce vardı, bu fazda üretilmedi. Düzeltme negatif glob olurdu (`'./Pages/**/!(*.test).jsx'`). | ✅ Kapandı — `resources/js/app.jsx` artık `import.meta.glob(['./Pages/**/*.jsx', '!./Pages/**/*.test.jsx'])` kullanıyor (Vite'ın negatif glob'u pozitif desenle aynı çağrıda listelenmesini istiyor). Doğrulandı: düzeltmeden önce `public/build/assets/` altında `AiInsights.test-*.js`, `Board.test-*.js`, `Index.test-*.js`, `Room.readReceipt.test-*.js`, `Room.test-*.js`, `Room.xss.test-*.js` yayınlanıyordu; düzeltmeden sonra hiçbiri yok, iç içe gerçek sayfalar hâlâ çözülüyor |
| 22 | **Windows'ta büyük/küçük harfe duyarsız modül çözümleme tuzağı** — aynı dizinde bir `Foo.js` + `Foo.jsx` çifti sessizce yanlış çözülüyor: Vite `.js`'i `.jsx`'ten önce deniyor, `import Foo from './Foo'` yardımcı modülü seçiyor ve bileşen `undefined` render ediyor. Sprints bölmesinde gerçekten yaşandı (`taskBoard.js` adlı bir yardımcı dosya `TaskBoard.jsx` ile çakıştı, 14 Sprints testinin tamamını "Element type is invalid" ile kırdı); yardımcı dosya `boardHelpers.js` olarak yeniden adlandırılarak çözüldü. | Kabul edilen ödünleşim — kural: böyle bir çift asla oluşturulmasın |
| 23 | **Bilgi notu — `@` import alias `vite.config.js`'te DEĞİL.** `@` alias'ı `laravel-vite-plugin`'in `config` kancasındaki `defaultAliases = { "@": "/resources/js" }`'den geliyor, `vite.config.js`'ten veya `jsconfig.json`'dan değil; `vitest.config.js` kendi ayrı kopyasını tutuyor. `vite.config.js`'te `resolve.alias` olmaması bu dalgada build'i kıran bir hata olarak işaretlenmişti — bu YANLIŞTI, `npm run build` başarıyla geçiyor, ampirik doğrulandı. | Bilgi notu — yeniden bulgu olarak işaretlenmesin |
| 24 | **`SprintController::joinTask()` yetkilendirme çağrısı içermiyor** (`app/Http/Controllers/SprintController.php:231-239`) — aynı controller'daki her kardeş eylemin aksine. Bu bir yetki AÇIĞI değil: eylem `$request->user()`'ı atıyor, yani bir çağıran yalnızca kendini katabilir. Gerçek risk yan etkide: `App\Actions\Tasks\JoinTaskAction::__invoke()` `grantStarterSkills()` çağırıyor, yani bir kullanıcı keyfi görevlere katılarak kendi profiline başlangıç yetenekleri kazandırabilir ve bu, eşleştirme motorunun rosterini besler. Veri bütünlüğü / oyunlaştırma sorunu olarak sınıflandırılmalı. `docs/API.md` yazılırken tespit edildi. | Açık |
| 25 | **`UserController::index()` ölü kod** — hiçbir rota ona bağlanmıyor, yalnızca `show()` route'lanıyor. `docs/API.md` yazılırken tespit edildi. | Açık |
| 26 | **`App\Http\Controllers\Api\BadgeController` tamamen route'suz ölü kod** — rozet oluşturma gerçekte `Admin\UserManagementController::storeBadge` üzerinden geçiyor. `docs/API.md` yazılırken tespit edildi. | Açık |
| 27 | **`password.confirm` middleware tam bağlı ama hiçbir rotaya takılı değil** — `ConfirmablePasswordController` var ve çalışıyor ama hiçbir rota onu kullanmıyor. `docs/API.md` yazılırken tespit edildi. | Açık |
| 28 | **Bilgi notu — `ChatController::show()` incelendi, açık DEĞİL.** Konuşma `Auth::id()` + rota-bağlı `$receiver`'dan türüyor (`app/Http/Controllers/ChatController.php:56-69`), yani kurcalanabilir bir ID yok; kullanıcı yalnızca kendi katıldığı konuşmalara ulaşabiliyor. "Herhangi bir kimliği doğrulanmış kullanıcı herhangi biriyle DM başlatabilir" bir takım aracı için olağan davranış. Faz 0.5'in chat IDOR düzeltmesi ID'YLE konuşma okumayı ilgilendiriyordu, farklı bir rota. `docs/API.md` yazılırken tekrar değerlendirildi. | Bilgi notu — yeniden bulgu olarak işaretlenmesin |
| 29 | **Bileşen bölme sırasında görülen, bilinçli olarak düzeltilmeyen küçük kod kalitesi kusurları** (saf-refactor disiplini gereği): `isAdmin` `resources/js/Pages/Sprints/Index.jsx:16`'da ölü (`role === 'admin' || role === 'observer'` olarak hesaplanıyor ama hiç okunmuyor); `resources/js/Pages/Sprints/Partials/SprintCardHeader.jsx` `realIsAdmin && !isSprintOver` ile `realIsAdmin && isSprintOver` dallarında bayt-bayt aynı edit/delete markup'ını render ediyor (tek koşula indirgenir ama bu DOM yapısını değiştirirdi, olduğu gibi kopyalandı); `resources/js/Pages/Sprints/Partials/TaskCard.jsx`'teki avatar `<img>`'ları dizi index'iyle key'leniyor ve `alt` yok; `resources/js/Layouts/SidebarHeaderLayout.jsx`'te `handleNotificationClick` içinde boş bir `catch (e) {}`, `JSON.parse` başarısızlıklarını (ve başka her şeyi) sessizce yutuyor. | Kabul edilen ödünleşim — saf-refactor kapsamı dışında bırakıldı |
| 30 | **Paylaşılan `flash` prop'u yok** — `HandleInertiaRequests::share()` oturum flash bag'ini hiç paylaşmıyor, ama birçok controller `->with('message'|'error'|'success', ...)` ile yönlendiriyor; bu değerler istemciye hiç ulaşmıyor. Tek istisna admin parola sıfırlama akışı (kendi session anahtarını okuyup açık `passwordReset` prop'u geçiyor). Faz 7 Dalga 2'de tip işi sırasında tespit edildi; `resources/js/types/inertia.ts` bilerek `flash` alanı taşımıyor. | ✅ Kapandı — `HandleInertiaRequests::share()` artık kodda gerçekten kullanılan üç anahtarı taşıyan bir `flash` prop'u paylaşıyor: `message`, `error`, `success` (`ObserverMiddleware`, `Api\BadgeController`, `DropboxController`, `Admin\UserManagementController` tarafından set ediliyor). Yeni `resources/js/Layouts/Partials/FlashMessages.jsx` bunları kapatılabilir toast olarak render ediyor, `SidebarHeaderLayout` içine bağlandı. Mesaj metni sunucudan geldiği için BİLEREK çevrilmiyor; yalnızca kapatma düğmesinin `aria-label`'ı çevrili (`layout:flash.dismiss`, iki dile de eklendi). `resources/js/types/inertia.ts` `flash` alanını kazandı, "bilerek flash prop'u yok" diyen eski yorum kaldırıldı. `Admin\UserManagementController::PASSWORD_RESET_FLASH` kasıtlı olarak bu mekanizmanın dışında, kendi ayrı session anahtarını koruyor. Test: `tests/Feature/FlashMessageTest.php` (4 test) |
| 31 | **`UserController::index()` ölü kod değil, bir tuzak** — routed controller'la aynı `AiInsights` sayfa bileşenini render ediyor ama materyal olarak farklı bir `dbTalent` şekliyle (`avatar` yok; yetenekler badge adlarından türüyor) ve `dbProjects`/`assignableCards`/`canAssign`'ı atlıyor. Sayfanın eksik prop'lar için varsayılanları olduğundan, rotayı yeniden bağlamak çökme yerine sessizce yanlış yetenek verisi render eder. Mevcut #25'i netleştiriyor (o giriş yalnızca "ölü kod" diyordu). Faz 7 Dalga 2'de tespit edildi. | Açık |
| 32 | **Satır içi stilli `<span>` parçalarının çevirisi üçüncü dile kırılgan** — `BottleneckAlertPanel.jsx` gibi yerlerde cümleler `<Trans>` yerine parça başına ayrı `t()` çağrılarına bölündü, İngilizce DOM'u bayt-bayt aynı tutmak için. TR+EN'de çalışıyor çünkü Türkçe metin sabit parça sırasına oturacak şekilde seçildi. Faz 7 Dalga 3'te bilinçli olarak seçildi. | Kabul edilen ödünleşim |
| 33 | **AI Insights etiketi arayüzde tutarsız** — sidebar `Ai Insights` diyor, sayfa başlığı `AI Insights` diyor. Bayt-bayt çeviri kuralı (Dalga 3) ikisini de olduğu gibi koruyor, sessizce birleştirmiyor. Düzeltmek bilinçli bir metin değişikliği ve kullanıcıya bırakıldı. | Açık |
| 34 | **PHP testleri frontend kaynak metnini okuyor — i18n metni altlarından çekebiliyor.** Faz 7 Dalga 3, fazda **hiçbir PHP dosyası değişmediği hâlde** `php artisan test` kapısını kırmızıya düşürdü: `tests/Feature/BroadcastTransportTest.php` `resources/js/Pages/Chat/Room.jsx` içinde `'TLS Secured'` / `'No TLS'` literal'lerini ve bunlar üzerine kurulu bir ternary regex'ini arıyordu; `tests/Feature/MetricHonestyTest.php` ise `resources/js/Pages/Workspaces/Index.jsx` içinde `'Complexity Balance'` arıyordu. Ne uygulama ne de çıkarma hatalıydı — iddiaların metni `resources/js/i18n/locales/` altına kadar takip etmesi gerekiyordu. İkisi de düzeltildi ve savundukları özellik artık daha geniş uygulanıyor: TLS rozeti testi *kaynakta* rozetin hâlâ ölçülen `transportIsTls` üzerinden iki **farklı** `chat:room.transport.*` anahtarına dallandığını, *pakette* ise `en`'in tam olarak `TLS Secured` / `No TLS` dediğini ve `tr`'de iki anahtarın da var, boş olmayan ve birbirinden farklı olduğunu kanıtlıyor (eski test Türkçeyi hiç kontrol edemiyordu); metrik dürüstlüğü testinde `AI Health` yasağı artık JSX'in yanı sıra `en`/`tr` `workspaces.json` paketlerini de kapsıyor — i18n taşımasının açtığı delik tam olarak buydu. Her iki teste `localeBundle(string $locale, string $namespace): array` yardımcısı eklendi. **Kaydedilmeye değer ders:** production kaynak metnini grep'leyen bir test, savunmak istediği davranışa değil metnin *nerede yaşadığına* bağlanır; UI metnini yerinden oynatan her değişiklik (yeni dil, CMS, daha ileri çıkarma) uygulamayı bozmadan böyle bir testi bozar. `grep -rn "resources/js" tests/` bugün yalnızca bu iki dosyayı döndürüyor, yani PHP tarafı tamamen hesaplı. Kalıp bilinçli korunuyor (bu testler başka hiçbir çalışma-zamanı iddiasının bu kadar ucuza kapsamadığı gerçek dürüstlük özelliklerini savunuyor), ama yeni bir kaynak-grep iddiası ekleyen herkes, metin kullanıcıya görünürse bileşene değil çeviri paketine karşı iddia kurmalı. | Kabul edilen ödünleşim |
| 35 | **`Room.test.jsx` render edilmiş İngilizce literal'lere iddia kuruyor** — `resources/js/Pages/Chat/Room.test.jsx` (yaklaşık 98-136 satırları) `screen.getByText` ile render edilmiş `'TLS Secured'` / `'No TLS'` literal'lerine iddia kuruyor. Bugün yalnızca `en` paketi hâlâ tam olarak bu dizeleri içerdiği ve testler varsayılan dilde render ettiği için geçiyor. PHP vakasından daha az kırılgan — *render edilmiş* çıktıya baktığı için iki dallı davranışı uçtan uca gerçekten kanıtlıyor — ama İngilizce metnin meşru bir şekilde yeniden yazılması onu kırmızıya döndürür. İstenirse sertleştirmesi: literal yerine `en/chat.json`'dan okunan değerlere (veya `data-testid` + farklılık kontrolüne) karşı iddia kurmak. Düzeltilmedi. | Açık |
| 36 | **Admin panelinden yetenek ekleme çalışmıyor** (kullanıcıya görünür) — `Admin\UserManagementController::storeSkill()` yalnızca `name`'i doğrulayıp ekliyordu, ama `skills.category` `enum('hard','soft')`, NOT NULL ve varsayılansız (`database/migrations/2026_03_07_000000_create_skills_table.php:17`); formun kendisi de (`resources/js/Pages/Admin/Partials/ManageSkillsCard.jsx`) yalnızca isim topluyordu — kategori girdisi hiç yoktu. Insert veritabanı katmanında reddediliyordu, özellik uçtan uca çalışmıyordu. Bir flash-message testi yazılırken bu uç hedeflenince fark edildi. | ✅ Kapandı — `Admin\UserManagementController::storeSkill()` (`app/Http/Controllers/Admin/UserManagementController.php:135-158`) artık `'category' => 'required\|in:hard,soft'` doğruluyor ve `Skill::create()`'e geçiriyor, aynı controller'daki `storeBadge()`'in (`:114-133`) zaten yaptığı gibi. `resources/js/Pages/Admin/Partials/ManageSkillsCard.jsx` bir kategori `<select>`'i kazandı (`:38-50`) — form, `ManageBadgesCard.jsx`'in kullandığı `grid grid-cols-1 md:grid-cols-N gap-4 items-end` düzenine yeniden yapılandırıldı (sütun sayısı formun kendi alan sayısına göre 3'te kaldı, `ManageBadgesCard.jsx` 4 sütunlu) — ve `resources/js/Pages/Admin/UserManagement.jsx`'teki skill `useForm` başlangıç verisine `category: 'hard'` eklendi (`:74`). `admin` namespace'ine her iki locale'de (`en`/`tr`) üç anahtar eklendi: `categoryLabel`, `categoryHard`, `categorySoft`. Sunucu tarafında bilinçli olarak varsayılan ATANMADI: `category` yeteneğin TÜRÜdür ve `domain`'den (`app/Models/Skill.php`) bağımsız bir eksen, dolayısıyla tahmin etmek veri üretmek değil veri uydurmak olurdu; `hard`/`soft` çifti için `app/`, `database/` veya `config/` içinde paylaşılan bir sabit yok (yalnızca migration, model docblock'u, `SkillSeeder` ve test fixture'larında yaşıyor), bu yüzden controller değerleri rozet emsaliyle birebir aynı şekilde sabit kodluyor. `tests/Feature/AdminSkillCreationTest.php` (4 test) kapsıyor: bir `hard` yetenek kategorisini kaydediyor, bir `soft` yetenek sessizce bir varsayılanla değiştirilmiyor, eksik veya enum dışı bir kategori 500 yerine doğrulama hatasıyla reddediliyor. **Doğrulama notu, bir varsayımı düzeltiyor:** düzeltme orijinal `storeSkill()` gövdesi geri yüklenip yeni testler yeniden çalıştırılarak kanıtlandı — dördü de `SQLSTATE[23000] ... NOT NULL constraint failed: skills.category` ile başarısız oldu; sqlite MySQL *enum*'unu zorlamıyor ama varsayılansız bir kolonda `NOT NULL`'ı zorluyor, yani hata test bağlantısında da üretiliyordu. **Ayrıca kaydedildi:** düzenleme yolu kontrol edildi, eşdeğer bir boşluk yok — `SkillEditorModal.jsx` (`resources/js/Pages/Admin/Partials/SkillEditorModal.jsx`) hiçbir skill kaydını düzenlemiyor, `user_skill` pivot'u üzerinde tek yazılabilir değeri `proficiency_level` olan kişi başına yeterlilik editörü, `syncSkills()` (`UserManagementController.php:406`) üzerinden kaydediyor; kategorisiz bir skill yaratamaz veya düşüremez. |
| 37 | **`done` durumunun terminal olduğu kural model katmanında uygulanmıyor** — `Card::ALLOWED_TRANSITIONS` `done`'ı terminal ilan ediyor, ama bu tabloyu zorlayan tek yer `app/Actions/Tasks/ChangeTaskStatusAction.php:45`. Doğrudan bir `$card->update(['status' => 'todo'])` done bir kartta başarıyla çalışıyor; değişmez hayatta kalıyor (bayrak ve damga tutarlı biçimde geri alınıyor) ama `completed_at` — lead-time ölçümünün dayandığı gerçek tamamlanma anı — geri dönüşsüz kayboluyor. Bugünkü davranış artık `tests/Feature/CardStatusInvariantTest.php` ile sabitlendi ve ADR-0014'te kayıtlı; bir hata olarak ele alınmadı, hiçbir şey değiştirilmedi. | Açık |
| 38 | **Admin formları doğrulama hatalarını hiç göstermiyor.** `resources/js/Pages/Admin/` altındaki hiçbir sayfa `errors` prop'unu okumuyor — `grep -rn "errors" resources/js/Pages/Admin/` sıfır sonuç döndürüyor, hiçbir admin partial'ı `InputError` bileşenini import etmiyor (yalnızca `Auth/ConfirmPassword.jsx` ve üç `Profile/Partials/` formu kullanıyor). Başarısız bir admin gönderiminde gözlemlenebilir tek etki `onSuccess`'in tetiklenmemesi — yani ne başarı mesajı çıkıyor ne form girdisi temizleniyor; kullanıcıya hiçbir şey söylenmiyor. #36'nın düzeltmesinden önce vardı ve düzeltmeyle değişmedi. Bugün erişilebilir vaka `storeSkill()`'in `unique:skills,name` kuralı — yinelenen bir skill adı göndermek sessizce başarısız oluyor; yeni `category` kuralı arayüzden erişilebilir değil, çünkü seçici yalnızca iki geçerli değeri üretebiliyor. Bu, #30'da kapatılan flash mesajlarından **farklı bir mekanizma**: flash, controller'ın yazdığı `->with('message'\|'error')` string'lerini taşıyor, doğrulama hataları ise Inertia'nın paylaşılan `errors` prop'una geliyor — admin sayfaları onu hiç okumuyor. | Açık |
| 39 | **Growth index hâlâ `cards.updated_at` üzerinden hesaplanıyor** — `app/Http/Controllers/Api/AiInsightsController.php:94` `cards.updated_at`'i seçiyor, `:111` `Carbon::parse($row->updated_at)->gte($thirtyDaysAgo)` ile son 30 günü, `:116` `->between($sixtyDaysAgo, $thirtyDaysAgo)` ile önceki 30 günü filtreliyor. `updated_at` HER düzenlemede üzerine yazılıyor, yani yalnızca başlığı bugün düzeltilen eski bir kart bugün tamamlanmış gibi sayılıyor. `cards.completed_at` — `done`'a İLK girişte tek seferlik damgalanan gerçek tamamlanma anı (`app/Models/Card.php:123-124`) — zaten şemada var ve tam olarak bu hesabın okuması gereken kolon. **Bu tabloda ayrı bir satırı hak ediyor çünkü:** kusur `docs/ROADMAP.md` Faz 8 madde 5'in düzyazısında tarif edilmişti, ama o madde `✅ UYGULANDI` işaretli — çünkü teslim edilen `completed_at` kolonuydu, hesabın ona taşınması değil; bunlar iki ayrı iş ve yalnızca birincisi yapıldı. Hiçbir kapanış kriteri ikinciyi kapsamadı, Bilinen engeller de hiç taşımadı — Faz 8 kapanıp ROADMAP "kalan planlı iş yok" dediğinde bu canlı kusur sahipsiz kaldı. Ders: bir kusur yalnızca bir fazın düzyazısında izleniyorsa, faz kapanınca kusur da kayboluyor; bulgu tablosu kalıcı yer, faz bölümü değil. **Ayrıca:** ROADMAP'in bu kusur için verdiği satır numaraları (`AiInsightsController.php:80,97,102`) artık dosyayla eşleşmiyor — gerçek satırlar `:94`, `:111`, `:116` — aynı sorunun bir başka belirtisi. **Düzeltme:** hesabı `cards.completed_at`'e yönlendir, hiç tamamlanmamış kartları (`completed_at IS NULL`) dışla; bu mevcut veri için raporlanan sayıları değiştirir — geçmiş satırlar geriye dönük doldurulmuş `completed_at` taşıyor, yani geçiş sırasında iki ölçüm uyuşmayacak, bu bir regresyon değildir. | Açık |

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
