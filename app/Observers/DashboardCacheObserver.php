<?php

namespace App\Observers;

use App\Services\Dashboard\DashboardCache;
use Illuminate\Database\Eloquent\Model;

/**
 * Dashboard gövdesini besleyen modellerden herhangi biri yazıldığında
 * önbelleği düşürür.
 *
 * Model bazlı ayrı ayrı observer yazmak yerine tek bir sınıf birden çok
 * modele bağlanıyor (bkz. AppServiceProvider::registerDashboardCacheInvalidation):
 * hepsinin cevabı aynı — "dashboard bayatladı, at gitsin". Hangi alanın
 * değiştiğine bakmıyoruz; kısmi invalidation, gövdedeki 15 alanın hangi
 * tabloya bağlı olduğunu kod içinde ikinci kez tarif etmek anlamına gelirdi
 * ve ilk sessiz bayatlama hatası orada çıkardı.
 *
 * DİKKAT — bu observer'ın YAPISAL OLARAK göremediği yazmalar var:
 *  - Pivot yazmaları (card_user, user_skill, badge_user, ...): Eloquent'in
 *    belongsToMany attach/sync/detach çağrıları model olayı üretmez.
 *  - Toplu güncellemeler (Query Builder update/delete) ve ham DB::table()
 *    yazmaları: model örneği hiç oluşturulmadığı için olay da yok.
 * Bu iki boşluk AppServiceProvider'daki yazma dinleyicisi ve
 * DashboardCache::TTL_SECONDS emniyet ağı ile kapatılıyor.
 */
class DashboardCacheObserver
{
    public function __construct(private readonly DashboardCache $cache) {}

    /**
     * created + updated'ın ikisini de kapsar.
     */
    public function saved(Model $model): void
    {
        $this->cache->flush();
    }

    public function deleted(Model $model): void
    {
        $this->cache->flush();
    }

    public function restored(Model $model): void
    {
        $this->cache->flush();
    }

    public function forceDeleted(Model $model): void
    {
        $this->cache->flush();
    }
}
