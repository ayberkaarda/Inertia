<?php

namespace App\Actions\Tasks;

use App\Events\SprintUpdated;
use App\Models\Card;
use App\Models\User;
use App\Services\AiEngine\RecommendationEventLogger;

/**
 * Bir kullanıcıyı bir göreve atar ve atamayı öneri döngüsünün kaydına
 * düşürür (Faz 9, madde 2 + 3).
 *
 * NEDEN ARTIK BİR ACTION: taşınmadan önce bu iş SprintController'da tek satırdı
 * (`syncWithoutDetaching` + broadcast) ve controller'ın kendi kuralı
 * "tek satırlık saf CRUD burada kalır" diyordu. Kural artık geçerli değil:
 * atama, aggregate dışına taşan bir yan etki kazandı — SEÇİM KAYDI. Bu
 * yüzden Action ölçütünü karşılıyor ve HTTP katmanı olmadan test edilebilir
 * hâle geliyor.
 *
 * YETKİ BURADA YOK: 'assign-tasks' gate'i controller'da çağrılır — CompleteTaskAction
 * ve CreateSprintTaskAction ile aynı desen. Action'ı çağıran her yer (konsol,
 * job, test) yetki kararını kendi bağlamında verir.
 *
 * ATAMA `syncWithoutDetaching` İLE YAPILIYOR, DEĞİŞMEDİ: idempotenttir (aynı
 * kişi iki kez atanamaz, `card_user` üzerindeki unique de bunu şart koşuyor)
 * ve mevcut atananları KORUR — bir kartın birden çok atananı olabilir.
 * `Card::users()` ilişkisi `withTimestamps()` taşıdığı için yazılan satır
 * DAMGALIDIR; değerlendirme veri setinin sızıntı hijyeni tam olarak o damgaya
 * dayanıyor (bkz. ExportEvalDatasetCommand).
 */
class AssignUserToTaskAction
{
    public function __construct(
        private readonly RecommendationEventLogger $eventLogger,
    ) {}

    /**
     * @param  string|null  $recommendationId  Atama bir öneri gösteriminden
     *                                         geldiyse o gösterimin korelasyon
     *                                         uuid'i; panodan yapılan düz bir
     *                                         atamada null.
     * @param  User|null  $actor  İşlemi yapan kişi; null ise oturumdaki
     *                            kullanıcı kullanılır.
     */
    public function __invoke(
        Card $card,
        User $assignee,
        ?string $recommendationId = null,
        ?User $actor = null,
    ): void {
        $card->users()->syncWithoutDetaching([$assignee->getKey()]);

        // Kayıt, atamadan SONRA. Sıra bilinçli: defter tutma asıl işlemi
        // bozamaz (logger Throwable'ı yutar), dolayısıyla önce gerçekleşmesi
        // gereken şey atamanın kendisidir. Ters sırada, kayıt yazılmış ama
        // atama patlamış bir satır üretilebilirdi — yani hiç olmamış bir
        // seçimin kaydı.
        $this->eventLogger->selection($card, $assignee, $recommendationId, $actor);

        SprintUpdated::dispatch();
    }
}
