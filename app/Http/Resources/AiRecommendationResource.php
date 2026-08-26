<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * /api/v1/ai/recommendations için tutarlı JSON zarfı.
 *
 * Kaynak, FastAPI öneri motorundan dönen ve Laravel tarafında
 * skills/badges ile zenginleştirilen dizidir.
 */
class AiRecommendationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->resource;

        return [
            'recommendations' => array_values((array) ($payload['recommendations'] ?? [])),

            // Faz 9: bu gösterimin korelasyon anahtarı. `recommendation_events`
            // tablosuna düşen GÖSTERİM satırının kimliğidir ve arayüz onu
            // "ata" isteğinde geri gönderir; seçim satırı böylece hangi öneri
            // listesinden çıktığını bilir. Gösterim kaydı yazılamamışsa
            // (defter tutma asıl işlemi bozmaz — RecommendationEventLogger)
            // null gider: bağlanacak bir gösterim yoktur, arayüz de öneriyi
            // korelasyonsuz gösterir. Zarfa EKLEME'dir; mevcut
            // `recommendations` anahtarı ve şekli DEĞİŞMEDİ.
            'recommendation_id' => $payload['recommendation_id'] ?? null,
        ];
    }
}
