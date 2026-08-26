# Inertia (Neural Link) — Mühendislik Seviyesi Yükseltme Prompt'u

> Bu prompt'u Claude Code veya benzeri bir kodlama ajanına, repo kök dizininde çalışırken ver.

---

## ROL VE BAĞLAM

Sen kıdemli bir full-stack yazılım mimarısın (Staff Engineer seviyesi). Elindeki proje: **Laravel 11 (backend) + React/Inertia.js (frontend) + FastAPI (Python AI mikroservisi) + Laravel Reverb (WebSocket)** ile yazılmış, "Neural Link" adlı AI destekli proje/yetenek yönetim platformu. Özellikler: sprint & görev panosu, akıllı görev-yetenek eşleştirme, Sprint Vault (dosya kasası), gerçek zamanlı chat (okundu bilgisi ile), skill decay motoru, growth index hesaplama.

Görevin: Bu hobi/portfolyo projesini **production-grade, kurumsal mühendislik standartlarında** bir kod tabanına dönüştürmek. Aşağıdaki fazları sırayla uygula. Her fazda önce mevcut kodu oku ve analiz et, sonra değişiklikleri küçük, atomik commit'ler halinde yap. Var olan davranışı bozmadan refactor et; davranış değişikliği gereken yerleri ayrıca raporla.

---

## FAZ 0 — Keşif ve Denetim (kod yazmadan önce)

1. Tüm dizin yapısını çıkar; `app/`, `routes/`, `resources/js/`, `ai-engine/`, `database/` içeriğini incele.
2. Şu denetim raporunu üret (`docs/AUDIT.md`):
   - N+1 query riskleri, eksik eager loading
   - Controller'larda iş mantığı sızıntısı (fat controller)
   - Yetkilendirme boşlukları (Policy/Gate kullanılmayan endpoint'ler)
   - Doğrulanmayan kullanıcı girdileri (FormRequest eksikleri)
   - Dosya yükleme güvenlik açıkları (MIME doğrulama, boyut limiti, path traversal)
   - Laravel ↔ FastAPI arası kimlik doğrulama var mı? (yoksa kritik bul)
   - Hardcode edilmiş değerler (Europe/Istanbul timezone, port 5000, magic number'lar)
   - Chat'in "Encrypted" iddiasının gerçekliği: gerçek E2E mi, sadece TLS mi? Dürüst şekilde belgele.

## FAZ 1 — Temel Kalite Altyapısı

1. **Statik analiz & stil:**
   - PHP: Laravel Pint + Larastan (PHPStan level 6+, hedef 8), `composer.json`'a script'ler ekle.
   - JS: ESLint (flat config) + Prettier; ardından **frontend'i kademeli TypeScript'e taşı** (`tsconfig.json`, önce yeni dosyalar TS, sonra sayfa sayfa dönüşüm; Inertia `PageProps` tipleri, paylaşılan `types/models.ts`).
   - Python: `ruff` + `mypy` (strict), `pyproject.toml` ile.
2. **Test altyapısı:**
   - Laravel: Pest'e geç. Feature testleri: sprint yaşam döngüsü (Active→Completed/Expired), vault erişim kuralları (görevde olmayan kullanıcı erişemez, expired sprint'te yükleme reddedilir), chat okundu bilgisi, yetki senaryoları. Factory'ler ve seeder'ları test-friendly yap. Hedef: kritik iş mantığında ≥%80 coverage.
   - FastAPI: `pytest` + `httpx.AsyncClient`; eşleştirme algoritması için birim testler (boş skill seti, eşit skorlar, decay sonrası skor).
   - Frontend: Vitest + React Testing Library ile kritik bileşenler (TaskBoard sürükle-bırak durum geçişleri, Chat read-receipt render'ı); Playwright ile 3-5 smoke E2E.
3. **CI/CD:** GitHub Actions — `lint`, `test` (MySQL service container ile), `build` job'ları; PR'da zorunlu. Python ve PHP ayrı job'lar, cache'li.

## FAZ 2 — Mimari Refactor (Laravel)

1. **Katmanlı mimari:** Controller → FormRequest → Action/Service → Model. İş mantığını `app/Actions/` (tek sorumluluk, invokable) ve `app/Services/` altına taşı. DTO'lar için `spatie/laravel-data` kullan.
2. **Yetkilendirme:** Her model için Policy (`SprintPolicy`, `TaskPolicy`, `VaultFilePolicy`, `MessagePolicy`). "Sadece sprint görevindeki kullanıcı vault'a erişir" kuralını Policy'de merkezileştir; controller'larda `authorize()` zorunlu.
3. **Time Keeper & Skill Decay:** Bunları Laravel Scheduler + kuyruk job'larına dönüştür (`ExpireSprintsJob`, `ApplySkillDecayJob`). Idempotent olsunlar, chunk'la işlesinler, başarısızlıkta retry/backoff tanımla. Cron ile değil `schedule:work`/Horizon ile çalıştır.
4. **Kuyruk & cache:** Redis'e geç (queue, cache, session). Dashboard/growth index hesaplarını cache'le (tag'li, olay bazlı invalidation).
5. **Veritabanı:** Migration'ları gözden geçir — foreign key'ler, composite index'ler (ör. `messages(conversation_id, created_at)`, `tasks(sprint_id, status)`), soft delete gereken yerler. N+1'leri `with()`/`loadMissing()` ile çöz; `Model::preventLazyLoading()` aktif et (non-production).
6. **API standardizasyonu:** `app/Http/Controllers/Api` altındaki endpoint'leri `/api/v1/` altında versiyonla; API Resource'lar ile tutarlı JSON zarfı; hata formatı RFC 7807 (problem+json).
7. **Timezone düzeltmesi:** Europe/Istanbul hardcode'unu kaldır. Sunucu UTC saklar; kullanıcı profiline `timezone` alanı ekle, frontend'de `Intl.DateTimeFormat` ile kullanıcının kendi diliminde göster.

## FAZ 3 — AI Motoru (FastAPI) Sertleştirme

1. Proje yapısını modülerleştir: `app/routers`, `app/services`, `app/schemas` (Pydantic v2), `app/core/config` (pydantic-settings ile env yönetimi).
2. **Servisler arası güvenlik:** Laravel → FastAPI çağrılarına paylaşılan HMAC imzalı header veya mTLS/servis token'ı ekle; FastAPI tarafında middleware ile doğrula. AI motoru asla public internete açılmasın.
3. Laravel tarafında `AiEngineClient` servisi: timeout (2-5 sn), retry + exponential backoff, circuit breaker davranışı; motor kapalıyken **graceful degradation** (eşleştirme önerisi yerine "öneri kullanılamıyor" durumu, uygulama çökmesin).
4. Eşleştirme algoritmasını belgelenebilir hale getir: skor formülü (tech stack overlap × complexity ağırlığı × decay çarpanı) `docs/MATCHING.md`'de matematiksel olarak yazılsın; deterministik ve test edilebilir olsun.
5. Health endpoint (`/healthz`), yapılandırılmış JSON loglama, request ID propagasyonu (Laravel'den gelen `X-Request-Id` taşınsın).

## FAZ 4 — Gerçek Zamanlı Katman ve Chat

1. Reverb kanal yetkilendirmelerini (`routes/channels.php`) sıkılaştır: private/presence kanalları, üyelik kontrolü Policy üzerinden.
2. Okundu bilgisi (read receipts) için race condition analizi: mesaj toplu okundu işaretleme tek query ile, event'ler debounce'lu.
3. Mesajlarda rate limiting (spam koruması), içerik uzunluk limiti, XSS'e karşı çıktı temizliği.
4. "Encrypted" iddiasını dürüstleştir: ya UI metnini "TLS ile güvenli bağlantı" yap, ya da gerçek E2E istiyorsan ayrı bir tasarım dokümanı (`docs/E2E-DESIGN.md`) yaz — client-side anahtar üretimi, anahtar değişimi, sunucuda yalnızca ciphertext saklama. Bunu ayrı bir epik olarak planla, şimdi uygulama.

## FAZ 5 — Sprint Vault Güvenliği

1. Dosya yüklemede: MIME sniffing (uzantıya güvenme), boyut limiti, dosya adı sanitizasyonu, rastgele UUID ile saklama, `storage/app/private` + signed URL ile servis etme (public symlink'ten kaldır).
2. Kilitli (Expired) vault kuralını hem Policy hem DB constraint/service katmanında uygula (yalnızca UI'da değil).
3. Yükleme/silme için audit log (kim, ne zaman, hangi dosya).
4. Kapasite hesaplarını DB agregasyonu ile yap, her istekte dosya sistemi taraması yapma.

## FAZ 6 — Gözlemlenebilirlik & Operasyon

1. **Docker Compose:** `app` (PHP-FPM), `nginx`, `mysql`, `redis`, `reverb`, `queue-worker`, `scheduler`, `ai-engine`, `vite` servisleri. Tek komutla ayağa kalksın: `docker compose up`. Production için multi-stage Dockerfile'lar.
2. Loglama: Laravel'de JSON structured log, kanal bazlı; Sentry (veya benzeri) entegrasyonu env ile opsiyonel.
3. Health check'ler: `/up` (Laravel 11 built-in) + AI motoru + Redis + DB bağlantı kontrolleri.
4. `.env.example`'ı eksiksiz güncelle; tüm yeni env değişkenlerini belgele.

## FAZ 7 — Dokümantasyon & DX

1. README'yi yeniden yaz: mimari diyagram (Mermaid), servis haritası, tek komutla kurulum (Docker), test çalıştırma, katkı rehberi.
2. `docs/ARCHITECTURE.md`: katmanlar, veri akışı (ör. "görev atandığında → event → AI eşleştirme → bildirim" akış diyagramı).
3. API dokümantasyonu: FastAPI otomatik OpenAPI + Laravel için Scribe veya benzeri.
4. ADR (Architecture Decision Records) klasörü başlat: ilk ADR'ler — "Neden Redis", "Neden TS migrasyonu", "AI servis güvenlik modeli".

---

## ÇALIŞMA KURALLARI

- Her faz sonunda: değişen dosyaların özeti + çalıştırılan testlerin sonucu + kalan riskler.
- Geriye dönük uyumsuz bir değişiklik gerekiyorsa önce sor/işaretle.
- Commit mesajları Conventional Commits formatında (`feat:`, `fix:`, `refactor:`, `test:`, `chore:`).
- Yeni bağımlılık eklerken gerekçesini yaz; gereksiz paket ekleme.
- Kod içi yorumlar ve dokümanlar İngilizce, kullanıcıya görünen UI metinleri mevcut dil yapısını korusun (i18n altyapısı — `laravel-lang` + React tarafında basit bir çeviri hook'u — Faz 7'de eklenebilir).

## BAŞARI KRİTERLERİ (Definition of Done)

- [ ] `docker compose up` ile tüm sistem ayakta
- [ ] CI yeşil: lint + statik analiz + testler (PHP, JS, Python)
- [ ] Kritik iş mantığında ≥%80 test coverage
- [ ] Tüm endpoint'ler Policy/FormRequest korumalı
- [ ] Laravel ↔ AI motoru arası imzalı/doğrulanmış iletişim
- [ ] UTC + kullanıcı bazlı timezone
- [ ] PHPStan level ≥6, mypy strict, ESLint hatasız
- [ ] AUDIT.md'deki tüm kritik bulgular kapatılmış veya issue olarak açılmış
