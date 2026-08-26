# ADR-0006 — Inertia'nın iki yarısı tek commit'te yükseltilir

**Durum:** kabul edildi (Faz 1.5, commit `cdf9db2`)

## Bağlam

`docs/PROGRESS.md` Karar 4, sürüm yükseltmelerinin kuralını koymuştu: Laravel 13,
Inertia 3, React 19 ve Tailwind 4 dört ayrı major sıçrama; frontend testi sıfır,
backend testi yalnızca Breeze auth. Bu yüzden yükseltmeler **test altyapısı ve CI
kurulduktan sonra**, **her biri ayrı commit ve yeşil CI ile** yapılacaktı. Playwright
smoke testleri yükseltmelerden **önce** yazıldı.

Bu kuralın Inertia'da bir istisnası var ve istisna teknik bir zorunluluktan geliyor:
Inertia tek bir kütüphane değil, **birbiriyle bir kablo protokolü konuşan iki
yarım**. Sunucu yarısı `composer.json`'da (`inertiajs/inertia-laravel`), istemci
yarısı `package.json`'da (`@inertiajs/react`). İki yarı ayrı paket yöneticilerinde
yaşadığı için ayrı ayrı yükseltilebilir — ve tam da bu yüzden ayrılabilir görünürler.

## Karar

**Inertia'nın sunucu ve istemci yarıları aynı commit'te yükseltilir.** Karar
commit'in kendi gövdesinde gerekçesiyle yazılı (`cdf9db2`):

> Kept as one commit on purpose: Inertia's server and client halves live in
> composer.json and package.json respectively, and they must move together.
> Splitting them would leave an intermediate commit where the two ends speak
> different protocol versions.

Yani "ayrı commit" kuralı burada bir **kırık ara durum** üretirdi: iki uç farklı
protokol sürümü konuşan, tek başına çalışmayan ve tek başına test edilemeyen bir
commit. `git bisect` böyle bir commit'e düştüğünde alacağı sonuç, aranan hatayla
ilgisiz bir protokol uyuşmazlığı olur.

Aynı commit'te üç yükseltme daha var (Laravel 13, React 19, Tailwind 4, Vite 8),
çünkü lock dosyaları ve peer aralıkları birbirine bağlı; bunlar da tek tek gövdede
ayrı paragraflar hâlinde gerekçelendirilmiş.

## Sonuçlar

- **Yükseltme sırasında resmî kılavuzun iki iddiası yanlış çıktı ve kurulu kaynağa
  karşı doğrulandı** (Inertia 3.7.0): `future` namespace hâlâ mevcut ve tüm
  bayrakları `false` varsayılanlı; `<title inertia>` hâlâ doğru nitelik —
  kılavuzu izleyip `data-inertia`'ya geçmek **sayfa başlığını bozdu**. Bu, "tek
  commit" kararının yan faydası: iki uç aynı anda elde olduğu için iddia deneyle
  sınanabildi.
- **Ölçülmüş bir regresyon kapatıldı.** Inertia 3, her istekte diske dosya yazan bir
  devtools katmanıyla geliyor; Windows bind mount üzerinde bu **~4.8 saniyelik**
  sıçramalar üretip e2e paketini kararsızlaştırdı. A/B ölçülüp kapatıldı.
- **React 19 kaynak değişikliği gerektirmedi** (`app.jsx` zaten `createRoot`
  kullanıyordu; `propTypes`, `defaultProps`, string ref ve legacy context yok).
  Ayrıca ağaçta **tek bir dedupe edilmiş React** olduğu doğrulandı — `.npmrc`
  `legacy-peer-deps` ayarladığı için çift React kurulumu aksi hâlde görünmezdi.
- **Tailwind 4 kanıtı ters yönde okundu:** üretilen CSS 81 KB'dan 108 KB'a
  **büyüdü**. Küçülme beklemek yanlış olurdu — sessiz bir içerik tarama arızası test
  paketine görünmez, büyüme ise taramanın hâlâ çalıştığının kanıtı.
- **`composer.json`'daki uzun ömürlü yalan aynı commit'te düzeltildi**: `php ^8.2`
  yazıyordu, lock zaten 8.4 istiyordu (`docs/PROGRESS.md`, engel 5). Elle
  değiştirmek lock content-hash'ini bozacağı için bu ancak `composer update` ile
  birlikte yapılabilirdi.
- **Bilerek dışarıda bırakıldı:** ~60 hardcoded hex rengin `@theme` tasarım
  token'larına çevrilmesi. "Bu bir yeniden tasarım, bir yükseltme değil" — ve kendi
  commit'ini hak ediyor.
- **Kuralın genel hâli:** *bir protokolün iki ucu tek commit'te hareket eder.* Aynı
  akıl yürütme Laravel ↔ ai-engine sınırı için de geçerli — orada sözleşmenin
  genişletilmesi (istek şeması) ile onu kullanacak skorlama değişikliği bilerek
  **ayrı** fazlara konuldu, çünkü orada eski şekil de kabul edilmeye devam ediyor
  (`docs/PROGRESS.md`, Faz 3A). Ayrılabilirliğin ölçüsü paket sayısı değil, geriye
  dönük uyumluluk.
