<?php

namespace App\Services\Sprints;

/**
 * Sprint durum sözlüğü.
 *
 * Kaynak: 2026_04_19_123530_create_sprints_table migration'ındaki
 * enum('status', ['planned', 'active', 'completed', 'expired']).
 * Migration'daki enum değişirse burası da güncellenmeli.
 *
 * Daha önce bu liste SprintController::SPRINT_STATUSES olarak controller'da,
 * tekil değerler ise ('planned', 'completed') controller gövdesinde çıplak
 * string olarak duruyordu. Sözlük tek yere alındı; controller'daki eski sabit
 * geriye dönük uyumluluk için buraya işaret ediyor.
 *
 * Not: App\Jobs\ExpireSprintsJob hâlâ kendi 'expired' literalini kullanıyor
 * (o dosya bu refactor'ın kapsamı dışında); ileride oraya da bu sözlük
 * uygulanmalı.
 */
final class SprintStatus
{
    public const PLANNED = 'planned';

    public const ACTIVE = 'active';

    public const COMPLETED = 'completed';

    public const EXPIRED = 'expired';

    /**
     * Dışarıdan kabul edilebilir tüm durumlar.
     *
     * @var array<int, string>
     */
    public const ALL = [
        self::PLANNED,
        self::ACTIVE,
        self::COMPLETED,
        self::EXPIRED,
    ];
}
