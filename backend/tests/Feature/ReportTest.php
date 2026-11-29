<?php

namespace Tests\Feature;

use App\Enums\IceLevel;
use App\Enums\OrderStatus;
use App\Enums\SugarLevel;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rating;
use App\Models\RecommendationEvent;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Models\UserPreference;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private function createOrderWithItem(
        Drink $drink,
        int $quantity,
        float $unitPrice,
        OrderStatus $status,
        ?User $user = null,
        ?\DateTimeInterface $createdAt = null,
        ?array $contextSnapshot = null,
    ): Order {
        $order = Order::query()->create([
            'user_id' => ($user ?? User::factory()->create())->id,
            'status' => $status,
            'total_price' => $unitPrice * $quantity,
            'context_snapshot' => $contextSnapshot,
        ]);

        // created_at không nằm trong $fillable của Order (mass-assignment bị bỏ qua) —
        // set trực tiếp thuộc tính rồi save() để giả lập đơn được tạo ở thời điểm mong muốn.
        if ($createdAt !== null) {
            $order->created_at = $createdAt;
            $order->save();
        }

        OrderItem::query()->create([
            'order_id' => $order->id,
            'drink_id' => $drink->id,
            'quantity' => $quantity,
            'sugar_level' => SugarLevel::Hundred,
            'ice_level' => IceLevel::NormalIce,
            'unit_price' => $unitPrice,
            'subtotal' => $unitPrice * $quantity,
        ]);

        return $order;
    }

    private function setLogCreatedAt(RecommendationLog $log, \DateTimeInterface $createdAt): void
    {
        $log->created_at = $createdAt;
        $log->save();
    }

    public function test_guest_and_customer_cannot_access_reports(): void
    {
        $endpoints = [
            '/api/admin/reports/overview',
            '/api/admin/reports/peak-hours',
            '/api/admin/reports/weather-correlation',
            '/api/admin/reports/best-selling-drinks',
            '/api/admin/reports/recommendation-effectiveness',
            '/api/admin/reports/recommendation-logs',
            '/api/admin/reports/export',
        ];

        foreach ($endpoints as $endpoint) {
            $this->getJson($endpoint)->assertUnauthorized();
        }

        Sanctum::actingAs(User::factory()->create());
        foreach ($endpoints as $endpoint) {
            $this->getJson($endpoint)->assertForbidden();
        }
    }

    public function test_report_endpoints_reject_invalid_filter_parameters_with_422(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/admin/reports/overview?from=2026-11-25&to=2026-11-20')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);

        $this->getJson('/api/admin/reports/overview?from=25-11-2026')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['from']);

        $this->getJson('/api/admin/reports/best-selling-drinks?limit=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['limit']);

        $this->getJson('/api/admin/reports/recommendation-effectiveness?window_hours=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['window_hours']);

        $this->getJson('/api/admin/reports/recommendation-logs?source=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source']);
    }

    public function test_best_selling_drinks_aggregates_only_done_orders(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $tra = Drink::factory()->create(['name' => 'Trà đào']);
        $cafe = Drink::factory()->create(['name' => 'Cà phê sữa']);

        $this->createOrderWithItem($tra, 3, 30000, OrderStatus::Done);
        $this->createOrderWithItem($cafe, 1, 25000, OrderStatus::Done);
        // Đơn huỷ có số lượng lớn hơn nhưng phải bị loại khỏi thống kê.
        $this->createOrderWithItem($tra, 10, 30000, OrderStatus::Cancelled);
        $this->createOrderWithItem($tra, 10, 30000, OrderStatus::Pending);

        $this->getJson('/api/admin/reports/best-selling-drinks')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.drink_id', $tra->id)
            ->assertJsonPath('data.0.total_quantity', 3)
            ->assertJsonPath('data.0.average_rating', null)
            ->assertJsonPath('data.0.total_revenue', 90000)
            ->assertJsonPath('data.1.drink_id', $cafe->id)
            ->assertJsonPath('data.1.total_quantity', 1)
            ->assertJsonPath('meta.total_revenue', 115000);

        $this->getJson('/api/admin/reports/best-selling-drinks?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total_revenue', 115000);
    }

    public function test_best_selling_drinks_respects_date_range_filter(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $drink = Drink::factory()->create();

        $this->createOrderWithItem($drink, 2, 30000, OrderStatus::Done, createdAt: now()->subDays(10));
        $this->createOrderWithItem($drink, 5, 30000, OrderStatus::Done, createdAt: now());

        $this->getJson('/api/admin/reports/best-selling-drinks?from='.now()->subDay()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.0.total_quantity', 5)
            ->assertJsonPath('meta.total_revenue', 150000);
    }

    public function test_best_selling_drinks_returns_average_rating_within_selected_period(): void
    {
        $this->freezeTime(function (): void {
            Sanctum::actingAs(User::factory()->admin()->create());
            $drink = Drink::factory()->create();

            $firstOrder = $this->createOrderWithItem($drink, 1, 30000, OrderStatus::Done);
            $secondOrder = $this->createOrderWithItem($drink, 1, 30000, OrderStatus::Done);
            $outsidePeriodOrder = $this->createOrderWithItem($drink, 1, 30000, OrderStatus::Done);

            Rating::query()->create([
                'user_id' => $firstOrder->user_id,
                'drink_id' => $drink->id,
                'order_id' => $firstOrder->id,
                'rating' => 4,
            ]);
            Rating::query()->create([
                'user_id' => $secondOrder->user_id,
                'drink_id' => $drink->id,
                'order_id' => $secondOrder->id,
                'rating' => 2,
            ]);
            $outsidePeriodRating = Rating::query()->create([
                'user_id' => $outsidePeriodOrder->user_id,
                'drink_id' => $drink->id,
                'order_id' => $outsidePeriodOrder->id,
                'rating' => 5,
            ]);
            $outsidePeriodRating->created_at = now()->subDays(3);
            $outsidePeriodRating->save();

            $this->getJson('/api/admin/reports/best-selling-drinks?from='.now()->subDay()->toDateString())
                ->assertOk()
                ->assertJsonPath('data.0.average_rating', 3);
        });
    }

    public function test_overview_and_peak_hours_calculate_kpis_pop_comparison_and_shifts(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $drink = Drink::factory()->create();

        // Kỳ trước (2026-11-19): 1 đơn done 50.000 đ
        $prevTime = Carbon::create(2026, 11, 19, 9, 30, 0, 'Asia/Ho_Chi_Minh')->utc();
        $this->createOrderWithItem($drink, 1, 50000, OrderStatus::Done, createdAt: $prevTime);

        // Kỳ hiện tại (2026-11-20): 1 đơn done 100.000 đ lúc 14:15 VN + 1 đơn cancelled 80.000 đ + 1 đơn pending
        $curTime = Carbon::create(2026, 11, 20, 14, 15, 0, 'Asia/Ho_Chi_Minh')->utc();
        $this->createOrderWithItem($drink, 2, 50000, OrderStatus::Done, createdAt: $curTime);
        $this->createOrderWithItem($drink, 2, 40000, OrderStatus::Cancelled, createdAt: $curTime);
        $this->createOrderWithItem($drink, 1, 30000, OrderStatus::Pending, createdAt: $curTime);

        $this->getJson('/api/admin/reports/overview?from=2026-11-20&to=2026-11-20')
            ->assertOk()
            ->assertJsonPath('data.kpis.total_revenue', 100000)
            ->assertJsonPath('data.kpis.completed_orders', 1)
            ->assertJsonPath('data.kpis.aov', 100000)
            ->assertJsonPath('data.kpis.total_orders', 3)
            ->assertJsonPath('data.kpis.cancelled_orders', 1)
            ->assertJsonPath('data.kpis.cancellation_rate', 33.33)
            ->assertJsonPath('data.previous_period.kpis.total_revenue', 50000)
            ->assertJsonPath('data.changes.revenue_pct', 100)
            ->assertJsonCount(1, 'data.series')
            ->assertJsonPath('data.series.0.bucket', '2026-11-20')
            ->assertJsonPath('data.series.0.revenue', 100000);

        $this->getJson('/api/admin/reports/peak-hours?from=2026-11-20&to=2026-11-20')
            ->assertOk()
            ->assertJsonPath('data.peak_hour.hour', 14)
            ->assertJsonPath('data.peak_hour.orders_count', 1)
            ->assertJsonPath('data.shifts.2.key', 'afternoon')
            ->assertJsonPath('data.shifts.2.orders_count', 1);
    }

    public function test_weather_correlation_aggregates_temperature_bands_including_soft_deleted_drinks(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $coldTea = Drink::factory()->create([
            'name' => 'Trà đào lạnh cũ',
            'category' => 'Trà trái cây',
            'temperature_type' => TemperatureType::Cold,
        ]);
        $hotCoffee = Drink::factory()->create([
            'name' => 'Cà phê nóng',
            'category' => 'Cà phê',
            'temperature_type' => TemperatureType::Hot,
        ]);

        // Món đã soft-delete vẫn phải xuất hiện trong báo cáo tương quan.
        $coldTea->delete();

        $this->createOrderWithItem($hotCoffee, 2, 30000, OrderStatus::Done, contextSnapshot: ['temperature' => 18]);
        $this->createOrderWithItem($coldTea, 3, 35000, OrderStatus::Done, contextSnapshot: ['temperature' => 33]);
        $this->createOrderWithItem($hotCoffee, 1, 30000, OrderStatus::Done, contextSnapshot: null);
        // Đơn bị hủy không được tính.
        $this->createOrderWithItem($coldTea, 10, 35000, OrderStatus::Cancelled, contextSnapshot: ['temperature' => 33]);

        $response = $this->getJson('/api/admin/reports/weather-correlation')
            ->assertOk()
            ->assertJsonPath('meta.total_orders', 3)
            ->assertJsonPath('meta.total_items', 6);

        $bands = collect($response->json('data.bands'))->keyBy('band');
        $this->assertSame(2, $bands['cool']['items_count']);
        $this->assertSame(100, $bands['cool']['by_temperature_type']['hot']['percent']);
        $this->assertSame(3, $bands['hot']['items_count']);
        $this->assertSame(100, $bands['hot']['by_temperature_type']['cold']['percent']);
        $this->assertSame(1, $bands['unknown']['items_count']);
    }

    public function test_recommendation_effectiveness_returns_zero_when_no_logs_exist(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/admin/reports/recommendation-effectiveness')
            ->assertOk()
            ->assertJsonPath('data.total_recommendations', 0)
            ->assertJsonPath('data.converted_recommendations', 0)
            ->assertJsonPath('data.conversion_rate', 0);
    }

    public function test_recommendation_effectiveness_tracks_conversion_by_position_without_n_plus_one(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $user = User::factory()->create();
        $drinkA = Drink::factory()->create();
        $drinkB = Drink::factory()->create();
        $drinkC = Drink::factory()->create();

        $logTime = now()->subHours(2);
        $log = RecommendationLog::query()->create([
            'user_id' => $user->id,
            'final_ranked_ids' => [$drinkA->id, $drinkB->id, $drinkC->id],
        ]);
        $this->setLogCreatedAt($log, $logTime);

        $this->createOrderWithItem($drinkB, 1, 40000, OrderStatus::Pending, user: $user, createdAt: $logTime->copy()->addHour());

        $secondLog = RecommendationLog::query()->create([
            'user_id' => $user->id,
            'final_ranked_ids' => [$drinkC->id],
        ]);
        $this->setLogCreatedAt($secondLog, now()->subHours(5));

        $doneLog = RecommendationLog::query()->create([
            'user_id' => $user->id,
            'final_ranked_ids' => [$drinkA->id],
        ]);
        $this->setLogCreatedAt($doneLog, now()->subHours(4));
        $this->createOrderWithItem($drinkA, 1, 35000, OrderStatus::Done, user: $user, createdAt: now()->subHours(3));

        $cancelledLog = RecommendationLog::query()->create([
            'user_id' => $user->id,
            'final_ranked_ids' => [$drinkA->id],
        ]);
        $this->setLogCreatedAt($cancelledLog, now()->subDays(2));
        $this->createOrderWithItem($drinkA, 1, 35000, OrderStatus::Cancelled, user: $user, createdAt: now()->subDays(2)->addHour());

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson('/api/admin/reports/recommendation-effectiveness')
            ->assertOk()
            ->assertJsonPath('data.total_recommendations', 4)
            ->assertJsonPath('data.converted_recommendations', 2)
            ->assertJsonPath('data.conversion_rate', 50)
            ->assertJsonPath('data.completed_recommendations', 1)
            ->assertJsonPath('data.completed_conversion_rate', 25)
            ->assertJsonPath('data.conversion_by_position.0', 1)
            ->assertJsonPath('data.conversion_by_position.1', 1);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, $queryCount);
    }

    public function test_recommendation_effectiveness_ignores_purchase_outside_window(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $user = User::factory()->create();
        $drink = Drink::factory()->create();

        $logTime = now()->subDays(3);
        $log = RecommendationLog::query()->create([
            'user_id' => $user->id,
            'final_ranked_ids' => [$drink->id],
        ]);
        $this->setLogCreatedAt($log, $logTime);

        $this->createOrderWithItem($drink, 1, 20000, OrderStatus::Pending, user: $user, createdAt: $logTime->copy()->addDays(2));

        $this->getJson('/api/admin/reports/recommendation-effectiveness')
            ->assertOk()
            ->assertJsonPath('data.converted_recommendations', 0);
    }

    public function test_recommendation_logs_and_inspector_detail_mask_email_and_return_four_pipeline_stages(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $customerLong = User::factory()->create(['email' => 'nguyen.van.a@example.com']);
        $customerShort = User::factory()->create(['email' => 'ab@test.vn']);
        UserPreference::query()->create([
            'user_id' => $customerLong->id,
            'taste_tags' => ['ngọt nhẹ', 'trái cây'],
            'avoid_allergens' => ['dairy'],
        ]);

        $drink1 = Drink::factory()->create(['name' => 'Trà đào cam sả']);
        $drink2 = Drink::factory()->create(['name' => 'Matcha đá xay']);
        $drink3 = Drink::factory()->create(['name' => 'Cold Brew cam']);
        $drink4 = Drink::factory()->create(['name' => 'Trà vải']);
        $drink4->delete();

        $logTime = now()->subHour();
        $inspectedLog = RecommendationLog::query()->create([
            'user_id' => $customerLong->id,
            'strategy' => 'hybrid_llm',
            'experiment_variant' => 'treatment_hybrid_llm',
            'query_text' => 'Tìm món trà mát ít ngọt',
            'extracted_constraints' => ['sweetness_preference' => 'less_sweet'],
            'context_snapshot' => [
                'temperature' => 33,
                'weather' => 'Nắng',
                'current_time' => '14:20',
                'user_tier' => 'active',
                'filter_summary' => [
                    'total_available' => 50,
                    'removed_by_allergy' => 12,
                    'removed_by_price' => 3,
                    'removed_by_temperature' => 5,
                    'remaining_candidates' => 30,
                    'temperature_relaxed' => false,
                ],
            ],
            'candidate_drink_ids' => [$drink1->id, $drink2->id, $drink3->id, $drink4->id],
            'final_ranked_ids' => [$drink4->id, $drink1->id],
            'score_breakdown' => [
                (string) $drink4->id => ['score' => 0.91, 'semantic' => 0.85, 'collaborative' => 0.7, 'context_popularity' => 0.8, 'rating' => 0.9, 'penalty' => 0.0],
                (string) $drink1->id => ['score' => 0.88, 'semantic' => 0.8, 'collaborative' => 0.6, 'context_popularity' => 0.9, 'rating' => 0.85, 'penalty' => 0.0],
            ],
            'llm_explanation' => json_encode([$drink4->id => 'Mát lạnh hợp trời nắng.', $drink1->id => 'Thanh mát dễ uống.'], JSON_UNESCAPED_UNICODE),
            'latency_ms' => 1850,
            'llm_latency_ms' => 1200,
            'prompt_tokens' => 450,
            'completion_tokens' => 120,
            'estimated_cost_usd' => 0.00042,
        ]);
        $this->setLogCreatedAt($inspectedLog, $logTime);

        RecommendationEvent::query()->create([
            'recommendation_log_id' => $inspectedLog->id,
            'user_id' => $customerLong->id,
            'drink_id' => $drink4->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ]);

        $this->createOrderWithItem($drink4, 1, 45000, OrderStatus::Done, user: $customerLong, createdAt: $logTime->copy()->addMinutes(15));

        $otherLog = RecommendationLog::query()->create([
            'user_id' => $customerShort->id,
            'strategy' => 'rule_based',
            'final_ranked_ids' => [$drink2->id],
        ]);
        $this->setLogCreatedAt($otherLog, now()->subMinutes(10));

        $listResponse = $this->getJson('/api/admin/reports/recommendation-logs?source=ai_barista&converted=yes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inspectedLog->id)
            ->assertJsonPath('data.0.user.masked_email', 'ngu***@example.com')
            ->assertJsonPath('data.0.conversion.is_converted', true)
            ->assertJsonPath('data.0.conversion.matched_drink_name', 'Trà vải');

        $this->assertSame('ai_barista', $listResponse->json('data.0.source'));

        $this->getJson("/api/admin/reports/recommendation-logs?user_id={$customerShort->id}")
            ->assertOk()
            ->assertJsonPath('data.0.user.masked_email', 'ab***@test.vn');

        $detail = $this->getJson("/api/admin/reports/recommendation-logs/{$inspectedLog->id}")
            ->assertOk()
            ->assertJsonPath('data.stage_1_input.user.masked_email', 'ngu***@example.com')
            ->assertJsonPath('data.stage_1_input.preference.avoid_allergens.0', 'dairy')
            ->assertJsonPath('data.stage_2_prefilter.available', true)
            ->assertJsonCount(4, 'data.stage_3_candidates')
            ->assertJsonPath('data.stage_4_rerank.items.0.drink.name', 'Trà vải')
            ->assertJsonPath('data.stage_4_rerank.items.0.drink.is_deleted', true)
            ->assertJsonPath('data.stage_4_rerank.items.0.pre_rank', 4)
            ->assertJsonPath('data.stage_4_rerank.items.0.final_rank', 1)
            ->assertJsonPath('data.stage_4_rerank.items.0.rank_delta', 3);

        $this->assertSame(50, $detail->json('data.stage_2_prefilter.funnel_steps.0.count'));
    }

    public function test_export_returns_utf8_bom_csv_stream(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $drink = Drink::factory()->create(['name' => 'Trà sen vàng']);
        $this->createOrderWithItem($drink, 2, 40000, OrderStatus::Done);

        $response = $this->get('/api/admin/reports/export')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Trà sen vàng', $csv);
        $this->assertStringContainsString('80000', $csv);
    }
}
