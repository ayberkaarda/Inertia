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
        ];
    }
}
