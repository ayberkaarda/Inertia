<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * /api/v1/dashboard için tutarlı JSON zarfı.
 *
 * Kaynak, DashboardController'ın ürettiği hazır istatistik dizisidir. Bu
 * Resource'un işi veriyi yeniden hesaplamak değil, sürüm sözleşmesini
 * (alan adları + tipleri) tek bir yerde sabitlemek ve JsonResource'un
 * varsayılan "data" zarfını uygulamaktır.
 *
 * İç içe model koleksiyonları (tasks, active_sprints_list, notifications,
 * search_*) bilinçli olarak olduğu gibi geçirilir: bunların serileştirmesi
 * ilgili modellerin $hidden/$appends tanımlarıyla belirlenir ve mevcut
 * arayüz doğrudan bu alan adlarını okur.
 */
class DashboardStatsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $stats */
        $stats = $this->resource;

        return [
            'skill_match_rate' => (int) ($stats['skill_match_rate'] ?? 0),
            'avg_complexity' => $stats['avg_complexity'] ?? 0,
            'bottleneck_alerts' => (int) ($stats['bottleneck_alerts'] ?? 0),
            'global_synergy' => (int) ($stats['global_synergy'] ?? 0),
            'skill_balance' => (string) ($stats['skill_balance'] ?? '0/10'),
            'efficiency_data' => $stats['efficiency_data'] ?? [],
            'tasks' => $stats['tasks'] ?? [],
            'smart_suggestion' => $stats['smart_suggestion'] ?? null,
            'active_sprints_list' => $stats['active_sprints_list'] ?? [],
            'active_sprints' => (int) ($stats['active_sprints'] ?? 0),
            'dbTalent' => $stats['dbTalent'] ?? [],
            'notifications' => $stats['notifications'] ?? [],
            'search_workspaces' => $stats['search_workspaces'] ?? [],
            'search_tasks' => $stats['search_tasks'] ?? [],
            'search_users' => $stats['search_users'] ?? [],
            'search_sprints' => $stats['search_sprints'] ?? [],
        ];
    }
}
