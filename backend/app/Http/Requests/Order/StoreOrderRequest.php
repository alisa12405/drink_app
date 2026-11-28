<?php

namespace App\Http\Requests\Order;

use App\Enums\DrinkSize;
use App\Enums\IceLevel;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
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

        $items = $this->input('items');
        if (is_array($items)) {
            $normalizedItems = array_map(static function (mixed $item): mixed {
                if (is_array($item) && isset($item['size']) && is_string($item['size'])) {
                    $sizeTrimmed = strtoupper(trim($item['size']));
                    $item['size'] = $sizeTrimmed === '' ? null : $sizeTrimmed;
                }

                return $item;
            }, $items);

            $this->merge(['items' => $normalizedItems]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxToppings = max(1, (int) config('menu.max_toppings_per_item', 3));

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
            'payment_method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.drink_id' => [
                'required',
                'integer',
                Rule::exists('drinks', 'id')->where('is_available', true)->whereNull('deleted_at'),
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'items.*.size' => ['nullable', Rule::enum(DrinkSize::class)],
            'items.*.serving_temperature' => ['nullable', 'string', Rule::in(['hot', 'cold'])],
            'items.*.sugar_level' => ['nullable', Rule::enum(SugarLevel::class)],
            'items.*.ice_level' => ['nullable', Rule::enum(IceLevel::class)],
            'items.*.topping_ids' => ['nullable', 'array', "max:{$maxToppings}"],
            'items.*.topping_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('toppings', 'id')->where('is_available', true)->whereNull('deleted_at'),
            ],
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
            'items.*.topping_ids.max' => 'Mỗi món chỉ được chọn tối đa :max topping.',
            'items.*.topping_ids.*.distinct' => 'Không thể chọn trùng cùng một loại topping cho một ly.',
            'items.*.topping_ids.*.exists' => 'Topping đã chọn không tồn tại hoặc hiện không còn phục vụ.',
            'table_code.exists' => 'Mã bàn không tồn tại hoặc hiện đang tạm ngưng phục vụ.',
        ];
    }
}
