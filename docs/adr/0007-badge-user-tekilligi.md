# ADR-0007 — `badge_user` pivotunda `(user_id, badge_id)` tekildir

**Durum:** kabul edildi (commit `effe65f`). Faz 2'deki "şimdilik dokunma" kararının
(`8f318f6`) yerini alır.

## Bağlam

Faz 2 pivot tablolarını sıkılaştırırken `user_skill` ve `card_user`'a unique
constraint ekledi ama **`badge_user`'ı bilerek dışarıda bıraktı**. O zamanki gerekçe
commit gövdesinde yazılı (`8f318f6`):

> badge_user was left alone on purpose - duplicates there are not an accident but
> the current product behaviour, since the talent matrix assumes a badge can be
> earned more than once.

Yani iki ayrı sinyal "mükerrer satır kasıtlı" diyordu: `TalentMatrixController`'ın
`badge->id . '-' . $historyIndex` biçiminde id üretmesi, ve bunu doğrulayan bir test.

Ayrıca tablonun kendi geçmişi de karışıktı: tekilliği ekleyecek olan migration
çağrıyı bir `if (! Schema::hasTable('badge_user'))` koşulunun içine sarmıştı ve tablo
zaten var olduğu için constraint **hiç uygulanmamıştı**
(`2026_05_04_093542_create_final_badge_pivot_tables.php:21-22`). Yani şemanın
taşıması gereken bileşik anahtar hiçbir zaman yürürlüğe girmemişti.

## Karar

Varsayım yeniden incelendi ve **yanlış olduğu ölçüldü**: mükerrer satır üreten
gerçek bir kod yolu yok. `(user_id, badge_id)` **tekil** yapılır; model "bir kullanıcı
bir rozeti bir kez taşır, süresi tazelenir".

Kanıtlar
(`2026_08_26_090500_add_unique_constraint_to_badge_user_table.php:9-29` docblock'u):

- `BadgeAwardService::awardForCompletedTask()` **`syncWithoutDetaching`** kullanıyor
  — mevcut pivot satırını günceller, yeni satır açmaz.
- `UserManagementController` rozet atamasında **`sync()`** kullanıyor.
- Mükerrer satırı **yalnızca testler** üretiyordu, o da ham
  `DB::table('badge_user')->insert()` ile.
- Pivot şeması (`last_earned_at`, `expires_at`) zaten bu model için tasarlanmış.

"Mükerrerlerin koruduğu zengin geçmiş" argümanı da ayakta durmuyor:
`syncWithoutDetaching` her tazelemede `last_earned_at`'i **eziyor**, yani biriken bir
şey yok. `TalentMatrixController`'daki `historyIndex` de bir geçmiş özelliği değildi
— kendi yorumu, React reconciliation'ı bozan bir `rand()` çağrısının yerine
konduğunu söylüyor ve sayfa onu yalnızca **key** olarak kullanıyor. Tekillik gelince
rozet id'si tek başına kararlı olduğu için `historyIndex` kaldırıldı.

## Sonuçlar

- **Davranış değişmedi; şema koda yetişti.** Mevcut bir rozetin çoğaltılmak yerine
  tazelendiğini doğrulayan action testi **hiç dokunulmadan** geçiyor — kanıt bu.
- **Migration savunmacı olarak dedup ediyor.** Canlı veritabanında bu tabloda 0 satır
  olduğu doğrulandı, ama başka ortamlarda (eski dump, yerel kopya) mükerrer
  kalabilir. `up()` her `(user_id, badge_id)` çifti için `last_earned_at`'i en yeni
  olan satırı tutuyor, eşitlikte en büyük `id`'yi seçiyor, kalanları siliyor
  (`:73-98`).
- **`down()` naif olamıyor — MySQL'e özgü bir tuzak var.** Unique index'in en soldaki
  kolonu bir foreign key kolonu olduğunda MySQL, o FK için daha önce açtığı tek
  kolonluk index'i (`badge_user_user_id_foreign`) gereksiz sayıp **düşürüyor**. Sade
  bir `dropUnique()`, "Cannot drop index ...: needed in a foreign key constraint"
  (**errno 1553**) ile patlıyor. `down()` bu yüzden önce FK'nin ihtiyaç duyduğu
  index'i geri kuruyor, sonra unique'i düşürüyor; index hâlâ duruyorsa (bu davranışı
  göstermeyen SQLite) tekrar oluşturmuyor (`:47-71`).
- **Aynı tuzak başka bir yerde de kayıtlı.** Faz 5'te vault kotası için kapsayıcı bir
  `(sprint_id, file_size)` index'i **eklenmedi**; en soldaki kolonu FK olan bir index,
  MySQL'i tam olarak bu şekle sürüklüyor (`docs/PROGRESS.md`, Karar 7.2). Yani bu
  ADR yalnızca bir tabloyu değil, tekrarlayan bir sınıf hatayı da kayda geçiriyor.
- **Genel ders:** "kod böyle davranıyor" ile "şema bunu garanti ediyor" aynı şey
  değil. Buradaki gecikmenin sebebi bir yorum satırı ve bir testin, ölçüm yapılmadan
  **niyet kanıtı** sayılmasıydı.
