# ADR-0011 — Embedding tabanlı eşleştirme

**Durum:** reddedildi (Faz 3C; `docs/MATCHING.md` "Matching: an alias table, not a
substring test, not an embedding" ve `docs/ROADMAP.md` #4)

## Bağlam

Yenilenmesi gereken şey, görev metnindeki teknoloji adlarını kullanıcı profilindeki
yeteneklerle eşleştiren katmandı. Eski hâli **substring testiydi** ve ölçülmüş bir
hata üretiyordu: `"java"` kelimesi `"javascript"` metninin içinde geçtiği için,
yalnızca JS bilen bir aday bir Java görevinde **27.2** puan alıyordu — aynı ölçüde
alakasız bir MySQL adayının **2.2** aldığı yerde (`docs/MATCHING.md` "What was
deleted").

Bunu düzeltmenin iki yolu vardı: bir sözlük (alias tablosu) veya bir embedding
modeli (sentence-transformer + kosinüs benzerliği).

## Karar

**Embedding kullanılmaz. Sözlük kullanılır.** `ai-engine/data/skill_aliases.yaml` —
~90 kanonik kavram, ~170 yüzey biçimi; açılışta yüklenip doğrulanıyor
(`app/services/aliases.py`). Eşleşme **tam**, bütün token'lar veya bütün çok
kelimeli ifadeler üzerinde.

Gerekçe (`docs/MATCHING.md`, "Why not embeddings"):

- **~90 kavram ölçeğinde** bir sentence-transformer ~90 MB'lık bir model, bir
  ısınma maliyeti ve **kimsenin ayıklayamayacağı bir arıza sınıfı** getirir
  ("Redis'i neden %30 Kafka sandı?") — bir sözlüğün **tam olarak** cevapladığı bir
  soruya.
- Sözlük yanlış cevap verdiğinde düzeltmesi tek satır; embedding yanlış cevap
  verdiğinde düzeltmesi bir model değişikliği ve yeniden değerlendirme.

Sözlüğün taşıdığı ve bir embedding'in **veremeyeceği** garantiler:

- **En uzun ifade kazanır ve token'larını tüketir**, böylece `tailwind css` tek bir
  kavram — bir Tailwind görevi CSS bilen herkesi kredilendirmiyor.
- `symbol_forms` noktalamanın **adın kendisi olduğu** birkaç ismi koruyor: `c#` →
  `csharp`, `.net` → `dotnet`, `ci/cd` → `cicd`. Onsuz `.net` sıradan bir Türkçe
  kelime olan `net` token'ına düşerdi.
- `text_ambiguous` (`go`, `rust`, `swift`, `dart`) yalnızca **beyan edilmiş
  veriden** okunuyor, düz metinden asla kazınmıyor — "go to the dashboard" bir
  Golang görevi değil.
- **Tablonun hiç duymadığı bir yetenek kendi normalize biçimine düşüyor**, yani
  `cobol` yazan iki kişi hâlâ birbiriyle ve COBOL isteyen bir görevle eşleşiyor.
  3C öncesi taksonomi dışındaki bir yetenek **tam olarak sıfır** ediyordu — bir
  COBOL uzmanının COBOL görevinde `0.0` almasının sebebi buydu.
- Türkçe kesme işaretli ekler bedavaya düşüyor (`Laravel'de` → `laravel de`).
  Kesmesiz yazılanlar (`Reactte`) **düzelmiyor** ve bu bilinen sınır açıkça
  yazılı — çözümü tabloya bir satır eklemek, bir stemmer cıvatalamak değil.

## Sonuçlar

- **Kararın tersine dönme koşulu sayıyla tanımlı:** tablo birkaç yüz kavramı geçtiğinde
  ve yüzey biçimlerini eklenebileceğinden daha hızlı kaçırmaya başladığında bu takas
  değişir. **Henüz değişmedi.**
- **Bu, ADR-0002'nin (ML değil) aynı kararı değil, komşusudur.** ADR-0002 skorun
  **ağırlıklarını** veriden öğrenmeyi erteliyor; bu ADR **eşleştirme katmanını**
  bir modele devretmeyi reddediyor. İkisi bağımsız: gerçek atama verisi geldiğinde
  ADR-0002 açılır, bu ADR açılmaz.
- `docs/ROADMAP.md` #4 ikisini tek satırda birleştiriyor ve ortak kanıtı veriyor:
  tamamlanmış atama sayısı **0**.
- **Sözlüğün bilinen boşluğu kayıt altında:** `domains` alanı **kısmi** — 90
  kavramın yalnızca 11'i taşıyor. Bu tasarım değil, miras: elle yazılmış bir örnek
  dosya `mysql`'i listeleyip `postgresql`'i listelemediği için `mysql` tie-breaker'a
  bir `database` token'ı katıyor, `postgresql` katmıyor. Boşluk **bilerek** açık
  bırakıldı, çünkü kapatmak golden kayıtları oynatırdı ve bu ayrı bir değişikliktir
  (`docs/MATCHING.md`, "The domain table, and the gap left in it on purpose").
- **Beraberinde bir dosya emekliye ayrıldı.** Taksonomi CSV'si (`weight` kolonu ölü,
  `category` kolonu skoru gerçekten oynatıyordu) doğrudan silinmedi — 11 `category`
  satırı `skill_aliases.yaml`'a `domains` olarak **bayt bayt** taşındı ve golden
  kayıtlar binde bir bile oynamadı. Dosyayı emekliye ayırmak ile beslediği sayıları
  değiştirmek iki ayrı değişikliktir; ikisini birden yapmak **ikisini de**
  incelenemez kılar. Not: o dosya depoya hiç commit edilmemişti (tek bir
  geliştiricinin diskindeydi) ve içeriği bir veri seti değil, UI'da "Kaggle
  Predictive Matcher" diye anılan **11 satır elle yazılmış örnek veriydi** — hiçbir
  Kaggle veri seti işin içinde olmadı.
