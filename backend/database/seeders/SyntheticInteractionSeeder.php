<?php

namespace Database\Seeders;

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
use App\Services\Recommendation\CollaborativeSignalService;
use App\Services\Recommendation\ContextPopularityService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * Opt-in seeder creating ~360 synthetic completed orders and ~240 ratings across
 * 4 behavioral personas (with clear time-of-day, weather, and co-purchase patterns)
 * for demonstrating Collaborative Filtering, Context Popularity, and SPEC-03 offline evaluation.
 *
 * Run explicitly: php artisan db:seed --class=SyntheticInteractionSeeder
 */
class SyntheticInteractionSeeder extends Seeder
{
    public function run(): void
    {
        if (User::query()->where('email', 'synthetic_01@demo.smartdrink.local')->exists()) {
            $this->command?->info('SyntheticInteractionSeeder already seeded; skipping duplicate data.');

            return;
        }

        $drinks = Drink::query()->available()->orderBy('id')->get();
        if ($drinks->count() < 6) {
            $this->command?->warn('Not enough available drinks to seed synthetic interactions.');

            return;
        }

        $buckets = $this->partitionDrinks($drinks);

        $personas = [
            [
                'key' => 'coffee_morning',
                'count' => 6,
                'taste_tags' => ['coffee', 'less_sweet'],
                'sugar' => SugarLevel::Thirty,
                'ice' => IceLevel::LessIce,
                'hours' => [7, 8, 9, 10],
                'temps' => [18.5, 20.0, 23.0, 26.5],
                'weather' => ['cloudy', 'clear'],
                'primary' => $buckets['coffee'],
                'secondary' => $buckets['hot_warm'],
                'disliked' => $buckets['milk_tea'],
            ],
            [
                'key' => 'milk_tea_afternoon',
                'count' => 6,
                'taste_tags' => ['sweet', 'milky'],
                'sugar' => SugarLevel::Seventy,
                'ice' => IceLevel::NormalIce,
                'hours' => [14, 15, 16, 17],
                'temps' => [24.0, 26.0, 29.0, 31.0],
                'weather' => ['clear', 'cloudy'],
                'primary' => $buckets['milk_tea'],
                'secondary' => $buckets['chocolate_matcha'],
                'disliked' => $buckets['coffee'],
            ],
            [
                'key' => 'fruit_hot_weather',
                'count' => 6,
                'taste_tags' => ['fruit_tea', 'refreshing', 'fresh', 'less_sweet'],
                'sugar' => SugarLevel::Thirty,
                'ice' => IceLevel::NormalIce,
                'hours' => [11, 12, 13, 15, 16],
                'temps' => [29.5, 31.0, 33.5, 35.0],
                'weather' => ['clear', 'cloudy'],
                'primary' => $buckets['fruit_juice'],
                'secondary' => $buckets['coffee'],
                'disliked' => $buckets['chocolate_matcha'],
            ],
            [
                'key' => 'warm_evening_cold',
                'count' => 6,
                'taste_tags' => ['matcha', 'chocolate', 'less_sweet'],
                'sugar' => SugarLevel::Fifty,
                'ice' => IceLevel::LessIce,
                'hours' => [19, 20, 21, 8, 9],
                'temps' => [16.5, 18.0, 19.5, 21.0],
                'weather' => ['cloudy', 'rain'],
                'primary' => $buckets['hot_warm'],
                'secondary' => $buckets['chocolate_matcha'],
                'disliked' => $buckets['fruit_juice'],
            ],
        ];

        $userIndex = 1;
        $orderTotal = 0;
        $ratingTotal = 0;

        foreach ($personas as $persona) {
            /** @var Collection<int, Drink> $primaryPool */
            $primaryPool = $persona['primary']->isNotEmpty() ? $persona['primary'] : $drinks->take(8);
            /** @var Collection<int, Drink> $secondaryPool */
            $secondaryPool = $persona['secondary']->isNotEmpty() ? $persona['secondary'] : $drinks->slice(8, 8);
            /** @var Collection<int, Drink> $dislikedPool */
            $dislikedPool = $persona['disliked']->isNotEmpty() ? $persona['disliked'] : $drinks->take(-4);

            for ($u = 0; $u < $persona['count']; $u++) {
                $email = sprintf('synthetic_%02d@demo.smartdrink.local', $userIndex);
                $user = User::query()->create([
                    'name' => sprintf('Demo User %02d (%s)', $userIndex, $persona['key']),
                    'email' => $email,
                    'password' => 'Demo@3618',
                    'role' => UserRole::Customer,
                    'is_active' => true,
                ]);

                UserPreference::query()->create([
                    'user_id' => $user->id,
                    'taste_tags' => $persona['taste_tags'],
                    'avoid_allergens' => [],
                    'sugar_level_default' => $persona['sugar'],
                    'ice_level_default' => $persona['ice'],
                    'allergy_notes' => null,
                    'profile_text' => 'Sở thích: '.implode(', ', $persona['taste_tags']),
                ]);

                // 15 completed orders per synthetic customer across the past 45 days (24 * 15 = 360 orders).
                for ($o = 0; $o < 15; $o++) {
                    $daysAgo = 45 - ($o * 3);
                    $hour = $persona['hours'][($userIndex + $o) % count($persona['hours'])];
                    $temp = $persona['temps'][($userIndex + $o) % count($persona['temps'])];
                    $weather = $persona['weather'][($userIndex + $o) % count($persona['weather'])];
                    $timestamp = now()->subDays(max(2, $daysAgo))->setTime($hour, 15);

                    $firstDrink = $primaryPool->values()->get(($userIndex + $o) % $primaryPool->count());
                    $itemsToBuy = [$firstDrink];

                    // Co-purchase pattern: 75% of orders pair two related drinks from primary/secondary pools.
                    if (($o % 4) !== 3) {
                        $partnerPool = ($o % 2 === 0 && $primaryPool->count() > 1) ? $primaryPool : $secondaryPool;
                        $partner = $partnerPool->values()->get(($userIndex + $o + 1) % $partnerPool->count());
                        if ($partner && $partner->id !== $firstDrink->id) {
                            $itemsToBuy[] = $partner;
                        }
                    }

                    // Occasional cross-taste trial (1 in 15 orders) that receives a low 1-2 star rating.
                    $isDislikedTrial = $o === 10 && $dislikedPool->isNotEmpty();
                    if ($isDislikedTrial) {
                        $trialDrink = $dislikedPool->values()->get($userIndex % $dislikedPool->count());
                        if ($trialDrink && ! collect($itemsToBuy)->contains('id', $trialDrink->id)) {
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
                            'synthetic' => true,
                        ],
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ])->save();

                    foreach ($itemsToBuy as $drink) {
                        $item = new OrderItem;
                        $item->forceFill([
                            'order_id' => $order->id,
                            'drink_id' => $drink->id,
                            'quantity' => 1,
                            'sugar_level' => $persona['sugar'],
                            'ice_level' => $persona['ice'],
                            'unit_price' => $drink->price,
                            'subtotal' => $drink->price,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ])->save();
                    }
                    $orderTotal++;

                    // Create realistic ratings (~10 ratings per user -> ~240 ratings total).
                    if ($isDislikedTrial) {
                        $rating = new Rating;
                        $rating->forceFill([
                            'user_id' => $user->id,
                            'drink_id' => $itemsToBuy[0]->id,
                            'order_id' => $order->id,
                            'rating' => ($userIndex % 2 === 0) ? 1 : 2,
                            'comment' => 'Chưa hợp khẩu vị lắm.',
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
                            'rating' => ($o % 3 === 0) ? 5 : 4,
                            'comment' => 'Rất hợp gu và đúng thời tiết.',
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ])->save();
                        $ratingTotal++;
                    }
                }

                $userIndex++;
            }
        }

        $cfStats = app(CollaborativeSignalService::class)->recomputeSimilarities();
        $ctxStats = app(ContextPopularityService::class)->warmCache();

        $this->command?->info(sprintf(
            'SyntheticInteractionSeeder completed: %d users, %d orders, %d ratings, %d similarity pairs, %d context buckets warmed.',
            $userIndex - 1,
            $orderTotal,
            $ratingTotal,
            $cfStats['pairs_stored'],
            $ctxStats['buckets_warmed'],
        ));
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @return array<string, Collection<int, Drink>>
     */
    private function partitionDrinks(Collection $drinks): array
    {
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
        ];
    }
}
