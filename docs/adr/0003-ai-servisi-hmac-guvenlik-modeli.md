# ADR-0003 — AI servisi çağrıları HMAC-SHA256 ile imzalanır

**Durum:** kabul edildi (Faz 3A, commit `1ce5a90`)

## Bağlam

Denetim, Laravel ↔ FastAPI arasındaki güveni `CRITICAL` olarak işaretledi
(`docs/AUDIT.md` D-1): **hiçbir** kimlik doğrulaması yoktu — token yok, imza yok,
API anahtarı yok, IP kısıtı yok. Laravel tarafı düz bir `Http::timeout(5)->post(...)`
atıyordu (`AiInsightsController.php:167`), FastAPI tarafında da bunu karşılayacak
bir middleware yoktu.

Aynı serviste CORS tamamen açıktı: `allow_origins=["*"]` **ve**
`allow_credentials=True` **ve** tüm metot/header'lar (`ai-engine/main.py:14-20`).
Bu kombinasyon CORS spesifikasyonuna zaten aykırı — tarayıcı `credentials` ile
birlikte `*` origin'i kabul etmez, yani ayar hiçbir zaman çalışmıyordu bile.

Etkisi: porta erişebilen her süreç, tüm kullanıcı adlarını ve yetenek verilerini
işleyen ucu sorgulayabilir veya istekleri taklit edebilirdi. Uç, her çağrıda
**bütün kullanıcı havuzunu** alıyor (D-4), yani tek bir isteğin karşılığı tüm
personel profili.

## Karar

**1. HMAC-SHA256 ile istek imzalama.** Sözleşme `docs/MATCHING.md` "Authentication"
bölümünde:

```
signing_string = "{X-Timestamp}" + "." + raw_request_body
X-Signature    = "sha256=" + lowercase_hex( HMAC_SHA256(AI_ENGINE_SECRET, signing_string) )
```

Tasarımın üç ayrıntısı gerekçeleriyle sabitlendi:

- **Ham gövde imzalanır, yeniden serileştirilmiş bir kopya değil.** JSON anahtar
  sırası, boşluk ve unicode kaçışı baytları değiştirir, bayt değişince MAC değişir.
  Laravel tarafında gövde **bir kez** encode edilip hem imzalanıyor hem
  gönderiliyor, böylece iki taraf ayrışamıyor. Python tarafı bu yüzden saf ASGI
  middleware: `BaseHTTPMiddleware` gövdeyi yeniden serileştirmeden replay edemiyor
  (`ai-engine/app/middleware/hmac_auth.py:1-7`).
- **±300 saniyelik pencere, iki yönde de.** Gelecek tarihli bir damga da bayat bir
  damga gibi reddediliyor — tek yönlü bir kontrol, saatini ileri alan bir istemciye
  süresiz replay hakkı verirdi.
- **401 gövdesi hangi kontrolün düştüğünü asla söylemez.** "Bozuk damga" ile "bozuk
  imza"yı ayırt edebilen bir çağıran bedava bir oracle kazanır; sebep yalnızca
  sunucu logunda (`hmac_auth.py:23-25`).

**2. CORS katmanı tamamen silindi** — daraltılmadı, silindi. Bu servisi hiçbir
tarayıcı çağırmıyor; yalnızca Laravel çağırıyor. Yapılandırılacak bir origin listesi
yok, çünkü meşru origin kavramı yok.

**3. Sır yoksa iki taraf da fail-closed davranır — ve hiçbiri numara yapmaz.**

- Laravel sır yokken imza başlıklarını **hiç göndermiyor**; boş anahtarla imzalayıp
  imzalıymış gibi görünmüyor (`config/services.php:44` → `env('AI_ENGINE_SECRET', '')`).
- Motor ayağa kalkıyor, hatayı logluyor, `/healthz` üzerinde
  `"signing_secret_configured": false` raporluyor ve **her imzalı rotaya 401**
  dönüyor.
- `docker compose` bunu daha erken yakalıyor: `AI_ENGINE_SECRET:?AI_ENGINE_SECRET must be set`
  (`docker-compose.yml:94` ve `:299`). Sır tanımlı değilken `docker compose config`
  bile render edilmiyor — yığın hiç ayağa kalkmıyor. Yani "yanlışlıkla imzasız
  çalışan bir kurulum" diye bir durum yok.
- **`/healthz` bilerek imzasız** (`ai-engine/app/core/constants.py:25-33`). İmzalı
  bir probe, "süreç ayakta ama yanlış yapılandırılmış" ile "süreç ölü" durumlarının
  **ikisinde de** 401 dönerdi ve bu ayrımı asla yapamazdı. Buna karşılık Laravel'in
  `/health` ucu, motor 200 dönüp `signing_secret_configured: false` raporladığında
  bunu **down** sayıyor — süreç canlı ama her imzalı çağrı 401 alıyorsa özellik
  tamamen kapalıdır (`docs/PROGRESS.md`, Karar 8.4).

## Değerlendirilen alternatif: mTLS

**Kaynak notu — bu bölüm bir kaydı aktarmıyor.** Proje belgelerinde ve commit
gövdelerinde mTLS'in değerlendirildiğine dair **hiçbir kayıt bulunamadı**; aşağıdaki
maddeler yalnızca bugün doğrulanabilir olguları listeler, geçmişte verilmiş bir
gerekçeyi değil.

Doğrulanabilir olgular:

- İki servis aynı özel Docker ağında konuşuyor (`docker-compose.yml`, `neural-link`
  ağı) ve motorun portu dışarıya yalnızca yerel geliştirme için açılıyor (`5000:5000`).
- Depoda hiçbir sertifika altyapısı yok: CA yok, sertifika üretimi yok, yenileme
  yolu yok. Servisler arası trafik bugün düz HTTP; `docs/E2E-DESIGN.md:9-27`
  tablosu nginx ↔ Laravel bacağını da "aynı ağ, düz" olarak kaydediyor.
- HMAC'in çözdüğü şey mTLS'inkiyle aynı değil: mTLS **kanalı** ve **karşı tarafın
  kimliğini** doğrular; HMAC **her isteğin gövdesini** doğrular ve replay penceresi
  koyar. İkisi birbirinin yerine geçmez.

mTLS gündeme gelirse bu, yeni bir ADR'nin konusudur — bu ADR onu reddetmiyor,
yalnızca yerine ne konduğunu ve neden yettiğini kayda geçiriyor.

## Sonuçlar

- **Yanlış sır = tam kesinti, ve bu görünür.** Laravel ile motorun sırrı ayrışırsa
  her çağrı 401 döner. Compose ikisini de aynı `.env` değişkeninden besliyor
  (`docker-compose.yml:86-94`, `:295-299`), yani ayrışma ancak elle yapılabilir.
- **Motor opsiyonel bir bağımlılık olarak muamele görüyor ve bu tutarlı.**
  `AiEngineClient` jitter'lı retry ve yarı-açık probe'lu bir devre kesici taşıyor;
  **4xx'te ne yeniden deniyor ne devreyi açıyor** — imza veya sözleşme hatası
  beklemekle düzelmez, devreyi açmak onu bir kesinti kılığına sokardı
  (commit `1ce5a90`). Motor düştüğünde uygulama yine render ediyor, öneriler
  "kullanılamıyor" olarak raporlanıyor. Bu yüzden `/health`'te `ai_engine` kritik
  değil: bozulan bir **özellik** yüzünden sapasağlam web örneklerini rotasyondan
  çıkarmak, özellik kesintisini site kesintisine çevirmek olurdu.
- **İmzalı gövde belleğe alınıyor**, bu yüzden kendi tavanı var:
  `MAX_SIGNED_BODY_BYTES = 8 MiB`, aşımda 413 (`hmac_auth.py:26-29`).
- Refactor **algoritmayı değiştirmedi**: dört golden istek imzalama öncesi gerçek
  HTTP üzerinden kaydedilip sonrasında replay edildi ve ham baytların sha256'sı
  karşılaştırıldı — dördü de birebir aynı (commit `1ce5a90`). Güvenlik değişikliği
  ile davranış değişikliği aynı commit'te karışmadı.
