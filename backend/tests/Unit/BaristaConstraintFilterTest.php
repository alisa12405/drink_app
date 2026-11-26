<?php

namespace Tests\Unit;

use App\Enums\AllergenTag;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Recommendation\BaristaConstraintFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BaristaConstraintFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_unions_profile_and_prompt_allergens_and_enforces_hard_price_and_calorie_limits(): void
    {
        $user = User::factory()->create();
        $preference = UserPreference::query()->create([
            'user_id' => $user->id,
            'avoid_allergens' => [AllergenTag::Nuts->value],
        ]);

        $dairyDrink = Drink::factory()->create([
            'name' => 'Trà sữa kem cheese',
            'price' => 35000,
            'calories' => 150,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [AllergenTag::Dairy->value],
        ]);
        $nutDrink = Drink::factory()->create([
            'name' => 'Latte hạnh nhân',
            'price' => 38000,
            'calories' => 160,
            'temperature_type' => TemperatureType::Hot,
            'allergens' => [AllergenTag::Nuts->value],
        ]);
        $expensiveDrink = Drink::factory()->create([
            'name' => 'Nước ép táo cao cấp',
            'price' => 58000,
            'calories' => 140,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
        ]);
        $highCalDrink = Drink::factory()->create([
            'name' => 'Sinh tố sầu riêng',
            'price' => 39000,
            'calories' => 320,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
        ]);
        $matchingDrink = Drink::factory()->create([
            'name' => 'Trà chanh sả',
            'price' => 35000,
            'calories' => 120,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
        ]);

        /** @var BaristaConstraintFilter $filter */
        $filter = app(BaristaConstraintFilter::class);
        $result = $filter->filter(
            collect([$dairyDrink, $nutDrink, $expensiveDrink, $highCalDrink, $matchingDrink]),
            [
                'exclude_allergens' => [AllergenTag::Dairy->value],
                'max_price' => 45000,
                'max_calories' => 200,
                'preferred_temperature' => 'cold',
                'caffeine_preference' => null,
            ],
            $preference,
        );

        $this->assertSame([$matchingDrink->id], $result['candidates']->pluck('id')->all());
        $this->assertSame([AllergenTag::Nuts->value], $result['applied_profile_allergens']);
        $this->assertEqualsCanonicalizing([AllergenTag::Nuts->value, AllergenTag::Dairy->value], $result['merged_allergens']);
        $this->assertSame(5, $result['filter_summary']['total_available']);
        $this->assertSame(2, $result['filter_summary']['removed_by_allergy']);
        $this->assertSame(1, $result['filter_summary']['removed_by_price']);
        $this->assertSame(1, $result['filter_summary']['removed_by_calories']);
        $this->assertFalse($result['filter_summary']['temperature_relaxed']);
    }

    public function test_relaxes_only_temperature_when_hard_constraints_leave_only_opposite_temperature(): void
    {
        $coldOnlySafeDrink = Drink::factory()->create([
            'name' => 'Nước ép dưa hấu',
            'price' => 35000,
            'calories' => 110,
            'temperature_type' => TemperatureType::Cold,
            'allergens' => [],
        ]);

        /** @var BaristaConstraintFilter $filter */
        $filter = app(BaristaConstraintFilter::class);
        $result = $filter->filter(
            collect([$coldOnlySafeDrink]),
            [
                'exclude_allergens' => [],
                'max_price' => 40000,
                'max_calories' => 180,
                'preferred_temperature' => 'hot',
                'caffeine_preference' => null,
            ],
            null,
        );

        $this->assertSame([$coldOnlySafeDrink->id], $result['candidates']->pluck('id')->all());
        $this->assertTrue($result['filter_summary']['temperature_relaxed']);
        $this->assertSame(0, $result['filter_summary']['removed_by_temperature']);
    }
}
