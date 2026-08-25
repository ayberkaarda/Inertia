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
            'required_skill' => 'nullable|string|max:255',
        ];
    }
}
