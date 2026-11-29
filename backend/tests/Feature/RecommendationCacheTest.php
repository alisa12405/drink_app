<?php

namespace Tests\Feature;

use App\Models\Drink;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecommendationCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.openai.key' => 'test-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'services.openai.embedding_dimensions' => 3,
            'services.weather.key' => null,
            'recommendation.cache.enabled' => true,
        ]);
        Http::preventStrayRequests();
    }

    public function test_recommendations_hit_response_cache_and_refresh_bypasses_cache(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['coffee'],
            'profile_embedding' => [1.0, 0.0, 0.0],
        ]);
        Sanctum::actingAs($user);

        $drinks = Drink::factory()->count(6)->create([
            'tags' => ['coffee'],
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);
        $targetId = $drinks->first()->id;

        Http::fake([
            'api.openai.test/v1/embeddings' => Http::response([
                'data' => [['embedding' => [0.0, 1.0, 0.0]]],
                'usage' => ['prompt_tokens' => 12],
            ]),
            'api.openai.test/v1/responses' => Http::response([
                'usage' => ['input_tokens' => 400, 'output_tokens' => 80],
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => 'Gợi ý cà phê đúng gu của bạn.',
                            'recommendations' => [[
                                'drink_id' => $targetId,
                                'explanation' => 'Hợp gu cà phê.',
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        // Lần 1: MISS -> gọi OpenAI 1 lần
        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertHeader('X-Cache', 'MISS')
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('meta.strategy', 'hybrid_llm');

        Http::assertSentCount(1);

        // Lần 2: HIT -> không gọi OpenAI thêm lần nào
        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertHeader('X-Cache', 'HIT')
            ->assertJsonPath('meta.cache_hit', true)
            ->assertJsonPath('meta.strategy', 'hybrid_llm');

        Http::assertSentCount(1);

        // ?refresh=1 -> bỏ qua cache và gọi lại OpenAI
        $this->getJson('/api/recommendations?refresh=1')
            ->assertOk()
            ->assertHeader('X-Cache', 'MISS')
            ->assertJsonPath('meta.cache_hit', false);

        Http::assertSentCount(2);
    }

    public function test_updating_preference_or_drink_invalidates_recommendation_cache(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['coffee'],
            'profile_embedding' => [1.0, 0.0, 0.0],
        ]);
        Sanctum::actingAs($user);

        $drinks = Drink::factory()->count(6)->create([
            'tags' => ['coffee'],
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);
        $targetDrink = $drinks->first();

        Http::fake([
            'api.openai.test/v1/embeddings' => Http::response([
                'data' => [['embedding' => [0.0, 1.0, 0.0]]],
                'usage' => ['prompt_tokens' => 12],
            ]),
            'api.openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => 'Gợi ý cá nhân hóa.',
                            'recommendations' => [[
                                'drink_id' => $targetDrink->id,
                                'explanation' => 'Hợp khẩu vị.',
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $this->getJson('/api/recommendations')->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/recommendations')->assertOk()->assertHeader('X-Cache', 'HIT');

        // Cập nhật sở thích -> đổi profile_hash -> cache MISS
        $this->putJson('/api/preferences', [
            'taste_tags' => ['fruit_tea'],
        ])->assertOk();

        $this->getJson('/api/recommendations')->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/recommendations')->assertOk()->assertHeader('X-Cache', 'HIT');

        // Sửa món trong menu -> DrinkObserver tăng menu_version -> cache MISS
        $targetDrink->update(['name' => 'Cà phê mới cập nhật']);

        $this->getJson('/api/recommendations')->assertOk()->assertHeader('X-Cache', 'MISS');
    }
}
