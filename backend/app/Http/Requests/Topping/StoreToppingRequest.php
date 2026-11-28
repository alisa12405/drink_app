<?php

namespace App\Http\Requests\Topping;

use App\Enums\AllergenTag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreToppingRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100'],
            'price' => ['required', 'numeric', 'min:0'],
            'allergens' => ['sometimes', 'nullable', 'array'],
            'allergens.*' => [Rule::enum(AllergenTag::class)],
            'is_available' => ['sometimes', 'boolean'],
        ];
    }
}
