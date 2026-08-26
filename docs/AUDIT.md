# Denetim Raporu — Neural Link (Inertia)

> Faz 0 çıktısı. Tarih: 2026-08-25. Kapsam: `app/`, `routes/`, `database/`, `resources/js/`, `ai-engine/`, kök konfigürasyon dosyaları.
> Bu belgedeki her iddia `dosya:satır` referansıyla desteklenmiştir. Ölçülemeyen şeyler bölüm 8'de "ölçülemedi" olarak işaretlenmiştir.

---

## 1. Özet

### Gerçek teknoloji yığını

| Katman | Belgelenen | **Gerçek** |
|---|---|---|
| Backend | Laravel 11 | **Laravel 12** (`composer.json:11` → `^12.0`) |
| PHP | 8.2 | `composer.json` `^8.2` diyor, **`vendor/` ≥ 8.4 istiyor** (Symfony 8.x) |
| Frontend | React | **React 18.2** (`package.json`), JSX — TypeScript yok |
| CSS | Tailwind | **Tailwind 3.2** + PostCSS (`@tailwindcss/vite ^4` kurulu ama kullanılmıyor) |
| Realtime | Laravel Reverb | Reverb ^1.10, `laravel-echo` ^2.3 |
| AI servisi | FastAPI mikroservisi | **Tek dosya**, 143 satır (`ai-engine/main.py`), ML modeli yok |
| Test | — | Yalnızca Breeze iskeleti (Auth + Profile). İş mantığında **sıfır** test |
| CI | — | **Yok** (`.github/` klasörü mevcut değil) |

### Bulgu dağılımı

| Severity | Adet |
|---|---|
| CRITICAL | 5 |
| HIGH | 13 |
| MEDIUM | 32 |
| LOW | 9 |
| **Toplam** | **59** |

> Not: LOW sayısı Faz 5'te 10 → 9'a düştü — C-5 doğrulama sırasında hatalı çıktığı için geri çekildi (bkz. ilgili madde).

Bunlara ek olarak, bölüm 2'deki **ortam engeli** tek başına bloke edicidir: uygulama şu anda bu makinede hiç çalışmamaktadır.

---

## 2. Ortam engeli (bloke edici)

Bu bir kod bulgusu değil, ortam bulgusudur — ancak diğer tüm fazları bloke ettiği için ilk sıraya alınmıştır.

### 2.1 — PHP sürüm uyuşmazlığı

```
$ php artisan --version
PHP Fatal error: Composer detected issues in your platform:
Your Composer dependencies require a PHP version ">= 8.4.0". You are running 8.2.12.
```

`composer.json:10` `"php": "^8.2"` beyan ediyor, ancak `composer.lock` içindeki Symfony 8.x bileşenleri (`symfony/string`, `symfony/translation`, `symfony/clock`, `symfony/yaml`, `symfony/event-dispatcher`, `symfony/css-selector` — tümü `">=8.4"`) PHP 8.4 gerektiriyor. Platform kısıtı tanımlanmadan `composer update` çalıştırılmış ve lock, yerel PHP'nin çalıştıramayacağı sürümlere sabitlenmiş.

**Etki:** `php artisan` hiç çalışmıyor → migration yok, tinker yok, test yok, queue yok. Hiçbir değişiklik yerel olarak doğrulanamaz.

**Düzeltme:** Faz -1 — konteyner PHP 8.4. `composer.json`'ın `php` kısıtı Faz 1.5'te (`composer update` ile birlikte) `^8.4`'e çekilecek; şimdi elle değiştirmek lock content-hash'ini bozar.

### 2.2 — Veritabanı mevcut değil

`.env` → `DB_CONNECTION=mysql`, `DB_DATABASE=inertia`. MySQL sunucusunda **`inertia` diye bir veritabanı yok** (`SHOW DATABASES` listesinde yalnızca ilgisiz projeler var). `database/database.sqlite` mevcut ama **eski/farklı bir şemaya ait** (boards/cards/lists/workspaces — `sprints` ve `sprint_files` tabloları yok). `database/database.sqlite.bak` **bozuk** ("database disk image is malformed").

**Etki:** Şema hiçbir yerde canlı değil. `sprint_files`, `messages`, `user_skill` gibi tablolarda ölçüm yapılamadı.

**Düzeltme:** Faz -1 — MySQL konteyneri `inertia` veritabanını oluşturur; migration elle çalıştırılır. `database.sqlite.bak` kurtarılamaz; ileride "eski veriyi geri alırız" varsayımı yapılmamalıdır.

### 2.3 — Çalışma ağacında bozuk konfigürasyon

`config/database.php` — commit edilmemiş bir değişiklik `redis` dizisinde `'default'` anahtarını **iki kez** tanımlamış (PHP'de sonraki kazanır, ilki ölü kod) ve `'options'` bloğunu (`cluster`, `prefix`, `persistent`) **tamamen silmiş** → Redis key prefix'i kaybolur, aynı Redis örneğini paylaşan projeler çakışır.

**Düzeltme:** Faz -1'de düzeltildi.

---

## 3. Bulgular

### A — Yetkilendirme & IDOR

Projede **hiç Policy sınıfı yok** (`app/Policies/` dizini mevcut değil). Tüm yetkilendirme `AppServiceProvider.php:18-52`'deki Gate closure'ları ve `ObserverMiddleware` üzerinden yürüyor.

---

**A-1 — Chat mesaj gönderme ve okundu işaretlemede üyelik kontrolü yok** · `CRITICAL`

`app/Http/Controllers/ChatController.php:107-152` (`store`) ve `:92-104` (`markAsRead`)

Route model binding ile gelen `{conversation}` üzerinde, isteği yapan kullanıcının konuşmanın taraflarından biri olup olmadığı **hiç kontrol edilmiyor** (`routes/web.php:78-79`). `ObserverMiddleware.php:24` ayrıca `chat.store`'u açıkça muaf tutuyor.

**Etki:** Kimliği doğrulanmış herhangi bir kullanıcı, ID tahmin ederek başkalarının özel konuşmasına mesaj enjekte edebilir ve okundu durumunu manipüle edebilir. Dinleyemezler (kanal auth doğru), ama yazabilirler.

**Düzeltme:** Üyelik kontrolü + `MessagePolicy`. → **Faz 0.5**

---

**A-2 — Sprint durumu yetkisiz değiştirilebiliyor** · `CRITICAL`

`app/Http/Controllers/SprintController.php:75-88` (`updateStatus`)

Ne Gate çağrısı ne de girdi doğrulaması var. `PUT /sprints/{sprint}/status` (`routes/web.php:43`) ile herhangi bir oturumlu kullanıcı herhangi bir sprint'i `completed` yapabilir; bu da `:81`'de tüm görevleri otomatik tamamlar ve dolaylı olarak rozet/XP motorunu tetikler.

**Düzeltme:** `SprintPolicy` + FormRequest (enum doğrulaması). → **Faz 0.5**

---

**A-3 — Başkasının görevi tamamlanabiliyor (oyunlaştırma manipülasyonu)** · `CRITICAL`

`app/Http/Controllers/SprintController.php:209-278` (`toggleTaskCompletion`)

`complete-task` gate'i `AppServiceProvider.php:50`'de **tanımlı ama hiçbir yerden çağrılmıyor**. Kullanıcı, atanmadığı bir kartı tamamlayıp başkalarına rozet, XP ve skill süre uzatımı dağıtabilir.

**Düzeltme:** `Gate::authorize('complete-task')` + `TaskPolicy`. → **Faz 0.5**

---

**A-4 — Ölü yetki mantığı: var olmayan kolona bakan gate'ler** · `HIGH`

`app/Providers/AppServiceProvider.php:40-47` (`edit-task`, `delete-task`)

Gate'ler `$card->user_id` alanını kontrol ediyor, ancak **`cards` tablosunda `user_id` kolonu yok** — ne `2026_02_16_175528_create_cards_table.php`'de ne de sonraki hiçbir migration'da eklenmiş. `$card->user_id` daima `null` döner.

**Etki:** Sahiplik dalı hiçbir zaman `true` dönmez; admin olmayan hiç kimse (kartı oluşturan dahil) düzenleme/silme yapamaz. Yetki modeli sessizce bozuk. Gate yorumları (`:39`, `:44`) niyeti açıkça yazıyor: *"Sadece Admin VEYA Görevi Oluşturan Kişi"*.

**Ürün tutarsızlığı:** `resources/js/Pages/Sprints/Index.jsx:455` "Add mission" alanını **herkese** gösteriyor, ama `:426` edit/delete butonlarını **yalnızca admin**'e. Yani admin olmayanlar kart oluşturup kendi kartlarına dokunamıyor.

**Düzeltme:** Nullable `cards.user_id` creator kolonu + `storeTask`'ta `Auth::id()`. Karar gerekçesi için bkz. `docs/PROGRESS.md`. → **Faz 0.5**

---

**A-5 — `storeTask`'ta `create-task` gate'i çağrılmıyor** · `HIGH`

`app/Http/Controllers/SprintController.php:90-127`

`create-task` gate'i `AppServiceProvider.php:35`'te tanımlı ama çağrılmıyor. Observer rolünü yalnızca global `ObserverMiddleware` (`bootstrap/app.php:18`, tüm non-GET isteklerini engelliyor) durduruyor — yani yetki modeli negatif listeye dayanıyor.

**Düzeltme:** → **Faz 0.5**

---

**A-6 — `joinTask` gate'siz: herkes kendini herhangi bir karta ekleyebiliyor** · `HIGH`

`app/Http/Controllers/SprintController.php:169-206`

`syncWithoutDetaching` ile herhangi bir kullanıcı kendini herhangi bir göreve atayabiliyor ve üstüne sprint skill'lerini otomatik kazanıyor (`:193`).

**Etki:** Bu, yetkilendirmeyi `card_user` pivot'una bağlamayı da imkânsız kılar — herkes "join" ederek kendine yetki satın alabilirdi. Bu yüzden creator kolonu seçildi (bkz. A-4).

**Düzeltme:** → **Faz 0.5**

---

**A-7 — Broadcast kanal auth'unda null dereference** · `MEDIUM`

`routes/channels.php:10-11`

`Conversation::find($conversationId)` null dönerse `->user_one_id` erişimi 500 üretir. Null kontrolü yok. Kanal üyelik mantığının kendisi doğru (`:9-12`).

**Düzeltme:** → **Faz 0.5**

---

**A-8 — `ObserverMiddleware` JSON isteklerinde `back()` dönüyor** · `MEDIUM`

`app/Http/Middleware/ObserverMiddleware.php:28`

API/XHR çağrılarında yönlendirme dönmesi sessiz başarısızlık üretir. Ayrıca middleware'in adı yanıltıcı — zamanla ilgisi yok, salt rol tabanlı bir yetki katmanı.

**Düzeltme:** → **Faz 2**

---

### B — Girdi doğrulama

Projede **yalnızca 2 FormRequest** var: `Auth/LoginRequest.php` ve `ProfileUpdateRequest.php`. Diğer her şey inline `$request->validate()` veya hiç doğrulama yok.

---

**B-1 — Mass assignment: `update($request->all())`** · `HIGH`

`app/Http/Controllers/SprintController.php:60`

`:58-60`'ta validate çağrısı var, ancak ardından `$sprint->update($request->all())` çalışıyor — doğrulanmamış alanlar dahil `fillable` her alan dışarıdan ezilebilir (`status` dahil).

**Düzeltme:** FormRequest `validated()` + açık alan listesi. → **Faz 0.5**

---

**B-2 — Chat mesajında uzunluk limiti yok** · `HIGH`

`app/Http/Controllers/ChatController.php:109`

Doğrulama yalnızca `'body' => 'required|string'` — `max:` yok. `text` kolonuna megabaytlarca veri yazılabilir.

**Düzeltme:** → **Faz 0.5**

---

**B-3 — Chat uçlarında rate limiting yok** · `HIGH`

`routes/web.php:76-79`

Hiçbir `throttle` middleware'i yok. Spam ve DB şişirme mümkün.

**Düzeltme:** → **Faz 0.5**

---

**B-4 — `updateStatus` girdi doğrulaması yok** · `HIGH`

`app/Http/Controllers/SprintController.php:75-77`

`$request->status` doğrudan modele yazılıyor. Enum dışı değer MySQL strict moda bağlı olarak hata veya boş değer üretir. (A-2 ile aynı metot, farklı boyut.)

**Düzeltme:** → **Faz 0.5**

---

**B-5 — `store`'da `required_skill` doğrulanmıyor** · `MEDIUM`

`app/Http/Controllers/SprintController.php:39-47`

`required_skill` doğrulanmadan kaydediliyor (`:47`); `name` için `max:` uzunluk sınırı yok.

**Düzeltme:** → **Faz 2**

---

**B-6 — Hata detayı istemciye sızdırılıyor** · `HIGH`

`app/Http/Controllers/Api/AiInsightsController.php:202`

Bağlantı hatasında `'details' => $e->getMessage()` yanıta ekleniyor — iç ağ topolojisi, dosya yolları ve port bilgisi sızabilir.

**Düzeltme:** Log'a yaz, istemciye genel mesaj dön. → **Faz 0.5**

---

### C — Dosya güvenliği (Sprint Vault)

---

**C-1 — Vault dosyaları public diskte, kimlik doğrulaması olmadan indirilebiliyor** · `CRITICAL`

`app/Http/Controllers/DropboxController.php:54` · `resources/js/Pages/Dropbox/Index.jsx:172` · `config/filesystems.php:41-48`

Dosyalar `store('dropbox/'.$sprint->id, 'public')` ile `storage/app/public/` altına yazılıyor ve `storage:link` sayesinde web'e açık. Frontend düz link veriyor: `href={'/storage/' + file.file_path}`. **Signed URL yok, erişim controller'ı yok.**

**Etki:** URL'yi bilen veya tahmin eden **oturumsuz herhangi biri** dosyayı indirebilir. `index()`'teki "yalnızca görev aldığın sprintler" filtresi (`DropboxController.php:19-24`) sadece **listelemeyi** kısıtlıyor, dosyanın kendisini değil. "Expired vault kilidi" de indirmede geçersiz.

**Ölçüm:** `storage/app/public/dropbox/` klasörü şu an **hiç mevcut değil** (0 dosya, 0 byte) ve `sprint_files` tablosu erişilebilir hiçbir veritabanında yok → taşınacak veri yok, temiz geçiş yapılabilir.

**Düzeltme:** `local` (private) diske geçiş + yetkilendirilmiş indirme endpoint'i. `avatars/` (3 dosya) ve `badgets/` (10 dosya) public kalır — hassas değiller, anonim görünürlük gerekiyor. → **Faz 0.5**

---

**C-2 — Vault kapasite/kota kontrolü yok** · `MEDIUM`

Proje genelinde `sum(file_size)` benzeri hiçbir agregasyon yok. Tek sınır dosya başına 10MB (`DropboxController.php:40`); sprint veya kullanıcı başına toplam sınır yok. `file_size` yalnızca kaydedilip UI'da gösteriliyor (`Index.jsx:179`).

**Düzeltme:** DB agregasyonuyla kota. → **Faz 5**

---

**C-3 — Yükleme/silme için audit log yok** · `MEDIUM`

`DropboxController.php` içinde hiçbir `Log::` çağrısı, activity-log paketi veya audit tablosu yok. Tek iz `sprint_files` satırının kendisi; `$file->delete()` (`:84`) ile o da kaybolur (soft delete yok).

**Düzeltme:** → **Faz 5**

---

**C-4 — Sprint silinince fiziksel dosyalar yetim kalıyor** · `MEDIUM`

`app/Http/Controllers/SprintController.php:69` yalnızca `$sprint->delete()` çağırıyor. DB kayıtları cascade ile gider ama diskteki dosyalar kalır.

**Düzeltme:** → **Faz 5**

---

**C-5 — `file_type` içerik yerine uzantıdan türetiliyor** · `LOW` · **GERİ ÇEKİLDİ / HATALI BULGU**

`app/Http/Controllers/DropboxController.php:61`

**Orijinal iddia (korunuyor, hatalı olduğu için üstü çizilmedi — kayıt amaçlı):** Yükleme doğrulamasının kendisi doğru — `mimes:...` kuralı (`:40`) Laravel'de içerik tabanlı MIME sniffing yapar ve 10MB limit var. Ancak DB'ye yazılan `file_type` alanı `$file->extension()` (tahmini/istemcinin verdiği uzantı) kullanıyor; yani bu alanın istemcinin bildirdiği uzantıya güvendiği iddia edilmişti.

**Çürütme (Faz 5'te doğrulandı, bkz. `docs/PROGRESS.md` Karar 7.5):** Bu iddia **yanlıştır**. `UploadedFile::extension()` çağrısı `Illuminate\Http\FileHelpers::extension()`'a gider (`FileHelpers.php:31-34`); bu metot doğrudan `guessExtension()`'ı çağırır, ve `guessExtension()` uzantıyı `MimeTypes::getExtensions($this->getMimeType())` ile **içerikten sniff edilen MIME tipinden** türetir — dosya adından veya istemcinin gönderdiği bilgiden değil. İstemcinin bildirdiği ada dayanan metot `clientExtension()`'dır ve bu proje genelinde **hiçbir yerde kullanılmıyor** (grep ile teyit). Dolayısıyla `file_type` alanı, doğrulamayla aynı içerik-tabanlı temele dayanıyor; iddia edilen ek güvenlik açığı yoktur.

**Sonuç:** Kod değişikliği yapılmadı — yapılacak bir şey yoktu. Bu madde severity dağılımından (bölüm 1) düşürülmüştür.

**Not (hâlâ geçerli):** Path traversal riski **yok** — yol `sprint->id` (integer) + Laravel'in ürettiği hash isimden oluşuyor, kullanıcı girdisi path'e girmiyor. Orijinal dosya adı sanitize edilmeden DB'ye yazılıyor (`:59`) ama React escape ettiği için XSS'e dönüşmüyor.

**Düzeltme:** Yok — bulgu geri çekildi.

---

**C-6 — "Expired vault" kuralı doğru uygulanmış** · `teyit, bulgu değil`

Yükleme (`DropboxController.php:34-36`) ve silme (`:71-73`) için backend kontrolü **var**; sprint üyeliği (`:44-50`) ve "yalnızca yükleyen silebilir" (`:76-78`) de kontrol ediliyor. UI tarafı da tutarlı (`Index.jsx:55, 110-154, 188`). Bu kural yalnızca **indirme** için geçersiz (bkz. C-1).

---

### D — Servisler arası güvenlik

---

**D-1 — FastAPI servisinde hiçbir kimlik doğrulaması yok** · `CRITICAL`

`ai-engine/main.py:55` · `app/Http/Controllers/Api/AiInsightsController.php:167`

Laravel → FastAPI arasında token, HMAC imzası, API anahtarı veya IP kısıtı **hiçbiri yok**. FastAPI'de auth middleware'i yok; Laravel çağrısı düz `Http::timeout(5)->post(...)`.

Ek olarak CORS tamamen açık: `allow_origins=["*"]` + `allow_credentials=True` + tüm metod/header (`ai-engine/main.py:14-20`) — bu kombinasyon CORS spesifikasyonuna aykırıdır.

**Etki:** Porta erişebilen her süreç, tüm kullanıcı isimlerini ve skill verilerini işleyen endpoint'i sorgulayabilir veya istekleri taklit edebilir.

**Düzeltme:** HMAC imzalı servis token'ı + middleware doğrulaması + CORS daraltma. → **Faz 3**

---

**D-2 — AI motoru URL'i hardcode** · `HIGH`

`app/Http/Controllers/Api/AiInsightsController.php:167`

`http://127.0.0.1:5000/api/recommend-user` koda gömülü; config/env'e alınmamış. Farklı bir ortamda AI özelliği komple kırılır.

**Düzeltme:** `AI_ENGINE_URL` env değişkeni (`.env.example`'a Faz -1'de eklendi) + `AiEngineClient` servisi. → **Faz 3**

---

**D-3 — Retry / circuit breaker yok** · `MEDIUM`

`AiInsightsController.php:167` — timeout (5 sn) var ama retry, exponential backoff veya circuit breaker yok. Motor kapalıysa uygulama çökmüyor (`:200-202`'de 502/500 dönüyor), yani graceful degradation kısmen mevcut.

**Düzeltme:** → **Faz 3**

---

**D-4 — Her istekte tüm kullanıcı verisi AI'ya gönderiliyor** · `MEDIUM`

`app/Http/Controllers/Api/AiInsightsController.php:155-164`

Tüm kullanıcılar, skill ve rozetleriyle birlikte her çağrıda gönderiliyor. Kullanıcı sayısıyla lineer büyür; `routes/web.php:81`'de throttle da yok.

**Düzeltme:** → **Faz 3**

---

**D-5 — AI motoru tek dosya, config yönetimi ve sürüm pini yok** · `MEDIUM`

`ai-engine/main.py` — 143 satır, tek dosya. Router/service/schema ayrımı yok, `pydantic-settings` veya dotenv yok, stop-word listeleri ve dataset yolu hardcode.

`ai-engine/requirements.txt`'te **hiçbir paket sürümü sabitlenmemiş** (5 satır: fastapi, uvicorn, pydantic, scikit-learn, pandas) — bugün kurulan pydantic v2, yarın v3 olabilir.

**Düzeltme:** Sürüm pinleme → **Faz 1.5**; modülerleştirme → **Faz 3**

---

**D-6 — Eşleştirme algoritması belgelenmemiş ve doyuma ulaşıyor** · `MEDIUM`

`ai-engine/main.py:55-143`

ML modeli veya eğitilmiş bir şey yok; deterministik, kural tabanlı bir skor:

1. TF-IDF + cosine similarity (`:83-88`)
2. Ham skor keyfi olarak `× 1.5 × 100` "boost" ediliyor (`:102`)
3. "Direct Hit": görev metnindeki her kelime kullanıcının skill string'inde **substring** olarak geçiyorsa **+25 puan/kelime** (`:107-119`) — bu yüzden "java" kelimesi "javascript" içinde de hit sayılır
4. CSV ağırlığı: skill CSV'de varsa `weight × 2` (`:121-125`)
5. `min(100, ...)` ile kırpılır (`:128`)

**Etki:** +25'lik hit puanları yüzünden çoğu eşleşme hızla %100'e doyuyor; `match_percentage` istatistiksel bir anlam taşımıyor. Ayrıca `extended_skill_task_assignment.csv` yalnızca 12 satır ve dosya yoksa kod **kendi örnek CSV'sini diske yazıyor** (`:28-35`) — "veri seti" fiilen hardcode örnek veridir.

**Düzeltme:** `docs/MATCHING.md`'de formülün dürüstçe belgelenmesi. → **Faz 3**

---

**D-7 — `--reload` ile production dışı başlatma** · `LOW`

`baslat.bat:18` · `README.md:88` — `uvicorn main:app --reload --port 5000`. Port kodda değil, yalnızca bat dosyasında tanımlı; `/healthz` benzeri bir health endpoint'i yok.

**Düzeltme:** → **Faz -1 (Docker), Faz 3 (health endpoint)**

---

### E — Veri modeli & migration

---

**E-1 — Kritik index'ler eksik** · `MEDIUM`

| Tablo | Eksik index | Etkilenen sorgu |
|---|---|---|
| `messages` (`2026_05_06_195320`) | `(conversation_id, created_at)` | Konuşma geçmişi listeleme |
| `cards` (`2026_02_16_175528`) | `sprint_id`, `is_completed`, `position` | Dashboard agregasyonları |
| `sprints` (`2026_04_19_123530`) | `status`, `end_date` | Time Keeper sorgusu (her sayfa yüklemesinde) |
| `user_skill` (`2026_05_10_190425`) | `expires_at` | Skill decay taraması |

**Düzeltme:** → **Faz 2**

---

**E-2 — Unique constraint eksikleri** · `MEDIUM`

`user_skill` (`2026_03_08_000001`) tablosunda `(user_id, skill_id)`, `card_user` (`2026_04_18_210949`) tablosunda `(card_id, user_id)` unique kısıtı yok → aynı kayıt iki kez eklenebilir.

**Düzeltme:** → **Faz 2**

---

**E-3 — Hiçbir tabloda soft delete yok** · `MEDIUM`

Grep sonucu sıfır. Kullanıcı silinince mesajları, konuşmaları ve sprint dosya kayıtları kalıcı gider.

**Düzeltme:** → **Faz 2**

---

**E-4 — `required_skill` normalize edilmemiş** · `MEDIUM`

`sprints.required_skill` virgülle ayrılmış **string** olarak tutuluyor; frontend `split(',')` ile parse edip `join(', ')` ile geri gönderiyor (`resources/js/Pages/Sprints/Index.jsx:56-58, 71-73, 88-90, 246`). Skill adı değişirse bağ kopar. `skills` tablosu zaten mevcutken pivot kullanılmıyor.

**Düzeltme:** → **Faz 2**

---

**E-5 — `list_id = 1` sabiti** · `MEDIUM`

`app/Http/Controllers/SprintController.php:100`

Kart oluştururken `list_id` sabit `1` atanıyor. `board_lists` tablosunda 1 numaralı kayıt yoksa foreign key hatası. Seeder bunu garanti etmiyor.

**Düzeltme:** → **Faz 2**

---

**E-6 — Boş `down()` metotları** · `MEDIUM`

`2026_04_19_123605_add_sprint_id_to_cards_table.php` ve `2026_05_10_190425_add_expires_at_to_user_skill_table.php` — `down()` metotları boş, rollback kırık. Faz 0.5'te eklenecek `cards.user_id` migration'ında bu hata tekrarlanmayacak.

**Düzeltme:** → **Faz 2**

---

**E-7 — `messages.is_read` ölü kolon** · `LOW`

`2026_05_06_195320` boolean `is_read` oluşturuyor, `2026_05_18_141440` timestamp `read_at` ekliyor. Kod `read_at` kullanıyor; `is_read` kullanılmıyor. Buna rağmen `app/Models/Message.php:8` `fillable`'ında `is_read` var, `read_at` yok — controller query builder ile yazdığı için çalışıyor.

**Düzeltme:** → **Faz 2**

---

**E-8 — Değerlendirmeyi bozan veri sızıntısı: skill profili görev atamasının sonucu** · `HIGH`

`app/Http/Controllers/SprintController.php:179-201` (`joinTask`)

Kullanıcı bir göreve katıldığında, sprint'in `required_skill` listesindeki yetenekler kullanıcıya **otomatik olarak ekleniyor** (`:199`, `proficiency_level => 1`). Yani kullanıcının skill profili kısmen "hangi görevi aldığının" sonucudur — nedensellik ters yönde işliyor (skill ← görev, olması gereken görev ← skill).

**Etki:** Eşleştirme motorunun offline değerlendirmesi geçmiş atamalar üzerinden yapılırsa, model "bu kullanıcıda bu skill var çünkü bu görevi almıştı" ilişkisini öğrenir ve metrikler **yapay olarak iyi** çıkar. Ground truth etiketleri kirlidir. Bu, Faz 3B'nin doğru kurulması için kapatılması zorunlu bir sızıntıdır.

**Azaltma yöntemi ve ONU BOZAN İKİNCİ BULGU:** Beklenen çözüm, `user_skill` pivotundaki `created_at` damgasını kullanarak "atama tarihinden sonra eklenen skill'leri" snapshot'tan çıkarmaktır. Şema bunu destekliyor — `2026_03_08_000001_create_user_skill_table.php:19` `$table->timestamps()` içeriyor. **Ancak hiçbir yazma yolu bu kolonları doldurmuyor:**

| Yazma yolu | Konum | Timestamp yazılıyor mu |
|---|---|---|
| `$user->skills()->attach($pivotData)` | `SprintController.php:199` | ❌ — `User::skills()` (`User.php:38-41`) `->withTimestamps()` **içermiyor** |
| `$user->skills()->sync($syncData)` | `UserManagementController.php:207` | ❌ — aynı ilişki, aynı eksik |
| `DB::table('user_skill')->update(...)` | `SprintController.php:263`, `DashboardController.php:223, 232` | ❌ — raw query builder timestamp'a hiç dokunmaz |

Karşılaştırma: `Skill::users()` (`app/Models/Skill.php`) `->withTimestamps()` **içeriyor**, ama sızıntıyı üreten yazma yolu o ilişkiden geçmiyor.

**Sonuç:** `user_skill.created_at` pratikte her zaman `NULL`. Zamana dayalı snapshot **şu anda mümkün değil**; önce `User::skills()` ilişkisine `->withTimestamps()` eklenmeli ve raw update yolları gözden geçirilmelidir. Geçmiş kayıtlar için damga geriye dönük üretilemez.

**Düzeltme:** `withTimestamps()` eklenmesi → **Faz 2**; sızıntıyı dışlayan snapshot mantığı ve ground truth çıkarımı → **Faz 3B**

---

**E-9 — Çift pivot tablo: `user_skill` ve `skill_user`** · `MEDIUM`

`database/migrations/2026_03_08_000001_create_user_skill_table.php` · `database/migrations/2026_04_18_214953_create_skill_user_table.php`

Neredeyse özdeş iki pivot tablo mevcut. Fark yalnızca `skill_user.proficiency_level`'ın `default(1)` taşıması ve `user_skill`'in sonradan `expires_at` (`2026_05_10_190425`) ile `tasks_completed` (`2026_05_10_200413`) kolonlarını almış olması.

**Doğrulama (grep ile teyit edildi):** `skill_user` adı, kendi migration dosyası dışında `app/`, `routes/`, `database/`, `resources/`, `config/`, `tests/`, `ai-engine/` altında **hiçbir yerde geçmiyor** (0 referans). Buna karşılık `user_skill` 22 yerde kullanılıyor.

**Eloquent konvansiyon riski de yok:** `User` ve `Skill` modelleri arasındaki `belongsToMany` ilişkilerinde varsayılan pivot adı alfabetik olarak `skill_user` olurdu; ancak her iki ilişki de tabloyu **açıkça** belirtiyor — `User::skills()` → `belongsToMany(Skill::class, 'user_skill')` (`app/Models/User.php:39`) ve `Skill::users()` → `belongsToMany(User::class, 'user_skill')` (`app/Models/Skill.php`). Dolayısıyla sessiz konvansiyon geri düşüşü mümkün değil.

**Sonuç:** `skill_user` ölü bir tablodur; şema karmaşası ve "hangisi canlı" belirsizliği dışında zararı yok. Yine de canlı veritabanında satır içerip içermediği **ölçülemedi** (bkz. bölüm 8) — düşürmeden önce satır sayımı yapılmalıdır.

**Düzeltme:** Migration ile düşürme, önce satır sayımı. → **Faz 2**

---

### F — Performans (N+1)

---

**F-1 — AI Insights: döngü içinde 24 sorgu** · `MEDIUM`

`app/Http/Controllers/Api/AiInsightsController.php:22-54` — `User::take(8)` map'i içinde her kullanıcı için 3 ayrı `DB::table('cards')->join(...)` sorgusu → 8 × 3 = 24 sorgu.

**F-2 — Görev tamamlamada iç içe döngü sorguları** · `MEDIUM`

`app/Http/Controllers/SprintController.php:238-270` — her `user × skill` kombinasyonu için 2 ayrı `DB::table('user_skill')` sorgusu (select + update).

**F-3 — Global sinerji hesabı** · `MEDIUM`

`app/Http/Controllers/Api/DashboardController.php:168-184` — tüm atanmış kartlar üzerinde döngü, her kullanıcı için ayrı `user_skill` sorgusu. `kart × kullanıcı` ile lineer büyür.

**F-4 — Workspace istatistikleri** · `MEDIUM`

`app/Http/Controllers/Api/WorkspaceController.php:62-94` — her author için döngü içinde 3 ayrı sorgu (workload, topSkillId, topSkillName).

**F-5 — Dashboard tek endpoint'te ~15 sorgu + sınırsız veri** · `MEDIUM`

`app/Http/Controllers/Api/DashboardController.php:60-87` — `User::all()` ve `Card::...take(50)` gibi geniş çekimler.

**F-6 — Talent Matrix: rozet kategorisi başına ayrı sayım** · `MEDIUM`

`app/Http/Controllers/Api/TalentMatrixController.php:83-87` — `$user->cards()->...->count()` her rozet kategorisi için ayrı sorgu.

> **Not:** `SprintController::index:26`, `UserManagementController::index:24` ve `DropboxController::index:19` eager loading'i **doğru** kullanıyor.

**Düzeltme (F-1…F-6):** `with()`/`loadMissing()` + agregasyon sorguları + `Model::preventLazyLoading()` (non-production). → **Faz 2**

---

### G — Zaman motorları

---

**G-1 — Scheduler yok; zaman motorları istek güdümlü** · `HIGH`

`routes/console.php:6-8` yalnızca varsayılan `inspire` komutunu içeriyor. `app/Console/`, Job sınıfı veya Observer **yok**.

- **Sprint expiry:** `SprintController.php:21-23` ve `DashboardController.php:20-22` — aynı UPDATE **iki yere kopyalanmış**, yalnızca ilgili sayfa açıldığında çalışır. Kimse açmazsa sprint hiç expire olmaz.
- **Skill decay:** `DashboardController.php:211-238` — yalnızca dashboard API'si çağrıldığında çalışır ve **race condition'a açık**: eşzamanlı iki istek çifte decay uygulayabilir.

**Etki:** İş mantığının doğruluğu kullanıcı trafiğine bağlı. Ayrıca `GET` isteğinin veri değiştirmesi HTTP semantiğine aykırı.

**Düzeltme:** `ExpireSprintsJob` + `ApplySkillDecayJob`; idempotent, chunk'lı, retry/backoff'lu; Laravel Scheduler ile. → **Faz 2**

---

**G-2 — Timezone çelişkisi** · `MEDIUM`

`config/app.php:68` → `'timezone' => 'UTC'` (env'e bile bağlanmamış). Ancak `app/Http/Controllers/ChatController.php:41, 77, 122` yorumları *"config/app.php Europe/Istanbul olduğu için Türkiye saati gelecek"* diyor — **varsayım yanlış**. `format('H:i')` çıktıları kullanıcıya UTC gösteriyor.

Frontend'de locale'e bağlı formatlama: `Pages/Dropbox/Index.jsx:181, 183` ve `Pages/Chat/Room.jsx:70, 153`.

**Düzeltme:** Kullanıcı profiline `timezone` alanı + frontend'de `Intl.DateTimeFormat`. → **Faz 2**

---

**G-3 — Read receipt: çift broadcast ve gereksiz istek** · `MEDIUM`

`app/Http/Controllers/ChatController.php:69-74` (odaya girişte okundu işaretleme + broadcast) ile `resources/js/Pages/Chat/Room.jsx:26` (mount'ta `triggerMarkAsRead`) aynı işi iki kez yapıyor. Ayrıca `Room.jsx:16-22, 32` her gelen mesajda ek bir HTTP isteği atıyor; `:41` `read_at`'i lokal `new Date()` ile dolduruyor (sunucu değeriyle uyuşmayabilir).

**Not:** Toplu okundu işaretlemenin kendisi **tek query** ile yapılıyor (`:96-101`) — verimli. Sorun tekrarlı tetikleme.

**Düzeltme:** → **Faz 4**

---

### H — Tooling & test

---

**H-1 — Kritik iş mantığında sıfır test** · `HIGH`

`tests/` altında yalnızca Breeze'in ürettikleri var: `Feature/Auth/*` (5 test), `Feature/ProfileTest.php`, 2 adet `ExampleTest`. Sprint yaşam döngüsü, chat, vault erişim kuralları, skill decay, level-up motoru ve gate'ler için **hiç test yok**. Frontend'de de sıfır test (`*.test.*` / `*.spec.*` dosyası yok, test runner kurulu değil).

**Düzeltme:** Pest + Vitest + RTL + Playwright. → **Faz 1**

---

**H-2 — CI/CD yok** · `HIGH`

`.github/` klasörü mevcut değil. Hiçbir workflow, PR şablonu veya dependabot yok.

**Düzeltme:** → **Faz 1**

---

**H-3 — Statik analiz ve stil araçları eksik** · `MEDIUM`

| Araç | Durum |
|---|---|
| Laravel Pint | **Kurulu** (`composer.json:22`) ama composer script'i ve CI entegrasyonu yok |
| Larastan / PHPStan | Yok |
| ESLint | Yok |
| Prettier | Yok |
| TypeScript | Yok (`tsconfig.json` yok, tüm dosyalar `.jsx`) |
| Vitest / Jest | Yok |
| ruff / mypy | Yok (`pyproject.toml` yok) |

`package.json:5-8` yalnızca `build` ve `dev` script'lerini içeriyor.

**Düzeltme:** → **Faz 1**

---

**H-4 — `.env.example` eksik: 16 anahtar** · `MEDIUM`

DB anahtarları (5), `MAIL_ENCRYPTION`, tüm `REVERB_*` (6) ve `VITE_REVERB_*` (4). **Kritik:** Reverb anahtarları olmadığı için temiz kurulumda WebSocket sessizce çalışmaz.

**Düzeltme:** Faz -1'de kapatıldı.

---

**H-5 — Tailwind sürüm çelişkisi** · `LOW`

`package.json:13` `@tailwindcss/vite ^4.0` kurulu, `:22` `tailwindcss ^3.2.1` kullanımda. Proje v3 + PostCSS pipeline'ı ile çalışıyor; v4 Vite eklentisi **ölü bağımlılık**.

**Düzeltme:** Tailwind 4'e geçişle çözülür. → **Faz 1.5**

---

**H-6 — `__pycache__` ignore edilmemiş** · `LOW`

`ai-engine/__pycache__/` untracked görünüyor, `.gitignore`'da kuralı yok.

**Düzeltme:** Faz -1'de kapatıldı.

---

**H-7 — `baslat.bat` ile `composer dev` script'i örtüşüyor** · `LOW`

`baslat.bat:6-22` beş pencere açıyor (`artisan serve`, `npm run dev`, `reverb:start`, `uvicorn`, `queue:work`); `composer.json:41-56`'daki `dev` script'i de benzer işi yapıyor ama Reverb ve uvicorn'u kapsamıyor. İki farklı başlatma yolu bakım yükü üretiyor.

**Düzeltme:** Docker tek giriş noktası olur. → **Faz -1 / Faz 7**

---

### I — Frontend kalitesi

---

**I-1 — Tek dosyada 483 satırlık sayfa bileşeni** · `MEDIUM`

`resources/js/Pages/Sprints/Index.jsx` — 6 ayrı state kümesi (`:14-28`), üç seviyeli iç içe ternary JSX (`:254`, `:390`), alt bileşene bölünmemiş. Diğer büyükler: `Admin/UserManagement.jsx` (332), `Layouts/SidebarHeaderLayout.jsx` (327), `Pages/AiInsights.jsx` (310), `Pages/Dashboard.jsx` (265).

**I-2 — Aynı endpoint iki kez çağrılıyor** · `MEDIUM`

`axios.get('/dashboard-stats')` hem `Pages/Dashboard.jsx:24` hem `Layouts/SidebarHeaderLayout.jsx:26` içinde — aynı sayfada iki kez. Ortak hook/servis katmanı yok. Ayrıca Dashboard veriyi Inertia props yerine mount sonrası çekiyor (`:23-29`), bu yüzden ilk render boş/sıfır değerlerle geliyor.

**I-3 — Tip güvenliği yok** · `MEDIUM`

PropTypes veya TypeScript yok. Savunmacı kalıplar her yerde — örn. `Dashboard.jsx:190` `t.required_skills || t.requiredSkills || []`: backend'in hangi alan adını gönderdiği bile belirsiz.

**I-4 — Render sırasında rastgelelik** · `LOW`

`resources/js/Pages/Dashboard.jsx:205` — `[...pool].sort(() => 0.5 - Math.random())` her render'da etiketleri değiştiriyor. Benzer şekilde `app/Http/Controllers/Api/TalentMatrixController.php:179` `rand(100,999)` ile "benzersiz" ID üretiyor (çakışabilir, her istekte değişir).

**I-5 — Tekrar eden avatar mantığı** · `LOW`

`https://ui-avatars.com/api/?...` fallback'i ve `/storage/${avatar}` yolu **7 ayrı dosyada** tekrarlanıyor (`Sprints/Index.jsx:436`, `Dashboard.jsx:216`, `AiInsights.jsx:218`, `Chat/Inbox.jsx`, `Chat/Room.jsx`, `Profile/Edit.jsx`, `Profile/Show.jsx`). Ortak `Avatar` bileşeni yok; `background=random` nedeniyle renk her render'da değişebilir.

**I-6 — Gereksiz prop drilling** · `LOW`

`auth` prop'u her sayfaya geçirilip `SidebarHeader auth={auth}` ile tekrar iletiliyor (`Sprints/Index.jsx:178`, `Dashboard.jsx:59`), oysa layout zaten `usePage().props`'tan alıyor (`SidebarHeaderLayout.jsx:10`).

**Düzeltme (I-1…I-6):** TS altyapısı → **Faz 1**; bileşen bölme ve ortak katman → **Faz 7**

---

### J — Sabit kodlanmış değerler

**J-1 — Magic number'lar** · `MEDIUM`

| Değer | Anlam | Konum |
|---|---|---|
| 30 gün | Skill geçerlilik süresi | `SprintController.php:193`, `UserManagementController.php:202` |
| 60 gün | Rozet geçerlilik süresi | `SprintController.php:227`, `UserManagementController.php:176` |
| 3 görev | Level-up eşiği | `SprintController.php:252` |
| 15 gün | Süre yenileme | `SprintController.php:254`, `DashboardController.php:221` |
| 10 | Level tavanı | `SprintController.php:257` |
| 70/30/85/95/15 | Taban puanlar | `UserController.php:22`, `AiInsightsController.php:33`, `DashboardController.php:163, 200, 203` |
| 5 / 4.8 | Verim çarpanları | `DashboardController.php:139-140` |

**J-2 — Sabit kodlanmış owner e-postası** · `LOW`

`app/Http/Controllers/Admin/UserManagementController.php:122, 153` → `'inertia@test.com'`

**Düzeltme:** Config'e taşı. → **Faz 2**

---

### K — Mimari (fat controller)

**K-1 — İş mantığı controller'larda** · `MEDIUM`

Service veya Action sınıfı **yok**. `app/` altında 1681 satır controller kodu var; en yoğun beşi:

| Dosya | Satır | Controller'da yaşayan iş mantığı |
|---|---|---|
| `SprintController.php` | 278 | Rozet dağıtımı, level-up/XP motoru, `expires_at` yenileme (`:209-278`); skill attach (`:169-206`); sprint expiry yan etkisi (`:21-23`) |
| `Api/TalentMatrixController.php` | 245 | Rozet gruplama, learning-path timeline üretimi, tarih formatlama — tek metotta (`:35-227`) |
| `Api/DashboardController.php` | 238 | Skill decay (`:211-238`), global sinerji (`:160-188`), akıllı öneri (`:90-133`) |
| `Api/AiInsightsController.php` | 204 | Performans/growth algoritması (`:22-77`), confidence hesabı (`:88-135`), harici HTTP çağrısı (`:167`) |
| `Api/WorkspaceController.php` | 104 | Stat agregasyonları, workload hesapları — raw DB sorgularıyla (`:19-94`) |

**Düzeltme:** `app/Actions/` + `app/Services/` katmanı, `spatie/laravel-data` DTO'ları. → **Faz 2**

---

## 4. "Encrypted" iddiasının dürüst değerlendirmesi

Prompt bu maddenin dürüstçe belgelenmesini özellikle istiyor. Bulgu nettir:

**Uygulama katmanında hiçbir şifreleme yoktur.**

| İddia nerede | Gerçek |
|---|---|
| `resources/js/Pages/Chat/Room.jsx:125` — yeşil **"Encrypted"** rozeti | Kozmetik. Hiçbir şifreleme durumuna bağlı değil. |
| `resources/js/Pages/Chat/Room.jsx:133` — **"[ SECURE CHANNEL OPENED ]"** | Kozmetik metin. |
| `app/Http/Controllers/ChatController.php:130` — bildirim: *"sent you an encrypted message."* | Yanıltıcı. |

**Kanıt:**

- Mesaj gövdesi **düz metin** olarak veritabanına yazılıyor — `app/Http/Controllers/ChatController.php:113-117`.
- `app/Models/Message.php` içinde `encrypted` cast'i veya herhangi bir şifreleme mutator'ı **yok** (`:8` `fillable`'ında yalnızca düz alanlar).
- İstemci tarafında anahtar üretimi, anahtar değişimi veya ciphertext üretimi **yok**.
- Veritabanı seviyesinde at-rest şifreleme yapılandırması **yok**.

**Var olan tek koruma:** Taşıma katmanı (HTTPS / WSS). O da ortama bağlı — `resources/js/bootstrap.js:20` `forceTLS` değerini `VITE_REVERB_SCHEME`'den alıyor; yerel geliştirmede `ws` (şifresiz) kullanılıyor.

**Sonuç:** Kullanıcıya "Encrypted" denmesi, gerçekte uçtan uca şifreleme olmadığı için **yanlış beyandır**. İki seçenek var:

1. **Dürüstleştirme (önerilen, Faz 0.5):** UI metnini "TLS ile güvenli bağlantı" benzeri doğru bir ifadeye çevir.
2. **Gerçek E2E (ayrı epik):** `docs/E2E-DESIGN.md` — istemci tarafı anahtar üretimi, anahtar değişimi, sunucuda yalnızca ciphertext saklama. Prompt bunun **şimdi uygulanmamasını**, yalnızca tasarım dokümanı olarak planlanmasını istiyor.

**Düzeltme:** Seçenek 1 Faz 0.5'te uygulandı (rozet "TLS Secured"). Yukarıdaki kanıt maddeleri **Faz 0 tarihli ölçümlerdir** ve bugünkü durumu artık anlatmıyor; o tarihten beri iki şey değişti:

- **At-rest şifreleme geldi.** `Message::casts()` artık `'body' => 'encrypted'` döndürüyor, yani veritabanına yazılan gövde `Crypt::encryptString()` zarfıdır. "`Message.php` içinde `encrypted` cast'i yok" maddesi bu yüzden geçersizdir. Bu **E2E DEĞİLDİR** — sunucu anahtarı (`APP_KEY`) elinde tutar, mesajı çözer ve yayına düz metin koyar; koruduğu şey veritabanına/dökümüne erişip uygulama anahtarına erişmeyen taraftır. Rozet bu yüzden "TLS Secured" olarak KALIYOR.
- **Taşıma katmanı artık ortama bağlı değil.** "`forceTLS` değerini `VITE_REVERB_SCHEME`'den alıyor" maddesi de geçersiz: soket nginx üzerinden aynı origin'in `/app/` yolundan geçiyor ve şema sayfanın kendi protokolünden türetiliyor (`docker/nginx/default.conf`, `resources/js/bootstrap.js`).

Seçenek 2 (gerçek E2E) hâlâ uygulanmamıştır ve `docs/E2E-DESIGN.md` tasarım dokümanı olarak durmaktadır.

---

## 5. Ölü kod ve tutarsızlıklar

| # | Öğe | Konum | Durum |
|---|---|---|---|
| 1 | `edit-task` / `delete-task` gate'leri var olmayan `cards.user_id` kolonuna bakıyor | `AppServiceProvider.php:40-47` | Yetki dalı hiç çalışmıyor (A-4) |
| 2 | `create-task` ve `complete-task` gate'leri tanımlı ama hiç çağrılmıyor | `AppServiceProvider.php:35, 50` | Ölü tanım (A-3, A-5) |
| 3 | `messages.is_read` boolean kolonu | `2026_05_06_195320`, `Message.php:8` | `read_at` ile değiştirilmiş, kullanılmıyor (E-7) |
| 4 | `@tailwindcss/vite ^4.0` | `package.json:13` | Kurulu ama v3 + PostCSS kullanılıyor (H-5) |
| 5 | Boş `down()` metotları | `add_sprint_id_to_cards_table`, `add_expires_at_to_user_skill_table` | Rollback kırık (E-6) |
| 6 | `rand(100, 999)` ile ID üretimi | `TalentMatrixController.php:179` | Çakışabilir, her istekte değişir (I-4) |
| 7 | Sprint expiry UPDATE'i iki yere kopyalanmış | `SprintController.php:21`, `DashboardController.php:20` | Kod tekrarı (G-1) |
| 8 | `ObserverMiddleware` adı içeriğiyle uyumsuz | `ObserverMiddleware.php` | Zamanla ilgisi yok, rol tabanlı yetki katmanı (A-8) |
| 9 | `database.sqlite` eski şema, `database.sqlite.bak` bozuk | `database/` | Kurtarılamaz (2.2) |
| 10 | CSV "veri seti" kod içinde yeniden üretiliyor | `ai-engine/main.py:28-35` | Dosya yoksa kendi örneğini yazıyor (D-6) |
| 11 | `skill_user` pivot tablosu | `2026_04_18_214953` | Kendi migration'ı dışında 0 referans — ölü (E-9) |
| 12 | `user_skill.created_at` / `updated_at` kolonları | `2026_03_08_000001:19` | Şemada var, hiçbir yazma yolu doldurmuyor → daima NULL (E-8) |
| 13 | `User::assignedCards()` ve `User::cards()` özdeş | `app/Models/User.php:59-67` | İkisi de `belongsToMany(Card::class, 'card_user')` — biri gereksiz |

---

## 6. Prompt ile gerçeğin uyuşmadığı yerler

Yükseltme prompt'undaki üç varsayım kodla örtüşmüyor. Plan bunlara göre düzeltildi:

| # | Prompt ne diyor | Kodda gerçek ne |
|---|---|---|
| 1 | "Laravel 11 (backend)" | **Laravel 12** — `composer.json:11` → `^12.0` |
| 2 | "TaskBoard sürükle-bırak durum geçişleri" için test yaz | **Sürükle-bırak yok.** Pano tamamen tıklama tabanlı: tamamlama checkbox'ı (`Sprints/Index.jsx:132-137, 412-418`), JOIN butonu (`:139, 440`), admin durum döngüsü butonu (`:105-121`). `dnd-kit` / `react-beautiful-dnd` kurulu değil. Testler gerçek tıklama akışını hedefleyecek. |
| 3 | "Europe/Istanbul hardcode'unu kaldır" | `config/app.php:68` **zaten UTC** ve env'e bağlı değil. Asıl hata ters yönde: `ChatController.php:41, 77, 122` yorumları timezone'un Europe/Istanbul olduğunu **varsayıyor** ve `format('H:i')` kullanıcıya UTC saat gösteriyor (G-2). |

Ek olarak prompt'un faz sırası, güvenlik sertleştirmesini (Faz 4-5) tooling ve refactor'dan **sonra** konumlandırıyor. A-1, A-2, A-3, C-1 ve D-1 canlı ve sömürülebilir olduğu için bunlar **Faz 0.5**'e alındı.

---

## 7. Kapanış planı — bulgu → faz eşlemesi

| Faz | Kapsam | Kapanan bulgular |
|---|---|---|
| **-1** | Docker, PHP 8.4, MySQL, Redis, env dosyaları | 2.1, 2.2, 2.3, H-4, H-6, H-7 (kısmi), D-7 (kısmi) |
| **0** | Bu belge + `docs/PROGRESS.md` | — |
| **0.5** | Güvenlik hotfix'leri | A-1, A-2, A-3, A-4, A-5, A-6, A-7, B-1, B-2, B-3, B-4, B-6, C-1, "Encrypted" dürüstleştirmesi |
| **1** | Lint, statik analiz, test altyapısı, CI | H-1, H-2, H-3, I-3 (TS altyapısı) |
| **1.5** | Sürüm yükseltmeleri | H-5, D-5 (pin), `composer.json` php kısıtı |
| **2** | Katmanlı mimari, Policy'ler, Job'lar, index'ler | A-8, B-5, E-1…E-7, E-8 (`withTimestamps()`), E-9, F-1…F-6, G-1, G-2, J-1, J-2, K-1 |
| **3A** | Servis iskeleti + veri sözleşmesi + HMAC | D-1, D-2, D-3, D-5 (yapı), D-7 |
| **3B** | Değerlendirme altyapısı (hit@3, MRR, baseline'lar) | E-8 (sızıntıyı dışlayan snapshot + ground truth) |
| **3C** | Dürüst skorlama çekirdeği | D-6 |
| **3D** | Veri katmanı ve ölçekleme | D-4 |
| **4** | Realtime & chat | G-3 |
| **5** | Vault | C-2, C-3, C-4 (C-5: geri çekildi, hatalı bulgu — bkz. ilgili madde) |
| **7** | Dokümantasyon, ADR, bileşen bölme | I-1, I-2, I-4, I-5, I-6 |

---

## 8. Ölçülemeyenler

Dürüstlük adına açıkça belirtilir — aşağıdakiler bu denetimde **doğrulanamadı**:

- **Tablo satır sayıları.** `php artisan tinker` çalışmıyor (2.1) ve `inertia` veritabanı mevcut değil (2.2). `sprint_files`, `messages`, `cards`, `user_skill` tablolarında kaç kayıt olduğu ölçülemedi.
- **Çalışma zamanı davranışı.** Uygulama ayağa kalkmadığı için hiçbir bulgu canlı olarak sömürülerek doğrulanmadı; tümü statik kod okumasına dayanıyor.
- **Başka ortamlardaki durum.** Proje başka bir makinede veya sunucuda çalışıyorsa oradaki `storage/app/public/dropbox/` içeriği bu ölçümde görünmez. C-1'in düzeltmesi deploy edilmeden önce o ortamda `find storage/app/public/dropbox -type f | wc -l` kontrolü yapılmalıdır.
- **Sürüm uyumlulukları.** React 19 ile `@headlessui/react` ve `recharts` uyumu peer aralıklarına göre uygun görünüyor ancak çalışma zamanında test edilmedi.
- **`local` diskin `serve => true` ayarı.** `config/filesystems.php`'de tanımlı; Faz 0.5'te indirme endpoint'i yazılırken bu yolun yanlışlıkla yetkisiz erişim açmadığı doğrulanmalıdır.
- **`skill_user` tablosunda satır olup olmadığı.** Kod tarafında ölü olduğu grep ile kesinleştirildi (E-9), ancak canlı veritabanı erişilemediği için satır sayısı ölçülemedi. Faz 2'de düşürmeden önce sayım yapılmalıdır.
- **Ground truth hacmi.** `card_user` + `cards.is_completed` üzerinden kaç tamamlanmış atama çıkarılabileceği ölçülemedi — bu sayı, Faz 3B'nin değerlendirme altyapısının anlamlı olup olmayacağını ve ML'e geçiş eşiğini doğrudan belirler.
