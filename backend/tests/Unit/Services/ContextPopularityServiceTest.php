<?php

namespace Tests\Unit\Services;

use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Recommendation\ContextPopularityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ContextPopularityServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolves_time_slots_temperature_buckets_and_context_popularity(): void
    {
        Cache::flush();
        $service = app(ContextPopularityService::class);

        $this->assertSame('morning', $service->resolveTimeSlot(8));
        $this->assertSame('noon', $service->resolveTimeSlot(12));
        $this->assertSame('afternoon', $service->resolveTimeSlot(16));
        $this->assertSame('evening', $service->resolveTimeSlot(21));

        $this->assertSame('cold', $service->resolveTempBucket(20.0));
        $this->assertSame('cold', $service->resolveTempBucket(22.0));
        $this->assertSame('mild', $service->resolveTempBucket(25.0));
        $this->assertSame('hot', $service->resolveTempBucket(30.0));
        $this->assertSame('unknown', $service->resolveTempBucket(null));

        $popularMorning = Drink::factory()->create([
            'name' => 'Cà phê nóng',
            'temperature_type' => TemperatureType::Hot,
        ]);
        $unpopular = Drink::factory()->create([
            'name' => 'Trà đá ít người mua',
            'temperature_type' => TemperatureType::Cold,
        ]);

        // Create 12 completed morning-cold orders for $popularMorning (>= min_bucket_orders = 10).
        for ($i = 0; $i < 12; $i++) {
            $order = Order::query()->create([
                'status' => OrderStatus::Done,
                'customer_name' => "Khách {$i}",
                'total_price' => 45000,
                'context_snapshot' => [
                    'hour' => 8,
                    'temperature' => 19.5,
                    'weather' => 'cloudy',
                ],
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'drink_id' => $popularMorning->id,
                'quantity' => 2,
                'unit_price' => 45000,
                'subtotal' => 90000,
            ]);
        }

        $warmStats = $service->warmCache();
        $this->assertSame(16, $warmStats['buckets_warmed']);
        $this->assertSame(12, $warmStats['total_done_orders']);
        $this->assertTrue(Cache::has('rec:context_popularity:morning:cold'));

        $scores = $service->scoresForContext(
            collect([$popularMorning, $unpopular]),
            ['hour' => 9, 'temperature' => 20.0],
        );

        $this->assertGreaterThan($scores[$unpopular->id], $scores[$popularMorning->id]);
    }
}
