# ADR-0010 — Çok-kiracılılık / workspace scoping

**Durum:** reddedildi (`docs/ROADMAP.md`, "Değerlendirildi, yapılmayacak" #1)

## Bağlam

Şemada "workspace" kelimesi geçiyor ve bir `board_user` tablosu üç rollü bir yetki
modeli tanımlıyor. Bu iki şey birlikte, projenin çok-kiracılı olmaya hazırlandığı
izlenimi veriyor. Ölçüldüğünde ikisi de ölü çıktı:

- `board_user`'ın üç rollü modeli
  (`..._175730_create_board_user_table.php:18`) **hiçbir kod tarafından
  okunmuyor**.
- Board katmanı için **hiçbir zaman** controller, route veya sayfa yazılmadı —
  `git log -S"BoardController"` boş dönüyor (`docs/ROADMAP.md`, "Doğrulama notları"
  #3).
- "Workspaces" sayfası bir board satırı bile okumuyor; `Api\WorkspaceController`
  sprint ve kart agregasyonları döndürüyor.

Bu arada Faz 3D, öneri motorunun aday havuzunu **istekten bağımsız** olarak
önbelleğe alan bir katman kurdu (`app/Services/AiEngine/RosterCache.php`).

## Karar

**Çok-kiracılılık uygulanmaz.** Faz 8 ölü board katmanını (`workspaces`, `boards`,
`lists`, `board_user`) düşürüyor.

Ana gerekçe bir varsayım değil, **testle mühürlenmiş bir olgu**: `RosterCache`'in
tüm anahtar şeması "aday havuzu isteği atana göre değişmez" olgusuna dayanıyor ve
bu `tests/Feature/AiEngineClientTest.php:642-675`'te bağlı. `AiInsightsController::recommend()`
havuzu `User::with(['skills','badges'])->get()` ile kuruyor — **ne `where`, ne
kapsam**.

Kiracılık eklemek:

- O anahtar şemasını yeniden açar. Kapsamlı bir havuz, kapsamsız bir anahtarla
  önbelleğe alındığında sonuç **IDOR**'dur — bir kiracının adayları başka bir
  kiracıya servis edilir. Sınıfın kendi docblock'u bunu yazıyor.
- Tüm Policy katmanını yeniden açar.
- Dashboard agregasyonlarını yeniden açar (bunlar bugün kullanıcı başına
  önbellekleniyor; kiracı boyutu üçüncü bir eksen ekler).

Tek kurumlu, tek takımlı bir araç için karşılığı yok.

**Aynı kararın ikinci yarısı — `board_user.role`'ü canlandırmak da reddedildi**
(`docs/ROADMAP.md` #2): canlandırmak, `users.role` (`admin` / `user` / `observer`)
ile yan yana duran **ikinci bir yetki modeli** demek. Bu, Faz 0.5'te kapatılan
belirsizliğin yeni sürümü olurdu.

## Sonuçlar

- **`RosterCache` bugünkü hâlini korumak zorunda değil ama bedeli bilinerek
  değiştirilmeli.** Kiracılık bir gün gerekirse ilk elden geçirilecek dosya odur ve
  ilgili test o sözleşmenin bekçisidir.
- **Faz 8 tabloları düşürüyor**, yani karar geri alınabilir olmaktan çıkıyor: geri
  dönüş, şemayı yeniden kurmak demek. Bu bilinçli — yarım kalmış bir kiracılık
  iskeleti, olmayan bir iskeletten daha tehlikelidir çünkü onu okuyan bir sonraki
  kişi "yetki zaten burada çözülmüş" sanır.
- **Sprint yetkisi bugün sahiplik üzerinden ifade edilemiyor** ve bu ayrı bir açık
  madde (`docs/ROADMAP.md` Faz 10.4): `sprints.user_id` kolonu **var** ve yeni
  sprintlerde doluyor, ama `Gate::define('create-sprint', ...)`
  (`AppServiceProvider.php:79`) hâlâ salt admin. Bu bir kiracılık sorunu değil, bir
  ürün kararı — ve karara kadar açık kalıyor.
- **Faz 8 sonrası doğrulama:** `grep -r "BoardList\|Workspace" app/ resources/ routes/`
  **boş** dönmeli (`docs/ROADMAP.md`, Faz 8 tamamlanma kriteri).
- Aynı ölçek gerekçesiyle **KVKK/GDPR export/silme takımı** da reddedildi
  (`docs/ROADMAP.md` #3) — "bu ölçekte uyumluluk tiyatrosu". Oradan çıkan **tek
  gerçek eksik** teknik bir observer işi olarak ayrıca kayıtlı: kullanıcı silinince
  `sprint_files.user_id` `cascadeOnDelete` satırları veritabanı seviyesinde siliyor,
  model olayı üretmiyor ve baytlar diskte yetim kalıyor (`docs/PROGRESS.md`,
  engel 12).
