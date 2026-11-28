<?php

namespace App\Http\Requests\Topping;

use App\Enums\AllergenTag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateToppingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'allergens' => ['sometimes', 'nullable', 'array'],
            'allergens.*' => [Rule::enum(AllergenTag::class)],
            'is_available' => ['sometimes', 'boolean'],
        ];
    }
}
