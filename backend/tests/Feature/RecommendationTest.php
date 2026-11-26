<?php

namespace Tests\Feature;

use App\Enums\AllergenTag;
use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rating;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecommendationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openai.key' => null,
            'services.weather.key' => null,
            'services.geocoding.enabled' => false,
        ]);
        Http::preventStrayRequests();
    }

    public function test_guest_cannot_request_recommendations(): void
    {
        $this->getJson('/api/recommendations')->assertUnauthorized();
        $this->get('/api/recommendations')->assertUnauthorized();
    }

    public function test_guest_can_view_basic_time_and_weather_context(): void
    {
        Cache::flush();
        config([
            'services.weather.provider' => 'openweather',
            'services.weather.key' => 'weather-test-key',
        ]);
        Http::fake([
            'api.openweathermap.org/*' => Http::response([
                'weather' => [['main' => 'Clouds']],
                'main' => ['temp' => 29.4],
            ]),
        ]);

        $this->getJson('/api/recommendation-context?lat=10.77&lon=106.70')
            ->assertOk()
            ->assertJsonPath('data.weather', 'cloudy')
            ->assertJsonPath('data.temperature', 29.4)
            ->assertJsonPath('data.location_used', true)
            ->assertJsonStructure(['data' => [
                'current_time',
                'current_date',
                'hour',
                'weather',
                'temperature',
                'location_used',
                'suggestion',
            ]]);
    }

    public function test_query_coordinates_and_occasion_are_validated(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/recommendations?lat=10.7')->assertUnprocessable();
        $this->getJson('/api/recommendations?lat=91&lon=181')->assertUnprocessable();
        $this->getJson('/api/recommendations?occasion='.str_repeat('a', 101))->assertUnprocessable();
    }

    public function test_rule_fallback_returns_available_drinks_with_stable_schema_and_log(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['coffee'],
        ]);
        Sanctum::actingAs($user);

        Drink::factory()->count(6)->create([
            'tags' => ['coffee'],
            'temperature_type' => TemperatureType::Cold,
        ]);
        $unavailable = Drink::factory()->unavailable()->create(['tags' => ['coffee']]);

        $response = $this->getJson('/api/recommendations?occasion='.urlencode('học bài'))
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.strategy', 'profile_rule_fallback')
            ->assertJsonPath('meta.fallback', true)
            ->assertJsonPath('meta.context.occasion', 'học bài')
            ->assertJsonStructure([
                'data' => [[
                    'rank',
                    'score',
                    'explanation',
                    'drink' => ['id', 'name', 'category', 'price', 'temperature_type', 'tags'],
                ]],
                'meta' => ['strategy', 'fallback', 'context', 'recommendation_log_id', 'reason_summary'],
            ]);

        $responseIds = collect($response->json('data'))->pluck('drink.id')->all();
        $this->assertNotContains($unavailable->id, $responseIds);
        $this->assertNotSame($response->json('meta.context.suggestion'), $response->json('meta.reason_summary'));
        $log = RecommendationLog::query()->sole();
        $this->assertCount(5, $log->final_ranked_ids);
        $this->assertNotContains($unavailable->id, $log->candidate_drink_ids);
    }

    public function test_empty_menu_returns_empty_fallback_without_log(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.strategy', 'empty_menu')
            ->assertJsonPath('meta.recommendation_log_id', null);

        $this->assertDatabaseCount('recommendation_logs', 0);
    }

    public function test_recommendations_are_rate_limited_per_user(): void
    {
        config(['services.recommendation.rate_limit_per_minute' => 2]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/recommendations')->assertOk();
        $this->getJson('/api/recommendations')->assertOk();
        $this->getJson('/api/recommendations')
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'Bạn đã yêu cầu gợi ý quá nhanh. Vui lòng chờ một phút rồi thử lại.');
    }

    public function test_semantic_candidates_are_limited_before_structured_llm_rerank(): void
    {
        config([
            'services.openai.key' => 'test-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
        ]);

        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['coffee'],
            'profile_embedding' => [1, 0, 0],
        ]);
        Sanctum::actingAs($user);

        $drinks = Drink::factory()->count(12)->create([
            'description_embedding' => [1, 0, 0],
        ]);
        $preferredId = $drinks->get(4)->id;

        Http::fake([
            'api.openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => 'Bạn thích cà phê, nên những món này được chọn theo khẩu vị của bạn.',
                            'recommendations' => [[
                                'drink_id' => $preferredId,
                                'explanation' => 'Phù hợp nhất với hồ sơ vị giác.',
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonPath('meta.strategy', 'hybrid_llm')
            ->assertJsonPath('meta.reason_summary', 'Bạn thích cà phê, nên những món này được chọn theo khẩu vị của bạn.')
            ->assertJsonPath('data.0.drink.id', $preferredId)
            ->assertJsonCount(5, 'data');

        Http::assertSent(function ($request): bool {
            $input = json_decode($request['input'], true, flags: JSON_THROW_ON_ERROR);

            return count($input['candidates']) === 10
                && $input['taste_tags'] === ['coffee']
                && $request['store'] === false
                && $request['text']['format']['type'] === 'json_schema'
                && in_array('summary', $request['text']['format']['schema']['required'], true);
        });
    }

    public function test_allergy_hard_filter_excludes_conflicting_drinks_and_reports_summary(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['sweet'],
            'avoid_allergens' => [AllergenTag::Dairy->value],
            'allergy_notes' => 'dị ứng hạnh nhân',
        ]);
        Sanctum::actingAs($user);

        $dairyDrink = Drink::factory()->create([
            'name' => 'Trà sữa trân châu',
            'tags' => ['sweet', 'best_seller'],
            'allergens' => [AllergenTag::Dairy->value, AllergenTag::Caffeine->value],
        ]);
        $nutDrink = Drink::factory()->create([
            'name' => 'Latte hạnh nhân yến mạch',
            'ingredients' => 'Espresso, sữa yến mạch, syrup hạnh nhân',
            'tags' => ['sweet'],
            'allergens' => [AllergenTag::Caffeine->value, AllergenTag::Nuts->value, AllergenTag::Gluten->value],
        ]);
        $safeDrinks = Drink::factory()->count(3)->create([
            'name' => fn () => 'Nước ép cam '.fake()->unique()->numberBetween(1, 999),
            'ingredients' => 'Cam tươi, đường',
            'tags' => ['sweet'],
            'allergens' => [],
        ]);

        $response = $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.filter_summary.total_available', 5)
            ->assertJsonPath('meta.filter_summary.removed_by_allergy', 2)
            ->assertJsonPath('meta.filter_summary.remaining_candidates', 3);

        $returnedIds = collect($response->json('data'))->pluck('drink.id')->all();
        $this->assertNotContains($dairyDrink->id, $returnedIds);
        $this->assertNotContains($nutDrink->id, $returnedIds);
        $this->assertEqualsCanonicalizing($safeDrinks->pluck('id')->all(), $returnedIds);
    }

    public function test_allergy_filter_returns_empty_result_without_relaxing_when_all_drinks_conflict(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'avoid_allergens' => [AllergenTag::Dairy->value],
        ]);
        Sanctum::actingAs($user);

        Drink::factory()->count(3)->create([
            'allergens' => [AllergenTag::Dairy->value],
        ]);

        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.strategy', 'allergy_filtered_empty')
            ->assertJsonPath('meta.filter_summary.removed_by_allergy', 3)
            ->assertJsonPath('meta.filter_summary.remaining_candidates', 0)
            ->assertJsonPath('meta.recommendation_log_id', null);

        $this->assertDatabaseCount('recommendation_logs', 0);
    }

    public function test_negative_ratings_penalize_candidate_scores(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['coffee'],
            'profile_embedding' => [1.0, 0.0],
        ]);
        Sanctum::actingAs($user);

        $disliked = Drink::factory()->create([
            'name' => 'Americano bị chê',
            'tags' => ['coffee'],
            'allergens' => [],
            'description_embedding' => [1.0, 0.0],
        ]);
        $neutral = Drink::factory()->create([
            'name' => 'Cold brew chuẩn gu',
            'tags' => ['coffee'],
            'allergens' => [],
            'description_embedding' => [1.0, 0.0],
        ]);

        $order = Order::query()->create([
            'user_id' => $user->id,
            'status' => OrderStatus::Done,
            'total_price' => 35000,
        ]);
        Rating::query()->create([
            'user_id' => $user->id,
            'drink_id' => $disliked->id,
            'order_id' => $order->id,
            'rating' => 1,
        ]);

        $response = $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonPath('data.0.drink.id', $neutral->id)
            ->assertJsonPath('data.1.drink.id', $disliked->id);

        $this->assertGreaterThan($response->json('data.1.score'), $response->json('data.0.score'));
    }

    public function test_cold_weather_20c_prioritizes_hot_drinks_and_sends_barista_cold_weather_guidance(): void
    {
        Cache::flush();
        config([
            'services.weather.provider' => 'openweather',
            'services.weather.key' => 'weather-test-key',
            'services.openai.key' => 'test-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
        ]);

        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['less_sweet', 'refreshing'],
            'profile_embedding' => [1.0, 0.0],
        ]);
        Sanctum::actingAs($user);

        $hotDrink = Drink::factory()->create([
            'name' => 'Cacao nóng',
            'temperature_type' => TemperatureType::Hot,
            'allergens' => [],
            'description_embedding' => [1.0, 0.0],
        ]);
        $coldDrinks = Drink::factory()->count(5)->create([
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
            'description_embedding' => [1.0, 0.0],
        ]);

        $longSummary = 'Trời Hà Nội hôm nay 20°C khá lạnh rồi bạn ạ, vào quán làm một ly đồ uống ấm bụng sẽ dễ chịu hơn hẳn! Mình đã chọn ưu tiên món nóng hợp gu ít ngọt và vị thanh nhẹ của bạn; còn nếu bạn vẫn thích gọi các món trái cây hay cà phê lạnh bên dưới thì cứ nhắn quán pha ít đá hoặc không đá cho êm họng nhé.';

        Http::fake([
            'api.openweathermap.org/*' => Http::response([
                'weather' => [['main' => 'Clouds']],
                'main' => ['temp' => 20.0],
            ]),
            'api.openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => $longSummary,
                            'recommendations' => [[
                                'drink_id' => $hotDrink->id,
                                'explanation' => 'Ly Cacao nóng thơm đậm, độ ngọt nhẹ vừa phải rất hợp gu của bạn. Trời 20°C lạnh thế này cầm một ly nóng hổi nhâm nhi là ấm người ngay lập tức.',
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $response = $this->getJson('/api/recommendations?lat=21.03&lon=105.85')
            ->assertOk()
            ->assertJsonPath('meta.strategy', 'hybrid_llm')
            ->assertJsonPath('meta.reason_summary', $longSummary)
            ->assertJsonPath('data.0.drink.id', $hotDrink->id);

        $this->assertGreaterThan(180, mb_strlen((string) $response->json('meta.reason_summary')));
        $this->assertStringNotContainsString('mát mẻ', mb_strtolower((string) $response->json('meta.context.suggestion')));
        $this->assertGreaterThan($response->json('data.1.score'), $response->json('data.0.score'));

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'api.openai.test')) {
                return false;
            }

            $input = json_decode($request['input'], true, flags: JSON_THROW_ON_ERROR);

            return $input['weather_feeling'] === 'trời lạnh'
                && str_contains((string) $input['weather_guidance'], 'TUYỆT ĐỐI KHÔNG gọi là thời tiết mát mẻ')
                && in_array('ít ngọt', $input['taste_labels'], true);
        });
    }

    public function test_context_resolves_vietnamese_ward_and_city_with_safe_fallback(): void
    {
        Cache::flush();
        config([
            'services.geocoding.enabled' => true,
            'services.geocoding.url' => 'https://nominatim.openstreetmap.org/reverse',
        ]);

        Http::fake([
            'nominatim.openstreetmap.org/reverse*' => Http::sequence()
                ->push([
                    'address' => [
                        'neighbourhood' => 'Hạ Đình',
                        'suburb' => 'Phường Khương Đình',
                        'city' => 'Hà Nội',
                    ],
                ])
                ->push([
                    'address' => [
                        'village' => 'Xã Phú Xuyên',
                        'city' => 'Hà Nội',
                    ],
                ])
                ->push(['error' => 'upstream down'], 503),
        ]);

        $this->getJson('/api/recommendation-context?lat=20.99068&lon=105.80983')
            ->assertOk()
            ->assertJsonPath('data.location_used', true)
            ->assertJsonPath('data.location_ward', 'Khương Đình')
            ->assertJsonPath('data.location_city', 'Hà Nội')
            ->assertJsonPath('data.location_name', 'Khương Đình - Hà Nội');

        $this->getJson('/api/recommendation-context?lat=20.7361&lon=105.9154')
            ->assertOk()
            ->assertJsonPath('data.location_used', true)
            ->assertJsonPath('data.location_ward', 'Phú Xuyên')
            ->assertJsonPath('data.location_city', 'Hà Nội')
            ->assertJsonPath('data.location_name', 'Phú Xuyên - Hà Nội');

        // Different coordinates hitting upstream error must degrade cleanly to null without failing request.
        $this->getJson('/api/recommendation-context?lat=10.7769&lon=106.7009')
            ->assertOk()
            ->assertJsonPath('data.location_used', true)
            ->assertJsonPath('data.location_name', null);
    }

    public function test_cold_start_user_receives_context_popularity_tier_and_score_breakdown(): void
    {
        Cache::flush();
        $coldUser = User::factory()->create();
        Sanctum::actingAs($coldUser);

        $earlyLowPop = Drink::factory()->create(['name' => 'Món đầu ID ít mua', 'tags' => []]);
        $laterPopular = Drink::factory()->create(['name' => 'Món hot buổi chiều', 'tags' => ['best_seller']]);
        Drink::factory()->count(4)->create(['tags' => []]);

        for ($i = 0; $i < 10; $i++) {
            $order = Order::query()->create([
                'customer_name' => "Khách {$i}",
                'status' => OrderStatus::Done,
                'total_price' => 45000,
                'context_snapshot' => ['hour' => 15, 'temperature' => null],
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'drink_id' => $laterPopular->id,
                'quantity' => 2,
                'unit_price' => 45000,
                'subtotal' => 90000,
            ]);
        }

        $this->artisan('recommendations:compute-signals')->assertSuccessful();

        $response = $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonPath('meta.user_tier', 'cold')
            ->assertJsonPath('data.0.drink.id', $laterPopular->id)
            ->assertJsonStructure([
                'data' => [[
                    'rank',
                    'score',
                    'explanation',
                    'score_breakdown' => ['semantic', 'collaborative', 'context_popularity', 'rating', 'penalty'],
                ]],
                'meta' => ['user_tier', 'weights'],
            ]);

        $this->assertNotSame($earlyLowPop->id, $response->json('data.0.drink.id'));
        $log = RecommendationLog::query()->sole();
        $this->assertIsArray($log->score_breakdown);
        $this->assertArrayHasKey((string) $laterPopular->id, $log->score_breakdown);
    }
}
