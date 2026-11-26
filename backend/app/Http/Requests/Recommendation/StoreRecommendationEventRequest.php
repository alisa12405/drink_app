<?php

namespace App\Http\Requests\Recommendation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRecommendationEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'drink_id' => ['required', 'integer', 'exists:drinks,id'],
            'event_type' => ['required', 'string', Rule::in(['click', 'add_to_cart'])],
            'rank_position' => ['required', 'integer', 'between:1,5'],
        ];
    }
}
