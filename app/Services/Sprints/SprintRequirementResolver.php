<?php

namespace App\Services\Sprints;

use App\Models\Badge;
use App\Models\Skill;
use App\Models\Sprint;

/**
 * sprints.required_skill tek bir serbest metin kolonudur: "PHP, React, Takım Oyuncusu"
 * gibi virgülle ayrılmış adlar tutar ve bu adlar hem skills hem badges tablosuna
 * karşılık gelebilir (aynı ad iki tabloda da aranır).
 *
 * Bu ayrıştırma daha önce SprintController'da üç ayrı yerde (storeTask, joinTask,
 * toggleTaskCompletion) birebir kopyalanmıştı. Kopyalar arasında sessizce
 * ayrışma riskini bitirmek için tek noktaya toplandı; ayrıştırma davranışı
 * (trim + explode) taşınan kodla birebir aynıdır.
 */
class SprintRequirementResolver
{
    /**
     * required_skill metnini ham adlara böler. Sprint yoksa veya kolon boşsa
     * hiç sorgu üretmeden boş liste döner (taşınan koddaki `! empty(...)`
     * kısa devresinin karşılığı).
     *
     * @return array<int, string>
     */
    public function names(?Sprint $sprint): array
    {
        if ($sprint === null) {
            return [];
        }

        $raw = $sprint->required_skill;

        if (empty($raw)) {
            return [];
        }

        return array_map('trim', explode(',', (string) $raw));
    }

    /**
     * required_skill içinde adı geçen skill kayıtlarının id'leri.
     *
     * @return array<int, int>
     */
    public function skillIds(?Sprint $sprint): array
    {
        $names = $this->names($sprint);

        if ($names === []) {
            return [];
        }

        return Skill::whereIn('name', $names)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * required_skill içinde adı geçen badge kayıtlarının id'leri.
     *
     * @return array<int, int>
     */
    public function badgeIds(?Sprint $sprint): array
    {
        $names = $this->names($sprint);

        if ($names === []) {
            return [];
        }

        return Badge::whereIn('name', $names)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
