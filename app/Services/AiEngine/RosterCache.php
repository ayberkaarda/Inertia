<?php

namespace App\Services\AiEngine;

use App\Models\Badge;
use App\Models\Skill;
use App\Models\User;
use Closure;
use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Öneri motoruna gönderilen ADAY LİSTESİ (roster) gövdesinin önbelleği.
 *
 * Desen App\Services\Dashboard\DashboardCache'ten alındı — tag'li store,
 * olay bazlı invalidation, pivot yazmalarını da dinleyen katman, TTL emniyet
 * ağı. Yeniden icat edilmedi; TEK ve BİLİNÇLİ farkı anahtar şeması.
 *
 * ---------------------------------------------------------------------------
 * 1. ANAHTAR ŞEMASI — KULLANICIYA ÖZEL *DEĞİL*, VE BU GÜVENLİ
 * ---------------------------------------------------------------------------
 * DashboardCache anahtarına kullanıcı kimliğini koymak ZORUNDAYDI: gövdesi
 * kullanıcıdan kullanıcıya değişiyordu (smart_suggestion, skill_match_rate,
 * notifications hep kişisel), dolayısıyla tek bir global anahtar ilk isteği
 * atanın kişisel verisini herkese servis etmek — yatay yetki ihlali — olurdu.
 *
 * Roster'da bu risk YOK, ve bu bir varsayım değil, doğrulanabilir bir olgu:
 * AiInsightsController::recommend() aday havuzunu
 *
 *     User::with(['skills', 'badges'])->get()
 *
 * ile kuruyor. Sorguda ne `where`, ne workspace kapsamı, ne de auth()->id()
 * var — İSTEYEN KİM OLURSA OLSUN dönen satırlar bire bir aynı. Gövde de
 * öyle: RecommendationPayloadBuilder::user() yalnızca id, ad, yetenekler ve
 * rozetler yazıyor; hiçbiri isteği atana göre değişmiyor. Kullanıcı bazlı
 * anahtar bu yüzden GEREKSİZ olurdu — ve zararsız da olmazdı: aynı gövdenin
 * N kopyasını tutup her birini ayrı ayrı ısıtmak, önbelleğin varlık sebebini
 * ortadan kaldırırdı.
 *
 * Bu yüzden anahtar tektir ve kimlik taşımaz:
 *
 *     ai:roster:v1
 *
 * (Tag'li store'da gerçek redis anahtarı sha1(tag-namespace) ile öneklenir;
 * yukarıdaki ek anahtarın içinde durduğu için redis-cli --scan --pattern
 * "*ai:roster*" ile görünür.)
 *
 * DİKKAT — bu muhakeme sorguya bağlı. Aday havuzu bir gün workspace'e,
 * role ya da isteği atanın görebildiklerine göre DARALTILIRSA gövde kişisel
 * hale gelir ve bu anahtar şeması o an IDOR'a dönüşür. RosterCacheTest o
 * varsayımı kilitliyor; oradaki test kırmızıya dönerse çözüm testi
 * gevşetmek değil, anahtara kapsamı eklemektir.
 *
 * ---------------------------------------------------------------------------
 * 2. NEDEN TAG, NEDEN AYRI TAG
 * ---------------------------------------------------------------------------
 * DashboardCache::TAG ile aynı tag kullanılabilirdi — tetikleyicilerin bir
 * kısmı ortak. Kullanılmadı: dashboard HER kart yazmasında bayatlar (başlık,
 * pozisyon, status, karmaşıklık — hepsi sayaçlara giriyor), roster ise kart
 * yazmalarının yalnızca DAR bir alt kümesinde. Ortak tag, her kart kaydında
 * roster'ı da düşürerek önbelleği fiilen devre dışı bırakırdı.
 *
 * DİKKAT — o alt küme boş DEĞİL: görev tamamlamak roster'ı DÜŞÜRÜR.
 * CompleteTaskAction, BadgeAwardService üzerinden `badge_user`'a ve
 * SkillProgressionService üzerinden `user_skill`'e yazıyor; ikisi de aşağıdaki
 * KATMAN 2'nin dinlediği tablolar, ikisi de gövdeye giren alanları
 * (proficiency_level, tasks_completed, expires_at, rozet expires_at)
 * değiştiriyor. Düşüş kartın kendi yazmasından değil, PİVOT yazmasından gelir.
 * Ölçüldü: anahtar ısıtılıp CompleteTaskAction çalıştırıldığında ai:roster:v1
 * kayboluyor; yalnızca `cards` güncelleyen bir yazmada duruyor. Katman 2'yi
 * "gereksiz" sanıp kaldırmak bu yüzden bayat aday listesi üretir.
 *
 * Store tag desteklemiyorsa (ör. CACHE_STORE=file) önbellek tamamen kapanır:
 * her istek taze hesaplar. Yavaşlarız ama asla bayat aday listesi göndermeyiz.
 *
 * ---------------------------------------------------------------------------
 * 3. NEDEN GÖVDE ÖNBELLEĞE GİRİYOR, MODELLER DEĞİL
 * ---------------------------------------------------------------------------
 * config/cache.php'de 'serializable_classes' => false. Önbellekten okunan
 * hiçbir nesne canlanmaz. Bu yüzden önbelleğe giren şey Eloquent koleksiyonu
 * değil, RecommendationPayloadBuilder'ın ÜRETTİĞİ saf dizi — motora giden
 * gövdenin ta kendisi. Yan fayda: sıcak yolda payload kurulumu da atlanır,
 * yalnızca sorgular değil.
 */
class RosterCache
{
    public const TAG = 'ai-roster';

    public const KEY = 'ai:roster:v1';

    /**
     * EMNİYET AĞI TTL'i (saniye).
     *
     * Asıl mekanizma olay bazlı invalidation. TTL yalnızca aşağıdaki hiçbir
     * katmanın göremediği yazmalar için üst sınır: uygulama dışından gelen
     * elle SQL, ve flush() sırasında redis'e ulaşılamaması. Dashboard'daki
     * 60 sn'den uzun tutuldu — bir aday listesi bir dashboard sayacından çok
     * daha yavaş değişir (yetenek atamaları elle ve seyrek yapılır), ve her
     * ıskalanan invalidation'ın bedeli burada yalnızca "bir isteklik eski
     * profil", bir yanlış sayı değil.
     */
    public const TTL_SECONDS = 300;

    /**
     * Roster gövdesini önbellekten döndürür, yoksa hesaplatıp yazar.
     *
     * @param  Closure(): array<int, mixed>  $callback
     * @return array<int, mixed>
     */
    public function remember(Closure $callback): array
    {
        $cache = $this->repository();

        if ($cache === null) {
            return $callback();
        }

        /** @var array<int, mixed> $roster */
        $roster = $cache->remember(self::KEY, self::TTL_SECONDS, $callback);

        return $roster;
    }

    /**
     * Roster'ı düşürür.
     *
     * Önbellek deposuna ulaşılamazsa yazma işlemini PATLATMAYIZ: invalidation
     * artık her yetenek atamasında çalışan bir yan etki ve redis'in
     * tökezlemesi "yetenek kaydedilemedi" hatasına dönüşmemeli. Hata
     * raporlanır, bayatlık TTL_SECONDS ile sınırlı kalır.
     */
    public function flush(): void
    {
        try {
            $this->repository()?->flush();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Roster'ı bayatlatan yazmaları dinler.
     *
     * AppServiceProvider'dan TEK satırla çağrılır. Kayıt mantığının burada
     * durmasının sebebi, neyin roster'ı bayatlattığını bilen tek yerin bu
     * sınıf olması: tetikleyici listesi gövdenin içeriğiyle birlikte
     * değişmeli, iki dosya öteden değil.
     *
     * İKİ KATMAN — Laravel'de tek kanca ikisini birden göremiyor:
     *
     *  KATMAN 1 — Model observer'ları.
     *      Kullanıcı eklenmesi/silinmesi (havuzun kendisi), yetenek ve rozet
     *      TANIMLARININ değişmesi (ad değişikliği gövdeye birebir yansır).
     *
     *  KATMAN 2 — Pivot yazma dinleyicisi.
     *      belongsToMany attach/sync/detach HİÇBİR model olayı üretmez; bir
     *      kullanıcıya yetenek ya da rozet VERİLMESİ Katman 1'e görünmez —
     *      ki roster'ı en çok değiştiren yazma tam olarak budur. Ayrıca
     *      ApplySkillDecayJob user_skill'e ham query builder ile yazıyor,
     *      SkillProgressionService::recordTaskCompletion() de öyle; bu katman
     *      ikisini de kapsıyor.
     *
     * Kart tabloları BİLİNÇLİ OLARAK dinlenmiyor: roster gövdesinde kart
     * verisi yok. Görev tarafı (task.required_skills) her istekte taze
     * okunuyor, önbelleğe hiç girmiyor.
     *
     * Bu, "kart etkinliği roster'ı hiç bayatlatmaz" demek DEĞİL: bir görevin
     * TAMAMLANMASI rozet ve yetenek pivotlarına yazdığı için Katman 2'den
     * geçer (bkz. yukarıdaki 2. başlık). Dinlenmeyen şey kart TABLOSU, düşüşü
     * tetikleyen şey ise o kartın yan etkisi olan pivot yazması.
     */
    public static function registerInvalidation(RosterCache $cache): void
    {
        // KATMAN 1
        foreach ([User::class, Skill::class, Badge::class] as $model) {
            $model::observe(RosterCacheObserver::class);
        }

        // KATMAN 2
        DB::listen(static function (QueryExecuted $query) use ($cache): void {
            if (self::touchesRosterPivot($query->sql)) {
                $cache->flush();
            }
        });
    }

    /**
     * Sorgu, roster gövdesini besleyen bir pivot tabloya YAZIYOR mu?
     *
     * Tablo adı SQL'den ayrıştırılmıyor (sürücüye göre değişen bir gramer
     * yeniden yazmak kırılgan olurdu); sadece "yazma fiili + tırnaklanmış
     * tablo adı" aranıyor. MySQL backtick, SQLite çift tırnak kullanır.
     * Yanlış pozitif yalnızca fazladan bir flush demek — davranışsal olarak
     * zararsız, en fazla bir soğuk istek.
     */
    private static function touchesRosterPivot(string $sql): bool
    {
        $verb = strtolower((string) strtok(ltrim($sql), " \t\r\n"));

        if (! in_array($verb, ['insert', 'update', 'delete', 'replace', 'truncate'], true)) {
            return false;
        }

        foreach (['user_skill', 'badge_user'] as $table) {
            if (str_contains($sql, '`'.$table.'`') || str_contains($sql, '"'.$table.'"')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tag'li repository; store tag desteklemiyorsa null (önbellek kapalı).
     */
    private function repository(): ?TaggedCache
    {
        if (! Cache::getStore() instanceof TaggableStore) {
            return null;
        }

        return Cache::tags([self::TAG]);
    }
}
