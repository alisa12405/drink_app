<?php

namespace App\Http\Requests\Drink;

use App\Enums\AllergenTag;
use App\Enums\DrinkSize;
use App\Enums\TemperatureType;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDrinkRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'ingredients' => ['sometimes', 'nullable', 'string'],
            'category' => ['sometimes', 'required', 'string', 'max:100'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'size_options' => [
                'sometimes',
                'nullable',
                'array',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }
                    if ($value === []) {
                        $fail('Vui lòng cấu hình ít nhất 1 kích cỡ hoặc để trống để dùng mặc định.');

                        return;
                    }
                    $allowedSizes = DrinkSize::values();
                    foreach ($value as $sizeKey => $surcharge) {
                        if (! in_array((string) $sizeKey, $allowedSizes, true)) {
                            $fail("Kích cỡ '{$sizeKey}' không hợp lệ (chỉ hỗ trợ S, M, L).");

                            return;
                        }
                        if (! is_numeric($surcharge) || (float) $surcharge < 0) {
                            $fail("Phụ thu cho size {$sizeKey} phải là số không âm.");

                            return;
                        }
                    }
                },
            ],
            'calories' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'temperature_type' => ['sometimes', 'required', Rule::enum(TemperatureType::class)],
            'tags' => ['sometimes', 'nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'allergens' => ['sometimes', 'nullable', 'array'],
            'allergens.*' => [Rule::enum(AllergenTag::class)],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_available' => ['sometimes', 'boolean'],
        ];
    }
}
