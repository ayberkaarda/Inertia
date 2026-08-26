<?php

namespace App\Services\Gamification;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Yetenek (skill) ilerleme motoru: XP sayacı, level atlama ve tazeleme kuralları.
 *
 * Bu kurallar daha önce SprintController::toggleTaskCompletion ve ::joinTask
 * içinde sayı sabitleri (3, 10, 15, 30) olarak gömülüydü. Kurallar burada isimli
 * sabit haline getirildi; HESAPLAMA TAŞINAN KODLA BİREBİR AYNIDIR.
 *
 * user_skill pivotuna neden Eloquent yerine query builder ile yazıldığı:
 * taşınan kod da öyle yazıyordu ve ApplySkillDecayJob bu yazarın davranışını
 * (read-modify-write) açıkça dokümante ediyor. Refactor sırasında yazma şekli
 * bilerek değiştirilmedi.
 *
 * Not: LEVEL_UP_REFRESH_DAYS (15) ve STARTER_SKILL_LIFETIME_DAYS (30) sayısal
 * olarak ApplySkillDecayJob::DECAY_WINDOW_DAYS / RESET_WINDOW_DAYS ile aynıdır
 * ama farklı kuralları ifade ederler (biri ödül tazelemesi, diğeri paslanma
 * cezası). Bilerek birbirine bağlanmadılar.
 */
class SkillProgressionService
{
    /**
     * Kullanıcı-yetenek pivot tablosu.
     */
    public const PIVOT_TABLE = 'user_skill';

    /**
     * Bir level atlamak için tamamlanması gereken görev sayısı (XP eşiği).
     */
    public const TASKS_REQUIRED_FOR_LEVEL_UP = 3;

    /**
     * Ulaşılabilecek en yüksek proficiency_level. Eşiğe ulaşılsa bile bu
     * seviyedeki yetenek daha fazla yükselmez (sayaç ve süre yine tazelenir).
     */
    public const MAX_PROFICIENCY_LEVEL = 10;

    /**
     * Eşik dolduğunda yeteneğin paslanma tarihi kaç gün ileri atılır.
     */
    public const LEVEL_UP_REFRESH_DAYS = 15;

    /**
     * Göreve katılırken ilk kez verilen yeteneğin başlangıç seviyesi ve ömrü.
     */
    public const STARTER_PROFICIENCY_LEVEL = 1;

    public const STARTER_TASKS_COMPLETED = 0;

    public const STARTER_SKILL_LIFETIME_DAYS = 30;

    /**
     * Kullanıcıda HENÜZ OLMAYAN yetenekleri başlangıç değerleriyle verir.
     * Kullanıcının zaten sahip olduğu yetenekler dokunulmadan bırakılır
     * (mevcut level/expires_at sıfırlanmaz).
     *
     * @param  array<int, int>  $skillIds
     */
    public function grantStarterSkills(User $user, array $skillIds): void
    {
        if ($skillIds === []) {
            return;
        }

        $existingSkills = $user->skills()->pluck('skills.id')->all();

        $pivotData = [];
        foreach ($skillIds as $id) {
            if (! in_array($id, $existingSkills)) {
                $pivotData[$id] = [
                    'proficiency_level' => self::STARTER_PROFICIENCY_LEVEL,
                    'tasks_completed' => self::STARTER_TASKS_COMPLETED,
                    'expires_at' => now()->addDays(self::STARTER_SKILL_LIFETIME_DAYS),
                ];
            }
        }

        if ($pivotData !== []) {
            $user->skills()->attach($pivotData);
        }
    }

    /**
     * Tamamlanan bir görev için XP işler.
     *
     * Kural (taşınan kodla birebir):
     *  - tasks_completed bir artar.
     *  - Eşiğe (>=3) ulaşıldıysa: sayaç 0'a döner, expires_at +15 güne tazelenir
     *    ve level 10'un altındaysa bir artar. Level 10'da level sabit kalır ama
     *    sayaç sıfırlama ve süre tazeleme YİNE uygulanır.
     *  - Kullanıcının o yeteneğe ait pivot satırı yoksa hiçbir şey yazılmaz
     *    (yetenek burada kendiliğinden verilmez).
     *
     * @param  array<int, int>  $skillIds
     */
    public function recordTaskCompletion(User $user, array $skillIds): void
    {
        foreach ($skillIds as $skillId) {
            $pivot = DB::table(self::PIVOT_TABLE)
                ->where('user_id', $user->id)
                ->where('skill_id', $skillId)
                ->first();

            if (! $pivot) {
                continue;
            }

            $tasksCompleted = $pivot->tasks_completed + 1;
            $proficiencyLevel = $pivot->proficiency_level;
            $expiresAt = $pivot->expires_at;

            if ($tasksCompleted >= self::TASKS_REQUIRED_FOR_LEVEL_UP) {
                // Sayaç sıfırlanır: kullanıcı paslanmaya karşı yeniden XP toplamaya başlar.
                $tasksCompleted = 0;
                // Level atlasa da atlamasa da süre her halükarda tazelenir.
                $expiresAt = now()->addDays(self::LEVEL_UP_REFRESH_DAYS);

                if ($proficiencyLevel < self::MAX_PROFICIENCY_LEVEL) {
                    $proficiencyLevel += 1;
                }
            }

            DB::table(self::PIVOT_TABLE)
                ->where('user_id', $user->id)
                ->where('skill_id', $skillId)
                ->update([
                    'tasks_completed' => $tasksCompleted,
                    'proficiency_level' => $proficiencyLevel,
                    'expires_at' => $expiresAt,
                ]);
        }
    }
}
