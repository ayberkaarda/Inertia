<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class NotificationController extends Controller
{
    /**
     * Tek bir bildirimi okundu olarak işaretle.
     */
    public function markAsRead($id)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        if ($user) {
            // Sorgu bilerek kullanıcının kendi ilişkisi üzerinden yapılıyor:
            // başkasının bildirimi için 404 dönen mevcut davranış korunuyor.
            $notification = $user->notifications()->findOrFail($id);

            // Sahiplik kuralının tek kaynağı NotificationPolicy; burada ikinci
            // savunma katmanı olarak doğrulanıyor.
            Gate::authorize('markAsRead', $notification);

            // Okundu işaretini 'read_at' sütununa şu anki zamanı (now) yazarak yapıyoruz
            $notification->update(['read_at' => now()]);
        }

        return back();
    }

    /**
     * Tüm okunmamış bildirimleri okundu olarak işaretle.
     */
    public function markAllAsRead()
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        if ($user) {
            // Sadece okunmamış olanları (read_at IS NULL) bul ve hepsinin saatini şu an yap
            $user->notifications()->whereNull('read_at')->update(['read_at' => now()]);
        }

        return back();
    }
}
