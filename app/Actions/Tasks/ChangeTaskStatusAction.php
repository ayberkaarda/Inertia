<?php

namespace App\Actions\Tasks;

use App\Events\SprintUpdated;
use App\Models\Card;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Kartın üç durumlu durum makinesini yürütür: todo / in_progress / done.
 *
 * `done` TERMİNALDİR. Geri geçişe bu turda bilerek izin verilmiyor; gerekçe
 * Card::ALLOWED_TRANSITIONS docblock'unda kayıtlı (XP monoton, rozet expires_at
 * tazeliyor — telafi fonksiyonu yok, geri geçiş bir ödül pompası olurdu).
 *
 * `done`'a giden yol CompleteTaskAction'a devredilir: rozet + XP + broadcast'in
 * TEK sahibi orasıdır ve "ilk giriş" koşulunu da orası bekler. Buradaki tek
 * ekleme geçişin MEŞRU olup olmadığı kararıdır.
 *
 * Yetkilendirme burada YOKTUR — 'complete-task' gate'i controller'da çağrılır
 * (CompleteTaskAction ile aynı desen).
 */
class ChangeTaskStatusAction
{
    public function __construct(
        private readonly CompleteTaskAction $completeTask,
    ) {}

    /**
     * @param  string  $target  Card::STATUS_* değerlerinden biri.
     * @return bool Bu çağrıda durum gerçekten değiştiyse true.
     *
     * @throws HttpException 403 — hedef durum geçersiz ya da geçiş yasak.
     */
    public function __invoke(Card $card, string $target): bool
    {
        $current = $card->status ?? Card::STATUS_TODO;

        // Aynı duruma geçiş sessiz no-op: idempotent uç, çift tıklama ya da
        // yarışan iki istek 403 üretmemeli.
        if ($current === $target) {
            return false;
        }

        if (! Card::canTransitionTo($current, $target)) {
            throw new HttpException(403, "Görev durumu '{$current}' -> '{$target}' geçişine kapalı.");
        }

        if ($target === Card::STATUS_DONE) {
            return ($this->completeTask)($card);
        }

        // todo <-> in_progress: hiçbir ödül dağıtılmaz, yalnızca durum yazılır.
        $card->update(['status' => $target]);

        SprintUpdated::dispatch();

        return true;
    }
}
