<?php

namespace Tests\Unit\Services;

use App\Enums\OrderStatus;
use App\Models\Drink;
use App\Models\DrinkSimilarity;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Recommendation\CollaborativeSignalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CollaborativeSignalServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_computes_co_occurrence_similarity_matrix_and_applies_time_decay(): void
    {
        $service = app(CollaborativeSignalService::class);

        // Safe on empty DB.
        $emptyStats = $service->recomputeSimilarities();
        $this->assertSame(0, $emptyStats['pairs_stored']);

        $drinkA = Drink::factory()->create(['name' => 'Cà phê đen']);
        $drinkB = Drink::factory()->create(['name' => 'Americano']);
        $drinkC = Drink::factory()->create(['name' => 'Trà sữa']);

        // 3 users bought BOTH A and B (completed orders).
        for ($u = 0; $u < 3; $u++) {
            $customer = User::factory()->create();
            $order = Order::query()->create([
                'user_id' => $customer->id,
                'status' => OrderStatus::Done,
                'total_price' => 80000,
            ]);
            OrderItem::query()->create(['order_id' => $order->id, 'drink_id' => $drinkA->id, 'quantity' => 1, 'unit_price' => 40000, 'subtotal' => 40000]);
            OrderItem::query()->create(['order_id' => $order->id, 'drink_id' => $drinkB->id, 'quantity' => 1, 'unit_price' => 40000, 'subtotal' => 40000]);
        }

        // Cancelled order pairing A and C must NOT count toward similarities.
        $cancelledUser = User::factory()->create();
        $cancelledOrder = Order::query()->create([
            'user_id' => $cancelledUser->id,
            'status' => OrderStatus::Cancelled,
            'total_price' => 80000,
        ]);
        OrderItem::query()->create(['order_id' => $cancelledOrder->id, 'drink_id' => $drinkA->id, 'quantity' => 1, 'unit_price' => 40000, 'subtotal' => 40000]);
        OrderItem::query()->create(['order_id' => $cancelledOrder->id, 'drink_id' => $drinkC->id, 'quantity' => 1, 'unit_price' => 40000, 'subtotal' => 40000]);

        $stats = $service->recomputeSimilarities();
        $this->assertSame(2, $stats['pairs_stored']); // (A->B) and (B->A)

        // Expected formula: 3 / sqrt(3 * 3 + 3) = 3 / sqrt(12) ≈ 0.8660
        $expectedScore = round(3 / sqrt(12), 4);
        $pair = DrinkSimilarity::query()
            ->where('drink_id', $drinkA->id)
            ->where('similar_drink_id', $drinkB->id)
            ->firstOrFail();
        $this->assertSame($expectedScore, $pair->score);
        $this->assertSame(3, $pair->co_order_count);
        $this->assertDatabaseMissing('drink_similarities', [
            'drink_id' => $drinkA->id,
            'similar_drink_id' => $drinkC->id,
        ]);

        // Time-decay verification: recent buyer of A gets higher CF score for B than 30-day-ago buyer of A.
        $recentUser = User::factory()->create();
        $recentOrder = Order::query()->create([
            'user_id' => $recentUser->id,
            'status' => OrderStatus::Done,
            'total_price' => 40000,
        ]);
        $recentOrder->forceFill(['created_at' => now()->subDay()])->save();
        OrderItem::query()->create(['order_id' => $recentOrder->id, 'drink_id' => $drinkA->id, 'quantity' => 1, 'unit_price' => 40000, 'subtotal' => 40000]);

        $oldUser = User::factory()->create();
        $oldOrder = Order::query()->create([
            'user_id' => $oldUser->id,
            'status' => OrderStatus::Done,
            'total_price' => 40000,
        ]);
        $oldOrder->forceFill(['created_at' => now()->subDays(30)])->save();
        OrderItem::query()->create(['order_id' => $oldOrder->id, 'drink_id' => $drinkA->id, 'quantity' => 1, 'unit_price' => 40000, 'subtotal' => 40000]);

        $recentScores = $service->scoresForUser($recentUser, collect([$drinkB]));
        $oldScores = $service->scoresForUser($oldUser, collect([$drinkB]));

        $this->assertGreaterThan($oldScores[$drinkB->id], $recentScores[$drinkB->id]);
    }
}
