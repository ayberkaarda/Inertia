<?php

namespace App\Providers;

use App\Models\Card;
use App\Models\User;
use App\Policies\CardPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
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

        // 1. Sprint Oluşturma İzni (Sadece Admin)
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
}
