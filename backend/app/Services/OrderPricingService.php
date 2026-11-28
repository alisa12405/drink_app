<?php

namespace App\Services;

use App\Enums\DrinkSize;
use App\Enums\IceLevel;
use App\Enums\SugarLevel;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Topping;
use App\Models\UserPreference;
use Illuminate\Validation\ValidationException;

class OrderPricingService
{
    /**
     * Tính giá toàn bộ item từ dữ liệu DB (bỏ qua mọi giá gửi từ client).
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array{items: list<array<string, mixed>>, total_price: float}
     */
    public function priceItems(array $rawItems, ?UserPreference $preference = null, mixed $weatherTemperature = null): array
    {
        $drinkIds = collect($rawItems)->pluck('drink_id')->unique()->values()->all();
        $drinks = Drink::query()->whereKey($drinkIds)->get()->keyBy('id');

        $allToppingIds = collect($rawItems)
            ->flatMap(fn (array $item): array => is_array($item['topping_ids'] ?? null) ? $item['topping_ids'] : [])
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $toppings = $allToppingIds === []
            ? collect()
            : Topping::query()->available()->whereKey($allToppingIds)->get()->keyBy('id');

        $maxToppings = max(1, (int) config('menu.max_toppings_per_item', 3));
        $pricedItems = [];
        $totalPrice = 0.0;

        foreach (array_values($rawItems) as $index => $item) {
            /** @var Drink $drink */
            $drink = $drinks->get((int) $item['drink_id']) ?? Drink::query()->findOrFail((int) $item['drink_id']);
            $sizeOptions = $drink->effectiveSizeOptions();

            $requestedSize = isset($item['size']) && is_string($item['size'])
                ? strtoupper(trim($item['size']))
                : null;

            if ($requestedSize === null || $requestedSize === '') {
                $resolvedSize = $drink->defaultSize()->value;
            } elseif (array_key_exists($requestedSize, $sizeOptions)) {
                $resolvedSize = $requestedSize;
            } else {
                throw ValidationException::withMessages([
                    "items.{$index}.size" => "Món \"{$drink->name}\" không hỗ trợ kích cỡ {$requestedSize}.",
                ]);
            }

            $sizeSurcharge = (float) ($sizeOptions[$resolvedSize] ?? 0.0);

            $requestedToppingIds = array_values(array_unique(array_map(
                static fn (mixed $id): int => (int) $id,
                is_array($item['topping_ids'] ?? null) ? $item['topping_ids'] : [],
            )));

            if (count($requestedToppingIds) > $maxToppings) {
                throw ValidationException::withMessages([
                    "items.{$index}.topping_ids" => "Mỗi món chỉ được chọn tối đa {$maxToppings} topping.",
                ]);
            }

            $toppingsSnapshot = [];
            $toppingsTotal = 0.0;

            foreach ($requestedToppingIds as $toppingId) {
                /** @var Topping|null $topping */
                $topping = $toppings->get($toppingId);
                if ($topping === null) {
                    throw ValidationException::withMessages([
                        "items.{$index}.topping_ids" => 'Một hoặc nhiều topping đã chọn hiện không còn phục vụ.',
                    ]);
                }

                $toppingPrice = round((float) $topping->price, 2);
                $toppingsSnapshot[] = [
                    'id' => $topping->id,
                    'name' => $topping->name,
                    'price' => $toppingPrice,
                ];
                $toppingsTotal += $toppingPrice;
            }

            $basePrice = round((float) $drink->price, 2);
            $quantity = (int) $item['quantity'];
            $lineSubtotal = round(($basePrice + $sizeSurcharge + $toppingsTotal) * $quantity, 2);

            $servingTemp = $this->resolveServingTemperature(
                $drink,
                $item['serving_temperature'] ?? null,
                $weatherTemperature,
            );

            $iceLevel = $servingTemp === 'hot'
                ? IceLevel::NoIce
                : ($item['ice_level'] ?? $preference?->ice_level_default ?? IceLevel::NormalIce);

            $pricedItems[] = [
                'drink_id' => $drink->id,
                'quantity' => $quantity,
                'size' => DrinkSize::from($resolvedSize),
                'size_surcharge' => round($sizeSurcharge, 2),
                'serving_temperature' => $servingTemp,
                'sugar_level' => $item['sugar_level'] ?? $preference?->sugar_level_default ?? SugarLevel::Hundred,
                'ice_level' => $iceLevel,
                'toppings_snapshot' => $toppingsSnapshot === [] ? null : $toppingsSnapshot,
                'note' => $item['note'] ?? null,
                'unit_price' => $basePrice,
                'subtotal' => $lineSubtotal,
            ];

            $totalPrice = round($totalPrice + $lineSubtotal, 2);
        }

        return [
            'items' => $pricedItems,
            'total_price' => $totalPrice,
        ];
    }

    private function resolveServingTemperature(Drink $drink, ?string $requested, mixed $weatherTemperature): string
    {
        if ($drink->temperature_type === TemperatureType::Hot) {
            return 'hot';
        }

        if ($drink->temperature_type === TemperatureType::Cold) {
            return 'cold';
        }

        if ($requested === 'hot' || $requested === 'cold') {
            return $requested;
        }

        $coldMax = (float) config('recommendation.context_popularity.cold_max_temp', 22.0);
        if (is_numeric($weatherTemperature) && (float) $weatherTemperature <= $coldMax) {
            return 'hot';
        }

        return 'cold';
    }
}
