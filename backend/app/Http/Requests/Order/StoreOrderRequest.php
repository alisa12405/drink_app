<?php

namespace App\Http\Requests\Order;

use App\Enums\IceLevel;
use App\Enums\OrderType;
use App\Enums\SugarLevel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $tableCode = $this->input('table_code');

        if (is_string($tableCode)) {
            $trimmed = strtoupper(trim($tableCode));
            $this->merge([
                'table_code' => $trimmed === '' ? null : $trimmed,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_name' => [
                Rule::requiredIf(fn (): bool => $this->user() === null),
                'nullable',
                'string',
                'min:2',
                'max:100',
            ],
            'table_code' => [
                'nullable',
                'string',
                'max:20',
                Rule::exists('dining_tables', 'code')->where('is_active', true),
            ],
            'items' => ['required', 'array', 'min:1'],
            'items.*.drink_id' => [
                'required',
                'integer',
                Rule::exists('drinks', 'id')->where('is_available', true)->whereNull('deleted_at'),
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'items.*.serving_temperature' => ['nullable', 'string', Rule::in(['hot', 'cold'])],
            'items.*.sugar_level' => ['nullable', Rule::enum(SugarLevel::class)],
            'items.*.ice_level' => ['nullable', Rule::enum(IceLevel::class)],
            'items.*.note' => ['nullable', 'string', 'max:255'],
            'order_type' => ['nullable', Rule::enum(OrderType::class)],
            'occasion' => ['nullable', 'string', 'max:100'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lon' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.*.drink_id.exists' => 'Món đã chọn không tồn tại hoặc hiện không còn phục vụ.',
            'table_code.exists' => 'Mã bàn không tồn tại hoặc hiện đang tạm ngưng phục vụ.',
        ];
    }
}
