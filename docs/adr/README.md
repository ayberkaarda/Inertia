# Mimari Karar Kayıtları (ADR)

Bu klasör, projede **gerçekten verilmiş** mimari kararları kayda geçirir. Amaç bir
karar deposu kurmak değil; **gerekçeyi kararın kendisi kadar kalıcı kılmak.**

Bir kararın gerekçesi kaybolduğunda karar da kaybolur: reddedilmiş bir fikir altı
ay sonra "yeni fikir" olarak geri gelir, kabul edilmiş bir kısıt ise sebebi
bilinmediği için "temizlik" adına sökülür. Bu yüzden burada **reddedilen kararlar
da** kabul edilenler kadar yer tutar.

## Biçim

Her ADR beş başlık taşır: **Başlık · Durum · Bağlam · Karar · Sonuçlar.**
Her ADR'de en az bir **kanıt** vardır — `dosya:satır` referansı, bir commit, veya
konuyu ölçmüş bir teknik doküman. Kanıtı olmayan gerekçe bu klasöre girmez.

Durumlar: `kabul edildi` · `reddedildi` · `değiştirildi (ADR-XXXX ile)`.

Bir ADR yazıldıktan sonra **düzenlenmez**. Karar değişirse yeni bir ADR yazılır ve
eskisinin durumu güncellenir — böylece kararın geçmişi de okunabilir kalır.

## Kayıtlar

| # | Karar | Durum |
|---|---|---|
| [0001](0001-redis-queue-cache-session.md) | Kuyruk, önbellek ve oturum için Redis; istemci olarak `predis` | kabul edildi |
| [0002](0002-kural-tabanli-skorlama-ml-degil.md) | Eşleştirme motoru kural tabanlı kalır, ML modeli eğitilmez | kabul edildi |
| [0003](0003-ai-servisi-hmac-guvenlik-modeli.md) | AI servisi çağrıları HMAC-SHA256 ile imzalanır | kabul edildi |
| [0004](0004-uctan-uca-sifreleme-yok.md) | Chat uçtan uca şifrelenmez | reddedildi (E2E) |
| [0005](0005-docker-ilk-faz.md) | Docker Compose, kod çalışmasından önceki ilk faz | kabul edildi |
| [0006](0006-inertia-yukseltmesi-tek-commit.md) | Inertia'nın sunucu ve istemci yarıları tek commit'te yükseltilir | kabul edildi |
| [0007](0007-badge-user-tekilligi.md) | `badge_user` pivotunda `(user_id, badge_id)` tekildir | kabul edildi |
| [0008](0008-red-spatie-laravel-data.md) | `spatie/laravel-data` DTO katmanı | reddedildi |
| [0009](0009-red-sentry.md) | Sentry hata izleme | reddedildi |
| [0010](0010-red-cok-kiracililik.md) | Çok-kiracılılık / workspace scoping | reddedildi |
| [0011](0011-red-embedding-tabanli-eslestirme.md) | Embedding tabanlı eşleştirme | reddedildi |
| [0012](0012-red-sahiplik-tabanli-sprint-yetkisi.md) | Sahiplik tabanlı sprint yetkisi (`sprints.user_id` salt köken kaydı) | reddedildi |
| [0013](0013-red-workspaces-yeniden-adlandirma.md) | Workspaces yeniden adlandırılması | reddedildi |
| [0014](0014-red-is-completed-okuma-yollarinin-degistirilmesi.md) | `is_completed` okuma yollarının `status`'a çevrilmesi | reddedildi |

## Kaynaklar

Bu ADR'lerin dayandığı belgeler:

- `docs/PROGRESS.md` — "Verilen kararlar" bölümü, faz durumu, bilinen engeller
- `docs/ROADMAP.md` — "Değerlendirildi, yapılmayacak" tablosu
- `docs/AUDIT.md` — denetim bulguları ve kanıtları
- `docs/MATCHING.md` — eşleştirme servisi sözleşmesi, skorlama, değerlendirme
- `docs/E2E-DESIGN.md` — uçtan uca şifreleme tasarımı ve tavsiyesi
- `git log` — faz commit'lerinin gövdeleri (kararların çoğu orada yazılı)
