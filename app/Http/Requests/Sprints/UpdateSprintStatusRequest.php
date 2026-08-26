<?php

namespace App\Http\Requests\Sprints;

use App\Services\Sprints\SprintStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Sprint durum değişikliği girdisi.
 *
 * Kabul edilen değerler migration'daki enum ile aynı olmak zorunda:
 * bkz. App\Services\Sprints\SprintStatus.
 */
class UpdateSprintStatusRequest extends FormRequest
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
            'status' => ['required', Rule::in(SprintStatus::ALL)],
        ];
    }

    public function status(): string
    {
        return (string) $this->validated('status');
    }
}
