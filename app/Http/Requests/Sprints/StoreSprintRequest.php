<?php

namespace App\Http\Requests\Sprints;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Sprint oluşturma girdisi.
 *
 * authorize() bilerek true: bu projede yetkilendirme tek bir yerde,
 * controller'daki Gate::authorize('create-sprint') çağrısında duruyor.
 * Gerekçe: yetki kuralı validasyonu olmayan uçlarda da (destroy, joinTask,
 * toggleTaskCompletion) uygulanıyor; ikiye bölünce "bu ucu kim koruyor?"
 * sorusunun cevabı FormRequest'e mi Gate'e mi bakmak gerektiğine dönüşürdü.
 * Mevcut yetki testleri (SprintAuthorizationTest, PolicyTest) de Gate'i
 * doğruluyor.
 */
class StoreSprintRequest extends FormRequest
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
            'name' => 'required|string|max:255',
            'end_date' => 'required|date',
            'start_date' => 'nullable|date|before_or_equal:end_date',
            'required_skill' => 'nullable|string|max:255',
        ];
    }

    public function sprintName(): string
    {
        return (string) $this->validated('name');
    }

    public function endDate(): string
    {
        return (string) $this->validated('end_date');
    }

    public function startDate(): ?string
    {
        $value = $this->validated('start_date');

        return $value === null ? null : (string) $value;
    }

    /**
     * Kolon NOT NULL degil ama tum okuyucular metin bekliyor; alan
     * gonderilmediginde null donup varsayilani Action belirliyor.
     */
    public function requiredSkill(): ?string
    {
        $value = $this->validated('required_skill');

        return $value === null ? null : (string) $value;
    }
}
