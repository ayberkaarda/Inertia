<?php

namespace App\Services\AiEngine;

/**
 * Motora ulaşıldı ama başarısız bir HTTP durumu döndü.
 *
 * 5xx geçicidir (yeniden denenir, devre kesiciyi besler); 4xx kalıcıdır
 * (imza/sözleşme hatası — yeniden denemek düzeltmez, devre kesiciyi de
 * açmaz çünkü cooldown böyle bir hatayı iyileştirmez, sadece gizler).
 */
class AiEngineBadResponseException extends AiEngineException
{
    public function __construct(string $message, private readonly int $statusCode = 0)
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
