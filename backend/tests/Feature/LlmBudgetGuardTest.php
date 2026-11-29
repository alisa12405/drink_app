<?php

namespace Tests\Feature;

use App\Models\Drink;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Telemetry\LlmBudgetGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LlmBudgetGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.openai.key' => 'test-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'services.weather.key' => null,
            'recommendation.budget.enabled' => true,
            'recommendation.budget.daily_limit_usd' => 0.05,
        ]);
        Http::preventStrayRequests();
    }

    public function test_exceeded_daily_budget_degrades_to_hybrid_without_calling_openai(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $user->id,
            'taste_tags' => ['coffee'],
            'profile_embedding' => [1.0, 0.0, 0.0],
        ]);
        Sanctum::actingAs($user);

        Drink::factory()->count(6)->create([
            'tags' => ['coffee'],
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);

        Http::fake();

        $guard = app(LlmBudgetGuard::class);
        $guard->recordCost(0.05, 'test_seed');
        $this->assertTrue($guard->isExceeded());

        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.strategy', 'hybrid')
            ->assertJsonPath('meta.budget_guarded', true)
            ->assertJsonPath('meta.fallback', true);

        Http::assertNothingSent();
    }

    public function test_successful_rerank_records_daily_cost_in_budget_guard(): void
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

        Http::fake([
            'api.openai.test/v1/responses' => Http::response([
                'usage' => ['input_tokens' => 2000, 'output_tokens' => 1000],
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => 'Gợi ý cân bằng.',
                            'recommendations' => [[
                                'drink_id' => $drinks->first()->id,
                                'explanation' => 'Rất hợp khẩu vị.',
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $this->getJson('/api/recommendations')
            ->assertOk()
            ->assertJsonPath('meta.strategy', 'hybrid_llm')
            ->assertJsonPath('meta.budget_guarded', false);

        $guard = app(LlmBudgetGuard::class);
        $this->assertGreaterThan(0.0, $guard->currentDailyCostUsd());
        $this->assertFalse($guard->isExceeded());
    }
}
