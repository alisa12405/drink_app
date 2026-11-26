<?php

namespace App\Services\Recommendation;

use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class ContextPopularityService
{
    public const TIME_SLOTS = ['morning', 'noon', 'afternoon', 'evening'];

    public const TEMP_BUCKETS = ['cold', 'mild', 'hot', 'unknown'];

    public function resolveTimeSlot(int $hour): string
    {
        return match (true) {
            $hour >= 5 && $hour <= 10 => 'morning',
            $hour >= 11 && $hour <= 14 => 'noon',
            $hour >= 15 && $hour <= 18 => 'afternoon',
            default => 'evening',
        };
    }

    public function resolveTempBucket(mixed $temperature): string
    {
        if (! is_numeric($temperature)) {
            return 'unknown';
        }

        $temp = (float) $temperature;
        $coldMax = (float) config('recommendation.context_popularity.cold_max_temp', 22.0);
        $hotMin = (float) config('recommendation.context_popularity.hot_min_temp', 28.0);

        return match (true) {
            $temp <= $coldMax => 'cold',
            $temp >= $hotMin => 'hot',
            default => 'mild',
        };
    }

    /**
     * Compute Context-Aware Popularity score S_ctx(d, c) in [0, 1] for each candidate drink.
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $context
     * @return array<int, float>
     */
    public function scoresForContext(Collection $drinks, array $context): array
    {
        if ($drinks->isEmpty()) {
            return [];
        }

        $hour = isset($context['hour']) && is_numeric($context['hour'])
            ? (int) $context['hour']
            : (int) now((string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh'))->format('G');
        $timeSlot = $this->resolveTimeSlot($hour);
        $tempBucket = $this->resolveTempBucket($context['temperature'] ?? null);

        $bucketData = $this->getBucketPopularity($timeSlot, $tempBucket);
        $hasOrderHistory = ($bucketData['order_count'] ?? 0) > 0;
        $popularityMap = $bucketData['scores'] ?? [];

        /** @var array<int, float> $scores */
        $scores = [];
        foreach ($drinks as $drink) {
            $tempMatch = $this->temperatureAlignment($drink, $tempBucket);
            $isBestSeller = in_array('best_seller', $drink->tags ?? [], true);

            if ($hasOrderHistory) {
                $popScore = (float) ($popularityMap[$drink->id] ?? $bucketData['baseline'] ?? 0.0);
                $combined = (0.65 * $popScore) + (0.35 * $tempMatch);
            } else {
                $combined = $tempMatch + ($isBestSeller ? 0.15 : 0.0);
            }

            $scores[$drink->id] = round(max(0.0, min(1.0, $combined)), 4);
        }

        return $scores;
    }

    /**
     * Warm Redis cache for all (time_slot x temp_bucket) combinations.
     *
     * @return array{buckets_warmed: int, total_done_orders: int}
     */
    public function warmCache(): array
    {
        $orders = $this->loadCompletedOrders();
        $ttl = (int) config('recommendation.context_popularity.cache_ttl', 3600);
        $warmed = 0;

        foreach (self::TIME_SLOTS as $timeSlot) {
            foreach (self::TEMP_BUCKETS as $tempBucket) {
                $data = $this->computeBucketFromOrders($orders, $timeSlot, $tempBucket);
                Cache::put($this->cacheKey($timeSlot, $tempBucket), $data, $ttl);
                $warmed++;
            }
        }

        return [
            'buckets_warmed' => $warmed,
            'total_done_orders' => $orders->count(),
        ];
    }

    /**
     * @return array{order_count: int, baseline: float, scores: array<int, float>}
     */
    private function getBucketPopularity(string $timeSlot, string $tempBucket): array
    {
        $key = $this->cacheKey($timeSlot, $tempBucket);
        $cached = Cache::get($key);

        if (is_array($cached) && isset($cached['scores']) && is_array($cached['scores'])) {
            return $cached;
        }

        $orders = $this->loadCompletedOrders();
        $data = $this->computeBucketFromOrders($orders, $timeSlot, $tempBucket);
        $ttl = (int) config('recommendation.context_popularity.cache_ttl', 3600);
        Cache::put($key, $data, $ttl);

        return $data;
    }

    /**
     * @return Collection<int, Order>
     */
    private function loadCompletedOrders(): Collection
    {
        return Order::query()
            ->where('status', OrderStatus::Done->value)
            ->with('items:id,order_id,drink_id,quantity')
            ->get(['id', 'context_snapshot', 'created_at']);
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{order_count: int, baseline: float, scores: array<int, float>}
     */
    private function computeBucketFromOrders(Collection $orders, string $timeSlot, string $tempBucket): array
    {
        $minBucketOrders = (int) config('recommendation.context_popularity.min_bucket_orders', 10);
        $alpha = (float) config('recommendation.context_popularity.laplace_alpha', 1.0);
        $timezone = (string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh');

        $bucketOrders = $orders->filter(function (Order $order) use ($timeSlot, $tempBucket, $timezone): bool {
            $snapshot = is_array($order->context_snapshot) ? $order->context_snapshot : [];
            $orderHour = isset($snapshot['hour']) && is_numeric($snapshot['hour'])
                ? (int) $snapshot['hour']
                : (int) $order->created_at?->copy()->timezone($timezone)->format('G');
            $orderSlot = $this->resolveTimeSlot($orderHour);
            $orderTempBucket = $this->resolveTempBucket($snapshot['temperature'] ?? null);

            return $orderSlot === $timeSlot && $orderTempBucket === $tempBucket;
        });

        $sourceOrders = $bucketOrders->count() >= $minBucketOrders ? $bucketOrders : $orders;
        if ($sourceOrders->isEmpty()) {
            return [
                'order_count' => 0,
                'baseline' => 0.0,
                'scores' => [],
            ];
        }

        /** @var array<int, int> $quantities */
        $quantities = [];
        $totalQty = 0;
        foreach ($sourceOrders as $order) {
            foreach ($order->items as $item) {
                $qty = max(1, (int) $item->quantity);
                $quantities[(int) $item->drink_id] = ($quantities[(int) $item->drink_id] ?? 0) + $qty;
                $totalQty += $qty;
            }
        }

        if ($totalQty === 0) {
            return [
                'order_count' => 0,
                'baseline' => 0.0,
                'scores' => [],
            ];
        }

        $catalogSize = max(count($quantities), Drink::query()->available()->count(), 1);
        $denom = $totalQty + ($alpha * $catalogSize);
        $maxSmoothed = (max($quantities) + $alpha) / $denom;
        $baseline = $maxSmoothed > 0.0 ? round(($alpha / $denom) / $maxSmoothed, 4) : 0.0;

        /** @var array<int, float> $scores */
        $scores = [];
        foreach ($quantities as $drinkId => $qty) {
            $smoothed = ($qty + $alpha) / $denom;
            $scores[$drinkId] = $maxSmoothed > 0.0 ? round($smoothed / $maxSmoothed, 4) : 0.0;
        }

        return [
            'order_count' => $sourceOrders->count(),
            'baseline' => $baseline,
            'scores' => $scores,
        ];
    }

    private function temperatureAlignment(Drink $drink, string $tempBucket): float
    {
        return match ($tempBucket) {
            'cold' => match ($drink->temperature_type) {
                TemperatureType::Hot => 1.00,
                TemperatureType::Both => 0.85,
                TemperatureType::Cold => 0.25,
            },
            'hot' => match ($drink->temperature_type) {
                TemperatureType::Cold => 1.00,
                TemperatureType::Both => 0.85,
                TemperatureType::Hot => 0.15,
            },
            default => 0.60,
        };
    }

    private function cacheKey(string $timeSlot, string $tempBucket): string
    {
        return "rec:context_popularity:{$timeSlot}:{$tempBucket}";
    }
}
