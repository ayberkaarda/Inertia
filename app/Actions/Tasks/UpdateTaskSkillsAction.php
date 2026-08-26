<?php

namespace App\Actions\Tasks;

use App\Events\SprintUpdated;
use App\Models\Card;

/**
 * Kartın gerektirdiği yetenekleri ve her birinin asgari seviyesini yazar
 * (Faz 9, madde 4).
 *
 * NEDEN BU KOLONA İLK GERÇEK YAZMA YOLU BU: `card_skill.min_required_level`
 * bugüne kadar TEK bir yerden yazıldı — CreateSprintTaskAction, sabit
 * `DEFAULT_MIN_REQUIRED_SKILL_LEVEL = 1` ile. Yani kolon şemada vardı, motora
 * gidiyordu, ama gerçek veride hiçbir zaman 1'den farklı olmadı. Sonucu
 * ölçüldü ve Faz 3C'nin dört skor bileşeninden biri, `proficiency_fit`,
 * hiçbir adayı diğerinden ayıramıyordu: payda daima 1 olduğu için
 * `min(1, level / 1)` her kullanıcıda 1'e doyuyordu. Bu Action o ölü
 * bileşeni ayağa kaldıran yazma yoludur.
 *
 * `sync()` KULLANILIYOR, `syncWithoutDetaching()` DEĞİL — ve fark burada
 * anlamlı: bu bir KÜRATÖRLÜK ucudur, ekleme ucu değil. Gönderilen liste
 * kartın gereksinimlerinin TAMAMIDIR; listede olmayan bir yetenek artık
 * gerekmiyor demektir ve bağın kopması gereken davranış budur. Boş dizi de
 * meşru: "bu görevin özel bir yetenek şartı yok".
 *
 * Not: sprint oluşturma yolundaki miras (CreateSprintTaskAction, sprintin
 * yeteneklerini karta kopyalar) DEĞİŞMEDİ. O, kartın DOĞUM değeridir; burası
 * doğduktan sonraki düzeltmedir.
 *
 * YETKİ BURADA YOK: 'edit-task' gate'i controller'da çağrılır (dosyadaki
 * diğer Action'larla aynı desen).
 */
class UpdateTaskSkillsAction
{
    /**
     * @param  array<int, int>  $skillLevels  skill_id => min_required_level
     */
    public function __invoke(Card $card, array $skillLevels): void
    {
        $pivot = [];

        foreach ($skillLevels as $skillId => $level) {
            $pivot[(int) $skillId] = ['min_required_level' => (int) $level];
        }

        $card->requiredSkills()->sync($pivot);

        // İlişki bellekte bayat kaldı: çağıran taraf (ör. yanıtı kuran
        // controller ya da test) taze pivot değerlerini görsün.
        $card->unsetRelation('requiredSkills');

        SprintUpdated::dispatch();
    }
}
