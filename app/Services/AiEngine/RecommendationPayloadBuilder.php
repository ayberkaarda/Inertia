<?php

namespace App\Services\AiEngine;

use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Faz 3A "zengin veri sözleşmesi" gövdesini kurar.
 *
 * Önceki gövde her kullanıcıyı düz bir string yetenek listesine indirgiyordu
 * (skills + badges tek dizide birleştirilmişti), yani ürünün asıl sinyali —
 * yetkinlik seviyesi, yeteneğin süresinin dolup dolmadığı, o yetenekle kaç
 * görev bitirildiği, görevin talep ettiği asgari seviye — motora hiç
 * ulaşmıyordu. Sözleşme ŞİMDİ kuruluyor ki motor bu alanları kullanmaya
 * başladığında (Faz 3C) Laravel tarafında hiçbir şey değişmesin.
 *
 * ALANLARIN GERÇEK KAYNAĞI (şema doğrulandı, uydurma yok):
 *   users[].skills[].proficiency_level        → user_skill.proficiency_level  (integer)
 *   users[].skills[].expires_at               → user_skill.expires_at         (nullable timestamp)
 *   users[].skills[].tasks_completed          → user_skill.tasks_completed    (integer, default 0)
 *   users[].badges[].expires_at               → badge_user.expires_at         (nullable timestamp)
 *   task.required_skills[].min_required_level → card_skill.min_required_level (integer)
 *   task.complexity_level                     → cards.complexity_level
 */
class RecommendationPayloadBuilder
{
    /**
     * Aday listesini gövde biçimine çevirir — ÖNBELLEĞE GİREN parça budur.
     *
     * `build()`'den ayrıldı çünkü gövdenin iki yarısının ömrü farklı: aday
     * listesi isteği atana ve göreve göre DEĞİŞMEZ (bkz. RosterCache), görev
     * tarafı ise her istekte farklıdır. Ayırmadan önbelleğe almak, görev
     * metnini de anahtara koymak ya da her görev için ayrı bir kopya tutmak
     * demekti; ikisi de önbelleği anlamsızlaştırırdı.
     *
     * @param  Collection<int, User>  $users  skills ve badges ilişkileri ÖNCEDEN
     *                                        yüklenmiş olmalı (N+1 koruması).
     * @return array<int, array<string, mixed>>
     */
    public function roster(Collection $users): array
    {
        return $users->map(fn (User $user): array => $this->user($user))->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $roster  roster() çıktısı —
     *                                                    önbellekten gelmiş olabilir.
     * @return array<string, mixed>
     */
    public function build(
        string $taskDescription,
        array $roster,
        ?Card $card = null,
        ?int $maxCandidates = null,
    ): array {
        return [
            'task' => $this->task($taskDescription, $card),
            'users' => array_values($roster),
            'max_candidates' => $maxCandidates,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function task(string $taskDescription, ?Card $card): array
    {
        if ($card === null) {
            // Uç yalnızca serbest metin aldıysa görev bağlamı bilinmiyor:
            // alanlar null/boş gider, sözleşmenin ŞEKLİ değişmez.
            return [
                'description' => $taskDescription,
                'complexity_level' => null,
                'required_skills' => [],
            ];
        }

        return [
            'description' => $taskDescription,
            'complexity_level' => $this->intOrNull($card->complexity_level),
            'required_skills' => $card->requiredSkills
                ->map(fn (Skill $skill): array => [
                    'skill_id' => (int) $skill->id,
                    'name' => (string) $skill->name,
                    'min_required_level' => $this->intOrNull(data_get($skill, 'pivot.min_required_level')),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function user(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'skills' => $user->skills
                ->map(fn (Skill $skill): array => [
                    'id' => (int) $skill->id,
                    'name' => (string) $skill->name,
                    'proficiency_level' => $this->intOrNull(data_get($skill, 'pivot.proficiency_level')),
                    // Süresi dolmuş yetenekleri BURADA elemiyoruz: eleme kararı
                    // motorun (Faz 3C skorlamasının) işi. Ham damgayı veriyoruz.
                    'expires_at' => $this->iso(data_get($skill, 'pivot.expires_at')),
                    'tasks_completed' => $this->intOrNull(data_get($skill, 'pivot.tasks_completed')) ?? 0,
                ])
                ->values()
                ->all(),
            'badges' => $user->badges
                ->map(fn (Badge $badge): array => [
                    'name' => (string) $badge->name,
                    'expires_at' => $this->iso(data_get($badge, 'pivot.expires_at')),
                ])
                ->values()
                ->all(),
        ];
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
