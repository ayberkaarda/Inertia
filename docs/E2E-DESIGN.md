# Uçtan Uca Şifreleme (E2E) — Tasarım Belgesi

> Faz 4 çıktısı. Tarih: 2026-08-26. Kapsam: `Chat` modülü (`ChatController`, `Message`, `Conversation`, `chat.{id}` kanalı, `resources/js/Pages/Chat/**`).
>
> **Bu belge bir tasarımdır, bir uygulama planı değildir. Bu fazda tek satır şifreleme kodu yazılmadı ve yazılmamalıdır.** Belgenin amacı, "chat'e E2E ekleyelim" cümlesinin gerçekte neyi gerektirdiğini ve neyi öldürdüğünü ölçülebilir hale getirmek; sonunda net bir tavsiye vermek.

---

## 1. Bugünkü durum: ne var, ne yok

Sohbet ekranındaki rozet Faz 0.5'te "Encrypted"tan **"TLS Secured"a** çevrildi. Bu değişiklik kozmetik değil, dürüstlük düzeltmesiydi ve bugün de doğru:

> **Not:** Aşağıdaki tablo ve ona bağlı birkaç ifade, belge yazıldıktan sonra güncellendi. Faz 4'ten sonra bu belgenin 8. bölümde tavsiye ettiği ara adım uygulandı ve `messages.body` **dururken şifreli** hâle geldi. Belgenin asıl yükü — tehdit modeli, maliyet ve tavsiye — aynen geçerlidir: E2E hâlâ uygulanmadı ve uygulanması tavsiye edilmiyor.

| Katman | Durum |
|---|---|
| Tarayıcı ↔ nginx | TLS (taşıma şifrelemesi) |
| nginx ↔ Laravel | Aynı ağ, düz |
| **Laravel** | Mesaj gövdesini **düz metin** olarak görür — şifreleyen ve çözen zaten odur |
| **MySQL** | `messages.body` **`APP_KEY` ile şifreli** saklanır: kolonda `Crypt::encryptString()` zarfı durur (`app/Models/Message.php:60-65`, `'body' => 'encrypted'`) |
| Laravel ↔ Reverb | Yayın payload'ı düz metin |
| Veritabanı dökümü / yedeği | Yalnızca ciphertext sızar — **ancak** `APP_KEY`'e de erişen için hiçbir şey değişmez |
| Uygulama logları / hata izleri | Gövde hâlâ düz metin olarak sızabilir (şifreleme yalnızca kolonun kendisindedir) |

Yani bugün mesajlar **taşınırken** (TLS) ve **dururken** (`APP_KEY` ile kolon şifrelemesi) korunuyor, **sunucudayken** korunmuyor.

Dururken şifrelemenin ne kadar koruduğunu abartmamak şart, çünkü bu belgenin varlık sebebi tam olarak böyle bir abartıyı engellemek: anahtar `APP_KEY`'dir ve uygulamanın kendisi onu tutar. Dolayısıyla bu koruma yalnızca **veritabanına erişip uygulama anahtarına erişemeyen** tarafa karşıdır — çalınmış bir döküm, yanlış paylaşılmış bir yedek, ele geçirilmiş bir replika, DBA gözü. Uygulama anahtarına da sahip olan hiçbir tarafa karşı — sunucuyu ele geçiren saldırgan, operatörün kendisi, mahkeme celbi — **hiçbir şey ifade etmez.** "TLS Secured" rozeti bu yüzden aynen kalıyor: rozet taşımayı anlatır, bu satır ise E2E'nin yerine geçmez.

E2E'nin vaadi tek cümledir: **sunucu operatörü (biz), veritabanı yedeği, hosting sağlayıcısı ve mahkeme celbi mesaj içeriğini okuyamaz.** Tehdit modeli buysa E2E gerekir. Değilse gerekmez.

---

## 2. Tehdit modeli — E2E neyi çözer, neyi çözmez

### Çözer
- Sunucuya erişen saldırgan (veya kötü niyetli operatör) mesaj **içeriğini** okuyamaz.
- Çalınan bir veritabanı yedeği içerik açısından değersizdir. (Bu tek maddeyi dururken şifreleme **zaten** karşılıyor — 1. bölüm. E2E'nin buradaki marjinal katkısı, yedeği çalanın uygulama anahtarına da sahip olduğu senaryodur.)
- İçerik için yasal talep karşılanamaz (elde ciphertext'ten başka bir şey yoktur).

### Çözmez (ve bu kısım genelde atlanır)
- **Metadata.** Kim kiminle, ne zaman, ne sıklıkta, kaç bayt yazdı — hepsi sunucuda kalır. `conversations`, `messages.created_at`, `read_at`, `notifications` tabloları aynen durur. Sosyal grafiği ve iletişim örüntüsünü gizlemez.
- **Uç nokta güvenliği.** Kullanıcının tarayıcısı ele geçtiyse E2E hiçbir şey yapmaz.
- **XSS.** Aksine, **XSS'i daha ölümcül hale getirir.** Bugün bir XSS oturum çalar; E2E'den sonra aynı XSS `IndexedDB`'deki **özel anahtarı** çalar ve saldırgan geçmişi çözebilir, kullanıcının kimliğine bürünüp mesaj imzalayabilir. Yani E2E, [Faz 4'te yazılan XSS regresyon testinin](../resources/js/Pages/Chat/Room.xss.test.jsx) önemini azaltmaz, katlar.
- **Kötü niyetli sunucu, anahtar dağıtımı üzerinden.** Anahtar dizinini sunucu servis ettiği için sunucu sahte bir anahtar enjekte edip MITM yapabilir. Bunu ancak kullanıcıların **güvenlik numarası (safety number) doğrulaması** engeller ve pratikte kimse yapmaz. Doğrulama olmadan E2E, "sunucuya güvenmiyoruz" iddiasını tam karşılamaz.

**Sonuç:** E2E, "sunucu operatörüne güvenmiyoruz" tehdidini çözer. Bu ürünün bilinen tehdit modelinde böyle bir madde henüz yok.

---

## 3. Kripto tasarımı

### 3.1 Algoritma seçimi

Sıfırdan protokol tasarlanmaz. İki gerçekçi seçenek var:

| Seçenek | Ne verir | Maliyet |
|---|---|---|
| **A. Basit ECDH + AES-GCM** | Konuşma başına tek bir paylaşılan anahtar | Düşük. **Forward secrecy yok**: anahtar sızarsa tüm geçmiş açılır |
| **B. Double Ratchet (Signal protokolü)** | Mesaj başına anahtar, forward secrecy + post-compromise recovery | Yüksek. Ratchet durumu, sıra dışı gelen mesajlar, atlanan anahtarlar, çoklu cihaz |

Ciddi bir E2E iddiası B'yi gerektirir. A'yı "E2E" diye pazarlamak, "Encrypted" rozetiyle aynı hataya düşmektir.

Tarayıcı tarafı primitifler (WebCrypto):
- Anahtar anlaşması: **X25519** (WebCrypto'da `X25519`; desteklenmeyen tarayıcılar için WASM libsodium fallback)
- Anahtar türetme: **HKDF-SHA256**
- İçerik şifreleme: **AES-256-GCM** (AEAD; associated data olarak `conversation_id` + `message_id` + gönderen kimliği bağlanır ki ciphertext başka bir konuşmaya taşınamasın)
- İmza: **Ed25519** (kimlik anahtarı, prekey imzası)

### 3.2 Anahtar üretimi — nerede

Tüm özel anahtarlar **istemcide**, `crypto.subtle.generateKey(..., extractable: false)` ile üretilir. Sunucu hiçbir zaman özel anahtar görmez; görürse tasarım anlamsızlaşır.

Cihaz başına üretilenler:
1. **Identity key (IK)** — uzun ömürlü Ed25519/X25519 çifti. Cihazın kimliği.
2. **Signed prekey (SPK)** — orta ömürlü X25519 çifti, IK ile imzalı, periyodik döner (örn. haftalık).
3. **One-time prekeys (OPK)** — tek kullanımlık X25519 çiftleri (örn. 100 adet), sunucuya yüklenir, tüketildikçe yenilenir.

Saklama: `IndexedDB` + `CryptoKey` nesneleri `extractable: false`. Bu, JS'in anahtar materyalini okumasını engeller (ama anahtarı **kullanmasını** engellemez — XSS hâlâ mesaj çözebilir).

### 3.3 Anahtar değişimi — kimden kime, hangi protokol

**X3DH (Extended Triple Diffie-Hellman)**, ardından Double Ratchet.

```
Alice (gönderen)                    Sunucu (anahtar dizini)        Bob (alıcı)
      |                                     |                            |
      |  GET /keys/{bob}/bundle             |                            |
      |------------------------------------>|                            |
      |   IK_B, SPK_B + imza, 1 adet OPK_B  |                            |
      |<------------------------------------|                            |
      |                                                                  |
      |  Yerel: 3-4 DH -> HKDF -> root key -> Double Ratchet başlat      |
      |                                                                  |
      |  POST /chat/{conv}/message { ciphertext, header }                |
      |------------------------------------>|  (yalnızca ciphertext)     |
      |                                     |--------------------------->|
      |                                                                  |
      |                       Bob: kendi SPK/OPK özel anahtarlarıyla       |
      |                       aynı root key'i türetir, çözer               |
```

Sunucunun rolü **yalnızca dizin ve posta kutusu**: açık anahtar paketlerini saklar, dağıtır, ciphertext'i iletir. Bugünkü `ChatController::store()` + Reverb `chat.{id}` kanalı bu iş için yapısal olarak uygundur; değişen tek şey `body` alanının içeriğidir.

**Kimlik doğrulama (TOFU + safety number):** ilk temasta Bob'un IK'sı "güvenilir" kabul edilir (trust on first use). İki tarafın IK'larından türetilen 60 haneli bir **güvenlik numarası** profil ekranında gösterilir; kullanıcılar bunu ayrı bir kanaldan karşılaştırırsa MITM kapanır. IK değişirse (yeni cihaz, yeniden kurulum) sohbette **kırmızı uyarı** çıkmalı. Bu uyarı olmadan sunucu istediği zaman anahtar değiştirip araya girebilir.

### 3.4 Sunucuda yalnızca ciphertext

Şema (yalnızca tasarım — **migration bu fazda yazılmadı, uygulanacaksa ayrı epik ve `database/migrations/**` sahibi tarafından yapılmalı**):

```
messages
  id
  conversation_id
  sender_id
  ciphertext        BLOB      -- AES-256-GCM çıktısı (nonce + tag dahil)
  header            JSON      -- ratchet public key, mesaj/zincir sayaçları
  algo_version      TINYINT   -- kripto şema sürümü (migrasyon için şart)
  created_at, read_at
  -- body kolonu YOK
```

Ek tablolar: `device_keys` (cihaz başına IK/SPK + imza), `one_time_prekeys` (tek kullanımlık, tüketildiğinde silinir), `device_sessions`.

**Kritik nokta:** sunucu `ciphertext`'i **hiçbir amaçla** açamaz. Bu, aşağıdaki 6. bölümdeki kayıpların kaynağıdır.

**Mevcut veri ne olacak?** Mevcut geçmiş — bugün `APP_KEY` altında, yani **sunucunun okuyabildiği** biçimde duruyor — alıcının anahtarıyla şifrelenemez (sunucunun alıcının anahtarı yok). Üç seçenek var, üçü de acı: (a) geçmişi bugünkü hâlinde bırakıp yalnızca yeni mesajları E2E şifrelemek — rozet yine yalan olur, (b) bir kesme tarihinden önceki her şeyi silmek, (c) her istemci ilk açılışta kendi geçmişini indirip kendi anahtarıyla şifreleyip geri yazmak — ki bu sunucunun düz metni zaten gördüğü gerçeğini değiştirmez.

---

## 4. Çoklu cihaz

Bu, E2E'nin en pahalı ve en çok küçümsenen parçası.

Özel anahtar cihazdan çıkmadığı için **her cihaz ayrı bir kriptografik kimliktir**. Bunun sonuçları:

1. **Fanout.** Alice'in 3 cihazı, Bob'un 2 cihazı varsa her mesaj **6 kez** ayrı ayrı şifrelenip gönderilir (Alice'in kendi diğer cihazları dahil). Mesaj boyutu ve yazma yükü cihaz sayısıyla çarpılır.
2. **Yeni cihazda geçmiş yoktur.** Telefondan giriş yapan kullanıcı, masaüstünde yazılmış hiçbir eski mesajı göremez — o mesajlar telefonun anahtarıyla hiç şifrelenmemiştir. Çözüm: cihazlar arası şifreli geçmiş aktarımı (QR ile eşleştirme + doğrudan transfer). Bu başlı başına bir epiktir.
3. **Cihaz listesi sunucudan gelir.** Sunucu listeye sahte bir cihaz ekleyerek sessizce kopya alabilir. Bu yüzden "yeni cihaz eklendi" bildirimi bir güvenlik özelliğidir, bir konfor özelliği değil.
4. **Cihaz iptali (revocation).** Çalınan telefonun anahtarının geçersiz kılınması, kalan cihazlarda ratchet'ın yeniden kurulması gerekir.

Bugün uygulamanın hiçbir yerinde cihaz kavramı yok — oturum kavramı var. Bu, sıfırdan eklenecek bir alan modeli demektir.

---

## 5. Anahtar kaybı ve kurtarma

Parola sıfırlama, E2E'den sonra **mesaj geçmişini geri getirmez**. Bu, kullanıcı desteğinin bugün alışık olmadığı bir gerçektir.

Seçenekler:

| Yaklaşım | Nasıl | Bedeli |
|---|---|---|
| **Kurtarma yok** | Cihazını kaybettin, geçmişi kaybettin | En güvenli, en acımasız. Destek talebi patlaması |
| **Şifreli bulut yedeği** | Anahtar bohçası, kullanıcının seçtiği bir **kurtarma parolasından** Argon2id ile türetilen anahtarla şifrelenip sunucuda saklanır | Zayıf parola = yedek kırılabilir. Kullanıcı parolayı unutursa yine kayıp |
| **Kurtarma kodu** | 32+ bitlik rastgele kod, kurulumda bir kez gösterilir | Güvenli ama kullanıcı kodu kaybeder; UX yükü yüksek |
| **Sosyal / cihazlar arası kurtarma** | İkinci güvenilen cihaz onaylar | En iyi UX, en karmaşık uygulama |

Gerçekçi minimum: **kurtarma kodu + ikinci cihazdan kurtarma**. İkisi de yeni ekran, yeni akış, yeni destek dokümanı demek.

---

## 6. Kaybedilecek özellikler — dürüst liste

Aşağıdakiler "belki bozulur" değil, **tanım gereği çalışmaz hale gelir**. Sunucu içeriği okuyamıyorsa içeriğe bağlı her sunucu tarafı özellik ölür.

| Bugün çalışan | E2E'den sonra | Not |
|---|---|---|
| **Inbox son mesaj önizlemesi** (`ChatController::index()` → `last_message`) | **Ölür.** Yerine "Şifreli mesaj" yazar | Ya da istemci tarafında çözülüp cihaz yerelinde önbelleklenir — ilk açılışta boş görünür |
| **Bildirim metni** (`NewNotification` → "X sent you a message") | Kısmen kalır. Gönderen adı metadata olduğu için görünebilir, **içerik önizlemesi görünemez** | Push bildirimlerinde payload sunucudan gider; içerik koyulamaz |
| ~~**Sunucu tarafı mesaj arama**~~ (dururken şifrelemeyle zaten gitti) | **Ölür.** `WHERE body LIKE ...` mümkün değil | Bu satır artık bir kayıp değil: kolon `APP_KEY` altında şifreli olduğu için `LIKE`/`ORDER BY`/FULLTEXT bugün de çalışmıyor. Her iki durumda da çözüm aynı: ayrı bir arama tasarımı |
| **Moderasyon / kötüye kullanım raporlama** | **Ölür.** Rapor edilen mesajı kimse doğrulayamaz | Ancak "kullanıcı raporlarken ciphertext'i kendi çözüp gönderir" gibi bir akışla kısmen kurtarılır |
| **Destek/admin içerik erişimi** | **Ölür.** "Mesajım kayboldu" talebi araştırılamaz | Ürün açısından bilinçli bir kabul olmalı |
| **AI özellikleri** (`ai-engine`, özetleme/eşleştirme sohbete uzanırsa) | **Ölür.** Mikroservis düz metin göremez | Tek çıkış: istemcide çalışan model. Bugünkü mimaride yok |
| **Sunucu tarafı içerik doğrulama** (`max:5000`) | Zayıflar. Sunucu yalnızca **ciphertext boyutunu** sınırlayabilir | Karakter sınırı istemci tarafında kalır; kötü niyetli istemci aşabilir |
| **Yeni cihazda geçmiş** | **Ölür** (bkz. bölüm 4) | |
| **Veri taşıma / dışa aktarma** | Yalnızca istemciden yapılabilir | |

**Kalan (ve önemli):** okundu bilgisi, zaman damgaları, yazıyor göstergesi, çevrimiçi durumu, `chat.{id}` kanal yetkilendirmesi, throttling. Bunların hepsi metadata üzerinde çalışır, içerik gerektirmez. Faz 4'te düzeltilen okundu bilgisi mimarisi E2E altında **aynen çalışır** — `read_at` bir metadata alanıdır, gövdeye dokunmaz. Bu iyi haber; kötü haberi maskelemez.

---

## 7. Uygulama maliyeti (kaba kırılım)

| Epik | İçerik |
|---|---|
| E1 — Kripto çekirdeği | X3DH + Double Ratchet, WebCrypto/WASM, birim testleri, test vektörleri |
| E2 — Cihaz ve anahtar dizini | `device_keys`, `one_time_prekeys`, prekey yenileme, cihaz iptali |
| E3 — Şema ve veri geçişi | `messages.body` → `ciphertext` + `header` + `algo_version`, eski veri kararı |
| E4 — İstemci anahtar deposu | IndexedDB, non-extractable anahtarlar, oturum/ratchet durumu kalıcılığı |
| E5 — Çoklu cihaz | Fanout, cihazlar arası geçmiş aktarımı, yeni cihaz uyarısı |
| E6 — Kurtarma | Kurtarma kodu, şifreli yedek, kayıp cihaz akışı |
| E7 — Doğrulama UX | Güvenlik numarası, IK değişimi uyarısı |
| E8 — Kaybedilen özelliklerin ikamesi | İstemci tarafı arama indeksi, inbox önizleme önbelleği, bildirim metni revizyonu |
| E9 — Bağımsız güvenlik denetimi | Kripto kodu denetlenmeden "E2E" iddia edilemez |

Dokuz epiğin hiçbiri opsiyonel değil. E1–E4 olmadan sistem çalışmaz; E5–E7 olmadan kullanıcı ilk cihaz değiştirdiğinde ürün kırılır; E9 olmadan iddia dayanaksızdır. Yanlış yapılmış bir E2E, hiç yapılmamış bir E2E'den **daha kötüdür**: kullanıcıya sahte bir güvence verir.

---

## 8. Tavsiye

**Bu ürün için şu an değmez.**

Gerekçe:

1. **Tehdit modeli talep etmiyor.** Neural Link bir proje/yetenek yönetim platformu; sohbet bir yan özellik. Kullanıcılar sunucu operatörünü zaten iş verisi (sprintler, dosya kasası, profiller) için güveniyor. Sadece sohbeti E2E yapmak, güvenin geri kalanını değiştirmeden en pahalı özelliği satın almak olur.
2. **Maliyet ile kazanç arasında büyük fark var.** 9 epik + bağımsız denetim karşılığında, tehdit modelinde henüz olmayan bir maddeyi kapatıyoruz; buna karşılık arama, önizleme, moderasyon, destek ve AI yolunu kapatıyoruz.
3. **Şu anki dürüstlük düzeyi zaten doğru.** "TLS Secured" rozeti yalan söylemiyor. Ürünün yaptığı ile söylediği bugün örtüşüyor — E2E'nin çözmesi gereken asıl sorun (yanlış vaat) Faz 0.5'te zaten çözüldü.
4. **Daha yüksek getirili güvenlik işleri sırada.** Aynı eforun küçük bir kısmıyla: dururken şifreleme (`messages.body` için uygulama katmanı şifrelemesi ya da veritabanı düzeyinde şifreleme — **bu madde o zamandan beri yapıldı**, bkz. aşağıdaki "Ara adım"), yedek şifreleme, log temizliği, saklama/silme politikası, sıkı CSP. Bunlar "sunucu operatörüne güvenmiyoruz" iddiasını karşılamaz ama **çalınan yedek** ve **sızan log** senaryolarının çoğunu kapatır ve hiçbir özelliği öldürmez.

**Hangi koşulda değer:**

- Ürün, sunucu operatörünün açıkça düşman kabul edildiği bir alana girerse (sağlık, hukuk, gazetecilik, ihbar hattı, tedarikçi ile ticari sır paylaşımı).
- Bir müşteri/regülasyon sözleşmede E2E şart koşarsa ve bunun bedelini (arama yok, moderasyon yok, kurtarma yok) yazılı olarak kabul ederse.
- Sohbet, ürünün yan özelliği olmaktan çıkıp ana özelliği hâline gelirse ve rakip konumlandırma buna dayanırsa.

**Ara adım (E2E'ye alternatif, tavsiye edilen) — UYGULANDI:** `messages.body` için **dururken şifreleme**. Anahtar uygulama tarafında (`APP_KEY`), sunucu hâlâ okuyabilir — yani "sunucuya güvenmiyoruz" iddiası kurulmaz — ama çalınan yedek değersizleşir. Bir epikten küçük bir iş, sıfır özellik kaybı. Rozetin "TLS Secured" kalması şartıyla dürüsttür.

Bu tavsiye Faz 4'ten sonra hayata geçirildi: `Message::casts()` içinde `'body' => 'encrypted'` (`app/Models/Message.php:60-65`), eski düz metin satırlar için tek seferlik ve idempotent `app/Console/Commands/EncryptMessageBodiesCommand.php`, ciphertext şişmesi için kolon genişletmesi `database/migrations/2026_08_26_150000_widen_messages_body_to_mediumtext.php`, kapsam `tests/Feature/MessageEncryptionTest.php`. Rozet "TLS Secured" kaldı ve bu belgenin E2E hakkındaki tavsiyesi değişmedi. Tek kaybedilen: şifreli kolonda sunucu tarafı `WHERE body LIKE ...` / `ORDER BY body` / FULLTEXT artık mümkün değil — bugün böyle bir sorgu yoktu, ileride mesaj araması istenirse ayrı bir arama tasarımı gerekir.

**Karar alınana kadar arayüzde E2E iması olmamalıdır.** Rozet "TLS Secured" kalır.
