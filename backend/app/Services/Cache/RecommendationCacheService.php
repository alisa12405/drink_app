<?php

namespace App\Services\Cache;

use App\Models\Drink;
use App\Models\Order;
use App\Models\Rating;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Recommendation\ContextPopularityService;
use Illuminate\Support\Facades\Cache;

class RecommendationCacheService
{
    public function __construct(
        private readonly ContextPopularityService $contextPopularityService,
        private readonly DrinkCatalogCacheService $catalogCache,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('recommendation.cache.enabled', true);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function buildKey(
        User $user,
        ?UserPreference $preference,
        array $context,
        ?string $occasion,
        ?string $strategyOverride,
    ): string {
        $menuVersion = $this->catalogCache->menuVersion();
        $profileHash = $this->profileHash($user, $preference);
        $hour = isset($context['hour']) && is_numeric($context['hour']) ? (int) $context['hour'] : 12;
        $timeSlot = $this->contextPopularityService->resolveTimeSlot($hour);
        $tempBucket = $this->contextPopularityService->resolveTempBucket($context['temperature'] ?? null);
        $occasionHash = md5(mb_strtolower(trim((string) ($occasion ?? '')), 'UTF-8'));
        $strategyKey = ($strategyOverride !== null && $strategyOverride !== '') ? $strategyOverride : 'auto';

        return "rec:result:u{$user->id}:m{$menuVersion}:{$profileHash}:{$timeSlot}:{$tempBucket}:{$occasionHash}:{$strategyKey}";
    }

    /**
     * @param  array<string, mixed>  $liveContext
     * @return array{recommendations: array<int, array<string, mixed>>, meta: array<string, mixed>}|null
     */
    public function get(string $key, array $liveContext, int $latencyMs): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $cached = Cache::get($key);
        if (! is_array($cached) || ! is_array($cached['items'] ?? null) || ! is_array($cached['meta'] ?? null)) {
            return null;
        }

        $drinksById = $this->catalogCache->getAvailableDrinks()->keyBy('id');
        $recommendations = [];

        foreach ($cached['items'] as $entry) {
            if (! is_array($entry) || ! isset($entry['drink_id'])) {
                return null;
            }

            /** @var Drink|null $drink */
            $drink = $drinksById->get((int) $entry['drink_id']);
            if ($drink === null) {
                return null;
            }

            $recommendations[] = [
                'rank' => (int) ($entry['rank'] ?? count($recommendations) + 1),
                'drink' => $drink,
                'score' => (float) ($entry['score'] ?? 0.0),
                'score_breakdown' => $entry['score_breakdown'] ?? null,
                'explanation' => (string) ($entry['explanation'] ?? ''),
            ];
        }

        if ($recommendations === []) {
            return null;
        }

        $meta = $cached['meta'];
        $meta['cache_hit'] = true;
        $meta['latency_ms'] = max(0, $latencyMs);
        $meta['context'] = $liveContext;

        return [
            'recommendations' => $recommendations,
            'meta' => $meta,
        ];
    }

    /**
     * @param  array{recommendations: array<int, array<string, mixed>>, meta: array<string, mixed>}  $result
     */
    public function put(string $key, array $result): void
    {
        if (! $this->isEnabled() || empty($result['recommendations'])) {
            return;
        }

        $items = [];
        foreach ($result['recommendations'] as $row) {
            $drink = $row['drink'] ?? null;
            if (! $drink instanceof Drink) {
                continue;
            }

            $items[] = [
                'rank' => (int) ($row['rank'] ?? count($items) + 1),
                'drink_id' => (int) $drink->id,
                'score' => (float) ($row['score'] ?? 0.0),
                'score_breakdown' => $row['score_breakdown'] ?? null,
                'explanation' => (string) ($row['explanation'] ?? ''),
            ];
        }

        if ($items === []) {
            return;
        }

        $ttl = max(30, (int) config('recommendation.cache.response_ttl', 900));
        Cache::put($key, [
            'items' => $items,
            'meta' => $result['meta'] ?? [],
        ], $ttl);
    }

    private function profileHash(User $user, ?UserPreference $preference): string
    {
        $lastOrder = Order::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->first(['id', 'status']);

        $lastRating = Rating::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->first(['id', 'rating']);

        $signature = [
            'pref_ts' => $preference?->updated_at?->getTimestamp(),
            'taste' => $preference?->taste_tags ?? [],
            'avoid' => $preference?->avoid_allergens ?? [],
            'notes' => $preference?->allergy_notes,
            'sugar' => $preference?->sugar_level_default?->value,
            'ice' => $preference?->ice_level_default?->value,
            'order_id' => $lastOrder?->id,
            'order_status' => $lastOrder?->status?->value,
            'rating_id' => $lastRating?->id,
            'rating_val' => $lastRating?->rating,
        ];

        return md5((string) json_encode($signature, JSON_UNESCAPED_UNICODE));
    }
}
