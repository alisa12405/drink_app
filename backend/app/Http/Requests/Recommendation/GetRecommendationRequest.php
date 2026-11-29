<?php

namespace App\Http\Requests\Recommendation;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GetRecommendationRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->filled('strategy_override')) {
            return $this->user()?->role === UserRole::Admin;
        }

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'lat' => ['nullable', 'required_with:lon', 'numeric', 'between:-90,90'],
            'lon' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'occasion' => ['nullable', 'string', 'max:100'],
            'refresh' => ['nullable', 'boolean'],
            'strategy_override' => [
                'nullable',
                'string',
                Rule::in(['popular', 'rule', 'semantic', 'hybrid', 'hybrid_llm']),
            ],
        ];
    }
}
