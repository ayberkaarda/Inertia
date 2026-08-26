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
        ];
    }

    public function userId(): int
    {
        return (int) $this->validated('user_id');
    }
}
