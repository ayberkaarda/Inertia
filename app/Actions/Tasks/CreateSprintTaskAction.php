<?php

namespace App\Actions\Tasks;

use App\Events\SprintUpdated;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Sprints\SprintRequirementResolver;
use RuntimeException;

/**
 * Sprint altında yeni görev (Card) açar ve sprintin gereksinimlerini göreve
 * miras bırakır: adı skills tablosunda geçenler requiredSkills'e,
 * badges tablosunda geçenler badges'e bağlanır.
 *
 * Daha önce SprintController::storeTask içindeydi.
 */
class CreateSprintTaskAction
{
    /**
     * Sprint görevlerinin düştüğü board listesi.
     *
     * BİLİNEN SINIRLAMA (taşınan koddan devralındı, bilerek değiştirilmedi):
     * sprint görevleri hangi board'a ait olacağını seçemiyor, hepsi id=1 olan
     * listeye yazılıyor. Kurulumunda id=1 listesi olmayan (ya da o listesi
     * silinmiş) bir veritabanında cards.list_id foreign key'i patlıyordu ve
     * hata mesajı "SQLSTATE[23000] foreign key constraint fails" gibi tamamen
     * anlamsızdı.
     *
     * Refactor'da davranış korunarak sadece teşhis düzeltildi: liste yoksa
     * ne yapılacağı ARTIK AÇIK bir hata mesajı. Kasıtlı olarak "ilk bulunan
     * listeye yaz" gibi bir fallback KONULMADI — görevi rastgele bir
     * workspace'in board'una düşürmek sessiz veri sızıntısı olurdu. Kalıcı
     * çözüm ürün kararı gerektiriyor (sprint -> board ilişkisi).
     */
    public const DEFAULT_BOARD_LIST_ID = 1;

    /**
     * Sprintten miras alınan yeteneğin görevdeki asgari gereklilik seviyesi.
     */
    public const DEFAULT_MIN_REQUIRED_SKILL_LEVEL = 1;

    /**
     * Yeni görevin board listesindeki başlangıç sırası.
     */
    public const DEFAULT_POSITION = 0;

    public function __construct(
        private readonly SprintRequirementResolver $requirements,
    ) {}

    public function __invoke(Sprint $sprint, string $title, int $complexityLevel, ?User $creator = null): Card
    {
        $card = Card::create([
            'title' => $title,
            'complexity_level' => $complexityLevel,
            'list_id' => $this->resolveBoardListId(),
            // creator: edit-task / delete-task gate'leri buna bakıyor
            'user_id' => $creator?->id,
            'sprint_id' => $sprint->id,
            'position' => self::DEFAULT_POSITION,
            'description' => '',
        ]);

        // SPRINT'İN YETENEKLERİNİ GÖREVE MİRAS BIRAKIYORUZ
        $skillIds = $this->requirements->skillIds($sprint);
        if ($skillIds !== []) {
            $skillsWithPivot = [];
            foreach ($skillIds as $id) {
                $skillsWithPivot[$id] = ['min_required_level' => self::DEFAULT_MIN_REQUIRED_SKILL_LEVEL];
            }
            $card->requiredSkills()->syncWithoutDetaching($skillsWithPivot);
        }

        $badgeIds = $this->requirements->badgeIds($sprint);
        if ($badgeIds !== []) {
            $card->badges()->syncWithoutDetaching($badgeIds);
        }

        SprintUpdated::dispatch();

        return $card;
    }

    private function resolveBoardListId(): int
    {
        if (! BoardList::query()->whereKey(self::DEFAULT_BOARD_LIST_ID)->exists()) {
            throw new RuntimeException(sprintf(
                'Sprint görevleri lists.id=%d listesine yazılıyor ama bu liste yok. '.
                'Bir workspace -> board -> list zinciri oluşturun veya '.
                '%s::DEFAULT_BOARD_LIST_ID sabitini güncelleyin.',
                self::DEFAULT_BOARD_LIST_ID,
                self::class,
            ));
        }

        return self::DEFAULT_BOARD_LIST_ID;
    }
}
