<?php

namespace Tests\Unit\Services;

use App\Enums\OrderStatus;
use App\Models\Drink;
use App\Models\DrinkSimilarity;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rating;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Recommendation\HybridScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HybridScoringServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolves_cold_warm_and_active_user_tiers_correctly(): void
    {
        $service = app(HybridScoringService::class);

        $noEmbedding = new UserPreference(['profile_embedding' => null]);
        $withEmbedding = new UserPreference(['profile_embedding' => [0.5, 0.5]]);

        $this->assertSame('cold', $service->resolveUserTier(null, 0, 0));
        $this->assertSame('cold', $service->resolveUserTier($noEmbedding, 1, 0));

        $this->assertSame('warm', $service->resolveUserTier($noEmbedding, 2, 0));
        $this->assertSame('warm', $service->resolveUserTier($withEmbedding, 1, 1));
        $this->assertSame('warm', $service->resolveUserTier($withEmbedding, 4, 2));

        $this->assertSame('active', $service->resolveUserTier($withEmbedding, 5, 0));
        $this->assertSame('active', $service->resolveUserTier($withEmbedding, 1, 3));
    }

    public function test_applies_adaptive_weights_rating_penalties_and_novelty_penalty_within_bounds(): void
    {
        Cache::flush();
        $service = app(HybridScoringService::class);

        $user = User::factory()->create();
        $preference = UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['coffee'],
            'profile_embedding' => [1.0, 0.0],
        ]);

        $drinks = Drink::factory()->count(8)->create([
            'tags' => ['coffee'],
            'description_embedding' => [0.8, 0.6],
        ]);

        // Give user 3 ratings to reach 'active' tier: 5-star on drink[0], 1-star on drink[1], 4-star on drink[2].
        $recentOrder = Order::query()->create([
            'user_id' => $user->id,
            'status' => OrderStatus::Done,
            'total_price' => 120000,
            'created_at' => now()->subHours(2),
        ]);
        foreach ([0, 1, 2] as $idx) {
            OrderItem::query()->create([
                'order_id' => $recentOrder->id,
                'drink_id' => $drinks[$idx]->id,
                'quantity' => 1,
                'unit_price' => 40000,
                'subtotal' => 40000,
            ]);
        }

        Rating::query()->create(['user_id' => $user->id, 'drink_id' => $drinks[0]->id, 'order_id' => $recentOrder->id, 'rating' => 5]);
        Rating::query()->create(['user_id' => $user->id, 'drink_id' => $drinks[1]->id, 'order_id' => $recentOrder->id, 'rating' => 1]);
        Rating::query()->create(['user_id' => $user->id, 'drink_id' => $drinks[2]->id, 'order_id' => $recentOrder->id, 'rating' => 4]);

        DrinkSimilarity::query()->create([
            'drink_id' => $drinks[0]->id,
            'similar_drink_id' => $drinks[3]->id,
            'score' => 0.9000,
            'co_order_count' => 8,
            'computed_at' => now(),
        ]);

        $result = $service->scoreCandidates($user, $preference, $drinks, ['hour' => 9, 'temperature' => 25.0], true);

        $this->assertSame('active', $result['user_tier']);
        $this->assertSame(0.45, $result['weights']['semantic']);
        $this->assertSame(0.30, $result['weights']['collaborative']);

        $byId = $result['candidates']->keyBy('drink_id');

        foreach ($result['candidates'] as $candidate) {
            $this->assertGreaterThanOrEqual(0.0, $candidate['score']);
            $this->assertLessThanOrEqual(1.0, $candidate['score']);
            $this->assertArrayHasKey('score_breakdown', $candidate);
        }

        // Drink[3] gets strong collaborative boost + no 24h novelty penalty -> outranks drink[4] (no CF).
        $this->assertGreaterThan($byId[$drinks[4]->id]['score'], $byId[$drinks[3]->id]['score']);
        $this->assertGreaterThan(0.8, $byId[$drinks[3]->id]['score_breakdown']['collaborative']);

        // Drink[1] gets 1-star penalty (0.35) + 24h novelty penalty (0.10) = 0.45 total penalty.
        $this->assertTrue($byId[$drinks[1]->id]['low_rated']);
        $this->assertSame(0.45, $byId[$drinks[1]->id]['score_breakdown']['penalty']);
        $this->assertLessThan($byId[$drinks[0]->id]['score'], $byId[$drinks[1]->id]['score']);
    }
}
