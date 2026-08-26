# ADR-0002 — Eşleştirme motoru kural tabanlı kalır; ML modeli eğitilmez

**Durum:** kabul edildi (Faz 3'te alındı; `docs/PROGRESS.md` Karar 6'nın ADR karşılığı)

## Bağlam

Ürün "AI destekli görev eşleştirme" iddiasıyla geliyordu. Denetim bu iddianın
altında ne olduğunu ölçtü (`docs/AUDIT.md` D-6): ortada eğitilmiş hiçbir şey yok,
143 satırlık tek bir dosyada deterministik bir kural yığını var — TF-IDF benzerliği,
sonucu keyfi olarak `× 1.5 × 100` "boost" eden bir çarpan, görev metnindeki her
kelime için **+25 puan** veren bir "direct hit" kuralı (substring eşleştiği için
"java" kelimesi "javascript" içinde de sayılıyordu), 12 satırlık bir CSV'den gelen
ağırlık ve sonunda `min(100, ...)` kırpması.

Etkisi ölçüldü: +25'lik hit puanları yüzünden çoğu eşleşme hızla %100'e doyuyordu,
yani `match_percentage` istatistiksel hiçbir anlam taşımıyordu.

Bunu düzeltmenin iki yolu vardı: kuralları dürüst ve ölçülebilir hâle getirmek, ya
da doğrudan bir model eğitmek.

## Karar

**Model eğitilmez. Skorlama kural tabanlı ama dürüst bir çekirdeğe taşınır** ve
yanında bir değerlendirme altyapısı kurulur (Faz 3B → 3C).

Şipmen edilen biçim (`ai-engine/app/services/scoring.py`, `docs/MATCHING.md`
"Scoring"):

```
score = w1·coverage + w2·proficiency_fit + w3·freshness + w4·text_sim
        w1 + w2 + w3 + w4 = 1,   her bileşen ∈ [0, 1]
match_score = round(score × 100, 1)
```

Ağırlıklar `coverage 0.50, proficiency_fit 0.25, freshness 0.15, text_sim 0.10`.

**Model neden eğitilemez — ölçülmüş sebep:** Ground truth üretebilecek tek kaynak
`card_user` + `cards.is_completed`. Canlı veritabanında bu sayı **sıfır**
(`docs/MATCHING.md:1001-1024` — `cards WHERE is_completed = 1` → 0 satır). Etiketsiz
bir problemde model eğitmek tanımsızdır. Üstelik etiketler var olsaydı bile
**kirliydi**: `user_skill.created_at` hiç yazılmadığı için (`docs/AUDIT.md` E-8,
`docs/PROGRESS.md` engel 7) bir yeteneğin atamadan önce mi sonra mı kazanıldığı
ayırt edilemiyordu — yani kullanıcının profili kısmen hangi görevi aldığının
**sonucu**. Bu hacim ve bu gürültüyle bir model ya ezberler ya gürültüyü öğrenir;
her iki durumda da kural tabanlı bir temel çizgiden daha kötü ve çok daha az
açıklanabilir olur.

**Kural tabanlı çekirdek ML'in alternatifi değil, ön hazırlığıdır.** Dört bileşen
(`coverage`, `proficiency_fit`, `freshness`, `text_sim`) doğrudan **feature**
olacak şekilde tasarlandı.

**ML'in gireceği eşik ve biçim — açıkça yazılı:**

- **Eşik:** temiz şekilde **≥ birkaç yüz tamamlanmış atama**. "Temiz"in ön koşulu
  `Card::users()` ilişkisine `withTimestamps()` eklenmesidir; o damga olmadan
  hiçbir kayıt `clean` sayılamaz (`docs/MATCHING.md:1144-1150`, madde 1).
- **Biçim:** `w1..w4` elle seçilmek yerine lojistik regresyon veya
  learning-to-rank ile **veriden öğrenilir**. Model bileşenleri değiştirmez,
  yalnızca ağırlıklandırır.

## Sonuçlar

- **Skor bir olasılık değil, bir uyum endeksidir ve arayüz bunu söyler.** Gerçek
  kalibrasyon (isotonic regression, Platt scaling) bin başına yüzlerce etiketli
  sonuç ister; sıfır tamamlanmış atama varken "80 = %80 başarı olasılığı" gibi bir
  cümle kurulamaz. `resources/js/Pages/AiInsights.jsx` bunu ekranda skorların
  yanında yazıyor (`docs/MATCHING.md` "Calibration").
- **Ağırlıklar gerekçeye dayanıyor, ölçüme değil — ve bu gizlenmiyor.**
  `eval/tune_weights.py` 0.05 kafesinde 969 ağırlık vektörü tarıyor ve **969'u da
  aynı skoru alıyor**: sentetik fikstürdeki her aday her yeteneği eşiğin üstünde
  taşıdığı ve hiçbirinde `expires_at` olmadığı için `proficiency_fit` ve
  `freshness` tam da ayırması gereken adaylar arasında **sabit**. Yani ölçüm
  ağırlıkları ayırt etmiyor; grid search tek bir yararlı şey kanıtlıyor — şipmen
  edilen ağırlıklar bir tuning başarısızlığını gizlemiyor.
- **Elde gerçek değerlendirme kanıtı yok ve doküman bunu iddia etmiyor.** Sentetik
  fikstür `"source": "synthetic"` etiketiyle işaretli, `run_eval.py` her koşumda
  uyarı basıyor, ve gerçek veri boş olduğunda araç **sıfır tablosu basmak yerine
  `1` ile çıkıyor**. Güvence, sayılardan değil davranış testlerinden geliyor.
- **Bir sonraki fazın işi tanımlı:** Faz 9 öneri döngüsünü kapatıp gerçek atama
  verisi toplayacak (`docs/ROADMAP.md`, Faz 9). O veri gelene kadar ML kapısı
  kapalı — ve kapalı olmasının sebebi burada yazılı.
