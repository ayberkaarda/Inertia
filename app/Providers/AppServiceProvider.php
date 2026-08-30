<?php

namespace App\Providers;

use App\Events\SprintUpdated;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Notification;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Observers\DashboardCacheObserver;
use App\Observers\SprintVaultObserver;
use App\Policies\CardPolicy;
use App\Services\AiEngine\RosterCache;
use App\Services\Dashboard\DashboardCache;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Eloquent'in model olayı ÜRETEMEDİĞİ, dashboard gövdesini besleyen
     * pivot tablolar (bkz. registerDashboardCacheInvalidation, Katman 3).
     *
     * @var list<string>
     */
    private const DASHBOARD_PIVOT_TABLES = [
        'card_user',
        'card_skill',
        'badge_user',
        'badge_card',
        'user_skill',
    ];

    /**
     * Aşağıdaki Gate'ler MODEL'E BAĞLI DEĞİL — hiçbiri bir Eloquent örneği almıyor,
     * hepsi salt rol kontrolü. Laravel'de Policy çözümlemesi ability'nin ilk
     * argümanındaki modele göre yapıldığı için, argümansız bu yetkilerin bir
     * Policy'de karşılığı olamaz; Gate olarak kalmaları doğru yer.
     * Model'e bağlı olan 'edit-task' / 'delete-task' / 'complete-task'
     * ise App\Policies\CardPolicy'ye taşındı.
     */
    public function boot(): void
    {
        // Gizli N+1'leri sessiz bir performans sorunu olmaktan çıkarıp GÖRÜNÜR
        // hataya çeviriyor: yüklenmemiş bir ilişkiye erişildiğinde Eloquent artık
        // arka planda ek sorgu atmak yerine LazyLoadingViolationException fırlatıyor.
        // Sadece production DIŞINDA açık — canlıda bir eager-load unutmak kullanıcıya
        // 500 döndürmemeli, orada yavaşlamak patlamaktan iyidir. Böylece ihlal
        // geliştirme ve test aşamasında yakalanıyor, canlıda değil.
        Model::preventLazyLoading(! $this->app->isProduction());

        $this->registerDashboardCacheInvalidation();

        // Sprint silinince vault dosyalarının diskte yetim kalmasını engeller
        // (docs/AUDIT.md C-4). SprintFile tarafındaki eşdeğeri modelin kendi
        // #[ObservedBy] niteliğinde duruyor; burada bir kayıt satırı gerekiyor
        // çünkü sprint_files.sprint_id cascadeOnDelete ve VERİTABANI seviyesinde
        // silinen satır Eloquent olayı ÜRETMİYOR — ölçüldü, SprintFile'ın
        // deleting/deleted dinleyicileri sıfır kez tetiklendi. Yani yetim
        // dosyaları yalnızca ebeveyn (Sprint) olayı görebiliyor.
        Sprint::observe(SprintVaultObserver::class);

        // Öneri motoruna giden aday listesinin önbelleği. Neyin roster'ı
        // bayatlattığını bilen tek yer RosterCache olduğu için tetikleyici
        // listesi orada duruyor; burası yalnızca kayıt noktası.
        RosterCache::registerInvalidation($this->app->make(RosterCache::class));

        // 1. Sprint Yönetimi İzni (Sadece Admin) — ADR-0012.
        //
        // Adı tarihsel olarak 'create-sprint' ama TEK kural DÖRT eylemi yanıtlıyor:
        // SprintController::store/update/destroy/updateStatus hepsi bu gate'i
        // çağırıyor. Bu bir tesadüf değil, kuralın kendisi: "sprint yönetimi bir
        // admin işlevidir" — kural değişirse dördü birden değişir.
        //
        // sprints.user_id (creator) burada BİLEREK OKUNMUYOR. Kolon yalnızca
        // köken/audit kaydı; sahiplik tabanlı sprint yetkisi değerlendirildi ve
        // REDDEDİLDİ (docs/adr/0012). Kısa gerekçe: sahipliğin anlam kazanması
        // için sprint açmanın admin dışına çıkması gerekirdi, o da (a) sahibin
        // atayamayacağı konteynerler ('assign-tasks' admin), (b) updateStatus
        // üzerinden başkalarının kartlarını toplu kapatma (CardPolicy'nin kart
        // seviyesinde reddettiği şeyin toptan hâli + eval ground-truth kirliliği),
        // (c) destroy üzerinden vault kaskadıyla SprintFilePolicy'nin "yalnızca
        // yükleyen siler" kuralının delinmesi demekti.
        // Not: Observer görebilir ama oluşturamaz, o yüzden burası admin kalabilir.
        Gate::define('create-sprint', function (User $user) {
            return $user->isAdmin();
        });

        // 2. Başka Kullanıcıyı Göreve Atama İzni (Sadece Admin)
        Gate::define('assign-tasks', function (User $user) {
            return $user->isAdmin();
        });

        // 3. Yetkileri ve Rozetleri Yönetme Sayfası İzni (Admin VEYA Observer)
        // 🌟 DEĞİŞTİRİLDİ: Observer bu sayfaya GİREBİLMELİ ama Middleware sayesinde işlem yapamayacak.
        Gate::define('manage-users', function (User $user) {
            return $user->isAdmin() || $user->role === 'observer';
        });

        // 4. Görev (Task) Oluşturma İzni (Admin veya User - Observer hariç)
        // 🌟 DEĞİŞTİRİLDİ: Observer'ın görev oluşturmasını engellemek için kısıtladık.
        Gate::define('create-task', function (User $user) {
            return $user->role !== 'observer';
        });

        // 5-6-7. Görev (Card) bazlı izinler ARTIK App\Policies\CardPolicy'de.
        //   'edit-task'     -> CardPolicy::editTask()
        //   'delete-task'   -> CardPolicy::deleteTask()
        //   'complete-task' -> CardPolicy::completeTask()
        // Gate, ability adını camelCase'e çevirip ilk argümanın modeline ait
        // Policy'yi otomatik bulduğu için SprintController'daki
        // Gate::authorize('edit-task', $card) çağrıları değişmeden çalışır.
        //
        // Tek istisna: Gate, ilk argüman YOKSA Policy'yi hiç devreye sokmaz.
        // 'complete-task' karttan bağımsız (argümansız) da çağrılabilecek şekilde
        // tanımlıydı; o yolu kaybetmemek için burada duruyor ama kuralı kendisi
        // taşımıyor, doğrudan Policy'ye devrediyor. Mantık tek yerde kalıyor.
        Gate::define('complete-task', function (User $user, ?Card $card = null) {
            return app(CardPolicy::class)->completeTask($user, $card);
        });

        // Şifre Sıfırlama Mail Yapılandırması
        ResetPassword::toMailUsing(function ($notifiable, $token) {
            return (new MailMessage)
                ->subject('Password Reset Request')
                ->greeting('Hello!')
                ->line('We received a password reset request for your account.')
                ->action('Reset Password', url(route('password.reset', [
                    'token' => $token,
                    'email' => $notifiable->getEmailForPasswordReset(),
                ], false)))
                ->line('This password reset link will expire in 60 minutes.')
                ->line('If you did not request a password reset or did it by mistake, no further action is required.')
                ->salutation('Best regards, '.config('app.name'));
        });
    }

    /**
     * Api\DashboardController'ın ürettiği (ve artık önbelleğe alınan) gövdeyi
     * bayatlatan yazmaları dinler.
     *
     * Geçersiz kılma SÜRE BAZLI DEĞİL, OLAY BAZLI. DashboardCache::TTL_SECONDS
     * yalnızca aşağıdaki hiçbir katmanın göremediği yazmalar için üst sınır.
     * Üç katman var çünkü Laravel'de tek bir kanca hepsini göremiyor:
     *
     *  KATMAN 1 — Alan olayı (SprintUpdated).
     *      Sprint/görev yazan bütün uçlar zaten bunu atıyor: sprint oluşturma,
     *      sprint durum değişimi, görev oluşturma/güncelleme/silme, kullanıcıyı
     *      göreve atama, göreve katılma, görev tamamlama (rozet + yetenek
     *      motoru dahil). Niyeti en açık ifade eden katman bu.
     *
     *  KATMAN 2 — Model observer'ları.
     *      SprintUpdated atmayan Eloquent yazmalarını yakalar: kullanıcı
     *      kaydı/silinmesi (dbTalent, search_users), bildirim oluşturma
     *      (notifications), skill/badge tanımları (skill_balance) ve sprint
     *      akışının dışında oluşturulan kartlar.
     *
     *  KATMAN 3 — Pivot yazma dinleyicisi.
     *      belongsToMany attach/sync/detach HİÇBİR model olayı üretmez; bir
     *      kullanıcıya yetenek/rozet verilmesi (Admin\UserManagementController
     *      sync'leri) ya da bir karta kullanıcı bağlanması Katman 2'ye
     *      görünmez. Bu tabloları Eloquent üzerinden gözlemlemek yapısal
     *      olarak mümkün olmadığı için tek çare yazma sorgusunu dinlemek.
     *      Bedava gelen kazanç: ApplySkillDecayJob user_skill'e HAM query
     *      builder ile yazıyor (bu yüzden observer'lar onu göremiyordu) —
     *      bu katman skill decay'i de kapsıyor.
     *
     * BİLİNEN BOŞLUK: ExpireSprintsJob, Sprint::query()->update() ile TOPLU
     * güncelleme yapıyor; toplu güncelleme model olayı üretmez ve 'sprints'
     * bir pivot tablo değil. O yol yalnızca TTL emniyet ağıyla kapanıyor
     * (en fazla 60 sn bayatlık). Job başkasının dosyası olduğu için oraya
     * bir olay eklenmedi.
     */
    private function registerDashboardCacheInvalidation(): void
    {
        $cache = $this->app->make(DashboardCache::class);

        // KATMAN 1
        Event::listen(SprintUpdated::class, static function () use ($cache): void {
            $cache->flush();
        });

        // KATMAN 2
        Card::observe(DashboardCacheObserver::class);
        Sprint::observe(DashboardCacheObserver::class);
        User::observe(DashboardCacheObserver::class);
        Skill::observe(DashboardCacheObserver::class);
        Badge::observe(DashboardCacheObserver::class);
        Notification::observe(DashboardCacheObserver::class);

        // KATMAN 3
        DB::listen(static function (QueryExecuted $query) use ($cache): void {
            if (self::touchesDashboardPivot($query->sql)) {
                $cache->flush();
            }
        });
    }

    /**
     * Sorgu, dashboard gövdesini besleyen bir pivot tabloya YAZIYOR mu?
     *
     * Tablo adı SQL'den ayrıştırılmıyor (sürücüye göre değişen bir gramer
     * yeniden yazmak kırılgan olurdu); sadece "yazma fiili + tırnaklanmış
     * tablo adı" aranıyor. MySQL backtick, SQLite çift tırnak kullanır.
     * Yanlış pozitif (ör. alt sorguda pivot adı geçen bir UPDATE) yalnızca
     * fazladan bir flush demek — davranışsal olarak zararsız.
     */
    private static function touchesDashboardPivot(string $sql): bool
    {
        $verb = strtolower((string) strtok(ltrim($sql), " \t\r\n"));

        if (! in_array($verb, ['insert', 'update', 'delete', 'replace', 'truncate'], true)) {
            return false;
        }

        foreach (self::DASHBOARD_PIVOT_TABLES as $table) {
            if (str_contains($sql, '`'.$table.'`') || str_contains($sql, '"'.$table.'"')) {
                return true;
            }
        }

        return false;
    }
}
