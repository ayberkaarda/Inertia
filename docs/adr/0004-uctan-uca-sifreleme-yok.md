# ADR-0004 — Chat uçtan uca şifrelenmez

**Durum:** reddedildi (Faz 4; tasarım `docs/E2E-DESIGN.md`'de yazıldı, uygulanmadı)

---

> ### ⚠ DURUM NOTU — aşağıdaki **Bağlam** tablosu güncel değildir
>
> **Karar değişmedi:** chat uçtan uca şifrelenmez, rozet "TLS Secured" kalır. Yeni bir ADR gerekmiyor.
>
> Değişen şey, bu ADR'nin **Sonuçlar** bölümünde "açık bıraktığı kapı" olarak tavsiye ettiği **ara adımın uygulanmış** olmasıdır: `messages.body` artık `APP_KEY` altında **dururken (at-rest) şifreli** saklanıyor — `app/Models/Message.php:60-65` (`'body' => 'encrypted'`), eski satırlar için `app/Console/Commands/EncryptMessageBodiesCommand.php`, kolon genişletmesi `database/migrations/2026_08_26_150000_widen_messages_body_to_mediumtext.php`, kapsam `tests/Feature/MessageEncryptionTest.php`.
>
> Anahtarı uygulama tuttuğu için bu koruma yalnızca **veritabanına erişip uygulama anahtarına erişemeyen** tarafa karşıdır (çalınmış döküm, yanlış paylaşılmış yedek, ele geçirilmiş replika); anahtara da sahip olan hiçbir tarafa karşı bir şey ifade etmez.
>
> **Dolayısıyla:** aşağıdaki **Bağlam** bölümündeki durum tablosu — özellikle "`messages.body` MySQL'de düz metin" ifadesi — ADR'nin **yazıldığı andaki** durumu tarif eder, bugünkü durumu değil. Metin, "bir ADR yazıldıktan sonra düzenlenmez" kuralı gereği (`docs/adr/README.md:19-20`) olduğu gibi bırakıldı. Güncel tablo: `docs/E2E-DESIGN.md` §1.

---

## Bağlam

Chat ekranında "Encrypted" yazan bir rozet vardı ve altında hiçbir şifreleme yoktu.
Faz 0.5 bunu **"TLS Secured"a** çevirdi — kozmetik değil, dürüstlük düzeltmesi.
`docs/AUDIT.md:701` bölümü ("Encrypted iddiasının dürüst değerlendirmesi") o işin
kaydı.

Rozet düzeldikten sonra asıl soru kaldı: gerçekten E2E yapılmalı mı? Faz 4, bu
soruyu **cevaplamak için** tasarım yazdı; tasarımın kendisi bir uygulama planı
değil, bir maliyet ölçümü (`docs/E2E-DESIGN.md`).

Bugünkü durum ölçülmüş hâliyle (`docs/E2E-DESIGN.md:9-27`): tarayıcı ↔ nginx TLS;
nginx ↔ Laravel düz; **Laravel mesaj gövdesini düz metin görüyor**; `messages.body`
MySQL'de düz metin; Reverb yayın payload'ı düz metin; yedekler ve loglar gövdeyi
sızdırabilir. Yani mesajlar **taşınırken** korunuyor, **dururken ve sunucudayken**
korunmuyor. "TLS Secured" tam olarak bunu söylüyor.

## Karar

**E2E uygulanmaz.** Rozet "TLS Secured" kalır ve **karar alınana kadar arayüzde E2E
iması olmaz.**

Gerekçe dört maddede (`docs/E2E-DESIGN.md:195-215`):

1. **Tehdit modeli talep etmiyor.** E2E'nin vaadi tek cümledir: *sunucu operatörü,
   veritabanı yedeği, hosting sağlayıcısı ve mahkeme celbi içeriği okuyamaz.* Bu
   ürünün tehdit modelinde **operatöre güvensizlik maddesi yok**. Kullanıcılar
   operatöre zaten sprintler, dosya kasası ve profiller için güveniyor; yalnızca
   sohbeti E2E yapmak, güvenin geri kalanını değiştirmeden en pahalı özelliği satın
   almak olur.
2. **Maliyet ile kazanç arasında büyük fark var.** Dokuz epik — kripto çekirdeği
   (X3DH + Double Ratchet), cihaz/anahtar dizini, şema ve veri geçişi, istemci
   anahtar deposu, çoklu cihaz fanout'u, kurtarma, doğrulama UX'i, kaybedilen
   özelliklerin ikamesi ve **bağımsız güvenlik denetimi** — ve hiçbiri opsiyonel
   değil (`docs/E2E-DESIGN.md:177-193`).
3. **Bugünkü dürüstlük düzeyi zaten doğru.** E2E'nin çözmesi gereken asıl sorun —
   yanlış vaat — Faz 0.5'te zaten çözüldü.
4. **Daha yüksek getirili güvenlik işleri sırada** (aşağıda ara adım).

**Reddedilen alt-seçenek:** "Basit ECDH + AES-GCM"i E2E diye şipmen etmek. Forward
secrecy'si yok, anahtar sızarsa tüm geçmiş açılır. Ciddi bir iddia Double
Ratchet gerektirir; A'yı "E2E" diye pazarlamak **"Encrypted" rozetiyle aynı hataya
düşmek** olurdu (`docs/E2E-DESIGN.md:47-62`).

## Sonuçlar

**Kaybedilecekti — tanım gereği, "belki bozulur" değil**
(`docs/E2E-DESIGN.md:157-175`): inbox son mesaj önizlemesi, sunucu tarafı mesaj
arama (`WHERE body LIKE` imkânsız), moderasyon/kötüye kullanım raporlaması,
destek/admin içerik erişimi, bildirim içerik önizlemesi, yeni cihazda geçmiş,
sunucu tarafı içerik doğrulaması (`max:5000` yalnızca ciphertext boyutuna
inebilirdi) ve sohbete uzanan her AI özelliği — mikroservis düz metin göremez.

**E2E'nin çözmediği, genelde atlanan kısım:**

- **Metadata durur.** Kim kiminle, ne zaman, ne sıklıkta, kaç bayt — `conversations`,
  `messages.created_at`, `read_at`, `notifications` aynen kalır. Sosyal grafik
  gizlenmez.
- **XSS'i daha ölümcül yapar.** Bugün bir XSS oturum çalar; E2E'den sonra aynı XSS
  `IndexedDB`'deki **özel anahtarı** çalar, saldırgan geçmişi çözer ve kullanıcı
  adına mesaj imzalar. Faz 4'te yazılan XSS regresyon testinin
  (`resources/js/Pages/Chat/Room.xss.test.jsx`) önemini azaltmaz, katlar.
- **Anahtar dağıtımı hâlâ sunucudan geçer.** Sunucu sahte anahtar enjekte edip MITM
  yapabilir; bunu yalnızca güvenlik numarası doğrulaması engeller ve pratikte kimse
  yapmaz.

**Sağlam kalan:** okundu bilgisi, zaman damgaları, yazıyor göstergesi, çevrimiçi
durumu, `chat.{id}` kanal yetkilendirmesi ve throttling — hepsi metadata üzerinde
çalışır. Faz 4'te düzeltilen okundu bilgisi mimarisi E2E altında **aynen** çalışırdı;
`read_at` gövdeye dokunmaz.

**Ara adım — tavsiye edilen ve bu ADR'nin açık bıraktığı kapı:** `messages.body`
için **dururken şifreleme** (uygulama katmanı veya veritabanı düzeyi). Anahtar
uygulama tarafında kalır, yani "sunucuya güvenmiyoruz" iddiası **kurulmaz** — ama
çalınan yedek değersizleşir. Bir epikten küçük bir iş, **sıfır özellik kaybı**.
Rozetin "TLS Secured" kalması şartıyla dürüsttür.

**Kararın yeniden açılacağı koşullar** (`docs/E2E-DESIGN.md:207-211`): ürün
operatörün açıkça düşman kabul edildiği bir alana girerse (sağlık, hukuk,
gazetecilik, ihbar hattı); bir müşteri/regülasyon E2E'yi sözleşmede şart koşar ve
bedelini —arama yok, moderasyon yok, kurtarma yok— **yazılı olarak** kabul ederse;
ya da sohbet yan özellik olmaktan çıkıp ürünün ana özelliği hâline gelirse.

> Yanlış yapılmış bir E2E, hiç yapılmamış bir E2E'den **daha kötüdür**: kullanıcıya
> sahte bir güvence verir. Bu ADR'nin varlık sebebi budur.
