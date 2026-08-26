<?php

namespace App\Http\Requests\Sprints;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Göreve kullanıcı atama girdisi.
 */
class AssignUserToTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'user_id' => 'required|exists:users,id',

            // Faz 9: atama bir öneri gösteriminden geldiyse o gösterimin
            // korelasyon uuid'i. `sometimes|nullable` — GERİYE DÖNÜK UYUM:
            // Sprints panosundan gelen mevcut istekler bu alanı hiç
            // göndermiyor ve göndermemeye devam edecek; onlar için değer null
            // kalır ve seçim kaydı "öneriden gelmedi" olarak düşer.
            //
            // Doğrulama YALNIZCA biçimseldir (uuid). Kimin kaçıncı sırada, kaç
            // puanla gösterildiği İSTEMCİDEN ALINMAZ; sunucu o gösterimin
            // kendi kaydından okur (RecommendationEventLogger::selection).
            // İstemci yalnızca "hangi gösterimden geldiğimi" söyleyebilir.
            'recommendation_id' => 'sometimes|nullable|uuid',
        ];
    }

    public function userId(): int
    {
        return (int) $this->validated('user_id');
    }

    public function recommendationId(): ?string
    {
        $value = $this->validated('recommendation_id');

        return is_string($value) && $value !== '' ? $value : null;
    }
}
