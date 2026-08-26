<?php

namespace App\Http\Requests\Sprints;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Sprint güncelleme girdisi.
 *
 * Kural listesi StoreSprintRequest ile şu an aynı ama BİLEREK ayrı sınıf:
 * asıl işlevi mass assignment kalkanı olmak. Controller $request->all()
 * yerine yalnızca validated() yazıyor; aksi halde istemci 'status' gibi
 * alanları dışarıdan ezebiliyordu (status yalnızca updateStatus üzerinden
 * değişmeli). Bu regresyon SprintAuthorizationTest'te kilitli.
 */
class UpdateSprintRequest extends FormRequest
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
