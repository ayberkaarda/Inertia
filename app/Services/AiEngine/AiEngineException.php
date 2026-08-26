<?php

namespace App\Services\AiEngine;

use RuntimeException;

/**
 * AI motoruna yapılan bir çağrının başarısız olduğunu bildiren temel istisna.
 *
 * Bu istisnaların mesajı SUNUCU TARAFI içindir (log). Faz 0.5'te kapatılan
 * sızıntıyı korumak için çağıran katman bu mesajı asla istemciye geçirmez;
 * AiInsightsController bunları sabit, jenerik metinlere çevirir.
 */
abstract class AiEngineException extends RuntimeException {}
