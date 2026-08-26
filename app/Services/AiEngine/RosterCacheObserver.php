<?php

namespace App\Services\AiEngine;

use Illuminate\Database\Eloquent\Model;

/**
 * Roster gövdesini besleyen modellerden biri yazıldığında önbelleği düşürür.
 *
 * App\Observers\DashboardCacheObserver ile aynı desen ve aynı gerekçe: model
 * başına ayrı observer yazmak yerine tek sınıf birden çok modele bağlanıyor,
 * çünkü hepsinin cevabı aynı — "aday listesi bayatladı, at gitsin". Hangi
 * alanın değiştiğine bakılmıyor; kısmi invalidation, gövdedeki hangi alanın
 * hangi kolona bağlı olduğunu kod içinde ikinci kez tarif etmek olurdu ve
 * ilk sessiz bayatlama hatası orada çıkardı.
 *
 * Bu sınıf App\Observers yerine App\Services\AiEngine altında duruyor:
 * roster önbelleğinin parçası, genel bir model observer'ı değil, ve
 * RosterCache::registerInvalidation() ile birlikte okunması gerekiyor.
 *
 * DİKKAT — yapısal olarak göremediği yazmalar var (pivot attach/sync/detach
 * ve ham query builder yazmaları model olayı üretmez). O boşluk
 * RosterCache::registerInvalidation()'daki DB::listen katmanı ve
 * RosterCache::TTL_SECONDS emniyet ağı ile kapatılıyor.
 */
class RosterCacheObserver
{
    public function __construct(private readonly RosterCache $cache) {}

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
