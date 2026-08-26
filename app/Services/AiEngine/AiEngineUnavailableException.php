<?php

namespace App\Services\AiEngine;

/**
 * Motora HİÇ ulaşılamadı: bağlantı reddedildi, DNS çözülmedi, timeout doldu
 * ya da devre kesici açık olduğu için çağrı hiç denenmedi.
 *
 * Geçici (transient) kabul edilir: yeniden denenir ve devre kesiciyi besler.
 */
class AiEngineUnavailableException extends AiEngineException {}
