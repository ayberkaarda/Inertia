<?php

namespace App\Http\Requests\Sprints;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Sprint görevi güncelleme girdisi.
 *
 * StoreSprintTaskRequest ile aynı kurallar ama ayrı sınıf: güncellemede
 * ileride alan seti (ör. atanan kişi, açıklama) ayrışacak ve controller
 * yalnızca validated() yazdığı için bu sınıf aynı zamanda mass assignment
 * kalkanı.
 */
class UpdateSprintTaskRequest extends FormRequest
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
            'title' => 'required|string|max:255',
            'complexity_level' => 'required|integer|min:1|max:10',
        ];
    }
}
