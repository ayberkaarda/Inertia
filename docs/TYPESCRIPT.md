# TypeScript — çekirdek dilim ve göç planı

Bu belge Faz 7'de verilen kararın uygulanmasını ve devamını anlatır:
**tam bir TypeScript göçü değil, bir çekirdek dilim.** Araç zinciri kuruldu,
_paylaşılan_ yüzey (Inertia sayfa propları, model tipleri, ortak util'ler)
tiplendi; sayfa bileşenleri `.jsx` olarak kaldı ve tipleri dışarıdan tüketiyor.

Kararın gerekçesi kısaca: bu depodaki `.jsx` dosyalarının ezici çoğunluğu
_görünüm_ kodu ve orada tip hatası nadir. Hatalar sözleşmenin kendisinde
oluyor — bir controller'ın hangi propu hangi şekilde gönderdiğinde. Bu yüzden
tipler önce oraya kondu.

---

## 1. Bugün ne tipli, ne değil

### Tipli (`.ts`, `strict`)

| Dosya                            | İçerik                                                                                 |
| -------------------------------- | -------------------------------------------------------------------------------------- |
| `resources/js/types/models.ts`   | Eloquent modellerinin **serileşmiş** JSON şekilleri (`$hidden`/`$appends`/`$casts` sonrası) |
| `resources/js/types/inertia.ts`  | Paylaşılan sayfa propları (`auth`, `errors`) + `PageProps<T>` yardımcısı                 |
| `resources/js/types/pages.ts`    | Her `Inertia::render(...)` çağrı noktası için bir prop tipi                              |
| `resources/js/types/api.ts`      | Gerçek JSON uçlarının yanıt şekilleri (`/api/v1/*` ve elle yazılmış küçük uçlar)         |
| `resources/js/types/index.ts`    | Barrel — `import type { User } from '@/types'`                                           |
| `resources/js/utils/datetime.ts` | Ortak tarih/saat formatlama (eskiden `datetime.js`)                                      |

### Tipsiz (`.js` / `.jsx`, `checkJs: false`)

`resources/js` altındaki diğer her şey:

- 70 `.jsx` bileşen/sayfa (`app.jsx` dahil, testler hariç),
- 7 `.test.jsx` test dosyası,
- 6 `.js` modül: `bootstrap.js`, `Components/AiInsights/formatters.js`,
  `Layouts/Partials/searchFilters.js`,
  `Pages/Sprints/Partials/boardHelpers.js`, `test/setup.js` (test yardımcısı)
  ve `utils/datetime.test.js` (test).

Bunlar **derleniyor ama denetlenmiyor.** `allowJs: true` sayesinde bir `.ts`
dosyası bir `.jsx` modülü import edebilir; `checkJs: false` sayesinde o
`.jsx` dosyasındaki hiçbir tip hatası rapor edilmez. Çekirdek dilimin tanımı
tam olarak budur: yeni yazılan `.ts` katı, mevcut `.jsx` ise olduğu gibi.

---

## 2. Araç zinciri

| Parça                                     | Not                                                                       |
| ----------------------------------------- | ------------------------------------------------------------------------- |
| `typescript` (6.x)                        | Sürüm sabitlemesinin gerekçesi §6'da                                       |
| `typescript-eslint`                       | `eslint.config.js` içinde yalnızca `resources/js/**/*.{ts,tsx}` kapsamında |
| `@types/react`, `@types/react-dom`        | React 19 tipleri                                                          |
| `@types/node`                             | `vite.config.js`/`vitest.config.js` gibi Node API'si kullanan dosyalar için |
| `npm run typecheck` → `tsc --noEmit`       | CI'da `js` job'ının ilk adımı                                              |

### `jsconfig.json` kaldırıldı

`tsconfig.json` onun yerini alır; ikisi bir arada bulunursa TypeScript
`jsconfig.json`'ı yok sayar ve editör ile `tsc` farklı ayarlara bakmaya
başlar. İki yol eşlemesi (`@/*` ve `ziggy-js`) `tsconfig.json`'a taşındı.

**Önemli:** `@` takma adı hiçbir zaman `jsconfig.json`'dan gelmiyordu. Onu
`laravel-vite-plugin` enjekte ediyor
(`node_modules/laravel-vite-plugin/dist/index.js`, `defaultAliases`), test
tarafında ise `vitest.config.js` kendi kopyasını tanımlıyor.
`tsconfig.json`'daki `paths` yalnızca **editör ve `tsc` çözümlemesi** içindir;
çalışma zamanı davranışını değiştirmez. `jsconfig.json` silindikten sonra
`npm run build` ve `npm run test` doğrulandı — ikisi de yeşil.

### `tsconfig.json` duruşu

```jsonc
"strict": true,        // yeni .ts kodu tavizsiz
"allowJs": true,       // .ts dosyaları .jsx modülleri import edebilsin
"checkJs": false,      // ama o .jsx dosyaları denetlenmesin
"noEmit": true,        // derleme Vite'ın işi, tsc yalnızca denetler
"jsx": "react-jsx",    // otomatik JSX runtime (React scope'ta olmak zorunda değil)
"isolatedModules": true, // Vite/esbuild dosya-başına derliyor; tsc aynı kısıtı uygular
"moduleResolution": "bundler"
```

`include` hem `.ts/.tsx` hem `.js/.jsx` içerir. Bu bilinçli: dosyalar programa
dahil olmazsa editör onları "projeye ait değil" sayar ve §5'teki JSDoc
tüketimi çalışmaz. `checkJs: false` olduğu için dahil olmaları bir maliyet
getirmiyor.

---

## 3. Bir dosya `.ts`'e ne zaman terfi eder?

Kural tek cümle: **bir dosya, tip bir SÖZLEŞMEYİ koruyor olduğunda `.ts`
olur; yalnızca ekrana bir şey çizdiğinde olmaz.**

Terfi eden:

1. **Saf, yan etkisiz, birden çok tüketicisi olan modüller** — `utils/`,
   `Partials/*helpers*.js`, formatlayıcılar. Girdisi ve çıktısı sabit bir
   sözleşmedir; tip orada gerçek bir hata yakalar.
2. **Sözleşme tanımları** — `types/` altındaki her şey. Zaten `.ts`.
3. **Sunucu verisini şekillendiren mantık** — bir prop'u normalize eden,
   filtreleyen, gruplayan kod. Sunucunun şekli değişince kırılması gereken
   yer burasıdır.
4. **Özel hook'lar** (bugün yok, açıldığında) — bir hook'un dönüş şekli
   çağıran her bileşenin sözleşmesidir.

Terfi etmeyen (şimdilik):

- Yalnızca prop alıp JSX döndüren sunum bileşenleri. Tipin katma değeri
  düşük, dönüşüm maliyeti (her `map`, her olay handler'ı) yüksek.
- Test dosyaları — gerekçe §6'da.

---

## 4. Kalan `.jsx` için önerilen dönüşüm sırası

Sıra "yaprak → kök" ilkesine göre kurulu: bir dosya, yalnızca **import
ettiği her şey zaten tipli olduğunda** dönüştürülür. Tersi yapılırsa üst
katman `any`/`unknown` denizine bakar ve tip yazmak yerine tip susturmak
zorunda kalınır.

### Adım 1 — Saf yardımcı modüller (3 dosya, `.js` → `.ts`)

- `resources/js/Components/AiInsights/formatters.js`
- `resources/js/Layouts/Partials/searchFilters.js`
- `resources/js/Pages/Sprints/Partials/boardHelpers.js`

**Neden önce:** hiçbiri JSX içermiyor, hepsi saf fonksiyon, hepsinin girdisi
zaten `types/models.ts` ve `types/pages.ts` ile tarif edilmiş durumda.
`boardHelpers.js` özellikle değerli: `skillRowsOf()` `required_skills` /
`pivot.min_required_level` sözleşmesini elle çözüyor ve o sözleşme sessizce
değişebilecek türden (bkz. §6, snake_case ilişki adları). Üstelik
`Board.test.jsx` bu dosyayı zaten kapsıyor, yani dönüşüm bir güvenlik ağıyla
yapılıyor.

### Adım 2 — Paylaşılan atomik bileşenler (`resources/js/Components/*.jsx`, 12 dosya)

`TextInput`, `PrimaryButton`, `Modal`, `Dropdown`, `Checkbox`, `NavLink`, …

**Neden ikinci:** bunlar uygulamanın en çok import edilen dosyaları ve prop
yüzeyleri en dar olanları. `.tsx`'e çevrilince, üstlerinde duran her sayfa
—hâlâ `.jsx` olsa bile— editörde doğru prop ipuçlarını almaya başlar. Yatırım
başına getirisi en yüksek adım budur. `TextInput.test.jsx` burada da güvenlik
ağı görevi görür.

### Adım 3 — Layout'lar (`resources/js/Layouts/**`, 7 dosya)

`AuthenticatedLayout`, `GuestLayout`, `SidebarHeaderLayout` ve `Partials/`.

**Neden üçüncü:** hepsi `auth` propunu tüketiyor, yani `types/inertia.ts`'in
`AuthUser` tipinin ilk gerçek müşterisi bunlar. Layout tiplendiğinde her
sayfanın layout'a ne geçirmesi gerektiği derleyici tarafından zorlanır.

### Adım 4 — Özellik bileşenleri (`Components/AiInsights/**`, `Components/Dashboard/**`, 14 dosya)

Wave 1'de zaten monolitlerden ayrılıp kendi klasörlerine taşındılar; sınırları
net ve her biri tek bir prop şekli tüketiyor (`AssignableCard`, `TalentRow`,
`DashboardStats` …). Adım 2 ve 3 bittiğinde bunlar neredeyse mekanik iş.

### Adım 5 — Sayfaların `Partials/`'ları (`Pages/**/Partials/**`, 19 dosya)

`Sprints/Partials` (9), `Admin/Partials` (7), `Profile/Partials` (3).
Sayfanın kendisinden önce gelmeleri gerekir: sayfa bunları import ediyor.

### Adım 6 — Sayfa bileşenleri (`Pages/**/*.jsx`, 17 dosya) + `app.jsx`

En son. Her sayfa için tip zaten hazır — `types/pages.ts`'teki eşlenik
(`SprintsIndexPageProps`, `ChatRoomPageProps`, …) — dolayısıyla bu adım
"tipi yazmak" değil, "hazır tipi bağlamak" olur:

```tsx
export default function Index({ initialSprints, skillOptions }: SprintsIndexPageProps) {
```

`Dashboard.jsx` bilinçli olarak en sona bırakılmalı: tek bir
`Inertia::render` propu almıyor, verisini `GET /api/v1/dashboard`'dan
çekiyor (şekli `types/api.ts`'te) ve dosya uygulamanın en büyüğü.

Uygulamanın giriş noktası `resources/js/app.jsx` de bu adıma dahildir; en
sonda, tek başına çevrilmelidir — `createInertiaApp`'in `resolve` callback'i
`import.meta.glob` üzerinden çalışıyor ve dosya uzantısı deseni orada
elle geçiyor.

### Adım 7 — Test dosyaları (8 dosya)

En son, ve **isteğe bağlı.** Gerekçe §6'da.

---

## 5. Bir `.jsx` sayfası bu tipleri bugün nasıl tüketir?

Sayfalar JavaScript kaldığı için tipler JSDoc üzerinden bağlanır. Bu,
çalışma zamanında sıfır etkiye sahiptir — sadece editör ve (ileride
`checkJs` açılırsa) `tsc` okur:

```jsx
/** @typedef {import('@/types').SprintsIndexPageProps} Props */

/** @param {Props} props */
export default function Index({ initialSprints, availableSkills, skillOptions }) {
    // initialSprints artık editörde SprintWithTasks[] olarak biliniyor.
}
```

Tek bir değer için kısa biçim:

```jsx
/** @type {import('@/types').VaultSprint | undefined} */
const activeSprint = sprints.find((s) => s.id === selectedSprint?.id);
```

`usePage()` için tip argümanı vermeye gerek yok: `types/inertia.ts`,
Inertia 3'ün `InertiaConfig` arayüzünü genişleterek `auth`'u global olarak
tanıtıyor.

Bu satırları eklemek **zorunlu değildir.** `checkJs: false` olduğu için
eksik bir JSDoc bir hata üretmez; eklemek yalnızca o dosyada editör
desteğini açar.

---

## 6. Sıkılaştırma yolu ve bilinen sürtünmeler

### `checkJs`'i açmak

`checkJs: true` bugün açılırsa 70 `.jsx` dosyası bir anda denetime girer ve
yüzlerce hata üretir — çoğu gerçek bir kusur değil, sadece tip bilgisi
olmayan koddur. Açılabilmesi için önce:

1. §4'teki Adım 1–3 bitmeli (yardımcılar, atomik bileşenler, layout'lar).
2. Kalan her `.jsx` dosyası ya `.tsx` olmalı ya da §5'teki JSDoc'u almalı.
3. Ancak o zaman `checkJs: true` — ve tercihen önce tek bir klasörde,
   dosya başına `// @ts-check` ile denenerek.

Ara adım olarak `strict` altındaki tek tek bayrakları
(`noUncheckedIndexedAccess`, `exactOptionalPropertyTypes`) açmak da
mümkündür; ikisi de bugünkü `types/` dilimini kırmıyor ama `.jsx` göçünden
önce açmak erken olur.

### TypeScript sürümü 6.x'te sabitlendi

`typescript@7.0.2` yayında ve `tsc --noEmit` onunla sorunsuz çalışıyor, ama
`typescript-eslint@8` onu **desteklemiyor** ve `npm run lint` şu hatayla
tamamen düşüyor:

> `typescript-eslint does not support TS 7.0.`

`typescript-eslint@8.68.0`'ın peer aralığı `typescript >=4.8.4 <6.1.0`.
Depodaki `.npmrc` (`legacy-peer-deps=true`, ESLint 10 / `eslint-plugin-react`
çakışması için) bu ihlali **sessizce yutuyor** — yani `npm install typescript`
uyarısız biçimde 7.x kurup lint'i kırıyor. Bu, `.npmrc`'nin kendi
yorumundaki uyarının ("gerçek peer uyumsuzlukları da sessizce yutulur")
gerçekleşmiş hâlidir.

#### Aralık neden `~6.0.3` (caret DEĞİL)

`package.json` şu satırı taşıyor:

```jsonc
"typescript": "~6.0.3"   // yalnızca 6.0.x
```

Bu darlık **bilinçlidir ve TypeScript 6.0'a ait hiçbir özellikle ilgisi
yoktur.** Tek sebebi yukarıdaki peer aralığıdır: `^6.0.3` yazılsaydı
`>=6.0.3 <7.0.0` çözülürdü ve TypeScript **6.1** yayınlandığı gün temiz bir
klonun `npm install`'ı, bir lockfile tazelemesi ya da otomatik bir bağımlılık
yükseltmesi peer penceresinin dışına çıkardı. `legacy-peer-deps=true` yüzünden
npm bunu ERESOLVE ile bildirmez — hata yalnızca `npm run lint` çalıştığında,
"typescript-eslint does not support TS ..." biçiminde ortaya çıkar.
`package-lock.json` bugün 6.0.3'ü sabitliyor, ama bir sonraki çözümlemeyi
yöneten şey lockfile değil manifest aralığıdır.

Açık biçimi tercih ediliyorsa `">=6.0.3 <6.1.0"` de aynı işi görür.

**Bu aralığı genişletirken:** `typescript-eslint`'i AYNI commit'te, peer
aralığı hedeflenen TypeScript sürümünü kapsayan bir sürüme yükseltin ve
`npm run lint`'i çalıştırıp doğrulayın. Yalnızca `typescript` aralığını
gevşetmek, kırılmayı bir sonraki yayına ertelemekten başka bir şey yapmaz.

Ayrıca TypeScript 7 `baseUrl` seçeneğini tamamen kaldırdı ve `paths`
girdilerinin göreli (`./` ile başlayan) olmasını şart koşuyor. `tsconfig.json`
bu yüzden `baseUrl` kullanmıyor ve eşlemeler `./resources/js/*` biçiminde
yazıldı — anlamı `jsconfig.json`'daki ile birebir aynı, ama hem 6.x hem 7.x
ile çalışıyor.

**Yükseltme koşulu:** `typescript-eslint` TS ≥7.1 desteğini yayınladığında
(izleme: `typescript-eslint/typescript-eslint#10940`) `typescript` 7'ye
alınabilir; `tsconfig.json`'da değişiklik gerekmeyecek.

### Ziggy'nin global `route()`'u

`resources/views/app.blade.php` `@routes` direktifini basıyor; bu, sayfaya
global bir `route()` fonksiyonu ve bir `Ziggy` nesnesi ekliyor. İkisi de bir
modülden import edilmiyor, dolayısıyla TypeScript onları görmüyor.

Bugün bu bir sorun değil çünkü `route()`'u yalnızca `.jsx` dosyaları çağırıyor
ve onlar denetlenmiyor; ESLint tarafında ikisi de hem `.js/.jsx` hem
`.ts/.tsx` bloğunda `readonly` global olarak tanımlı.

Bir `.tsx` dosyası `route()` çağırmaya başladığında iki seçenek var:

1. `ziggy-js`'i import etmek — `tsconfig.json` yol eşlemesi (`ziggy-js` →
   `./vendor/tightenco/ziggy`) bunun için zaten duruyor.
2. Global olarak bildirmek: `resources/js/types/globals.d.ts` içinde
   `declare global { const route: typeof import('ziggy-js').default }`.

Tercih (1) olmalı: global bildirim çalışma zamanında var olmayan bir şeyi de
var gibi gösterebilir.

### `withSum` toplamları sayı değil

`DropboxController::index()` kotayı `withSum` ile hesaplıyor. Eloquent bu
takma adlara cast eklemiyor (`withAggregate` yalnızca `withExists` için
`bool` cast'i koyar), dolayısıyla MySQL'in `SUM()`'ı ondalık **string**,
SQLite'ınki sayı, dosyası olmayan sprintte ise `null` döner. `VaultSprint`
tipi bunu `number | string | null` olarak yazıyor — `Dropbox/Index.jsx`
zaten `Number(... ?? 0)` ile temizliyordu, tip artık bunun neden gerektiğini
söylüyor.

### İlişki adları snake_case'e dönüyor

`Model::$snakeAttributes` varsayılan olarak `true`, yani `requiredSkills()`
ilişkisi JSON'a `required_skills`, `userOne()` ise `user_one` olarak iniyor.
`types/models.ts` bunu böyle yazıyor. Kod tabanında hâlâ ikisini birden
deneyen bir yer var (`Components/Dashboard/ActiveLogsPanel.jsx`,
`t.required_skills || t.requiredSkills`); o dosya `.tsx`'e çevrildiğinde ikinci
dal tip hatası verecek ve silinebilecek.

### Test dosyaları neden `.ts` değil?

`utils/datetime.test.js` bilinçli olarak `.js` bırakıldı. Test,
`Intl.DateTimeFormat`'ı `{ resolvedOptions: () => ({ timeZone }) }` döndüren
bir sahte ile değiştiriyor; bu nesne `Intl.DateTimeFormat`'ın tam arayüzünü
karşılamıyor ve `strict` altında `as unknown as ...` gibi bir dizi cast
gerektirirdi. Cast'lerle dolu bir test dosyası, tipten hiçbir güvence almadan
okunabilirliğini kaybeder. İçe aktarım zaten uzantısız
(`from './datetime'`), bu yüzden `datetime.js` → `datetime.ts` dönüşümü test
dosyasına hiç dokunmadan tamamlandı ve 60 testin hepsi yeşil kaldı.

Aynı ölçüt diğer testler için de geçerli: bir test dosyası ancak sahteleme
(`vi.mock`, `vi.spyOn`) yapmadığı ya da sahtelediği şeyin tam arayüzünü
karşılayabildiği zaman `.tsx` olmalı.

---

## 7. Özet: sonraki adımın kapsamı

Bir sonraki dalga için en küçük anlamlı iş paketi **§4 Adım 1 + Adım 2**'dir:
3 saf yardımcı modül ve 12 atomik bileşen. 74 test-dışı kaynak dosyanın
yaklaşık beşte biri, ama uygulamanın en çok import edilen kısmı; bittiğinde
`checkJs` tartışmasını yapmak için gereken zemin oluşur.
