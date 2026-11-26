<?php

namespace Tests\Feature;

use App\Enums\AllergenTag;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiBaristaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.openai.key' => null,
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'services.weather.key' => null,
            'services.geocoding.enabled' => false,
        ]);
        Http::preventStrayRequests();
    }

    public function test_guest_cannot_ask_ai_barista(): void
    {
        $this->postJson('/api/recommendations/ask', [
            'query' => 'Trời nóng muốn uống món thanh mát dưới 50k',
        ])->assertUnauthorized();
    }

    public function test_ask_validates_query_length_and_coordinates(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/recommendations/ask', ['query' => 'ab'])->assertUnprocessable();
        $this->postJson('/api/recommendations/ask', ['query' => str_repeat('a', 251)])->assertUnprocessable();
        $this->postJson('/api/recommendations/ask', ['query' => 'Trời nóng cần đồ uống mát', 'lat' => 10.77])->assertUnprocessable();
    }

    public function test_ask_enforces_merged_allergies_max_price_grounds_ids_and_logs_telemetry(): void
    {
        config(['services.openai.key' => 'test-key']);

        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['refreshing', 'fruit_tea'],
            'avoid_allergens' => [AllergenTag::Nuts->value],
            'profile_embedding' => [1.0, 0.0, 0.0],
        ]);
        Sanctum::actingAs($user);

        Drink::factory()->create([
            'name' => 'Trà sữa kem cheese',
            'price' => 35000,
            'allergens' => [AllergenTag::Dairy->value],
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);
        Drink::factory()->create([
            'name' => 'Sữa hạnh nhân lạnh',
            'price' => 38000,
            'allergens' => [AllergenTag::Nuts->value],
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);
        Drink::factory()->create([
            'name' => 'Nước ép lựu đắt',
            'price' => 55000,
            'allergens' => [],
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);

        $safe1 = Drink::factory()->create([
            'name' => 'Trà đào cam sả',
            'price' => 39000,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
            'description_embedding' => [0.95, 0.05, 0.0],
        ]);
        $safe2 = Drink::factory()->create([
            'name' => 'Nước ép cam tươi',
            'price' => 35000,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
            'description_embedding' => [0.90, 0.10, 0.0],
        ]);

        Http::fake(function ($request) use ($safe1) {
            if (str_contains($request->url(), '/embeddings')) {
                return Http::response([
                    'data' => [['embedding' => [1.0, 0.0, 0.0]]],
                ]);
            }

            $instructions = (string) ($request['instructions'] ?? '');
            if (str_contains($instructions, 'bộ trích xuất ý định')) {
                return Http::response([
                    'output' => [[
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode([
                                'is_drink_related' => true,
                                'exclude_allergens' => ['dairy'],
                                'preferred_temperature' => 'cold',
                                'max_price' => 40000,
                                'max_calories' => null,
                                'caffeine_preference' => null,
                                'sweetness_preference' => 'less_sweet',
                                'semantic_query' => 'đồ uống thanh mát không sữa dưới 40k',
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ]],
                    'usage' => ['input_tokens' => 200, 'output_tokens' => 60],
                ]);
            }

            // Include one hallucinated drink_id (999999) to verify deterministic grounding drops it.
            return Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'barista_message' => 'Mình đã lọc bỏ sữa, các loại hạt và món trên 40k để chọn cho bạn 2 ly thanh mát nhất!',
                            'recommendations' => [
                                [
                                    'drink_id' => 999999,
                                    'explanation' => 'Món bịa ngoài menu.',
                                    'suggested_sugar_level' => '50',
                                    'suggested_ice_level' => 'normal_ice',
                                    'suggested_serving_temperature' => 'cold',
                                ],
                                [
                                    'drink_id' => $safe1->id,
                                    'explanation' => 'Trà đào thanh mát 39.000đ, không sữa và không hạt.',
                                    'suggested_sugar_level' => '30',
                                    'suggested_ice_level' => 'less_ice',
                                    'suggested_serving_temperature' => 'cold',
                                ],
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
                'usage' => ['input_tokens' => 400, 'output_tokens' => 110],
            ]);
        });

        config(['services.openai.embedding_dimensions' => 3]);

        $response = $this->postJson('/api/recommendations/ask', [
            'query' => 'Không sữa bò, dưới 40k, vị thanh mát',
        ])
            ->assertOk()
            ->assertJsonPath('meta.is_drink_related', true)
            ->assertJsonPath('meta.strategy', 'ai_barista_rag')
            ->assertJsonPath('meta.fallback', false)
            ->assertJsonPath('meta.applied_profile_allergens.0', 'nuts')
            ->assertJsonPath('data.0.drink.id', $safe1->id)
            ->assertJsonPath('data.0.suggested_options.sugar_level', '30')
            ->assertJsonPath('data.0.suggested_options.ice_level', 'less_ice')
            ->assertJsonPath('data.0.suggested_options.serving_temperature', 'cold')
            ->assertJsonCount(2, 'data');

        $returnedIds = collect($response->json('data'))->pluck('drink.id')->all();
        $this->assertSame([$safe1->id, $safe2->id], $returnedIds);
        $this->assertNotContains(999999, $returnedIds);

        $logId = $response->json('meta.recommendation_log_id');
        $log = RecommendationLog::query()->findOrFail($logId);
        $this->assertSame('ai_barista_rag', $log->strategy);
        $this->assertSame('Không sữa bò, dưới 40k, vị thanh mát', $log->query_text);
        $this->assertSame(40000, $log->extracted_constraints['max_price']);
        $this->assertSame(600, $log->prompt_tokens);
        $this->assertSame(170, $log->completion_tokens);

        $this->postJson("/api/recommendations/{$logId}/events", [
            'drink_id' => $safe1->id,
            'event_type' => 'click',
            'rank_position' => 1,
        ])->assertCreated();

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), '/responses')) {
                return false;
            }
            if (! str_contains((string) ($request['instructions'] ?? ''), 'NHÂN VIÊN PHA CHẾ')
                && ! str_contains((string) ($request['instructions'] ?? ''), 'AI Barista')) {
                return false;
            }

            $input = json_decode((string) ($request['input'] ?? ''), true);
            $candidates = $input['candidates'] ?? [];

            return is_array($candidates)
                && $candidates !== []
                && array_key_exists('ingredients', $candidates[0])
                && array_key_exists('description', $candidates[0]);
        });
    }

    public function test_out_of_scope_prompt_returns_polite_rejection_without_embeddings(): void
    {
        config(['services.openai.key' => 'test-key']);
        Sanctum::actingAs(User::factory()->create());
        Drink::factory()->count(2)->create();

        Http::fake([
            'api.openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'is_drink_related' => false,
                            'exclude_allergens' => [],
                            'preferred_temperature' => null,
                            'max_price' => null,
                            'max_calories' => null,
                            'caffeine_preference' => null,
                            'sweetness_preference' => null,
                            'semantic_query' => '',
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $this->postJson('/api/recommendations/ask', [
            'query' => 'Hãy viết code Python sắp xếp mảng nhanh nhất',
        ])
            ->assertOk()
            ->assertJsonPath('meta.is_drink_related', false)
            ->assertJsonPath('meta.strategy', 'ai_barista_out_of_scope')
            ->assertJsonCount(0, 'data');

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/embeddings'));
    }

    public function test_fallback_returns_200_and_respects_hard_constraints_when_openai_fails(): void
    {
        config(['services.openai.key' => 'test-key']);
        Sanctum::actingAs(User::factory()->create());

        Drink::factory()->create([
            'name' => 'Trà sữa đắt',
            'price' => 55000,
            'allergens' => [AllergenTag::Dairy->value],
        ]);
        $validDrink = Drink::factory()->create([
            'name' => 'Trà chanh mật ong',
            'price' => 35000,
            'allergens' => [],
        ]);

        Http::fake([
            'api.openai.test/v1/*' => Http::response(['error' => 'upstream_error'], 500),
        ]);

        $this->postJson('/api/recommendations/ask', [
            'query' => 'Không sữa bò dưới 40k giải nhiệt',
        ])
            ->assertOk()
            ->assertJsonPath('meta.is_drink_related', true)
            ->assertJsonPath('meta.fallback', true)
            ->assertJsonPath('meta.strategy', 'ai_barista_fallback')
            ->assertJsonPath('data.0.drink.id', $validDrink->id)
            ->assertJsonCount(1, 'data');
    }

    public function test_ask_shares_recommendation_rate_limit(): void
    {
        config(['services.recommendation.rate_limit_per_minute' => 2]);
        Sanctum::actingAs(User::factory()->create());
        Drink::factory()->create(['price' => 35000]);

        $this->postJson('/api/recommendations/ask', ['query' => 'Món thanh mát dưới 50k'])->assertOk();
        $this->postJson('/api/recommendations/ask', ['query' => 'Món cà phê tỉnh táo'])->assertOk();
        $this->postJson('/api/recommendations/ask', ['query' => 'Món ít ngọt'])->assertTooManyRequests();
    }

    public function test_text_grounding_guard_replaces_hallucinated_off_menu_or_dairy_suggestions(): void
    {
        config(['services.openai.key' => 'test-key']);

        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'avoid_allergens' => [AllergenTag::Dairy->value],
        ]);
        Sanctum::actingAs($user);

        $safeDrink = Drink::factory()->create([
            'name' => 'Nước chanh dây',
            'price' => 39000,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
        ]);

        Http::fake(function ($request) use ($safeDrink) {
            if (str_contains($request->url(), '/embeddings')) {
                return Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]]);
            }

            $instructions = (string) ($request['instructions'] ?? '');
            if (str_contains($instructions, 'bộ trích xuất ý định')) {
                return Http::response([
                    'output' => [[
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode([
                                'is_drink_related' => true,
                                'exclude_allergens' => ['caffeine'],
                                'preferred_temperature' => 'hot',
                                'max_price' => null,
                                'max_calories' => null,
                                'caffeine_preference' => 'none',
                                'sweetness_preference' => null,
                                'semantic_query' => 'món ấm không caffeine dễ ngủ',
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ]],
                ]);
            }

            return Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'barista_message' => 'Bạn hãy thử một tách trà thảo mộc ấm hoặc sữa ấm nhé!',
                            'recommendations' => [[
                                'drink_id' => $safeDrink->id,
                                'explanation' => 'Món nước chanh dây tươi mát nhưng mình sẽ không đề xuất do không ấm. Thay vào đó, hãy thử một tách trà thảo mộc hoặc sữa ấm.',
                                'suggested_sugar_level' => '30',
                                'suggested_ice_level' => 'no_ice',
                                'suggested_serving_temperature' => 'cold',
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]);
        });

        config(['services.openai.embedding_dimensions' => 3]);

        $response = $this->postJson('/api/recommendations/ask', [
            'query' => 'Sắp đi ngủ rồi, có món nào ấm người dễ ngủ không',
        ])
            ->assertOk()
            ->assertJsonPath('meta.filter_summary.temperature_relaxed', true);

        $baristaMessage = (string) $response->json('meta.barista_message');
        $itemExplanation = (string) $response->json('data.0.explanation');

        $this->assertStringNotContainsString('trà thảo mộc', mb_strtolower($baristaMessage));
        $this->assertStringNotContainsString('sữa ấm', mb_strtolower($baristaMessage));
        $this->assertStringNotContainsString('trà thảo mộc', mb_strtolower($itemExplanation));
        $this->assertStringNotContainsString('sữa ấm', mb_strtolower($itemExplanation));
        $this->assertStringNotContainsString('không đề xuất', mb_strtolower($itemExplanation));
        $this->assertStringContainsString('Nước chanh dây', $itemExplanation);
    }

    public function test_admin_is_whitelisted_from_recommendation_rate_limit(): void
    {
        config(['services.recommendation.rate_limit_per_minute' => 2]);
        Drink::factory()->create(['price' => 35000]);

        Sanctum::actingAs(User::factory()->admin()->create());
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->postJson('/api/recommendations/ask', ['query' => 'Món thanh mát dưới 50k'])->assertOk();
            $this->getJson('/api/recommendations')->assertOk();
        }

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/recommendations/ask', ['query' => 'Món thanh mát dưới 50k'])->assertOk();
        $this->postJson('/api/recommendations/ask', ['query' => 'Món cà phê tỉnh táo'])->assertOk();
        $this->postJson('/api/recommendations/ask', ['query' => 'Món ít ngọt'])->assertTooManyRequests();
    }
}
