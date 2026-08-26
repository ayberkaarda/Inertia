<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Middleware\ObserverMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Admin parola sifirlama ucunun sozlesmesi.
 *
 * ------------------------------------------------------------------------
 * NEDEN VAR
 * ------------------------------------------------------------------------
 * MAIL_MAILER=log. forgot-password akisi hata vermiyor, sadece e-postayi
 * storage/logs/laravel.log'a yaziyor -- yani hicbir kullanicinin okuyamayacagi
 * bir yere. Hesaplar zaten admin panelinden elle aciliyor. Bu ikisi bir arada
 * demek ki: parolasini unutan kullanicinin GERI DONUS YOLU YOKTU.
 *
 * Asagidaki testler ucun calistigini degil, YANLIS BICIMDE calismadigini
 * kanitliyor: observer'in eline gecmemesi, admin'in kendi oturumunu kazara
 * dusurmemesi, gecici parolanin bir kez gosterilip yok olmasi ve eski
 * parolanin gercekten olmesi.
 *
 * @see \App\Http\Controllers\Admin\UserManagementController::resetPassword()
 */
class AdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PASSWORD = 'old-password-123';

    private function admin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'password' => Hash::make(self::OLD_PASSWORD),
        ]);
    }

    private function target(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'role' => 'user',
            'password' => Hash::make(self::OLD_PASSWORD),
        ]);
    }

    // ---------------------------------------------------------------
    // Mutlu yol -- ve gercekten degistigi
    // ---------------------------------------------------------------

    public function test_admin_resets_a_users_password_and_sees_it_once(): void
    {
        $admin = $this->admin();
        $target = $this->target();

        $response = $this
            ->actingAs($admin)
            ->from(route('admin.users'))
            ->post(route('admin.users.password', $target));

        $response->assertRedirect(route('admin.users'));
        $response->assertSessionHas(UserManagementController::PASSWORD_RESET_FLASH);

        $issued = session(UserManagementController::PASSWORD_RESET_FLASH);

        $this->assertIsArray($issued);
        $this->assertSame($target->id, $issued['user_id']);
        $this->assertSame($target->email, $issued['email']);

        // Uretilen degerin kendisi: uzunluk ve alfabe sozlesmesi. Bu bir stil
        // tercihi degil -- kisa ya da tahmin edilebilir bir gecici parola,
        // ucun cozdugu sorunu daha kotusuyle degistirir.
        $this->assertSame(20, strlen($issued['password']));
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Za-km-z2-9]{20}$/', $issued['password']);

        // ASIL IDDIA: yeni parola gecerli, eskisi olu.
        $target->refresh();
        $this->assertTrue(Hash::check($issued['password'], $target->password));
        $this->assertFalse(Hash::check(self::OLD_PASSWORD, $target->password));
    }

    public function test_the_new_password_actually_logs_in_and_the_old_one_does_not(): void
    {
        $admin = $this->admin();
        $target = $this->target();

        $this->actingAs($admin)->post(route('admin.users.password', $target));

        $issued = session(UserManagementController::PASSWORD_RESET_FLASH);

        // Hash::check'i degil, GERCEK giris ucunu kullaniyoruz: parolanin
        // dogru saklanmasi ile onunla giris yapilabilmesi ayri iddialar.
        //
        // forgetGuards(): actingAs() korumaya admin'i YERLESTIRIYOR ve o
        // yerlesim istekler arasinda kaliyor. Temizlenmezse POST /login
        // `guest` middleware'ine takilip dogrulamaya hic ulasmaz -- yani test
        // parolayi degil, middleware'i olcerdi.
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->post('/login', [
            'email' => $target->email,
            'password' => self::OLD_PASSWORD,
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->post('/login', [
            'email' => $target->email,
            'password' => $issued['password'],
        ]);
        $this->assertAuthenticatedAs($target);
    }

    public function test_temporary_password_is_rendered_once_and_then_gone(): void
    {
        $admin = $this->admin();
        $target = $this->target();

        $this->actingAs($admin)->post(route('admin.users.password', $target));

        $issued = session(UserManagementController::PASSWORD_RESET_FLASH);

        // Yonlendirmenin indigi istek: prop dolu.
        $this->actingAs($admin)
            ->get(route('admin.users'))
            ->assertInertia(fn ($page) => $page
                ->where('passwordReset.password', $issued['password'])
                ->where('passwordReset.user_id', $target->id)
            );

        // Bir sonraki ziyaret: flash omrunu doldurdu, prop null. "Bir kez
        // gosterilir" ancak bu dogruysa bir anlam tasiyor.
        $this->actingAs($admin)
            ->get(route('admin.users'))
            ->assertInertia(fn ($page) => $page->where('passwordReset', null));
    }

    // ---------------------------------------------------------------
    // Observer -- IKI KATMANDA da durduruluyor
    // ---------------------------------------------------------------

    public function test_observer_is_blocked_by_the_global_middleware(): void
    {
        $observer = User::factory()->create(['role' => 'observer']);
        $target = $this->target();
        $before = $target->password;

        $response = $this
            ->actingAs($observer)
            ->from(route('admin.users'))
            ->post(route('admin.users.password', $target));

        $response->assertRedirect(route('admin.users'));
        $response->assertSessionHas('error');
        $response->assertSessionMissing(UserManagementController::PASSWORD_RESET_FLASH);

        $this->assertSame($before, $target->fresh()->password);
    }

    /**
     * ObserverMiddleware kuresel bir yapilandirma: bu rotayi `web` grubunun
     * disina tasiyan ya da yigini yeniden siralayan tek bir refactor,
     * salt-okunur observer'i sessizce parola dagiticisina cevirir. Controller
     * icindeki acik kontrol tam da bunun icin var; bu test onu middleware'i
     * devre disi birakarak ayri ayri kanitliyor.
     */
    public function test_observer_is_still_blocked_without_the_middleware(): void
    {
        $observer = User::factory()->create(['role' => 'observer']);
        $target = $this->target();
        $before = $target->password;

        $response = $this
            ->actingAs($observer)
            ->withoutMiddleware(ObserverMiddleware::class)
            ->from(route('admin.users'))
            ->post(route('admin.users.password', $target));

        $response->assertRedirect(route('admin.users'));
        $response->assertSessionHas('error');
        $response->assertSessionMissing(UserManagementController::PASSWORD_RESET_FLASH);

        $this->assertSame($before, $target->fresh()->password);
    }

    // ---------------------------------------------------------------
    // Yetki sinirlari
    // ---------------------------------------------------------------

    public function test_plain_user_cannot_reset_anyones_password(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $target = $this->target();
        $before = $target->password;

        $this->actingAs($user)
            ->post(route('admin.users.password', $target))
            ->assertForbidden();

        $this->assertSame($before, $target->fresh()->password);
    }

    public function test_guest_cannot_reset_a_password(): void
    {
        $target = $this->target();
        $before = $target->password;

        $this->post(route('admin.users.password', $target))->assertRedirect('/login');

        $this->assertSame($before, $target->fresh()->password);
    }

    public function test_admin_cannot_reset_their_own_password(): void
    {
        $admin = $this->admin();
        $before = $admin->password;

        $response = $this
            ->actingAs($admin)
            ->from(route('admin.users'))
            ->post(route('admin.users.password', $admin));

        $response->assertSessionHas('error');
        $response->assertSessionMissing(UserManagementController::PASSWORD_RESET_FLASH);

        $this->assertSame($before, $admin->fresh()->password);
    }

    // ---------------------------------------------------------------
    // Owner karari -- KORUNMUYOR, bilerek
    // ---------------------------------------------------------------

    /**
     * destroy() ve updateRole() inertia@test.com'a dokunmayi reddediyor; bu
     * uc REDDETMIYOR ve bu bilincli bir karar. O iki koruma KAYBI onluyor
     * (silinemeyen, rutbesi dusurulemeyen bir owner). Sifirlama ise kurtarma
     * yolunun kendisi: owner'i kurtarmadan korumak hesabi muhafaza etmez,
     * mahsur birakir -- ustelik owner silinip yeniden de olusturulamadigi
     * icin bu, sistemdeki tek geri donusu olmayan durum olurdu.
     *
     * Guvenlik acisindan da bedava degil, bedelsiz: bu koda yalnizca admin
     * ulasabiliyor ve bir admin zaten yeni admin yaratabiliyor, baska her
     * admin'i sifirlayabiliyor. Owner hesabi bir admin'den daha yetkili
     * degil; sadece silinemez ve rutbesi dusurulemez.
     */
    public function test_owner_account_can_be_reset_by_design(): void
    {
        $admin = $this->admin();
        $owner = $this->target(['email' => UserManagementController::OWNER_EMAIL, 'role' => 'admin']);

        $response = $this
            ->actingAs($admin)
            ->from(route('admin.users'))
            ->post(route('admin.users.password', $owner));

        $response->assertSessionHas(UserManagementController::PASSWORD_RESET_FLASH);

        $issued = session(UserManagementController::PASSWORD_RESET_FLASH);
        $owner->refresh();

        $this->assertTrue(Hash::check($issued['password'], $owner->password));
        $this->assertFalse(Hash::check(self::OLD_PASSWORD, $owner->password));
    }

    /**
     * Ayni hesabin SILINEMEZ ve RUTBESI DUSURULEMEZ oldugu hala dogru olmali.
     * Kontrol grubu: yukaridaki karar mevcut owner korumalarini gevsetmedi,
     * yalnizca kapsamlarina bir istisna eklemedi.
     */
    public function test_owner_is_still_protected_from_deletion_and_demotion(): void
    {
        $admin = $this->admin();
        $owner = $this->target(['email' => UserManagementController::OWNER_EMAIL, 'role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.users'))
            ->delete(route('admin.users.destroy', $owner))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $owner->id]);

        $this->actingAs($admin)
            ->from(route('admin.users'))
            ->put(route('admin.users.role', $owner), ['role' => 'user'])
            ->assertSessionHas('error');

        $this->assertSame('admin', $owner->fresh()->role);
    }

    // ---------------------------------------------------------------
    // Oturum gecersizlestirme
    // ---------------------------------------------------------------

    /**
     * "Beni hatirla" cerezi varsayilan olarak YILLARCA yasiyor. Token
     * dondurulmezse sifirlanmis bir hesaba eski bir cihaz dogruca girmeye
     * devam eder -- yani sifirlama hicbir sey yapmamis olur.
     */
    public function test_reset_rotates_the_remember_token(): void
    {
        $admin = $this->admin();
        $target = $this->target();

        $before = $target->getRememberToken();
        $this->assertNotEmpty($before);

        $this->actingAs($admin)->post(route('admin.users.password', $target));

        $after = $target->fresh()->getRememberToken();

        $this->assertNotEmpty($after);
        $this->assertNotSame($before, $after);
    }

    /**
     * Laravel'de parola degistirmek TEK BASINA mevcut oturumlari kapatmiyor:
     * oturum kimligi `login_web_*` anahtarinda tasiniyor ve parola hash'i
     * degisse bile o anahtar gecerli kaliyor. Kapatan sey routes/web.php'ye
     * eklenen `auth.session` middleware'i.
     *
     * Bu test kaydin degil davranisin testi: oturumdaki parola hash'i
     * kullanicinin guncel hash'iyle uyusmadiginda istek login'e dusuyor mu?
     */
    public function test_a_session_holding_a_stale_password_hash_is_logged_out(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        // Saglikli oturum: middleware hash'i oturuma yaziyor ve sayfa aciliyor.
        $this->actingAs($user)->get(route('admin.users'));
        $this->assertNotEmpty(session('password_hash_web'));

        // Sifirlamanin oturumlara yaptigi sey tam olarak budur: kullanicinin
        // hash'i degisir, oturumdaki kopya bayatlar.
        $this->withSession(['password_hash_web' => 'stale-hash-from-before-the-reset'])
            ->actingAs($user)
            ->get(route('admin.users'))
            ->assertRedirect('/login');
    }

    /**
     * Kapsam kaydi: middleware'in gercekten bu rotalarda oldugu. Yukaridaki
     * davranis testi tek bir rotayi kanitliyor; bu, korumanin panelin
     * tamamini ve kullanicinin kendi parola degisikligi ucunu (routes/auth.php,
     * PUT /password) kapsadigini kanitliyor -- ikincisi olmazsa kullanici
     * kendi parolasini degistirdiginde kendi oturumunu kaybeder.
     */
    public function test_auth_session_middleware_covers_the_admin_panel_and_the_password_endpoint(): void
    {
        foreach (['admin.users', 'admin.users.password', 'dashboard', 'password.update'] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, "Rota bulunamadi: {$name}");
            $this->assertContains(
                'auth.session',
                $route->gatherMiddleware(),
                "auth.session middleware'i eksik: {$name}"
            );
        }
    }
}
