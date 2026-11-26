<?php

namespace Database\Seeders;

use App\Enums\AllergenTag;
use App\Enums\IceLevel;
use App\Enums\OrderStatus;
use App\Enums\SugarLevel;
use App\Enums\TemperatureType;
use App\Enums\UserRole;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rating;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\DrinkAllergyFilterService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * Standalone benchmark seeder (SPEC-03 Section 8 Q1 = Yes) creating 50 users across
 * 6 behavioral personas (including 2 allergy-constrained personas), ~750 done orders,
 * and ~450 ratings separated via benchmark emails.
 *
 * Run explicitly: php artisan db:seed --class=EvaluationBenchmarkSeeder
 */
class EvaluationBenchmarkSeeder extends Seeder
{
    public function run(): void
    {
        if (User::query()->where('email', 'eval_user_01@benchmark.smartdrink.local')->exists()) {
            $this->command?->info('EvaluationBenchmarkSeeder already seeded; skipping duplicate data.');

            return;
        }

        $drinks = Drink::query()->available()->orderBy('id')->get();
        if ($drinks->count() < 8) {
            $this->command?->warn('Not enough available drinks to seed benchmark dataset.');

            return;
        }

        $allergyFilter = app(DrinkAllergyFilterService::class);

        $dairyFreePref = new UserPreference(['avoid_allergens' => [AllergenTag::Dairy->value]]);
        $caffeineNutFreePref = new UserPreference([
            'avoid_allergens' => [AllergenTag::Caffeine->value, AllergenTag::Nuts->value],
            'allergy_notes' => 'dị ứng đậu phộng',
        ]);

        $buckets = $this->partitionDrinks($drinks, $allergyFilter, $dairyFreePref, $caffeineNutFreePref);

        $personas = [
            [
                'key' => 'coffee_lover_morning',
                'count' => 9,
                'taste_tags' => ['coffee', 'less_sweet'],
                'avoid_allergens' => [],
                'allergy_notes' => null,
                'sugar' => SugarLevel::Thirty,
                'ice' => IceLevel::LessIce,
                'hours' => [7, 8, 9, 10],
                'temps' => [18.0, 20.5, 22.0, 25.0],
                'weather' => ['cloudy', 'clear'],
                'primary' => $buckets['coffee'],
                'secondary' => $buckets['hot_warm'],
                'disliked' => $buckets['milk_tea'],
            ],
            [
                'key' => 'milk_tea_sweet',
                'count' => 9,
                'taste_tags' => ['sweet', 'milky'],
                'avoid_allergens' => [],
                'allergy_notes' => null,
                'sugar' => SugarLevel::Seventy,
                'ice' => IceLevel::NormalIce,
                'hours' => [14, 15, 16, 17],
                'temps' => [25.0, 27.5, 30.0, 32.0],
                'weather' => ['clear', 'cloudy'],
                'primary' => $buckets['milk_tea'],
                'secondary' => $buckets['chocolate_matcha'],
                'disliked' => $buckets['coffee'],
            ],
            [
                'key' => 'fruit_refreshing_hot',
                'count' => 9,
                'taste_tags' => ['fruit_tea', 'refreshing', 'fresh', 'less_sweet'],
                'avoid_allergens' => [],
                'allergy_notes' => null,
                'sugar' => SugarLevel::Thirty,
                'ice' => IceLevel::NormalIce,
                'hours' => [11, 12, 13, 15, 16],
                'temps' => [29.0, 31.0, 33.5, 35.0],
                'weather' => ['clear', 'cloudy'],
                'primary' => $buckets['fruit_juice'],
                'secondary' => $buckets['dairy_free'],
                'disliked' => $buckets['chocolate_matcha'],
            ],
            [
                'key' => 'matcha_chocolate_warm',
                'count' => 8,
                'taste_tags' => ['matcha', 'chocolate', 'less_sweet'],
                'avoid_allergens' => [],
                'allergy_notes' => null,
                'sugar' => SugarLevel::Fifty,
                'ice' => IceLevel::LessIce,
                'hours' => [19, 20, 21, 8, 9],
                'temps' => [16.5, 18.0, 19.5, 21.5],
                'weather' => ['cloudy', 'rain'],
                'primary' => $buckets['hot_warm'],
                'secondary' => $buckets['chocolate_matcha'],
                'disliked' => $buckets['fruit_juice'],
            ],
            [
                'key' => 'dairy_allergy_health',
                'count' => 8,
                'taste_tags' => ['no_milk', 'refreshing', 'less_sweet'],
                'avoid_allergens' => [AllergenTag::Dairy->value],
                'allergy_notes' => null,
                'sugar' => SugarLevel::Thirty,
                'ice' => IceLevel::LessIce,
                'hours' => [9, 12, 15, 18],
                'temps' => [23.0, 26.5, 29.5, 32.0],
                'weather' => ['clear', 'cloudy'],
                'primary' => $buckets['dairy_free'],
                'secondary' => $buckets['dairy_free'],
                'disliked' => collect(),
            ],
            [
                'key' => 'caffeine_nut_allergy',
                'count' => 7,
                'taste_tags' => ['fresh', 'sweet', 'refreshing'],
                'avoid_allergens' => [AllergenTag::Caffeine->value, AllergenTag::Nuts->value],
                'allergy_notes' => 'dị ứng đậu phộng',
                'sugar' => SugarLevel::Fifty,
                'ice' => IceLevel::NormalIce,
                'hours' => [13, 15, 19, 20],
                'temps' => [24.0, 28.0, 31.0, 33.0],
                'weather' => ['clear', 'cloudy'],
                'primary' => $buckets['caffeine_nut_free'],
                'secondary' => $buckets['caffeine_nut_free'],
                'disliked' => collect(),
            ],
        ];

        $userIndex = 1;
        $orderTotal = 0;
        $ratingTotal = 0;

        foreach ($personas as $persona) {
            $primaryPool = $persona['primary']->isNotEmpty() ? $persona['primary'] : $drinks->take(8);
            $secondaryPool = $persona['secondary']->isNotEmpty() ? $persona['secondary'] : $primaryPool;
            $dislikedPool = $persona['disliked'];

            for ($u = 0; $u < $persona['count']; $u++) {
                $email = sprintf('eval_user_%02d@benchmark.smartdrink.local', $userIndex);
                $user = User::query()->create([
                    'name' => sprintf('Benchmark User %02d (%s)', $userIndex, $persona['key']),
                    'email' => $email,
                    'password' => 'Demo@3618',
                    'role' => UserRole::Customer,
                    'is_active' => true,
                ]);

                UserPreference::query()->create([
                    'user_id' => $user->id,
                    'taste_tags' => $persona['taste_tags'],
                    'avoid_allergens' => $persona['avoid_allergens'],
                    'sugar_level_default' => $persona['sugar'],
                    'ice_level_default' => $persona['ice'],
                    'allergy_notes' => $persona['allergy_notes'],
                    'profile_text' => 'Sở thích: '.implode(', ', $persona['taste_tags']),
                ]);

                // 15 completed orders per user across 60 days -> 50 * 15 = 750 orders.
                for ($o = 0; $o < 15; $o++) {
                    $daysAgo = 60 - ($o * 4);
                    $hour = $persona['hours'][($userIndex + $o) % count($persona['hours'])];
                    $temp = $persona['temps'][($userIndex + $o) % count($persona['temps'])];
                    $weather = $persona['weather'][($userIndex + $o) % count($persona['weather'])];
                    $timestamp = now()->subDays(max(1, $daysAgo))->setTime($hour, 20);

                    $firstDrink = $primaryPool->values()->get(($userIndex + $o) % $primaryPool->count());
                    $itemsToBuy = [$firstDrink];

                    // Co-purchase pattern on 2 out of 3 orders within safe persona pools.
                    if (($o % 3) !== 2) {
                        $partnerPool = ($o % 2 === 0 && $primaryPool->count() > 1) ? $primaryPool : $secondaryPool;
                        $partner = $partnerPool->values()->get(($userIndex + $o + 1) % $partnerPool->count());
                        if ($partner && $partner->id !== $firstDrink->id) {
                            $itemsToBuy[] = $partner;
                        }
                    }

                    // Keep allergy personas 100% compliant; non-allergic personas have 1 low-rated trial in Train window (o=3).
                    $isDislikedTrial = $o === 3 && $dislikedPool->isNotEmpty() && $persona['avoid_allergens'] === [];
                    if ($isDislikedTrial) {
                        $trialDrink = $dislikedPool->values()->get($userIndex % $dislikedPool->count());
                        if ($trialDrink !== null) {
                            $itemsToBuy = [$trialDrink];
                        }
                    }

                    $totalPrice = collect($itemsToBuy)->sum(static fn (Drink $d): float => (float) $d->price);

                    $order = new Order;
                    $order->forceFill([
                        'user_id' => $user->id,
                        'customer_name' => $user->name,
                        'status' => OrderStatus::Done,
                        'total_price' => $totalPrice,
                        'context_snapshot' => [
                            'hour' => $hour,
                            'weather' => $weather,
                            'temperature' => $temp,
                            'order_type' => ($o % 2 === 0) ? 'dine_in' : 'takeaway',
                            'occasion' => null,
                            'benchmark' => true,
                        ],
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ])->save();

                    foreach ($itemsToBuy as $drink) {
                        $servingTemp = $drink->temperature_type === TemperatureType::Hot
                            ? 'hot'
                            : (($drink->temperature_type === TemperatureType::Both && $temp <= 22.0) ? 'hot' : 'cold');

                        $item = new OrderItem;
                        $item->forceFill([
                            'order_id' => $order->id,
                            'drink_id' => $drink->id,
                            'quantity' => 1,
                            'sugar_level' => $persona['sugar'],
                            'ice_level' => $servingTemp === 'hot' ? IceLevel::NoIce : $persona['ice'],
                            'serving_temperature' => $servingTemp,
                            'unit_price' => $drink->price,
                            'subtotal' => $drink->price,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ])->save();
                    }
                    $orderTotal++;

                    if ($isDislikedTrial) {
                        $rating = new Rating;
                        $rating->forceFill([
                            'user_id' => $user->id,
                            'drink_id' => $itemsToBuy[0]->id,
                            'order_id' => $order->id,
                            'rating' => ($userIndex % 2 === 0) ? 1 : 2,
                            'comment' => 'Hơi khác gu của mình.',
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ])->save();
                        $ratingTotal++;
                    } elseif ($o < 9) {
                        $rating = new Rating;
                        $rating->forceFill([
                            'user_id' => $user->id,
                            'drink_id' => $itemsToBuy[0]->id,
                            'order_id' => $order->id,
                            'rating' => ($o % 2 === 0) ? 5 : 4,
                            'comment' => 'Rất hợp khẩu vị và thời tiết.',
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ])->save();
                        $ratingTotal++;
                    }
                }

                $userIndex++;
            }
        }

        $this->command?->info(sprintf(
            'EvaluationBenchmarkSeeder completed: %d benchmark users, %d orders, %d ratings.',
            $userIndex - 1,
            $orderTotal,
            $ratingTotal,
        ));
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @return array<string, Collection<int, Drink>>
     */
    private function partitionDrinks(
        Collection $drinks,
        DrinkAllergyFilterService $allergyFilter,
        UserPreference $dairyFreePref,
        UserPreference $caffeineNutFreePref,
    ): array {
        return [
            'coffee' => $drinks->filter(static fn (Drink $d): bool => str_contains(mb_strtolower($d->category), 'cà phê')
                || in_array('coffee', $d->tags ?? [], true))->values(),
            'milk_tea' => $drinks->filter(static fn (Drink $d): bool => str_contains(mb_strtolower($d->category), 'trà sữa')
                || str_contains(mb_strtolower($d->category), 'phô mai')
                || str_contains(mb_strtolower($d->category), 'sữa tươi'))->values(),
            'fruit_juice' => $drinks->filter(static fn (Drink $d): bool => str_contains(mb_strtolower($d->category), 'trà trái cây')
                || str_contains(mb_strtolower($d->category), 'nước ép'))->values(),
            'chocolate_matcha' => $drinks->filter(static fn (Drink $d): bool => str_contains(mb_strtolower($d->category), 'chocolate')
                || str_contains(mb_strtolower($d->category), 'latte')
                || in_array('matcha', $d->tags ?? [], true))->values(),
            'hot_warm' => $drinks->filter(static fn (Drink $d): bool => in_array(
                $d->temperature_type,
                [TemperatureType::Hot, TemperatureType::Both],
                true,
            ) || str_contains(mb_strtolower($d->category), 'latte')
                || str_contains(mb_strtolower($d->category), 'chocolate'))->values(),
            'dairy_free' => $allergyFilter->filter($drinks, $dairyFreePref)['safe'],
            'caffeine_nut_free' => $allergyFilter->filter($drinks, $caffeineNutFreePref)['safe'],
        ];
    }
}
