# ADR-0009 — Sentry hata izleme

**Durum:** reddedildi (Faz 6; `docs/PROGRESS.md` Karar 8.3'ün ADR karşılığı).
Bir DSN sağlandığı gün **yeniden açılmalıdır.**

## Bağlam

Faz 6'nın konusu gözlemlenebilirlikti ve hata izleme servisi bu başlığın doğal bir
maddesiydi. Fazın sonunda uygulama şunları üretiyordu:

- Satır başına bir JSON nesnesi yazan yapılandırılmış log (`App\Logging\JsonFormatter`),
  anahtarları `ai-engine/app/core/logging.py` ile **birebir aynı**: `timestamp`,
  `level`, `logger`, `request_id`, `message`.
- Uçtan uca korelasyon: kimlik Laravel'in **Context** deposunda gizli olarak
  tutuluyor, kuyruk yüküne serileşip işçide geri çözülüyor — yani bir web isteğinin
  dağıttığı iş **o isteğin kimliğiyle** koşuyor.
- Dört kontrollü derin bir `/health` ucu (`database`, `cache`, `queue`, `ai_engine`).
- Konteyner çalışma zamanı bu akışı zaten topluyor (`LOG_STACK: single,json`,
  `docker-compose.yml:69-70`).

## Karar

**`sentry/sentry-laravel` eklenmez.** `.env.example`'da yorum satırı hâlinde bir yer
tutucu var; kod tarafında hiçbir şey yok.

Gerekçe dört soruya verilen cevaplarla (`docs/PROGRESS.md`, Karar 8.3):

1. **Bugün ne kazandırırdı? Hiçbir şey.** Sağlanmış bir DSN yok, bu depoda bir
   üretim dağıtım hedefi yok. Sentry'nin somut faydası — gruplanmış istisnalar,
   sürüm bazlı regresyon takibi, uyarı yönlendirme — yalnızca gerçek bir DSN ve
   gerçek trafik varken doğuyor.
2. **Ne kadara?** Yeni bir birinci seviye bağımlılık ve geçişli bağımlılıkları; PHP
   8.4 / Symfony 8'e sabitlenmiş ve **daha önce kırılmış** bir lock dosyasının
   üstüne. "DSN boşken no-op" iddiası bedava değil: paket yine keşfediliyor,
   sağlayıcı yine boot ediliyor, istisna işleyicisi yine sarılıyor. Sıfır fayda
   karşılığında yeni bir boot yolu ve yeni bir arıza yüzeyi.
3. **Boşluk gerçekten var mı? Hayır.** Hata *raporlaması* bir yönlendirme problemi;
   stdout + log toplayıcı onu çözüyor.
4. **Yarın pahalıya patlar mı? Hayır — ve kritik olan bu.** Laravel'in
   `withExceptions(...)` kancası ve log yığını zaten takılabilir dikişler. DSN
   gerçekten var olduğunda `composer require sentry/sentry-laravel` + tek bir env
   değişkeni **bütün değişiklik**.

Yani karar "gerekmiyor" değil, **"henüz karşılığı yok ve ertelemenin maliyeti
sıfır"**.

## Sonuçlar

- **Kabul edilen boşluk açıkça kayıtlı** (`docs/PROGRESS.md`, bilinen engel 18):
  bugün istisnalar yalnızca yapılandırılmış logda; **gruplama yok, sürüm bazlı
  regresyon takibi yok, uyarı yönlendirme yok.** Bir hatanın "yeni mi, yoksa
  haftadır mı oluyor" sorusu bugün elle yanıtlanıyor.
- **Korelasyonun sınırları da kayıtlı:** `request_id` yalnızca uygulama katmanında —
  nginx erişim logu ve Reverb bu kimliği kendi satırlarına koymuyor, yani nginx
  tarafındaki 4xx/5xx'ler korele edilemiyor (engel 16). Konsol komutları da `-` ile
  logluyor (engel 17).
- **Kararın yeniden açılma koşulu tek ve nettir: bir DSN sağlandığı gün.** O gün
  değişecek tek şey bir `composer require` ve bir env değişkeni; bu faz hiçbir
  şeyle o kapıyı kapatmadı.
- Aynı gerekçeyle **Prometheus / Grafana / OpenTelemetry** de reddedildi
  (`docs/ROADMAP.md`, "Değerlendirildi, yapılmayacak" #5): tek konteyner kümesi, tek
  kullanıcı, ölçülecek trafik yok; gözlemlenebilirliğin faydalı yarısı
  (yapılandırılmış log + `/healthz`) zaten var ve testlerle bağlı
  (`tests/Feature/LoggingTest.php`, `tests/Feature/HealthCheckTest.php`).
