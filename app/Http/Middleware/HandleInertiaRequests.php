<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => $request->user()->role,
                    'developer_title' => $request->user()->developer_title,
                    'talent_score' => $request->user()->talent_score,
                    'avatar' => $request->user()->avatar,
                    // Her sayfa tarih/saati kullanıcının saat diliminde gösterebilsin diye
                    // paylaşılıyor. null = tercih yok, istemci tarayıcı saat dilimine düşer.
                    'timezone' => $request->user()->timezone,

                    // Bildirimler TEMBEL (closure) paylaşılıyor.
                    //
                    // NEDEN: bu middleware `web` yığınında, yani /api/v1/*
                    // altındaki GERÇEK JSON uçları da buradan geçiyor. Onların
                    // yanıtı hiçbir zaman bir Inertia sayfası olmuyor,
                    // dolayısıyla paylaşılan proplar OKUNMUYOR — ama sorgu yine
                    // de atılıyordu. Inertia, prop'lardaki closure'ları yalnızca
                    // gerçekten bir sayfa yanıtı kurarken (ve kısmi yeniden
                    // yüklemede yalnızca istenen proplar için) çözüyor, bu
                    // yüzden closure'a sarmak sayfalarda hiçbir şeyi
                    // değiştirmeden JSON isteklerinden bir sorgu düşürüyor.
                    //
                    // Ölçüldü: POST /api/v1/ai/recommendations sıcak yolu, Faz
                    // 9'un öneri GÖSTERİM kaydı (bir INSERT) eklendikten sonra
                    // bu sayede eski sorgu bütçesinin içinde kalıyor — yani
                    // kaydın maliyeti, hiç kullanılmayan bir sorgunun
                    // kaldırılmasıyla ödendi.
                    // `?->` YOK: bu dal zaten `$request->user()` dolu olduğu
                    // için kuruldu ve kullanıcı istek boyunca memoize edilmiş
                    // durumda; closure çözüldüğünde de aynı nesne dönüyor.
                    'notifications' => fn () => $request->user()->notifications()
                        ->latest()
                        ->take(10)
                        ->get(),
                ] : null,
            ],

            // Session flash bag, exposed as page props so redirects such as
            // `->with('message', ...)`, `->with('error', ...)` and
            // `->with('success', ...)` actually reach the client. Only the
            // keys controllers are observed to set are listed here — do not
            // widen this without a real call site.
            //
            // `Admin\UserManagementController::index()` shares its own
            // `passwordReset` prop from a dedicated session key
            // (PASSWORD_RESET_FLASH); that is intentionally NOT part of this
            // bag.
            'flash' => [
                'message' => session('message'),
                'error' => session('error'),
                'success' => session('success'),
            ],
        ];
    }
}
