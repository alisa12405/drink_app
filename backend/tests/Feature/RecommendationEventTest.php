<?php

namespace Tests\Feature;

use App\Enums\IceLevel;
use App\Enums\OrderStatus;
use App\Enums\SugarLevel;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Services\Recommendation\ExperimentBucketer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecommendationEventTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openai.key' => null,
            'services.weather.key' => null,
            'services.geocoding.enabled' => false,
            'recommendation.ab_testing.enabled' => false,
        ]);
        Http::preventStrayRequests();
    }

    public function test_customer_can_track_click_and_add_to_cart_events_idempotently(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $drinks = Drink::factory()->count(5)->create(['temperature_type' => TemperatureType::Cold]);

        $log = RecommendationLog::query()->create([
            'user_id' => $owner->id,
            'strategy' => 'hybrid',
            'experiment_variant' => 'treatment_hybrid',
            'candidate_drink_ids' => $drinks->pluck('id')->all(),
            'final_ranked_ids' => $drinks->pluck('id')->all(),
            'latency_ms' => 18,
        ]);
        $targetDrink = $drinks->first();
        $outsiderDrink = Drink::factory()->create();

        // Another user cannot write events onto owner's log.
        Sanctum::actingAs($otherUser);
        $this->postJson("/api/recommendations/{$log->id}/events", [
            'drink_id' => $targetDrink->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ])->assertForbidden();

        // Owner tracking invalid drink outside final_ranked_ids gets 422.
        Sanctum::actingAs($owner);
        $this->postJson("/api/recommendations/{$log->id}/events", [
            'drink_id' => $outsiderDrink->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ])->assertUnprocessable();

        // Invalid event_type gets 422.
        $this->postJson("/api/recommendations/{$log->id}/events", [
            'drink_id' => $targetDrink->id,
            'event_type' => 'impression',
            'rank_position' => 1,
        ])->assertUnprocessable();

        // Valid click returns 201 first time, 200 idempotent second time.
        $this->postJson("/api/recommendations/{$log->id}/events", [
            'drink_id' => $targetDrink->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ])
            ->assertCreated()
            ->assertJsonPath('data.event_type', 'click')
            ->assertJsonPath('data.rank_position', 1);

        $this->postJson("/api/recommendations/{$log->id}/events", [
            'drink_id' => $targetDrink->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ])->assertOk();

        // add_to_cart event also recorded cleanly.
        $this->postJson("/api/recommendations/{$log->id}/events", [
            'drink_id' => $targetDrink->id,
            'event_type' => 'add_to_cart',
            'rank_position' => 1,
        ])->assertCreated();

        $this->assertDatabaseCount('recommendation_events', 2);
    }

    public function test_admin_can_override_recommendation_strategy_while_customer_is_forbidden(): void
    {
        Drink::factory()->count(6)->create(['temperature_type' => TemperatureType::Cold]);

        $customer = User::factory()->create();
        Sanctum::actingAs($customer);
        $this->getJson('/api/recommendations?strategy_override=rule')->assertForbidden();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->getJson('/api/recommendations?strategy_override=rule')
            ->assertOk()
            ->assertJsonPath('meta.strategy', 'rule_based')
            ->assertJsonPath('meta.experiment_variant', 'admin_override')
            ->assertJsonPath('meta.fallback', false);

        $this->getJson('/api/recommendations?strategy_override=popular')
            ->assertOk()
            ->assertJsonPath('meta.strategy', 'popular')
            ->assertJsonPath('meta.experiment_variant', 'admin_override');

        $this->assertDatabaseHas('recommendation_logs', [
            'user_id' => $admin->id,
            'strategy' => 'rule_based',
            'experiment_variant' => 'admin_override',
        ]);
    }

    public function test_online_ab_testing_assigns_deterministic_variant_and_logs_telemetry(): void
    {
        config([
            'recommendation.ab_testing.enabled' => true,
            'recommendation.ab_testing.experiment_key' => 'exp_v1',
            'recommendation.ab_testing.traffic_split' => [
                'control_rule' => 20,
                'treatment_hybrid' => 30,
                'treatment_hybrid_llm' => 50,
            ],
            'services.openai.key' => 'test-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
        ]);

        $drinks = Drink::factory()->count(6)->create(['temperature_type' => TemperatureType::Cold]);

        // Pick a user guaranteed to land in treatment_hybrid_llm for LLM usage test.
        $bucketer = app(ExperimentBucketer::class);
        $user = null;
        for ($i = 0; $i < 20; $i++) {
            $candidate = User::factory()->create();
            if ($bucketer->resolveVariant($candidate) === 'treatment_hybrid_llm') {
                $user = $candidate;
                break;
            }
        }
        $this->assertNotNull($user);

        Http::fake([
            'api.openai.test/v1/responses' => Http::response([
                'usage' => [
                    'input_tokens' => 450,
                    'output_tokens' => 150,
                ],
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => 'Gợi ý theo nhóm A/B Hybrid + LLM.',
                            'recommendations' => [
                                ['drink_id' => $drinks->first()->id, 'explanation' => 'Lựa chọn hàng đầu cho bạn.'],
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        Sanctum::actingAs($user);
        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonPath('meta.strategy', 'hybrid_llm')
            ->assertJsonPath('meta.experiment_variant', 'treatment_hybrid_llm')
            ->assertJsonPath('meta.prompt_tokens', 450)
            ->assertJsonPath('meta.completion_tokens', 150);

        $log = RecommendationLog::query()->where('user_id', $user->id)->sole();
        $this->assertSame('hybrid_llm', $log->strategy);
        $this->assertSame('treatment_hybrid_llm', $log->experiment_variant);
        $this->assertSame(450, $log->prompt_tokens);
        $this->assertSame(150, $log->completion_tokens);
        $this->assertNotNull($log->latency_ms);
        $this->assertGreaterThan(0.0, (float) $log->estimated_cost_usd);
    }

    public function test_ab_comparison_report_computes_ctr_add_to_cart_both_conversions_latency_and_cost(): void
    {
        $this->getJson('/api/admin/reports/ab-comparison')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/reports/ab-comparison')->assertForbidden();

        Sanctum::actingAs(User::factory()->admin()->create());
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $drink1 = Drink::factory()->create();
        $drink2 = Drink::factory()->create();

        $t0 = now()->subHours(4);

        // 2 impressions for control_rule:
        // - log1: click + add_to_cart + PENDING order for drink1 (counted in order_conversion, NOT completed_conversion)
        // - log2: CANCELLED order for drink1 (not counted in either conversion)
        $log1 = $this->createLog($userA, 'rule_based', 'control_rule', [$drink1->id], 20, null, 0.0, $t0);
        $log2 = $this->createLog($userB, 'rule_based', 'control_rule', [$drink1->id], 30, null, 0.0, $t0);

        // 1 impression for treatment_hybrid_llm: click + DONE order
        $log3 = $this->createLog($userA, 'hybrid_llm', 'treatment_hybrid_llm', [$drink2->id], 420, 380, 0.00025, $t0);

        Sanctum::actingAs($userA);
        $this->postJson("/api/recommendations/{$log1->id}/events", [
            'drink_id' => $drink1->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ])->assertCreated();
        $this->postJson("/api/recommendations/{$log1->id}/events", [
            'drink_id' => $drink1->id,
            'event_type' => 'add_to_cart',
            'rank_position' => 1,
        ])->assertCreated();
        $this->postJson("/api/recommendations/{$log3->id}/events", [
            'drink_id' => $drink2->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ])->assertCreated();

        $this->createOrder($userA, $drink1, OrderStatus::Pending, $t0->copy()->addMinutes(20));
        $this->createOrder($userB, $drink1, OrderStatus::Cancelled, $t0->copy()->addMinutes(20));
        $this->createOrder($userA, $drink2, OrderStatus::Done, $t0->copy()->addMinutes(30));

        Sanctum::actingAs(User::factory()->admin()->create());
        $response = $this->getJson('/api/admin/reports/ab-comparison?window_hours=24')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $rows = collect($response->json('data'))->keyBy('strategy');

        $rule = $rows->get('rule_based');
        $this->assertSame(2, $rule['impressions']);
        $this->assertSame(50.0, (float) $rule['ctr_percent']);
        $this->assertSame(50.0, (float) $rule['add_to_cart_rate']);
        $this->assertSame(50.0, (float) $rule['order_conversion_rate']);
        $this->assertSame(0.0, (float) $rule['completed_conversion_rate']);
        $this->assertEqualsWithDelta(25.0, (float) $rule['avg_latency_ms'], 0.1);

        $llm = $rows->get('hybrid_llm');
        $this->assertSame(1, $llm['impressions']);
        $this->assertSame(100.0, (float) $llm['ctr_percent']);
        $this->assertSame(100.0, (float) $llm['order_conversion_rate']);
        $this->assertSame(100.0, (float) $llm['completed_conversion_rate']);
        $this->assertEqualsWithDelta(0.00025, (float) $llm['total_cost_usd'], 0.00001);
    }

    private function createLog(
        User $user,
        string $strategy,
        string $variant,
        array $rankedIds,
        int $latencyMs,
        ?int $llmLatencyMs,
        float $costUsd,
        \DateTimeInterface $createdAt,
    ): RecommendationLog {
        $log = new RecommendationLog;
        $log->forceFill([
            'user_id' => $user->id,
            'strategy' => $strategy,
            'experiment_variant' => $variant,
            'candidate_drink_ids' => $rankedIds,
            'final_ranked_ids' => $rankedIds,
            'latency_ms' => $latencyMs,
            'llm_latency_ms' => $llmLatencyMs,
            'estimated_cost_usd' => $costUsd,
            'created_at' => $createdAt,
        ])->save();

        return $log;
    }

    private function createOrder(User $user, Drink $drink, OrderStatus $status, \DateTimeInterface $createdAt): void
    {
        $order = new Order;
        $order->forceFill([
            'user_id' => $user->id,
            'customer_name' => $user->name,
            'status' => $status,
            'total_price' => 45000,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        OrderItem::query()->create([
            'order_id' => $order->id,
            'drink_id' => $drink->id,
            'quantity' => 1,
            'sugar_level' => SugarLevel::Hundred,
            'ice_level' => IceLevel::NormalIce,
            'unit_price' => 45000,
            'subtotal' => 45000,
        ]);
    }
}
