<?php

namespace Tests\Feature;

use App\Enums\AllergenTag;
use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rating;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EvaluateCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_evaluate_command_runs_five_models_exports_files_and_enforces_zero_allergy_violations(): void
    {
        config([
            'services.openai.key' => 'test-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
        ]);
        Http::preventStrayRequests();

        // Create dairy drinks (which popular baseline will push to top) and dairy-free fruit drinks.
        $dairyPopularDrinks = Drink::factory()->count(4)->create([
            'name' => fn () => 'Trà sữa kem '.fake()->unique()->numberBetween(1, 999),
            'category' => 'Trà sữa',
            'tags' => ['sweet', 'milky', 'best_seller'],
            'allergens' => [AllergenTag::Dairy->value],
            'temperature_type' => TemperatureType::Cold,
            'description_embedding' => [1.0, 0.0, 0.0],
        ]);
        $fruitSafeDrinks = Drink::factory()->count(4)->create([
            'name' => fn () => 'Trà trái cây '.fake()->unique()->numberBetween(1, 999),
            'category' => 'Trà trái cây',
            'tags' => ['fruit_tea', 'refreshing'],
            'allergens' => [],
            'temperature_type' => TemperatureType::Cold,
            'description_embedding' => [0.0, 1.0, 0.0],
        ]);
        $coffeeHotDrinks = Drink::factory()->count(2)->create([
            'name' => fn () => 'Cà phê nóng '.fake()->unique()->numberBetween(1, 999),
            'category' => 'Cà phê',
            'tags' => ['coffee'],
            'allergens' => [AllergenTag::Caffeine->value],
            'temperature_type' => TemperatureType::Hot,
            'description_embedding' => [0.0, 0.0, 1.0],
        ]);

        // Make dairy drinks heavily purchased globally so Popular baseline recommends them to everyone.
        $regularUser = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $regularUser->id,
            'taste_tags' => ['sweet', 'milky'],
            'avoid_allergens' => [],
        ]);
        for ($o = 0; $o < 5; $o++) {
            $drink = $dairyPopularDrinks[$o % $dairyPopularDrinks->count()];
            $order = new Order;
            $order->forceFill([
                'user_id' => $regularUser->id,
                'status' => OrderStatus::Done,
                'total_price' => 45000,
                'context_snapshot' => ['hour' => 15, 'temperature' => 30.0],
                'created_at' => now()->subDays(20 - $o),
                'updated_at' => now()->subDays(20 - $o),
            ])->save();
            OrderItem::query()->create([
                'order_id' => $order->id,
                'drink_id' => $drink->id,
                'quantity' => 3,
                'unit_price' => 45000,
                'subtotal' => 135000,
            ]);
        }

        // Create dairy-allergic user who always buys fruitSafeDrinks.
        $allergicUser = User::factory()->create();
        UserPreference::query()->create([
            'user_id' => $allergicUser->id,
            'taste_tags' => ['fruit_tea', 'refreshing'],
            'avoid_allergens' => [AllergenTag::Dairy->value],
        ]);
        for ($o = 0; $o < 5; $o++) {
            $drink = $fruitSafeDrinks[$o % $fruitSafeDrinks->count()];
            $order = new Order;
            $order->forceFill([
                'user_id' => $allergicUser->id,
                'status' => OrderStatus::Done,
                'total_price' => 42000,
                'context_snapshot' => ['hour' => 14, 'temperature' => 32.0],
                'created_at' => now()->subDays(15 - $o),
                'updated_at' => now()->subDays(15 - $o),
            ])->save();
            OrderItem::query()->create([
                'order_id' => $order->id,
                'drink_id' => $drink->id,
                'quantity' => 1,
                'unit_price' => 42000,
                'subtotal' => 42000,
            ]);
            if ($o < 3) {
                Rating::query()->create([
                    'user_id' => $allergicUser->id,
                    'drink_id' => $drink->id,
                    'order_id' => $order->id,
                    'rating' => 5,
                ]);
            }
        }

        Http::fake([
            'api.openai.test/v1/responses' => Http::response([
                'usage' => ['input_tokens' => 400, 'output_tokens' => 120],
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => 'Gợi ý offline benchmark.',
                            'recommendations' => [
                                ['drink_id' => $fruitSafeDrinks->first()->id, 'explanation' => 'Hợp khẩu vị.'],
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $jsonPath = storage_path('app/evaluations/test_eval.json');
        $csvPath = storage_path('app/evaluations/test_eval.csv');
        $mdPath = storage_path('app/evaluations/test_eval.md');

        File::delete([$jsonPath, $csvPath, $mdPath]);

        $this->artisan('recommendations:evaluate', [
            '--models' => 'popular,rule,semantic,hybrid,hybrid_llm',
            '--k' => 5,
            '--llm-sample' => 5,
            '--min-orders' => 4,
            '--source' => 'all',
            '--export' => $jsonPath,
            '--export-csv' => $csvPath,
            '--export-md' => $mdPath,
        ])->assertSuccessful();

        $this->assertFileExists($jsonPath);
        $this->assertFileExists($csvPath);
        $this->assertFileExists($mdPath);

        $decoded = json_decode(File::get($jsonPath), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('models', $decoded);
        foreach (['popular', 'rule', 'semantic', 'hybrid', 'hybrid_llm'] as $modelKey) {
            $this->assertArrayHasKey($modelKey, $decoded['models']);
        }

        // Baselines (M1/M2) do not have allergy hard filter; M3/M4/M5 must strictly achieve 0.00% violations.
        $this->assertGreaterThan(0.0, (float) $decoded['models']['popular']['allergy_violation_rate_percent']);
        $this->assertSame(0.0, (float) $decoded['models']['semantic']['allergy_violation_rate_percent']);
        $this->assertSame(0.0, (float) $decoded['models']['hybrid']['allergy_violation_rate_percent']);
        $this->assertSame(0.0, (float) $decoded['models']['hybrid_llm']['allergy_violation_rate_percent']);
        $this->assertGreaterThan(0.0, (float) $decoded['models']['hybrid_llm']['estimated_cost_per_1k_usd']);

        // Unused coffee drinks variable silenced check
        $this->assertCount(2, $coffeeHotDrinks);

        File::delete([$jsonPath, $csvPath, $mdPath]);
    }
}
