<?php

namespace App\Http\Requests\Sprints;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Sprint görevi oluşturma girdisi.
 *
 * complexity_level 1-10 aralığı taşınan kuraldan birebir alındı; Card
 * modelinde bu kolon için cast/validasyon yok, tek kapı burası.
 */
class StoreSprintTaskRequest extends FormRequest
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

    public function title(): string
    {
        return (string) $this->validated('title');
    }

    public function complexityLevel(): int
    {
        return (int) $this->validated('complexity_level');
    }
}
