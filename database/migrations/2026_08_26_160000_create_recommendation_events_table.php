<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Öneri döngüsünün kaydı (Faz 9, madde 3).
 *
 * NEDEN VAR: bugüne kadar öneri ekranı çıkmaz sokaktı — motora bir metin
 * gidiyor, ekrana bir liste geliyor ve HİÇBİR ŞEY kaydedilmiyordu. Bu yüzden
 * "öneri kabul oranı" sorusu sorulamıyordu: ne gösterildiğinin ne de
 * gösterilenden birinin seçilip seçilmediğinin bir izi vardı. Bu tablo o iki
 * olayı kaydeder ve sorunun ilk kez cevaplanabilmesini sağlar.
 *
 * ---------------------------------------------------------------------------
 * ŞEMA KARARI 1 — GÖSTERİM VE SEÇİM AYRI SATIRLARDIR, TEK SATIR DEĞİL
 * ---------------------------------------------------------------------------
 * Alternatif, gösterim başına tek satır tutup seçim gerçekleştiğinde o satırı
 * UPDATE etmekti (`selected_user_id` doldurulur). Üç nedenle reddedildi:
 *
 *  a) Kayıt EKLEMELİ (append-only) olmalı. VaultAuditLog ile aynı ilke: bir
 *     olay kaydının sonradan yeniden yazılabilmesi, kaydın kendisini
 *     tartışmalı hâle getirir. Burada `UPDATED_AT = null` ve bu satırları
 *     güncelleyen hiçbir kod yolu yok.
 *  b) Bir gösterimden BİRDEN FAZLA seçim çıkabilir: atama çoka-çok bir pivota
 *     yazıyor (`card_user`), yani admin aynı öneri listesinden iki kişiyi de
 *     karta atayabilir. Tek satır bu gerçeği taşıyamaz; ikincisini sessizce
 *     yutar ya da birincisini ezerdi.
 *  c) Seçim, gösterimden BAĞIMSIZ da olabilir: Sprints ekranından yapılan bir
 *     atamanın arkasında hiçbir öneri yoktur. Aşağıdaki `recommendation_id`
 *     NULL'lu satırlar tam olarak bunlardır ve bilerek kaydediliyorlar —
 *     böylece "atamaların kaçta kaçı öneri motoru üzerinden yapıldı" sorusu
 *     da aynı tablodan, ek maliyet olmadan cevaplanabiliyor.
 *
 * İki olay TEK TABLODA duruyor (ayrı iki tablo değil), çünkü ikisi de aynı
 * şeyin — bir öneri döngüsünün — parçası ve kabul oranı TEK sorguyla
 * hesaplanabilmeli (bkz. App\Models\RecommendationEvent::acceptanceRate()).
 * İki tablo, o sorguyu bir JOIN'e ya da iki ayrı sorguya çevirirdi.
 *
 * `recommendation_id` (uuid) iki olayı birbirine bağlayan korelasyon
 * anahtarıdır. Otomatik artan bir id'ye referans YERİNE uuid seçildi, çünkü
 * bu değerin istemciye gidip geri dönmesi gerekiyor (öneri yanıtında çıkar,
 * atama isteğinde geri gelir) ve satır kimliği sızdırmak istemiyoruz.
 *
 * ---------------------------------------------------------------------------
 * ŞEMA KARARI 2 — SKORLAR JSON, AYRI SATIR DEĞİL
 * ---------------------------------------------------------------------------
 * Aday başına ayrı satır (`recommendation_candidates` benzeri bir tablo) daha
 * "normal" görünürdü ama:
 *
 *  a) SICAK YOL MALİYETİ. Roadmap'in kendi riski: "öneri gösterimini
 *     kaydetmek sıcak yola bir yazma ekler; RosterCache'in kazandırdığı
 *     sorgu tasarrufunun bir kısmı geri verilir." Aday başına satır, tek
 *     INSERT'i N+1 INSERT'e çevirirdi. JSON ile gösterim başına maliyet
 *     SABİT: bir satır.
 *  b) SKOR ŞEKLİ SÜRÜMLÜ. Motor bugün dört bileşen döndürüyor
 *     (coverage / proficiency_fit / freshness / text_sim); beşincisi
 *     eklendiğinde normalize bir tablo migration ister. JSON, o gün ne
 *     gösterildiyse onu olduğu gibi dondurur.
 *  c) ANLIK GÖRÜNTÜ SEMANTİĞİ. VaultAuditLog'un `file_name`'i neden
 *     denormalize ise bu da öyle: kayıt "o an ekranda ne yazıyordu"yu
 *     saklamalı. Kullanıcı sonradan yetenek kazanınca geçmişteki bir öneri
 *     kaydının skoru değişmemeli.
 *  d) GERİ DÖNÜŞÜ VAR. Aggregate ihtiyacı doğarsa MySQL 8 JSON_TABLE ile
 *     sorgulanabiliyor; gerekirse normalize etmek bir backfill script'i
 *     demek — veri kaybı değil. Ters yön (atılmış skoru geri getirmek)
 *     mümkün değil.
 *
 * Liste BAŞTAN KIRPILIYOR (RecommendationEventLogger::MAX_STORED_CANDIDATES).
 * Seçim sıralamanın tepesinde olur; kuyruğu saklamak bir kayıt satırını yük
 * dökümüne çevirirdi. Gerçek aday sayısı `candidate_count`'ta duruyor, yani
 * kırpma SESSİZ DEĞİL.
 *
 * ---------------------------------------------------------------------------
 * ŞEMA KARARI 3 — KULLANICI SİLİNİRSE NE OLUR
 * ---------------------------------------------------------------------------
 * Üç yabancı anahtarın üçü de `nullable + nullOnDelete`, HİÇBİRİ cascade
 * DEĞİL. Cascade, "bu kişi önerildi ve seçilmedi" kaydını kişi silindiğinde
 * yok ederdi — yani kaydın var olma sebebini. nullOnDelete "yabancı anahtar
 * hiç olmasın" seçeneğine tercih edildi: hedef yaşadığı sürece işaretçinin
 * geçerli olduğu garanti (geri dönüştürülmüş bir id'ye sessizce join'lenen
 * artık satır olmaz), hedef gidince işaretçi NULL olur ve hikâyeyi
 * denormalize kolonlar taşır: `card_title`, `selected_user_name` ve
 * `candidates` JSON'unun içindeki isimler.
 *
 * KİŞİSEL VERİ / SAKLAMA SÜRESİ: bu tablo "kim kime önerildi" bilgisini
 * tutar. Roadmap'in riski aynen geçerli — saklama süresi baştan
 * tanımlanmazsa sonradan tanımlanması zorlaşır. Süre modelde sabit olarak
 * duruyor (RecommendationEvent::RETENTION_DAYS) ve `stale()` scope'u ile
 * sorgulanabilir. Süreyi UYGULAYAN bir süpürücü bu fazın kapsamında değil;
 * kapsamda olan, süreyi ve onu hangi kolonun taşıdığını BUGÜNDEN
 * sabitlemektir.
 *
 * ---------------------------------------------------------------------------
 * INDEXLER
 * ---------------------------------------------------------------------------
 *  (recommendation_id)            — bir gösterimi seçimlerine bağlayan
 *                                   korelasyon araması; kabul oranı
 *                                   sorgusunun da dayanağı.
 *  (event_type, created_at)       — "son X gündeki gösterimler / seçimler".
 *  (card_id, created_at)          — "bu kart için ne önerildi, ne seçildi".
 *  (selected_user_id, created_at) — "bu kişi kaç kez seçildi, ne zaman".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recommendation_events', function (Blueprint $table) {
            $table->id();

            // impression | selection (App\Models\RecommendationEvent::EVENT_TYPES)
            $table->string('event_type', 16);

            // Gösterimi seçimlerine bağlayan korelasyon anahtarı. Öneri
            // motorundan geçmemiş bir atamada NULL — bkz. ŞEMA KARARI 1(c).
            $table->uuid('recommendation_id')->nullable();

            $table->foreignId('card_id')->nullable()->constrained()->nullOnDelete();

            // Anlık görüntü: card_id nullOnDelete olduğu için kart silindiğinde
            // satır yalnızca "bir şey için öneri yapıldı" demeye başlardı.
            $table->string('card_title')->nullable();

            // Eylemi yapan (öneriyi isteyen / atamayı yapan) kişi.
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();

            // Motora giden serbest metin. İsteğin ayırt edici yarısı budur;
            // aday listesi roster'dan türüyor ve her istekte aynı, onu her
            // satıra kopyalamak tabloyu şişirirdi.
            $table->text('task_description')->nullable();

            // Motorun döndürdüğü GERÇEK aday sayısı (kırpmadan önce).
            $table->unsignedSmallInteger('candidate_count')->nullable();

            // Sıralı anlık görüntü: [{rank, user_id, name, match_score, components}]
            $table->json('candidates')->nullable();

            $table->foreignId('selected_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('selected_user_name')->nullable();

            // Seçilen kişinin gösterimdeki sırası (1 tabanlı) ve skoru.
            // İSTEMCİDEN ALINMAZ: gösterim satırının kendi JSON'undan okunur
            // (bkz. RecommendationEventLogger::selection()). İstemcinin
            // iddiasına göre yazılsaydı hem kabul oranı hem sıralama kalitesi
            // uydurulabilir bir sayı olurdu.
            $table->unsignedSmallInteger('selected_rank')->nullable();
            $table->unsignedSmallInteger('selected_score')->nullable();

            // created_at YALNIZ: satırlar eklemeli, güncellenmiyor.
            $table->timestamp('created_at')->nullable();

            $table->index('recommendation_id', 'recommendation_events_recommendation_id_index');
            $table->index(['event_type', 'created_at'], 'recommendation_events_event_type_created_at_index');
            $table->index(['card_id', 'created_at'], 'recommendation_events_card_id_created_at_index');
            $table->index(['selected_user_id', 'created_at'], 'recommendation_events_selected_user_id_created_at_index');
        });
    }

    /**
     * MySQL errno 1553 TUZAĞI — burada NEDEN GEÇERLİ DEĞİL.
     *
     * Tuzak (2026_08_26_090100_add_unique_constraints_to_pivot_tables'ta
     * kayıtlı): en soldaki kolonu bir FK kolonu olan bir index düşürüldüğünde
     * MySQL o FK için gereken index'i kaybeder ve "Cannot drop index ...:
     * needed in a foreign key constraint" der. Bu tabloda İKİ index bu tarife
     * uyuyor — (card_id, created_at) ve (selected_user_id, created_at) — yani
     * koşul BURADA DA VAR; kurtaran şey down()'ın onları tek tek düşürmemesi.
     *
     * DROP TABLE, yabancı anahtarları ve index'leri tabloyla birlikte tek
     * ifadede götürür; ardından "hâlâ bir FK tarafından ihtiyaç duyulan"
     * index kalmaz. Aynı gerekçe 2026_08_26_110000_create_vault_audit_logs
     * için de yazılmıştı. Bu tabloya İLERİDE parça parça index düşüren bir
     * migration yazılırsa, o migration 090100'deki deseni (önce tek kolonluk
     * FK index'ini geri kur, sonra bileşiği düşür) uygulamak ZORUNDA.
     */
    public function down(): void
    {
        Schema::dropIfExists('recommendation_events');
    }
};
