# PROGRESS — Neural Link (Inertia)

> Bu dosya her oturumun başında okunur (bkz. `CLAUDE.md`). Amacı: nerede kalındığını, hangi kararların verildiğini ve hangi engellerin açık olduğunu tek bakışta göstermek.
>
> Son güncelleme: 2026-08-25

---

## Proje

Neural Link, Laravel 12 + React/Inertia.js + FastAPI (AI mikroservisi) + Laravel Reverb (WebSocket) ile yazılmış AI destekli bir proje/yetenek yönetim platformudur. Özellikler: sprint & görev panosu, görev-yetenek eşleştirme, Sprint Vault (dosya kasası), gerçek zamanlı chat, skill decay motoru, growth index hesaplama.

Devam eden çalışma: hobi/portfolyo seviyesindeki kod tabanını production-grade mühendislik standartlarına taşımak. Kapsam ve faz tanımları `inertia-muhendislik-prompt.md`'de, denetim bulguları `docs/AUDIT.md`'de.

---

## Faz durumu

| Faz | Kapsam | Durum |
|---|---|---|
| **-1** | Docker Compose (PHP 8.4, MySQL, Redis, Reverb, ai-engine, Vite), `.env.example` tamamlama, bozuk `config/database.php` düzeltmesi | 🔄 devam |
| **0** | Denetim raporu (`docs/AUDIT.md`) + bu dosya | 🔄 devam |
| **0.5** | Güvenlik hotfix'leri: chat IDOR, vault private disk, sprint/görev yetkileri, `cards.user_id`, rate limit, "Encrypted" dürüstleştirmesi | ⬜ bekliyor |
| **1** | Kalite altyapısı: Pint + Larastan, ESLint + Prettier, ruff + mypy, Pest, Vitest + RTL, Playwright smoke, GitHub Actions CI | ⬜ bekliyor |
| **1.5** | Sürüm yükseltmeleri: Laravel 13, Inertia 3, React 19, Tailwind 4, Vite 8, Python bağımlılık pinleri | ⬜ bekliyor |
| **2** | Mimari refactor: `app/Actions` + `app/Services`, Policy'ler, Scheduler + Job'lar, index'ler, N+1 çözümü, timezone, `withTimestamps()` düzeltmesi, `skill_user` temizliği | ⬜ bekliyor |
| **3A** | Servis iskeleti ve veri sözleşmesi (M) | ⬜ bekliyor |
| **3B** | Değerlendirme altyapısı (M) | ⬜ bekliyor |
| **3C** | Dürüst skorlama çekirdeği (L) | ⬜ bekliyor |
| **3D** | Veri katmanı ve ölçekleme (S) | ⬜ bekliyor |
| **4** | Realtime & chat: read-receipt çift tetikleme, kanal sıkılaştırma | ⬜ bekliyor |
| **5** | Vault: kota, audit log, yetim dosya temizliği, `file_type` düzeltmesi | ⬜ bekliyor |
| **7** | Dokümantasyon: README, `docs/ARCHITECTURE.md`, ADR'ler, TS migrasyonunun tamamlanması, bileşen bölme | ⬜ bekliyor |

> Faz 6 (Docker + gözlemlenebilirlik) bölündü: Docker kısmı ortam engeli olduğu için Faz -1'e çekildi, loglama/health-check kısmı Faz 7 ile birleşti.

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
- **Zorunlu:** `docs/AUDIT.md` E-8'deki veri sızıntısı burada dışlanmalı. `joinTask` skill'leri otomatik eklediği için etiketler kirli; atama tarihinden sonra kazanılan skill'ler snapshot'tan çıkarılmalı. **Dikkat:** bunun için gereken `user_skill.created_at` damgası şu anda hiçbir yazma yolunda doldurulmuyor (bkz. E-8 tablosu) — Faz 2'deki `withTimestamps()` düzeltmesi bu fazın ön koşuludur ve geçmiş kayıtlar için damga geriye dönük üretilemez.
- **Kabul kriteri:** `run_eval.py` üç baseline için metrik tablosu üretir.

### Faz 3C — Dürüst Skorlama Çekirdeği (L)

- Substring eşleşmesi kalkar → alias tablosu + **tam token eşleşmesi** ("java" artık "javascript" ile eşleşmez).
- Skor **konveks kombinasyona** döner:
  `w1·coverage + w2·proficiency_fit + w3·freshness + w4·text_sim`, `Σw = 1`, her bileşen `[0,1]` aralığında.
- `×1.5`, `+25` ve `min(100, ...)` kırpması **tamamen silinir** — skorun doyuma ulaşmasının kaynağı bunlardı.
- TF-IDF `w4 ≈ 0.1` ile tie-breaker seviyesine iner.
- Gerçek açıklanabilirlik: yanıta `explanation` alanı eklenir (hangi bileşen ne kadar katkı verdi).

### Faz 3D — Veri Katmanı ve Ölçekleme (S)

- CSV ve "Kaggle veri seti" iması silinir. Taksonominin tek kaynağı: `skills` tablosu + repo içinde `skill_aliases.yaml`.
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

Laravel 13 `^8.3`, Pest 5 ve PHPUnit 13 `^8.4`, mevcut `vendor/` `>=8.4` istiyor — 8.4 hepsini karşılar. PHP 8.5.9 mevcut ancak ekosistem gecikmesi riskini şimdi almanın karşılığı yok; Faz 7'de ayrı bir adım olarak değerlendirilir.

### 4. Sürüm yükseltmeleri Faz 1'den sonra

Laravel 13, Inertia 3, React 19 ve Tailwind 4 dört ayrı major sürüm sıçraması. Frontend testi şu an **sıfır**, backend testi yalnızca Breeze auth. Bu yüzden yükseltmeler test altyapısı ve CI kurulduktan sonra, her biri ayrı commit ve yeşil CI ile yapılır. Playwright smoke testleri yükseltmelerden **önce** yazılır.

### 5. Faz sırası değiştirildi

Prompt güvenlik sertleştirmesini Faz 4-5'e koyuyordu. `docs/AUDIT.md`'deki A-1, A-2, A-3, C-1 ve D-1 canlı ve sömürülebilir olduğu için bunlar Faz 0.5'e alındı ve tooling çalışmasının önüne geçirildi.

### 6. ML'e şimdi geçilmiyor

Eşleştirme motoru Faz 3C'de **kural tabanlı ama dürüst** bir skorlamaya taşınır; makine öğrenmesi modeli eğitilmez.

**Gerekçe:** Ground truth üretebilecek tek kaynak `card_user` + `cards.is_completed` ve bu, hobi ölçeğindeki bir projede muhtemelen onlarca satırdır (kesin hacim ölçülemedi — bkz. `docs/AUDIT.md` bölüm 8). Üstelik etiketler **kirli**: E-8'deki sızıntı yüzünden kullanıcının skill profili kısmen hangi görevi aldığının sonucu. Bu hacim ve bu gürültüyle bir model ya ezberler ya da gürültüyü öğrenir; her iki durumda da kural tabanlı bir temel çizgiden daha kötü ve çok daha az açıklanabilir olur.

**ML'in gireceği doğru biçim:** Temiz şekilde ≥ birkaç yüz atama biriktiğinde, 3C'nin dört bileşeni (`coverage`, `proficiency_fit`, `freshness`, `text_sim`) doğrudan **feature** olur ve `w1..w4` ağırlıkları elle seçilmek yerine lojistik regresyon veya learning-to-rank ile öğrenilir. Yani 3C, ML'in alternatifi değil ön hazırlığıdır.

Faz 7'de ADR olarak yazılacak: **"Neden ML değil (henüz)"**.

---

## Bilinen engeller

| # | Engel | Durum |
|---|---|---|
| 1 | **PHP sürüm uyuşmazlığı** — yerel 8.2.12, `vendor/` ≥ 8.4 istiyor (Symfony 8.x). `php artisan` hiç çalışmıyor. | Faz -1'de Docker ile çözülüyor |
| 2 | **`inertia` veritabanı mevcut değil** — `.env` ona işaret ediyor ama MySQL'de yok. `database.sqlite` eski şema, `database.sqlite.bak` bozuk ve kurtarılamaz. | Faz -1'de MySQL konteyneri oluşturuyor; migration elle çalıştırılacak |
| 3 | **`local` diskin `serve => true` ayarı** — `config/filesystems.php`'de tanımlı. Faz 0.5'te indirme endpoint'i yazılırken bu yolun yanlışlıkla yetkisiz erişim açmadığı doğrulanmalı. | Açık |
| 4 | **Başka ortamdaki vault dosyaları** — proje bir sunucuda veya başka makinede canlıysa oradaki `storage/app/public/dropbox/` bu ölçümde görünmez. C-1 düzeltmesi deploy edilmeden önce o ortamda dosya sayımı yapılmalı. | Açık |
| 5 | **`composer.json` php kısıtı yalan** — `^8.2` yazıyor, lock `>=8.4` istiyor. Elle değiştirmek lock content-hash'ini bozar. | Faz 1.5'te `composer update` ile birlikte düzeltilecek |
| 6 | **Sürüm uyumlulukları test edilmedi** — React 19 ile `@headlessui/react` ve `recharts` peer aralıkları uygun görünüyor ama çalışma zamanında doğrulanmadı. | Faz 1.5'te doğrulanacak |
| 7 | **`user_skill.created_at` daima NULL** — şemada `timestamps()` var ama `User::skills()` ilişkisi `withTimestamps()` içermiyor ve raw update yolları timestamp'a dokunmuyor (E-8). Faz 3B'nin sızıntı dışlama mekanizması buna bağlı. | Faz 2'de düzeltilecek; **geçmiş kayıtlar için damga geriye dönük üretilemez** |
| 8 | **Ground truth hacmi bilinmiyor** — `card_user` + `is_completed`'den kaç tamamlanmış atama çıkacağı ölçülemedi. Bu sayı Faz 3B'nin anlamlılığını ve Karar 6'daki ML eşiğini belirler. | Faz -1 sonrası ölçülecek |

---

## Açık sorular

Faz 3'e geçmeden durulacağı için bunlar **kayıt amaçlıdır, acil değildir**. Faz 3C'nin skorlama tasarımı başlamadan önce cevaplanmaları gerekir; birkaçı ürün kararı, birkaçı ölçüm sorusu.

| # | Soru | Neden önemli |
|---|---|---|
| 1 | Skor UI'da **yüzde** olarak mı gösterilsin, yoksa **"uyum endeksi + neden kırılımı"** olarak mı? | Yüzde, olmayan bir kesinlik iması taşıyor. 3C'nin `explanation` alanı ikinci seçeneği mümkün kılıyor. |
| 2 | **Overqualified** cezalandırılsın mı? (level 9 kullanıcı → complexity 2 görev) | `proficiency_fit` bileşeninin monoton mu yoksa tepe noktalı mı olacağını belirler. |
| 3 | **Badge'ler** skill ile aynı ağırlıkta mı sayılsın, decay'e dahil mi? | Şu an badge'lerin skorda rolü belirsiz; ayrı bir bileşen mi yoksa `proficiency_fit` içinde mi olacağı açık değil. |
| 4 | **İş yükü dengesi** (`availability`) bir skor bileşeni olsun mu? | Olursa bu, eşleştirme motorunu bir **atama politikası motoruna** dönüştürür — kapsam genişlemesi, bilinçli karar gerekiyor. |
| 5 | `user_skill` mi `skill_user` mi canlı? | Kod tarafında `skill_user` ölü (E-9, grep ile teyit), ancak canlı DB'de satır olup olmadığı ölçülemedi. Düşürmeden önce sayım şart. |
| 6 | Öneri ekranı AI'ya **serbest metin** mi yoksa `card_id` mi göndersin? | 3A'nın istek sözleşmesini doğrudan etkiler; `card_id` yapılandırılmış `required_skills` alanını mümkün kılar, serbest metin kılmaz. |

---

## Çalışma kuralları (bu proje için)

- **Commit'leri kullanıcı atar.** Ajan veya main thread `git add` / `git commit` çalıştırmaz; her faz sonunda komutlar hazır olarak kullanıcıya verilir.
- Commit mesajları Conventional Commits formatında (`feat:`, `fix:`, `refactor:`, `test:`, `chore:`).
- Kod içi yorumlar ve teknik dokümanlar İngilizce; bu ilerleme/denetim belgeleri ve kullanıcıya görünen UI metinleri mevcut dil yapısını korur.
- Her faz sonunda: değişen dosyaların özeti + çalıştırılan testlerin sonucu + kalan riskler.
- Geriye dönük uyumsuz bir değişiklik gerekiyorsa önce sorulur veya açıkça işaretlenir.
