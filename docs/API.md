# API — Neural Link

> Elle yazılmış, kodla doğrulanmış referans. OpenAPI/Swagger üretilmedi —
> gerekçe `docs/PROGRESS.md`'de kayıtlı: uygulama ağırlıklı olarak Inertia
> döndürür (HTML sayfa yanıtları), gerçek JSON uçları azdır ve bir spec'in
> büyük kısmı yalnızca HTML dönen rotaları tarif etmeye çalışırdı.
>
> Kod tabanı ile senkron tutulmalıdır: bir rota, middleware veya doğrulama
> kuralı değiştiğinde bu dosya da güncellenmelidir. Satır numarası referansları
> (`dosya:satır`) yazıldığı anda doğrudur; ileride kayabilir.

---

## 1. Giriş

Bu belge uygulamanın **tüm HTTP yüzeyini** kapsar: sayfa rotaları, gerçek JSON
uçları, broadcast kanalları ve `ai-engine` (FastAPI) sözleşmesi.

**Inertia ile JSON ayrımı önemlidir ve bu belge boyunca korunur:**

- Bir **Inertia rotası** aynı URI'ye göre iki farklı yanıt üretebilir: normal
  bir tarayıcı isteğinde tam bir HTML sayfası (`resources/views/app.blade.php`
  + hydrate edilen React bileşeni), istemci taraflı bir Inertia navigasyonunda
  ise (`X-Inertia: true` başlığı taşıyan XHR) `Content-Type: application/json`
  ile aynı sayfanın prop'larını taşıyan bir JSON gövdesi. **Bu bir REST API
  değildir** — gövde şekli sayfa bileşenine göre değişir, bir kaynak şemasına
  göre değil, ve dışarıdan (tarayıcı dışı bir istemciden) tüketilmek üzere
  tasarlanmamıştır. Rota tablosundaki `Inertia` tipi bu davranışı ifade eder.
- Bir **JSON ucu**, isteğin şekline bakılmaksızın her zaman JSON döner ve
  sözleşmesi (alan adları, tipleri, hata biçimi) sabittir. Bu belgenin
  "JSON uçları" bölümü yalnızca bunları kapsar.
- `redirect` tipi, işlemi yapıp `back()`/`redirect()->route(...)` ile
  yönlendiren klasik form-post uçlarını; `file download` tipi ise
  `Content-Disposition: attachment` ile dosya akışı döndüren uçları belirtir.

Sürümlenmiş gerçek JSON API'si `/api/v1/*` altında yaşar
(`routes/api.php:1-30`, kayıt yeri `bootstrap/app.php:24-26`). Bilinçli olarak
Laravel'in varsayılan `api` middleware yığınına DEĞİL, `web` yığınına
bağlanır: kimlik doğrulama oturum çerezine dayanır, istekler tarayıcıdan aynı
origin üzerinden axios ile atılır (`routes/api.php:9-16`).

---

## 2. Kimlik doğrulama ve oturum

- **Mekanizma:** Laravel'in standart oturum tabanlı (session cookie) kimlik
  doğrulaması. Token/Sanctum/API-key tabanlı bir kimlik doğrulama katmanı
  yoktur — `composer.json`'da `laravel/sanctum` bağımlılığı bulunmuyor ve
  hiçbir rota `auth:sanctum` guard'ı kullanmıyor.
- **CSRF:** `web` middleware grubunun varsayılan bir parçası olan
  `VerifyCsrfToken` (bootstrap/app.php'de override edilmedi, bkz.
  `bootstrap/app.php:51-59` — yalnızca `AssignRequestId` global olarak
  `prepend` ediliyor, `web` grubuna yalnızca `HandleInertiaRequests`,
  `ObserverMiddleware` ve `AddLinkHeadersForPreloadedAssets` `append`
  ediliyor). `/api/v1/*` de aynı `web` grubundan geçtiği için CSRF koruması
  oraya da uygulanır.
- **Oturum bütünlüğü — `auth.session`:** `routes/web.php:46` içindeki asıl
  auth grubu `['auth', 'auth.session', 'verified']` middleware'leriyle
  sarmalanır; `routes/auth.php` de ayrı bir dış grupla aynı şekilde
  sarmalanır (`routes/web.php:163`). `auth.session`
  (`Illuminate\Session\Middleware\AuthenticateSession`) oturumda saklı parola
  hash'ini her istekte kullanıcının güncel hash'iyle karşılaştırır; uyuşmazsa
  oturumu düşürür. Bunun var olma nedeni, admin parola sıfırlamasının
  (`UserManagementController::resetPassword`) gerçek bir "kilitleme"
  olmasını sağlamaktır — aksi hâlde ele geçirilmiş bir oturum, parola
  sıfırlandıktan sonra da açık kalırdı. Kapsam dürüstlüğü notu doğrudan
  kod yorumunda kayıtlı: middleware yalnızca `web.php` ve `auth.php`'yi
  kapsar; `/api/v1/*` teknik olarak dışarıda kalır ama pratikte fark
  etmez, çünkü o uçlara her zaman bir sayfa üzerinden erişilir ve her sayfa
  ziyareti zaten `auth.session`'dan geçer.
- **`verified` gate'i:** `routes/web.php:46` ve `routes/api.php:27` grupları
  `verified` middleware'ini taşır — e-posta doğrulaması yapılmamış bir
  kullanıcı bu rotalara erişemez, `verification.notice` sayfasına yönlenir.
  `routes/auth.php`'deki e-posta doğrulama/onay rotaları bu gruba girmez
  (doğal olarak — kullanıcı henüz doğrulanmamışken bu sayfalara erişebilmesi
  gerekir).
- **`password.confirm` (confirmed-password) gate'i:** `ConfirmablePassword
  Controller` üzerinden `confirm-password` rotası mevcut ve
  `auth.password_confirmed_at` oturum anahtarını dolduruyor
  (`app/Http/Controllers/Auth/ConfirmablePasswordController.php:29`), ama
  hiçbir rota `password.confirm` middleware'ini **taşımıyor** — grep ile
  doğrulandı, `routes/` altında `password.confirm` middleware string'i hiç
  geçmiyor. Yani bu akış Laravel Breeze iskeletinden kalma, çağrılabilir
  durumda ama şu an hiçbir rotayı fiilen korumuyor. Bkz. §10.
- **Login rate limit:** `LoginRequest::ensureIsNotRateLimited()`
  (`app/Http/Requests/Auth/LoginRequest.php:61-77`) e-posta+IP anahtarıyla 5
  başarısız denemeden sonra kilitler (`RateLimiter::tooManyAttempts($key, 5)`);
  anahtar `Str::transliterate(Str::lower(email)).'|'.ip()`
  (`app/Http/Requests/Auth/LoginRequest.php:82-85`).
- **Gözlemci (observer) salt-okunur kısıtı:** `ObserverMiddleware`
  (`app/Http/Middleware/ObserverMiddleware.php`), `web` grubuna global olarak
  eklenmiştir (`bootstrap/app.php:57-61`). `role === 'observer'` olan bir
  kullanıcının GET dışındaki her isteğini `logout` ve `chat.store` (mesaj
  gönderme) istisnaları dışında reddeder ve `back()->with('error', ...)`
  döner — bu bir 403 DEĞİL, bir redirect + flash mesajdır.
- **Şifre sıfırlama e-postaları fiilen ulaşmaz:** `MAIL_MAILER=log`
  olduğu için `forgot-password` akışı e-postayı `storage/logs/laravel.log`'a
  yazar; kullanıcı hiçbir zaman göremez. Bu nedenle kilitli hesaplar için
  gerçek kurtarma yolu admin panelindeki `admin.users.password` ucudur
  (bkz. §5, `UserManagementController::resetPassword` docblock'u).

---

## 3. Yetki modeli

### 3.1 Roller

`User` modelinin `role` kolonu üç değer alır (`app/Models/User.php:18`):
`'admin' | 'user' | 'observer'`. `isAdmin()` yardımcı metodu
`role === 'admin'` kontrolüdür (`app/Models/User.php:105-108`).

### 3.2 Gate'ler (model'e bağlı olmayan, `app/Providers/AppServiceProvider.php`)

| Gate | Kural | Tanım |
|---|---|---|
| `create-sprint` | yalnızca admin | `app/Providers/AppServiceProvider.php:93-95` |
| `assign-tasks` | yalnızca admin | `app/Providers/AppServiceProvider.php:98-100` |
| `manage-users` | admin **veya** `role === 'observer'` (gözlemci sayfayı görebilir, `ObserverMiddleware` işlem yapmasını engeller) | `app/Providers/AppServiceProvider.php:104-106` |
| `create-task` | `role !== 'observer'` (admin veya user) | `app/Providers/AppServiceProvider.php:110-112` |
| `complete-task` | argümansız çağrıldığında `CardPolicy::completeTask($user, null)`'a devreder (bkz. altta) | `app/Providers/AppServiceProvider.php:126-128` |

`create-sprint` adı tarihseldir ama sprint yönetiminin **dört** ucunu
(`store`/`update`/`destroy`/`updateStatus`) tek başına korur; kod yorumunda
açıkça belirtildiği gibi `sprints.user_id` (oluşturan) bu kararda rol
oynamaz — sahiplik tabanlı sprint yetkisi `docs/adr/0012` ile reddedildi.

### 3.3 Policy'ler (model'e bağlı, `app/Policies/`)

Laravel'in isim kuralına dayalı otomatik keşfi kullanılıyor
(`App\Models\{X}` → `App\Policies\{X}Policy`); depoda ayrı bir
`$policies` haritası (AuthServiceProvider) yok.

| Policy | Ability | Kural | Kaynak |
|---|---|---|---|
| `CardPolicy` | `editTask` | admin **veya** kartı oluşturan, **ve** `role !== 'observer'` | `app/Policies/CardPolicy.php:21-24`, `:62-65` |
| `CardPolicy` | `deleteTask` | `editTask` ile aynı kural | `app/Policies/CardPolicy.php:29-32` |
| `CardPolicy` | `completeTask($user, ?$card)` | observer asla; admin veya `$card === null` her zaman; diğerleri yalnızca karta atanmışsa veya oluşturmuşsa | `app/Policies/CardPolicy.php:44-56` |
| `ConversationPolicy` | `view` | kullanıcı konuşmanın iki tarafından biri | `app/Policies/ConversationPolicy.php:25-28` |
| `ConversationPolicy` | `sendMessage` | aynı kural | `app/Policies/ConversationPolicy.php:33-36` |
| `ConversationPolicy` | `markAsRead` | aynı kural | `app/Policies/ConversationPolicy.php:41-44` |
| `NotificationPolicy` | `markAsRead` | `notification.user_id === user.id` | `app/Policies/NotificationPolicy.php:21-24` |
| `SprintFilePolicy` | `viewVault($user, $sprint)` | kullanıcı sprintin görevlerinden birine atanmış | `app/Policies/SprintFilePolicy.php:41-44` |
| `SprintFilePolicy` | `view($user, $file)` (indirme) | `viewVault` ile aynı kural, `Response::deny(...)` mesajıyla | `app/Policies/SprintFilePolicy.php:49-54` |
| `SprintFilePolicy` | `create($user, $sprint)` (yükleme) | sprint `status === 'active'` **ve** `viewVault` | `app/Policies/SprintFilePolicy.php:59-68` |
| `SprintFilePolicy` | `delete($user, $file)` | sprint `status === 'active'` **ve** yalnızca yükleyen (`file.user_id === user.id`) | `app/Policies/SprintFilePolicy.php:73-82` |

### 3.4 Hangi rota hangi kapıdan geçiyor

Kontrolör düzeyinde çağrılan `Gate::authorize(...)` / `Gate::allows(...)`
çağrıları rota tablosunda (§4) "Yetki" sütununda ayrıca listelenir. Özetle:

- Sprint yönetimi (store/update/destroy/updateStatus) → `create-sprint`
  (`app/Http/Controllers/SprintController.php:93`, `:108`, `:122`, `:138`).
- Görev oluşturma → `create-task` (`app/Http/Controllers/SprintController.php:148`).
- Görev düzenleme/silme → `edit-task`/`delete-task` policy ability'leri,
  argüman kart (`app/Http/Controllers/SprintController.php:160`, `:171`, `:224`).
- Göreve kullanıcı atama → `assign-tasks` (`app/Http/Controllers/SprintController.php:191`).
- Görev durumu geçişi → `complete-task` (`app/Http/Controllers/SprintController.php:260`).
- **`joinTask` bir `Gate` çağrısı taşımıyor, ama bu bir yetki açığı
  değil**: `SprintController::joinTask()`
  (`app/Http/Controllers/SprintController.php:231-239`) hiçbir
  `Gate::authorize`/`Gate::allows` çağırmıyor, ama işlem çağıranı
  (`$request->user()`) karta ekliyor — istemcinin seçebileceği bir hedef
  kullanıcı parametresi yok, yani bir kullanıcı yalnızca **kendini**
  katabilir, başkasını değil. Gerçek risk bir yetkilendirme boşluğu değil,
  bir **veri bütünlüğü** sorunu: `App\Actions\Tasks\JoinTaskAction::__invoke()`
  (`app/Actions/Tasks/JoinTaskAction.php:26-33`) katılımla birlikte
  `SkillProgressionService::grantStarterSkills()`'i çağırıyor, yani bir
  kullanıcı kendi atanmadığı herhangi bir göreve katılarak o görevin
  sprintinin gerektirdiği yetenekleri kendi profiline başlangıç
  seviyesinde kazandırabiliyor — bu yetenekler daha sonra öneri motoruna
  giden `roster` gövdesini besliyor (§6.3,
  `app/Services/AiEngine/RecommendationPayloadBuilder.php:101-126`).
  Ayrıntı için "Kod tutarsızlıkları" bölümüne bakınız.
- Admin panel (kullanıcı/skill/badge CRUD, parola sıfırlama) → tamamı
  `manage-users` (`UserManagementController.php` — her metotta ilk satır).
- Vault (Dropbox) → `SprintFilePolicy` ability'leri (`app/Http/Controllers/DropboxController.php:31`,
  `:55`, `:101`, `:138`).
- Chat → `ConversationPolicy` ability'leri (`app/Http/Controllers/ChatController.php:106`, `:146`).
- Bildirim okundu işaretleme → `NotificationPolicy::markAsRead`
  (`app/Http/Controllers/NotificationController.php:25`).

---

## 4. Rota tablosu

Middleware sütunundaki `[auth-grubu]` kısaltması `['auth', 'auth.session',
'verified']` (`routes/web.php:46`) anlamına gelir; tüm bu grubun altındaki
rotalar ayrıca global middleware'leri de taşır: `AssignRequestId` (prepend,
tüm uygulama), ve `web` grubu varsayılanları + `HandleInertiaRequests` +
`ObserverMiddleware` + `AddLinkHeadersForPreloadedAssets`
(`bootstrap/app.php:51-61`).

**`redirect` tipindeki uçların çoğu `back()->with('message'|'error'|'success',
...)` ile bir oturum flash mesajı bırakır** (örn.
`app/Http/Controllers/Admin/UserManagementController.php:99`,
`app/Http/Controllers/DropboxController.php:88`). Bu değer **istemciye
ulaşmaz**: `HandleInertiaRequests::share()`
(`app/Http/Middleware/HandleInertiaRequests.php:30-74`) yalnızca `auth`
paylaşır ve üst sınıfın `share()`'i (`Inertia\Middleware::share()`) yalnızca
`errors` ekler — ikisi de klasik Laravel `session('message'|'error'|
'success')` değerini okuyup bir Inertia prop'una çevirmez, hiçbir controller
da bunu elle yapmaz (grep ile doğrulandı). Bu yüzden bu flash mesajları
yalnızca ham Laravel oturumunda durur, sayfa prop'u olarak asla görünmez —
tek istisna admin parola sıfırlama akışı: o, kendi özel oturum anahtarını
(`UserManagementController::PASSWORD_RESET_FLASH`) `index()` içinde elle
okuyup `passwordReset` adlı ayrı bir prop olarak geçiriyor
(`app/Http/Controllers/Admin/UserManagementController.php:70`).

### 4.1 Genel

| Method | URI | Ad | Controller@Action | Middleware | Tip |
|---|---|---|---|---|---|
| GET | `/` | — | closure (`routes/web.php:18`) | web | Inertia |

### 4.2 Auth (`routes/auth.php`, dış sarmalayıcı: `auth.session`)

| Method | URI | Ad | Controller@Action | Middleware | Tip |
|---|---|---|---|---|---|
| GET | `login` | `login` | `Auth\AuthenticatedSessionController@create` | guest, auth.session | Inertia |
| POST | `login` | — | `Auth\AuthenticatedSessionController@store` | guest, auth.session | redirect |
| GET | `forgot-password` | `password.request` | `Auth\PasswordResetLinkController@create` | guest, auth.session | Inertia |
| POST | `forgot-password` | `password.email` | `Auth\PasswordResetLinkController@store` | guest, auth.session | redirect |
| GET | `reset-password/{token}` | `password.reset` | `Auth\NewPasswordController@create` | guest, auth.session | Inertia |
| POST | `reset-password` | `password.store` | `Auth\NewPasswordController@store` | guest, auth.session | redirect |
| GET | `verify-email` | `verification.notice` | `Auth\EmailVerificationPromptController` | auth, auth.session | Inertia (doğrulanmamışsa) / redirect (doğrulanmışsa) |
| GET | `verify-email/{id}/{hash}` | `verification.verify` | `Auth\VerifyEmailController` | auth, auth.session, **signed**, `throttle:6,1` | redirect |
| POST | `email/verification-notification` | `verification.send` | `Auth\EmailVerificationNotificationController@store` | auth, auth.session, `throttle:6,1` | redirect |
| GET | `confirm-password` | `password.confirm` | `Auth\ConfirmablePasswordController@show` | auth, auth.session | Inertia |
| POST | `confirm-password` | — | `Auth\ConfirmablePasswordController@store` | auth, auth.session | redirect |
| PUT | `password` | `password.update` | `Auth\PasswordController@update` | auth, auth.session | redirect |
| POST | `logout` | `logout` | `Auth\AuthenticatedSessionController@destroy` | auth, auth.session | redirect |

### 4.3 Sprint & Görevler (`[auth-grubu]`)

| Method | URI | Ad | Controller@Action | Yetki | Tip |
|---|---|---|---|---|---|
| GET | `/sprints` | `sprints.index` | `SprintController@index` | — (yalnızca oturum) | Inertia |
| POST | `/sprints` | — | `SprintController@store` | `create-sprint` | redirect |
| PUT | `/sprints/{sprint}` | — | `SprintController@update` | `create-sprint` | redirect |
| DELETE | `/sprints/{sprint}` | — | `SprintController@destroy` | `create-sprint` | redirect |
| PUT | `/sprints/{sprint}/status` | — | `SprintController@updateStatus` | `create-sprint` | redirect |
| POST | `/sprints/{sprint}/tasks` | — | `SprintController@storeTask` | `create-task` | redirect |
| PUT | `/tasks/{card}` | — | `SprintController@updateTask` | `edit-task` (policy, kart) | redirect |
| DELETE | `/tasks/{card}` | — | `SprintController@destroyTask` | `delete-task` (policy, kart) | redirect |
| POST | `/tasks/{card}/join` | `tasks.join` | `SprintController@joinTask` | **yok** — yalnızca kendini atar, veri bütünlüğü notu bkz. §3.4 | redirect |
| PATCH | `/tasks/{card}/toggle-completion` | — | `SprintController@toggleTaskCompletion` | `complete-task` (policy, kart) | redirect |
| POST | `/tasks/{card}/assign` | `tasks.assign` | `SprintController@assignUserToTask` | `assign-tasks` | redirect |
| PUT | `/tasks/{card}/skills` | `tasks.skills.update` | `SprintController@updateTaskSkills` | `edit-task` (policy, kart) | redirect |

### 4.4 Profil (`[auth-grubu]`)

| Method | URI | Ad | Controller@Action | Tip |
|---|---|---|---|---|
| GET | `/profile` | `profile.edit` | `ProfileController@edit` | Inertia |
| PATCH | `/profile` | `profile.update` | `ProfileController@update` | redirect |
| DELETE | `/profile` | `profile.destroy` | `ProfileController@destroy` | redirect |
| POST | `/user/avatar` | `profile.avatar.update` | `ProfileController@updateAvatar` | JSON |

### 4.5 Chat (`[auth-grubu]`)

| Method | URI | Ad | Controller@Action | Yetki | Middleware | Tip |
|---|---|---|---|---|---|---|
| GET | `/inbox` | `chat.inbox` | `ChatController@index` | — | — | Inertia |
| GET | `/chat/{receiver}` | `chat.show` | `ChatController@show` | — (herhangi bir kullanıcıyla konuşma açılabilir/oluşturulabilir) | — | Inertia |
| POST | `/chat/{conversation}/message` | `chat.store` | `ChatController@store` | `sendMessage` (policy) | `throttle:30,1` | JSON |
| POST | `/chat/{conversation}/read` | — | `ChatController@markAsRead` | `markAsRead` (policy) | — | JSON |

`ChatController@show`'un ayrı bir `Gate::authorize` taşımaması bir yetki
boşluğu **değil, tasarım gereği gereksiz**: konuşma her zaman oturum
sahibinin kendi `Auth::id()`'si ile rota üzerinde bağlanan `$receiver`
modelinden türetilir (`app/Http/Controllers/ChatController.php:56-69`) —
istemcinin manipüle edebileceği bir konuşma ID'si yok, dolayısıyla kullanıcı
yalnızca kendisinin tarafı olduğu bir konuşmaya ulaşabilir veya onu
oluşturabilir. "Herhangi bir kullanıcı başka herhangi bir kullanıcıyla DM
başlatabilir" bu tür bir ekip aracında olağan davranıştır, bir IDOR
değildir — Faz 0.5'teki chat IDOR düzeltmesi konuşmayı **ID ile okumayı**
hedefliyordu (farklı bir rota/senaryo), burada tamperlenebilir bir ID yok.
Konuşma oluşturulduktan sonraki her işlem (mesaj gönderme, okundu
işaretleme) ayrıca `ConversationPolicy` ile korunuyor.

### 4.6 Vault / Dropbox (`[auth-grubu]`)

| Method | URI | Ad | Controller@Action | Yetki | Middleware | Tip |
|---|---|---|---|---|---|---|
| GET | `/dropbox` | `dropbox.index` | `DropboxController@index` | `SprintFilePolicy::accessibleSprints` (satır içi filtre) | — | Inertia |
| POST | `/dropbox/{sprint}` | `dropbox.store` | `DropboxController@store` | `create` (`SprintFile`, policy) | — | redirect |
| GET | `/dropbox/file/{file}/download` | `dropbox.download` | `DropboxController@download` | `view` (policy) | `throttle:30,1` | file download |
| DELETE | `/dropbox/file/{file}` | `dropbox.destroy` | `DropboxController@destroy` | `delete` (policy) | — | redirect |

### 4.7 Admin panel (`[auth-grubu]`, tamamı `manage-users`)

| Method | URI | Ad | Controller@Action | Middleware | Tip |
|---|---|---|---|---|---|
| GET | `/admin/users` | `admin.users` | `Admin\UserManagementController@index` | — | Inertia |
| POST | `/admin/users` | `admin.users.store` | `Admin\UserManagementController@store` | — | redirect |
| PUT | `/admin/users/{user}/role` | `admin.users.role` | `Admin\UserManagementController@updateRole` | — | redirect |
| DELETE | `/admin/users/{user}` | `admin.users.destroy` | `Admin\UserManagementController@destroy` | — | redirect |
| POST | `/admin/users/{user}/password` | `admin.users.password` | `Admin\UserManagementController@resetPassword` | `throttle:10,1` | redirect |
| POST | `/admin/skills` | `admin.skills.store` | `Admin\UserManagementController@storeSkill` | — | redirect |
| DELETE | `/admin/skills/{skill}` | `admin.skills.destroy` | `Admin\UserManagementController@destroySkill` | — | redirect |
| POST | `/admin/users/{user}/skills` | `admin.users.skills` | `Admin\UserManagementController@syncSkills` | — | redirect |
| POST | `/admin/badges` | `admin.badges.store` | `Admin\UserManagementController@storeBadge` | — | redirect |
| DELETE | `/admin/badges/{badge}` | `admin.badges.destroy` | `Admin\UserManagementController@destroyBadge` | — | redirect |
| POST | `/admin/users/{user}/badges` | `admin.users.badges` | `Admin\UserManagementController@syncBadges` | — | redirect |

### 4.8 Bildirimler (`[auth-grubu]`)

| Method | URI | Ad | Controller@Action | Yetki | Tip |
|---|---|---|---|---|---|
| POST | `/notifications/{id}/read` | `notifications.read` | `NotificationController@markAsRead` | `markAsRead` (policy, ikinci savunma katmanı — birincisi `$user->notifications()->findOrFail()` sorgusu) | redirect |
| POST | `/notifications/mark-all-read` | `notifications.mark-all-read` | `NotificationController@markAllAsRead` | — (yalnızca `Auth::user()`'ın kendi ilişkisi üzerinden toplu update) | redirect |

### 4.9 AI Insights / Talent Matrix / Dashboard / Workspaces (`[auth-grubu]`, `App\Http\Controllers\Api\*`)

Bu dört controller `Api\` ad alanında yaşıyor ama **JSON değil, Inertia sayfa
yanıtı** döndürüyor — ad alanı yalnızca tarihsel/organizasyonel, gerçek
sürümlenmiş JSON API `/api/v1/*` altındadır (§4.10).

| Method | URI | Ad | Controller@Action | Tip |
|---|---|---|---|---|
| GET | `/ai-insights` | `ai.index` | `Api\AiInsightsController@index` | Inertia |
| GET | `/talent-matrix` | `talent-matrix.index` | `Api\TalentMatrixController@index` | Inertia |
| GET | `/workspaces` | `workspaces.index` | `Api\WorkspaceController@index` | Inertia |
| GET | `/user-profile/{id}` | `user.profile` | `UserController@show` | Inertia |
| GET | `/dashboard` | `dashboard` | closure (`routes/web.php:48`) | Inertia |

**Kullanımdan kaldırılmış (deprecated) uçlar** — geriye dönük uyumluluk için
duruyor, zarfsız/eski gövde şekli bilinçli olarak korunuyor, yanıtlar
`Deprecation: true` + `Link: <...>; rel="successor-version"` başlığı taşır:

| Method | URI | Ad | Controller@Action | Yerini alan | Tip |
|---|---|---|---|---|---|
| GET | `/dashboard-stats` | — | `Api\DashboardController@legacyIndex` | `GET /api/v1/dashboard` | JSON (zarfsız) |
| GET | `/api/dashboard` | `api.dashboard` | `Api\DashboardController@legacyIndex` | `GET /api/v1/dashboard` | JSON (zarfsız) |
| POST | `/api/ai/recommendations` | `ai.recommendations` | `Api\AiInsightsController@getRecommendations` | `POST /api/v1/ai/recommendations` | JSON (zarfsız, `{"error": "..."}` hata şekli) |

### 4.10 Sürümlenmiş JSON API — `/api/v1/*` (`routes/api.php`, middleware: `web`, `auth`, `verified`; rota adı ön eki `api.v1.`)

| Method | URI | Ad | Controller@Action | Tip |
|---|---|---|---|---|
| GET | `/api/v1/dashboard` | `api.v1.dashboard` | `Api\DashboardController@index` | JSON |
| POST | `/api/v1/ai/recommendations` | `api.v1.ai.recommendations` | `Api\AiInsightsController@store` | JSON |

### 4.11 Health (`bootstrap/app.php`, middleware yok)

| Method | URI | Ad | Controller@Action | Tip |
|---|---|---|---|---|
| GET | `/health` | `health` | `HealthController` (`__invoke`) | JSON |

`GET /health`, `bootstrap/app.php:24-49` içinde **`web` middleware
grubunun dışında**, ayrı bir `Route::middleware('web')->prefix(...)` bloğu
DIŞINDA tanımlanır — kasıtlı olarak: `web` bir Redis-destekli oturum açar,
Redis öldüğünde uç kendisi cevap veremez hâle gelirdi. `throttle:` de yok,
aynı gerekçeyle (hız sınırlayıcı da aynı cache deposuna dayanıyor).
Kimlik doğrulama gerektirmez; ayrıntı §8 ve §9.

Laravel'in kendi `/up` ucu da ayrıca vardır (`health: '/up'` parametresi,
`bootstrap/app.php:15`) ama bu, uygulama kodunun değil frameworkün kendi
"liveness" probudur; hiçbir özel mantık taşımaz ve bu belgenin kapsamı
dışındadır.

### 4.12 Rota sayısı özeti

Toplam **62** rota kaydı (framework'ün kendi `/up`'ı hariç):

| Tip | Adet |
|---|---|
| Inertia | 16 (+1 koşullu: `verify-email`, doğrulanmışsa redirect'e düşer) |
| JSON | 9 |
| redirect | 35 |
| file download | 1 |
| **Toplam** | **62** |

---

## 5. JSON uçları

Bu bölüm yalnızca §1'de tanımlanan **gerçek JSON uçlarını** kapsar — Inertia
sayfa rotalarının `X-Inertia` isteğindeki JSON gövdesi burada değildir.

### 5.1 `GET /api/v1/dashboard`

- **Middleware:** `web`, `auth`, `verified`.
- **İstek gövdesi:** yok.
- **Yanıt:** `App\Http\Resources\DashboardStatsResource`. Gövde **`data`
  anahtarının altında sarmalanır** — `JsonResource::$wrap` varsayılanı
  `'data'`dır ve tek bir `JsonResource` döndürüldüğünde de uygulanır (yalnızca
  koleksiyonlara özgü değildir). Bu, testle sabitlenmiştir:
  `tests/Feature/ApiContractTest.php:61` —
  `$this->assertSame(['data'], array_keys($response->json()));` — gövdenin
  kökünde yalnızca `data` anahtarı olduğunu doğruluyor. Alanlar
  (`app/Http/Resources/DashboardStatsResource.php:31-47`) bu anahtarın
  altında yaşar:

```json
{
  "data": {
    "skill_match_rate": 0,
    "avg_complexity": 0,
    "bottleneck_alerts": 0,
    "global_synergy": 0,
    "skill_balance": "0/10",
    "efficiency_data": [],
    "tasks": [],
    "smart_suggestion": null,
    "active_sprints_list": [],
    "active_sprints": 0,
    "dbTalent": [],
    "notifications": [],
    "search_tasks": [],
    "search_users": [],
    "search_sprints": []
  }
}
```

  Gerçek değerler `App\Services\Dashboard\DashboardStatsService::build()`
  tarafından hesaplanır ve kullanıcı bazlı önbelleğe alınır
  (`App\Services\Dashboard\DashboardCache`,
  `app/Http/Controllers/Api/DashboardController.php:63-72`); bu belge yalnızca **zarfın alan
  adlarını ve tiplerini** doğruluyor, iç hesaplama mantığını değil (o
  servisin kendi dosyasında belgelenmelidir, bu görevin kapsamı dışında).
- **Hata biçimi:** RFC 7807 problem+json — bkz. §8.

### 5.2 `POST /api/v1/ai/recommendations`

- **Middleware:** `web`, `auth`, `verified`.
- **İstek gövdesi** (`Api\AiInsightsController::validateRecommendationRequest`,
  `app/Http/Controllers/Api/AiInsightsController.php:392-399`):

  | Alan | Kural |
  |---|---|
  | `task_description` | `required|string|min:5` |
  | `card_id` | `sometimes|nullable|integer|exists:cards,id` |
  | `max_candidates` | `sometimes|nullable|integer|min:1|max:50` |

```json
{
  "task_description": "React ile bir dashboard bileşeni yazılacak.",
  "card_id": 42,
  "max_candidates": 10
}
```

- **Yanıt:** `App\Http\Resources\AiRecommendationResource`
  (`app/Http/Resources/AiRecommendationResource.php:19-37`). §5.1'deki ile
  aynı sebeple gövde `data` altında sarmalanır — ikinci pin:
  `tests/Feature/ApiContractTest.php:75` —
  `$this->assertSame(['data'], array_keys($response->json()));`, ayrıca
  `:74`'teki `assertJsonStructure(['data' => ['recommendations']])`:

```json
{
  "data": {
    "recommendations": [
      {
        "user_id": 7,
        "name": "Örnek Kullanıcı",
        "match_score": 82.5,
        "matched_skills": ["react"],
        "explanation": {
          "matched_skills": [
            { "name": "react", "user_level": 4, "required_level": 3, "fresh": true }
          ],
          "missing_skills": [],
          "components": {
            "coverage": 1.0,
            "proficiency_fit": 0.9,
            "freshness": 1.0,
            "text_sim": 0.4
          }
        },
        "badges": ["🛡️ Rookie", "🌱 Fast Learner"]
      }
    ],
    "recommendation_id": "00000000-0000-4000-8000-000000000000"
  }
}
```

  `explanation` ve üstündeki alanlar `ai-engine`'in `Recommendation` şemasından
  gelir (§6.4); `badges` Laravel tarafında eklenir
  (`app/Http/Controllers/Api/AiInsightsController.php:483-501`); `recommendation_id`, gösterim
  kaydının (`recommendation_events` tablosu) korelasyon uuid'idir — yazma
  başarısız olursa `null` gider, ana işlemi bozmaz
  (`RecommendationEventLogger::impression`,
  `app/Services/AiEngine/RecommendationEventLogger.php:81-88`).
- **Durum kodları:** `ai-engine`'e ulaşılamazsa veya devre kesici açıksa
  `500 "AI Server Down."`; motor 4xx/5xx dönerse `502 "FastAPI server is
  not responding."` (`app/Http/Controllers/Api/AiInsightsController.php:450-458`) — bu iki durum
  `HttpException` fırlatır ve `bootstrap/app.php`'deki `ProblemDetails`
  render'ı tarafından RFC 7807'ye çevrilir (§8). Doğrulama hatası `422`.

### 5.3 `POST /api/ai/recommendations` (kullanımdan kaldırıldı)

Aynı doğrulama ve aynı skorlama akışını kullanır (`recommend()` private
metodu paylaşılır, `app/Http/Controllers/Api/AiInsightsController.php:418-526`) ama:

- Yanıt gövdesi **zarfsız** — doğrudan `$payload` dizisi (yukarıdaki
  `recommendations`/`recommendation_id` alanları aynı isimlerle ama
  `AiRecommendationResource` sarmalaması olmadan).
- Hata gövdesi RFC 7807 değil, düz `{"error": "<mesaj>"}`
  (`app/Http/Controllers/Api/AiInsightsController.php:283-295`).
- Her iki durumda da yanıt `Deprecation: true` ve
  `Link: </api/v1/ai/recommendations>; rel="successor-version"` başlığı taşır.

### 5.4 `GET /dashboard-stats`, `GET /api/dashboard` (kullanımdan kaldırıldı)

`Api\DashboardController::legacyIndex()` aynı `buildStats()` çıktısını
zarfsız döner + aynı `Deprecation`/`Link` başlıkları
(`app/Http/Controllers/Api/DashboardController.php:37-49`).

### 5.5 `POST /user/avatar`

- **Middleware:** `[auth-grubu]`.
- **İstek gövdesi:** `multipart/form-data`, `avatar` alanı —
  `required|image|mimes:jpeg,png,jpg,webp|max:2048` (KB)
  (`app/Http/Controllers/ProfileController.php:54-56`).
- **Başarı yanıtı (200):**

```json
{
  "message": "avatar successfully updated!",
  "avatar_url": "http://.../storage/avatars/<hash>.jpg"
}
```

- **Dosya yoksa (400):** `{"message": "not found."}`
  (`app/Http/Controllers/ProfileController.php:80`) — standart Laravel 422 doğrulama hatasından
  farklı olarak burada elle üretilen düz bir 400 gövdesi.

### 5.6 `POST /chat/{conversation}/message`

- **Middleware:** `[auth-grubu]`, `throttle:30,1`.
- **Yetki:** `Gate::authorize('sendMessage', $conversation)`.
- **İstek gövdesi:** `body` — `required|string|max:5000`
  (`app/Http/Controllers/ChatController.php:150`).
- **Yanıt (200):**

```json
{
  "id": 123,
  "conversation_id": 45,
  "sender_id": 7,
  "body": "merhaba",
  "read_at": null,
  "created_at": "2026-08-30T12:00:00.000000Z",
  "sender": { "id": 7, "name": "..." }
}
```

  Yanıtla eş zamanlı olarak `MessageSent` özel kanala (`chat.{conversationId}`)
  ve alıcıya `NewNotification` özel kanala (`user.{id}`) broadcast edilir
  (§7).

### 5.7 `POST /chat/{conversation}/read`

- **Middleware:** `[auth-grubu]`.
- **Yetki:** `Gate::authorize('markAsRead', $conversation)`.
- **İstek gövdesi:** yok.
- **Yanıt (200), hiçbir şey güncellenmediyse:**

```json
{ "success": true, "updated": 0, "read_at": null }
```

- **Yanıt (200), güncellendiyse:**

```json
{ "success": true, "updated": 3, "read_at": "2026-08-30T12:00:00.000000Z" }
```

  İkinci durumda `MessagesRead` özel kanala broadcast edilir (§7).

### 5.8 `GET /health`

Bkz. §9 (rate limit yok) ve aşağıdaki örnek:

```json
{
  "status": "ok",
  "request_id": "b3f5...-uuid-veya---",
  "checks": {
    "database": { "status": "ok", "critical": true, "duration_ms": 4.2 },
    "cache": { "status": "ok", "critical": true, "duration_ms": 1.1 },
    "queue": { "status": "ok", "critical": false, "duration_ms": 0.8 },
    "ai_engine": { "status": "ok", "critical": false, "duration_ms": 12.4 }
  }
}
```

`status`: `"ok"` (tümü sağlıklı), `"degraded"` (kritik olmayan bir bağımlılık
düşük, HTTP 200) veya `"down"` (kritik bir bağımlılık düşük, HTTP 503)
(`app/Http/Controllers/HealthController.php:94`, `:106`). Her `checks[*].status` değeri `ok` /
`down` / `timeout` olabilir. Yanıt asla sürücü adı, hostname veya istisna
mesajı içermez — bunlar yalnızca sunucu logunda, bu isteğin `request_id`'si
altında yazılır (`app/Http/Controllers/HealthController.php:22-47`, `:316-319`).

---

## 6. ai-engine sözleşmesi

Kaynak: `docs/adr/0003-ai-servisi-hmac-guvenlik-modeli.md`,
`app/Services/AiEngine/AiEngineClient.php`,
`ai-engine/app/middleware/hmac_auth.py`, `ai-engine/app/core/security.py`,
`ai-engine/app/core/constants.py`, `ai-engine/app/schemas/matching.py`.

### 6.1 İmza protokolü

```
signing_string = "{X-Timestamp}" + "." + <ham_istek_govdesi>
X-Signature    = "sha256=" + hex(HMAC_SHA256(AI_ENGINE_SECRET, signing_string))
```

- `X-Timestamp`: unix saniye, tam sayı, **string** olarak gönderilir
  (`app/Services/AiEngine/AiEngineClient.php:182-185`).
- İmzalanan gövde **tam olarak bir kez** encode edilir
  (`json_encode(..., JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES |
  JSON_UNESCAPED_UNICODE)`, `app/Services/AiEngine/AiEngineClient.php:64`) ve `Http::withBody()` ile
  yeniden serileştirilmeden gönderilir — bu yüzden Python tarafı saf ASGI
  middleware'dir (`BaseHTTPMiddleware` gövdeyi replay edemez,
  `ai-engine/app/middleware/hmac_auth.py:1-7`).
- **Tolerans: ±300 saniye**, iki yönde de (`ai-engine/app/core/config.py:52`,
  varsayılan `signature_tolerance_seconds=300`;
  `ai-engine/app/core/security.py:73-75`).
- **Sır boşsa Laravel imza başlıklarını hiç göndermez**
  (`app/Services/AiEngine/AiEngineClient.php:181-186`); motor da sır boşsa her imzalı isteği 401
  ile reddeder ve `/healthz`'de `signing_secret_configured: false` raporlar
  (`ai-engine/app/core/security.py:61-62`, `ai-engine/app/routers/health.py:44`).
- **401 gövdesi hiçbir zaman nedeni söylemez** — sabit
  `{"detail": "Unauthorized"}` (`ai-engine/app/middleware/hmac_auth.py:24`, `:63`). Gerçek neden
  (`SignatureError` enum'ı: `MISSING_SECRET`, `MISSING_TIMESTAMP`,
  `MALFORMED_TIMESTAMP`, `STALE_TIMESTAMP`, `MISSING_SIGNATURE`,
  `MALFORMED_SIGNATURE`, `MISMATCH` — `ai-engine/app/core/security.py:24-38`) yalnızca motorun
  kendi logunda tutulur.
- **Gövde boyutu üst sınırı:** `MAX_SIGNED_BODY_BYTES = 8 MiB`
  (`ai-engine/app/middleware/hmac_auth.py:28`); aşımda `413 {"detail": "Payload Too Large"}`
  (`ai-engine/app/middleware/hmac_auth.py:46`).
- **İmzasız (unsigned) yollar:** `/healthz`, `/docs`,
  `/docs/oauth2-redirect`, `/redoc`, `/openapi.json`
  (`ai-engine/app/core/constants.py:25-33`).

### 6.2 Laravel → ai-engine gönderilen HTTP başlıkları

| Başlık | Ne zaman |
|---|---|
| `Accept: application/json` | her zaman |
| `X-Request-Id` | her zaman — `App\Logging\RequestId::get()`, gelen istekten devralınır ya da üretilir (`app/Logging/RequestId.php:99-102`, `app/Services/AiEngine/AiEngineClient.php:169-174`) |
| `X-Timestamp`, `X-Signature` | yalnızca `AI_ENGINE_SECRET` boş değilse (`app/Services/AiEngine/AiEngineClient.php:181-186`) |
| `Content-Type: application/json` | `withBody($body, 'application/json')` ile (`app/Services/AiEngine/AiEngineClient.php:156`) |

`GET /healthz` çağrısı (Laravel'in `/health` ucundan) **bilerek imzasız**
gönderilir, yalnızca `Accept` ve `X-Request-Id` taşır
(`app/Http/Controllers/HealthController.php:278-284`) — gerekçe §9.

### 6.3 `POST /api/recommend-user`

- **Kaynak:** `ai-engine/app/routers/matching.py:19-48`.
- **İstek şeması** iki şekli kabul eder (`ai-engine/app/schemas/matching.py`):
  - **legacy:** `{"task_description": "...", "users": [{"id":1,"name":"Ada","skills":["react","javascript"]}]}`
  - **current (Laravel'in fiilen gönderdiği):**
    `{"task": {"description": "...", "complexity_level": null|int,
    "required_skills": [{"skill_id":int|null,"name":str,
    "min_required_level":int|null}]}, "users": [{"id":int,"name":str,
    "skills":[{"id":int|null,"name":str,"proficiency_level":int|null,
    "expires_at":datetime|null,"tasks_completed":int|null}],
    "badges":[{"name":str,"expires_at":datetime|null}]}],
    "max_candidates": int|null}`
  - `task` ve `task_description` içinden en az biri **zorunlu**; ikisi de
    verilirse `task.description` kazanır
    (`ai-engine/app/schemas/matching.py:119-136`).
  - Sabit tavanlar (Pydantic tarafından reddedilir, 422): `users` en fazla
    `MAX_USERS = 1000`, kullanıcı başına `skills`/`badges` en fazla
    `MAX_SKILLS_PER_USER = 500`, görev açıklaması en fazla
    `MAX_TASK_DESCRIPTION_CHARS = 20000` (`ai-engine/app/schemas/matching.py:38-40`).
  - Bilinmeyen alanlar reddedilmez, **yok sayılır**
    (`model_config = ConfigDict(extra="ignore")`, `ai-engine/app/schemas/matching.py:50`) — Laravel
    istemcisi ile motor bağımsız sürümlenir.
  - `Laravel'in gönderdiği gerçek gövde` `RecommendationPayloadBuilder::build()`
    tarafından üretilir (`app/Services/AiEngine/RecommendationPayloadBuilder.php:56-67`).
- **Yanıt şeması (`RecommendResponse`, `ai-engine/app/schemas/matching.py:196-209`)** — alan
  **sırası sözleşmenin parçasıdır:

```json
{
  "task": "React ile bir dashboard bileşeni yazılacak.",
  "engine": "Skill Coverage + Proficiency + Freshness + TF-IDF",
  "weights": { "coverage": 0.4, "proficiency_fit": 0.3, "freshness": 0.2, "text_sim": 0.1 },
  "required_skills": ["react"],
  "recommendations": [
    {
      "user_id": 7,
      "name": "Ada",
      "match_score": 82.5,
      "matched_skills": ["react"],
      "explanation": {
        "matched_skills": [{ "name": "react", "user_level": 4, "required_level": 3, "fresh": true }],
        "missing_skills": [],
        "components": { "coverage": 1.0, "proficiency_fit": 0.9, "freshness": 1.0, "text_sim": 0.4 }
      }
    }
  ]
}
```

  `weights` örnek değerleri gösterim amaçlıdır; gerçek ağırlıklar
  `ai-engine/app/services/scoring.py`'de tanımlıdır ve bu görevin kapsamı
  dışındadır. **Aday yoksa** yanıt yalnızca `{"recommendations": []}`
  olur — `task`/`engine`/`weights`/`required_skills` tamamen düşer, testle
  sabitlenmiş bir asimetridir (`ai-engine/app/schemas/matching.py:199-203`).
- `match_score` **0-100 arası bir uyum endeksidir, bir olasılık değildir**
  (`ai-engine/app/schemas/matching.py:184-187`).

### 6.4 `GET /healthz` (imzasız)

`ai-engine/app/routers/health.py:20-45`:

```json
{
  "status": "ok",
  "engine": "Skill Coverage + Proficiency + Freshness + TF-IDF",
  "engine_version": "3c.0",
  "uptime_seconds": 123.456,
  "taxonomy": { "loaded": true, "concepts": 42, "surface_forms": 118, "domains": 4, "path": "/app/data/skill_aliases.yaml" },
  "signing_secret_configured": true
}
```

### 6.5 Laravel istemci tarafı dayanıklılık (`AiEngineClient` + `CircuitBreaker`)

Config kaynağı `config/services.php:38-70`:

| Ayar | Varsayılan | Env |
|---|---|---|
| Timeout | 5 sn | `AI_ENGINE_TIMEOUT` |
| Retry — toplam deneme | 3 (1 asıl + 2 tekrar) | `AI_ENGINE_RETRY_TIMES` |
| Retry — taban gecikme | 200 ms (üstel: 200→400ms, +%25'e kadar jitter) | `AI_ENGINE_RETRY_BASE_DELAY_MS` |
| Devre kesici — eşik | 5 art arda geçici hata (→ toplam 15 deneme) | `AI_ENGINE_CB_THRESHOLD` |
| Devre kesici — soğuma | 30 sn, sonra tek bir "yarı-açık" deneme | `AI_ENGINE_CB_COOLDOWN` |

Yalnızca **geçici** hatalarda (bağlantı hatası, timeout, 5xx) yeniden denenir
ve devre kesici beslenir; **4xx kalıcı kabul edilir**, retry yapılmaz, devre
kesici de beslenmez — imza reddi veya sözleşme hatası beklemekle düzelmez
(`app/Services/AiEngine/AiEngineClient.php:112-124`, `docs/adr/0003-ai-servisi-hmac-guvenlik-modeli.md:97-100`).

---

## 7. Broadcast kanalları

Taşıma: Laravel Reverb (Pusher protokolü uyumlu), oturum çerezi
`Broadcast::routes(['middleware' => ['web']])` ile `/broadcasting/auth`
üzerinden doğrulanır (`routes/channels.php:17`).

| Kanal | Tip | Yetkilendirme | Kaynak | Yayınlanan olay(lar) |
|---|---|---|---|---|
| `chat.{conversationId}` | private | `Gate::forUser($user)->allows('view', $conversation)` — `ConversationPolicy::view`; conversation yoksa veya kullanıcı yoksa `false` (500 değil, sessiz ret) | `routes/channels.php:19-27` | `MessageSent` (`app/Events/MessageSent.php:24-29`), `MessagesRead` (broadcastAs: `MessagesRead`, `app/Events/MessagesRead.php:31-36`) |
| `user.{id}` | private | `$user && (string)$user->id === (string)$id` — **bilerek string karşılaştırma**, `(int)` dönüşümü `"12abc"` gibi bir kanalı 12'ye indirger diye kaçınılmış | `routes/channels.php:44-46` | `NewNotification` (broadcastAs: `NewNotification`, `app/Events/NewNotification.php:19-24`) |
| `sprints` | **public** (`Channel`, `PrivateChannel` değil) | yok — herkese açık, `routes/channels.php`'de hiç tanımlı değil (public kanallar yetkilendirme gerektirmez) | `app/Events/SprintUpdated.php:16-19` | `SprintUpdated` (veri taşımaz, yalnızca tetikleyici — istemci olayı alınca ilgili veriyi ayrı bir isteklerle çeker) |

`SprintUpdated`, sprint/görev yazan hemen her uçtan (`store`, `update`,
`destroy`, `updateStatus`, `storeTask`, `updateTask`, `destroyTask`,
`assignUserToTask`) dispatch edilir — tam liste için ilgili controller/action
dosyalarına bakınız; bu belge yalnızca kanalın kendisini ve yetkilendirmesini
doğruluyor.

---

## 8. Hata biçimleri

İki paralel hata protokolü vardır; hangisinin uygulandığı
`App\Exceptions\ProblemDetails::appliesTo()`'ya göre belirlenir
(`app/Exceptions/ProblemDetails.php:78-85`): yol `/api/v1/*` **VE** istek
`X-Inertia` başlığı taşımıyor.

### 8.1 `/api/v1/*` (X-Inertia olmayan) — RFC 7807 `application/problem+json`

Gövde şablonu (`app/Exceptions/ProblemDetails.php:154-173`):

```json
{
  "type": "https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.21",
  "title": "Unprocessable Content",
  "status": 422,
  "detail": "The given data was invalid.",
  "instance": "/api/v1/ai/recommendations",
  "errors": { "task_description": ["The task description field is required."] }
}
```

| Durum | Ne zaman | `detail` |
|---|---|---|
| 422 | `ValidationException` | `"The given data was invalid."` + `errors` haritası (`app/Exceptions/ProblemDetails.php:92-99`) |
| 401 | `AuthenticationException` | `"Unauthenticated."` (`:101-103`) |
| 403 | `AuthorizationException` | istisnanın mesajı veya `"This action is unauthorized."` (`:105-107`) |
| 404 | `ModelNotFoundException` | `"The requested resource does not exist."` (`:109-111`) |
| diğer `HttpExceptionInterface` (405, 409, 429, 502, 503, ...) | route model binding, throttle, vb. | istisnanın kendi mesajı, boşsa başlık metni (`:113-123`, `:141-148`) |
| 500 | yakalanmamış diğer istisnalar | `config('app.debug')` açıksa istisna mesajı, kapalıysa `"An unexpected error occurred."` (`:127-133`) |

`type` alanı bilinen durum kodları için RFC 9110/6585 bölüm linkine gider
(`app/Exceptions/ProblemDetails.php:36-48`), bilinmiyorsa `about:blank`. `Content-Type`
elle `application/problem+json` olarak set edilir (`:170`).

### 8.2 Inertia / klasik web istekleri — Laravel/Inertia varsayılanı

Bu yol için özel bir render eklenmedi (`bootstrap/app.php:60-73`'teki tek
`$exceptions->render(...)` çağrısı yalnızca §8.1'i kapsar), yani Laravel'in
kendi varsayılan davranışı geçerlidir:

- **422 (doğrulama hatası):** Inertia isteklerinde `302` + oturuma flash
  edilen `errors` (Inertia sayfa prop'u olarak istemciye ulaşır); XHR
  olmayan bir form-post'ta da aynı redirect + session flash.
- **401 (`AuthenticationException`):** web guard için `login` rotasına
  redirect.
- **403 (`AuthorizationException`):** Laravel'in varsayılan 403 hata sayfası
  — depoda `resources/views/errors/*.blade.php` altında **özel bir hata
  view'i tanımlı değil** (grep ile doğrulandı), yani framework'ün kendi
  varsayılan şablonu render edilir.
- **404:** aynı şekilde, özel view yok; framework varsayılanı.
- **419 (`TokenMismatchException` — CSRF):** Laravel'in `TITLES` sabitinde
  `"Page Expired"` olarak da tanımlı (`app/Exceptions/ProblemDetails.php:60`) ama bu yalnızca
  §8.1 kapsamına giren isteklerde kullanılır; Inertia istemcisi 409/419
  yanıtlarını kendi protokolünde ayrıca ele alabilir — bu davranış istemci
  tarafı kod olduğundan bu görevin kapsamı dışında, bkz. §10.
- **500/503:** özel bir hata sayfası tanımlı değil; framework varsayılanı
  (`APP_DEBUG=true` iken Laravel'in hata ekranı, kapalıyken framework'ün
  jenerik 500 view'i).

`resources/js/Pages` altında `Error`/`ErrorPage` adında bir bileşen
bulunmuyor (grep ile doğrulandı) — yani bu senaryolarda Inertia istemcisinin
tam sayfa (non-Inertia) HTML yanıtını nasıl ele aldığı istemci tarafı
davranıştır ve bu backend-odaklı belgenin doğrulama alanı dışındadır.

### 8.3 `/health` (kimlik doğrulama, hata biçimi kendine özgü)

Ayrı bir protokol: her zaman `200` veya `503`, gövde her zaman aynı şema
(§5.8). RFC 7807 kullanılmaz çünkü bu uç `/api/v1/*` öneki altında değildir.

---

## 9. Rate limit'ler

Depoda merkezi bir `RateLimiter::for(...)` tanımı **yok** (grep ile
doğrulandı — `app/Providers/AppServiceProvider.php` içinde böyle bir çağrı
bulunmuyor). Tüm hız sınırlamaları ya rota üzerinde `throttle:` middleware'i
ya da `LoginRequest`'in elle yönettiği `RateLimiter` çağrılarıdır.

| Uç / mekanizma | Sınır | Anahtar | Kaynak |
|---|---|---|---|
| `POST login` | 5 başarısız deneme | `lower(email) transliterate` + `'|'` + IP | `app/Http/Requests/Auth/LoginRequest.php:61-85` (Laravel Breeze varsayılanı) |
| `GET verify-email/{id}/{hash}` | `throttle:6,1` (6 istek/dakika) | IP (Laravel varsayılan throttle anahtarı) | `routes/auth.php:36-38` |
| `POST email/verification-notification` | `throttle:6,1` | IP | `routes/auth.php:40-42` |
| `POST /admin/users/{user}/password` | `throttle:10,1` (10/dakika) | IP — bir kimlik bilgisi ÜRETEN uç, amacı çift tıklama/döngüsel istemci hatasını sınırlamak, kötüye kullanılan bir admin oturumunu değil (gerekçe rota yorumunda) | `routes/web.php:106-108` |
| `POST /chat/{conversation}/message` | `throttle:30,1` | IP | `routes/web.php:125` |
| `GET /dropbox/file/{file}/download` | `throttle:30,1` (~300 MB/dk üst sınır, en kötü durum) | IP | `routes/web.php:146-148` |
| `GET /health` | **yok, bilerek** — hız sınırlayıcı da teşhis edilen cache deposuna dayandığı için | — | `bootstrap/app.php:36-42` |
| `POST /api/recommend-user` (ai-engine) | uygulama seviyesinde bir limiter yok; koruma `AiEngineClient`'ın devre kesicisi ve retry bütçesi (§6.5) | — | `app/Services/AiEngine/CircuitBreaker.php` |

Not: `throttle:N,M` middleware'inin anahtarı Laravel varsayılanında
kimliği doğrulanmış kullanıcı için `user id`, aksi hâlde IP'dir; bu
rotaların tümü zaten `[auth-grubu]` altında olduğundan fiilen kullanıcı
ID'sine göre sınırlanır (framework varsayılanı, rotalarda override
edilmemiş).

---

## 10. Doğrulanamayanlar / Unverified

- **`password.confirm` middleware'i hiçbir rotayı korumuyor** (§2): akış
  (`ConfirmablePasswordController`) tam işlevsel ama depoda `routes/`
  altında `password.confirm` middleware string'i hiç geçmiyor (grep ile
  doğrulandı). Laravel Breeze iskeletinden kalma, kullanılmayan bir güvenlik
  katmanı olup olmadığı netleştirilemedi.
- **Inertia istemcisinin 401/403/404/419/500/503 yanıtlarını fiilen nasıl
  render ettiği** (§8.2): `resources/js/Pages` altında özel bir `Error`
  bileşeni yok; Inertia'nın client kütüphanesinin bu durumda tam sayfa
  (non-Inertia) yanıtı nasıl ele aldığı istemci tarafı JS koduna bakmayı
  gerektirir ve bu görevin dosya kapsamı (yalnızca `docs/API.md`) dışındadır.
- **`DashboardStatsService::build()`'in `smart_suggestion`, `efficiency_data`
  gibi alanların gerçek iç şeması** (§5.1): `DashboardStatsResource` bu
  alanları olduğu gibi geçiriyor (`$stats['...'] ?? [...]`); iç yapıları
  (örn. `tasks` dizisinin eleman şeması) ayrı bir servis dosyasında
  tanımlı ve bu görev kapsamında satır satır doğrulanmadı — Resource'un
  zarf/alan-adı sözleşmesi doğrulandı, iç veri şekli doğrulanmadı.
- **`ai-engine/app/services/scoring.py` içindeki gerçek ağırlık değerleri**
  (§6.3'teki `weights` örneği): kod okunmadı, `docs/MATCHING.md`'ye
  yönlendirilir; bu görev yalnızca zarfın alan adlarını/sırasını doğruladı.
- **CSRF üzerinde axios'un `X-XSRF-TOKEN` başlığını otomatik gönderip
  göndermediği** (§2): `resources/js/bootstrap.js`'de bu davranış açıkça
  devre dışı bırakılmamış (axios'un varsayılanı budur), ama bunu bozan bir
  ayarın frontend'in başka bir dosyasında olup olmadığı bu görevin dosya
  kapsamı dışında kaldığı için tam doğrulanmadı.

---

## Kod tutarsızlıkları (düzeltilmedi, yalnızca kaydedildi)

Bu görev yalnızca dokümantasyon yazımı kapsamındaydı; aşağıdakiler koddan
okunurken fark edildi ama **değiştirilmedi**:

1. **`UserController::index()` hiçbir rotaya bağlı değil, ve yalnızca
   ölü değil, bir tuzak** (`app/Http/Controllers/UserController.php:13-37`).
   `routes/web.php` yalnızca `UserController@show`'u (`/user-profile/{id}`)
   bağlıyor; `index()` ölü kod (grep ile teyit: `UserController` yalnızca bir
   yerde, `routes/web.php:12` ve `:60`'ta geçiyor, `index` hiç çağrılmıyor).
   Tehlikeli olan yanı: bu metot da `/ai-insights`'ın gerçek sahibi
   `Api\AiInsightsController::index()`
   (`app/Http/Controllers/Api/AiInsightsController.php:75-222`) ile **aynı
   sayfa bileşenini** (`Inertia::render('AiInsights', ...)`) render ediyor
   ama **farklı bir prop şekliyle**: yalnızca `dbTalent` prop'unu dolduruyor
   (`app/Http/Controllers/UserController.php:34-36`) ve o `dbTalent` girdileri `avatar` alanını
   hiç taşımıyor, `skills` alanı da kullanıcının `skills` ilişkisi yerine
   `badges` isimlerinden geliyor (`app/Http/Controllers/UserController.php:23-31`) — routed
   controller'daki `dbTalent`'te ise `avatar` var ve `skills` gerçek
   `user->skills` isimlerinden gelir
   (`app/Http/Controllers/Api/AiInsightsController.php:130-139`). Üstelik bu
   metot `dbProjects`, `assignableCards`, `canAssign` prop'larının hiçbirini
   göndermiyor. `AiInsights.jsx` bunlar için varsayılan değerler tanımladığı
   için bir rota bu metoda bağlanırsa sayfa **çökmez** ama proje öngörüleri
   ve atama özelliği sessizce boş/kapalı render edilir — yani bu ölü kod
   yeniden bağlanırsa yalnızca fazlalık değil, yanlış veriyle sessizce
   bozulan bir sayfa üretir.
2. **`App\Http\Controllers\Api\BadgeController` hiçbir rotaya bağlı değil**
   (`app/Http/Controllers/Api/BadgeController.php`). Rozet oluşturma fiilen
   `Admin\UserManagementController::storeBadge` üzerinden yapılıyor
   (`/admin/badges`); bu ayrı controller tamamen ölü kod (grep ile teyit).
3. **`SprintController::joinTask()`'ta `Gate` çağrısı yok — ama bu bir
   yetki açığı değil, bir veri bütünlüğü sorunu.** İşlem çağıranı
   (`$request->user()`) karta ekliyor, yani kullanıcı yalnızca kendini
   katabiliyor; başkasını atayabileceği bir parametre yok. Asıl etkisi
   `App\Actions\Tasks\JoinTaskAction::__invoke()`
   (`app/Actions/Tasks/JoinTaskAction.php:26-33`) üzerinden geliyor: katılım,
   `SkillProgressionService::grantStarterSkills()`'i tetikleyip sprintin
   gerektirdiği yetenekleri kullanıcının profiline başlangıç seviyesinde
   yazıyor. Bir kullanıcı, kendisine atanmamış herhangi bir göreve
   katılarak profiline yetenek "kazandırabilir" ve bu yetenekler öneri
   motoruna giden `roster` gövdesini besler (§6.3). Tehdit modeli
   yetkilendirme değil, veri bütünlüğüdür — bir sonraki okuyucunun yanlış
   taraftan (authz) bakmaması için burada ayrıca not edildi.
4. **`password.confirm` middleware'i tanımlı ama hiçbir yerde kullanılmıyor**
   — bkz. §10.
