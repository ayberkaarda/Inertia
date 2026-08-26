<?php

namespace App\Actions\Tasks;

use App\Events\SprintUpdated;
use App\Models\Card;
use App\Services\Gamification\BadgeAwardService;
use App\Services\Gamification\SkillProgressionService;
use App\Services\Sprints\SprintRequirementResolver;

/**
 * Bir görevi tamamlar ve tamamlamanın oyunlaştırma sonuçlarını uygular:
 * rozet dağıtımı + yetenek XP/level motoru.
 *
 * Daha önce SprintController::toggleTaskCompletion içindeydi ve HTTP katmanı
 * olmadan test edilemiyordu; denetimde "en karmaşık, hiç test edilmemiş iş
 * mantığı" olarak işaretlenen parça budur. Buradaki akış taşınan kodla
 * BİREBİR AYNIDIR (sıra: tamamlama -> rozetler -> yetenekler -> broadcast).
 *
 * Yetkilendirme burada YOKTUR: 'complete-task' gate'i controller'da çağrılır,
 * böylece Action'ı çağıran her yer (job, konsol komutu, test) yetki kararını
 * kendi bağlamında verir.
 */
class CompleteTaskAction
{
    public function __construct(
        private readonly SprintRequirementResolver $requirements,
        private readonly BadgeAwardService $badges,
        private readonly SkillProgressionService $skills,
    ) {}

    /**
     * @return bool Görev bu çağrıda tamamlandıysa true; zaten tamamlanmışsa false.
     *              Zaten tamamlanmış görevde hiçbir ödül tekrar dağıtılmaz ve
     *              broadcast yapılmaz (taşınan koddaki erken dönüşün aynısı).
     */
    public function __invoke(Card $card): bool
    {
        // ⚠️ ÖDÜLLERİN TEK BEKÇİSİ BU KOŞUL — "done'a İLK giriş".
        //
        // Aşağıdaki iki yan etkinin ikisi de geri alınamaz: XP/level motoru
        // monotondur, rozet ise her çağrıda expires_at'i tazeler. Bu yüzden
        // ölçüt "kart done mı" değil, "daha önce HİÇ done olmuş mu"dur ve
        // bunun kalıcı izi `completed_at` damgasıdır (Card::booted() onu
        // yalnızca ilk girişte yazar, sonra asla tazelemez).
        //
        // `is_completed` de kontrol ediliyor çünkü modeli atlayarak ham SQL
        // ile yazılmış satırlarda damga hiç oluşmamış olabilir; o satırların
        // ikinci kez ödül dağıtmasına izin verilmez.
        if ($card->completed_at !== null || $card->is_completed) {
            return false;
        }

        // status yazılıyor; is_completed ve completed_at'i Card::booted()
        // senkron tutuyor (geçiş dönemi sözleşmesi).
        $card->update([
            'status' => Card::STATUS_DONE,
        ]);

        $card->load(['users', 'badges', 'sprint']);

        // 1. ROZET (BADGE) İŞLEMLERİ
        foreach ($card->users as $user) {
            $this->badges->awardForCompletedTask($user, $card->badges);
        }

        // 2. LEVEL UP & REFRESH MOTORU
        // Görevin kendi requiredSkills'i değil, SPRINT'in required_skill metni
        // esas alınır — taşınan kod da böyle çalışıyordu.
        $requiredSkillIds = $this->requirements->skillIds($card->sprint);

        foreach ($card->users as $user) {
            $this->skills->recordTaskCompletion($user, $requiredSkillIds);
        }

        SprintUpdated::dispatch();

        return true;
    }
}
