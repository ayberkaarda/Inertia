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
                    // Bildirimleri buraya ekliyoruz
                    'notifications' => $request->user()->notifications()->latest()->take(10)->get(),
                ] : null,
            ],
        ];
    }
}
