<?php

namespace App\Services\Recommendation;

use App\Enums\AllergenTag;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\UserPreference;
use App\Services\DrinkAllergyFilterService;
use Illuminate\Support\Collection;

class BaristaConstraintFilter
{
    public function __construct(
        private readonly DrinkAllergyFilterService $allergyFilterService,
    ) {}

    /**
     * Deterministic Constraint-First Filtering:
     * 1. Hard Allergy Union (prompt exclude_allergens ∪ profile avoid_allergens/notes) — NEVER relaxed.
     * 2. Hard max_price & max_calories — NEVER relaxed.
     * 3. Soft preferred_temperature — relaxed gracefully only if 0 drinks remain.
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $constraints
     * @return array{
     *     candidates: Collection<int, Drink>,
     *     applied_profile_allergens: list<string>,
     *     merged_allergens: list<string>,
     *     filter_summary: array{
     *         total_available: int,
     *         removed_by_allergy: int,
     *         removed_by_price: int,
     *         removed_by_calories: int,
     *         removed_by_temperature: int,
     *         temperature_relaxed: bool,
     *         remaining_candidates: int
     *     }
     * }
     */
    public function filter(Collection $drinks, array $constraints, ?UserPreference $preference = null): array
    {
        $totalAvailable = $drinks->count();

        $extraAllergens = is_array($constraints['exclude_allergens'] ?? null)
            ? $constraints['exclude_allergens']
            : [];
        if (($constraints['caffeine_preference'] ?? null) === 'none') {
            $extraAllergens[] = AllergenTag::Caffeine->value;
        }

        $allergyResult = $this->allergyFilterService->filterWithExtraAllergens(
            $drinks,
            $preference,
            $extraAllergens,
        );

        $safeAfterAllergy = $allergyResult['safe'];
        $removedByAllergy = $allergyResult['removed_count'];

        // 2. Hard max_price filter
        $afterPrice = $safeAfterAllergy;
        $removedByPrice = 0;
        $maxPrice = is_numeric($constraints['max_price'] ?? null) ? (int) $constraints['max_price'] : null;
        if ($maxPrice !== null && $maxPrice > 0) {
            $afterPrice = $safeAfterAllergy
                ->filter(static fn (Drink $drink): bool => (float) $drink->price <= $maxPrice)
                ->values();
            $removedByPrice = $safeAfterAllergy->count() - $afterPrice->count();
        }

        // 3. Hard max_calories filter
        $afterCalories = $afterPrice;
        $removedByCalories = 0;
        $maxCalories = is_numeric($constraints['max_calories'] ?? null) ? (int) $constraints['max_calories'] : null;
        if ($maxCalories !== null && $maxCalories > 0) {
            $afterCalories = $afterPrice
                ->filter(static fn (Drink $drink): bool => $drink->calories !== null && (int) $drink->calories <= $maxCalories)
                ->values();
            $removedByCalories = $afterPrice->count() - $afterCalories->count();
        }

        // 4. Soft preferred_temperature filter (never override hard safety/budget filters)
        $finalCandidates = $afterCalories;
        $removedByTemperature = 0;
        $temperatureRelaxed = false;
        $preferredTemp = $constraints['preferred_temperature'] ?? null;

        if (in_array($preferredTemp, [TemperatureType::Hot->value, TemperatureType::Cold->value], true) && $afterCalories->isNotEmpty()) {
            $targetTemp = TemperatureType::from($preferredTemp);
            $tempFiltered = $afterCalories
                ->filter(static fn (Drink $drink): bool => in_array($drink->temperature_type, [$targetTemp, TemperatureType::Both], true))
                ->values();

            if ($tempFiltered->isNotEmpty()) {
                $removedByTemperature = $afterCalories->count() - $tempFiltered->count();
                $finalCandidates = $tempFiltered;
            } else {
                $temperatureRelaxed = true;
            }
        }

        return [
            'candidates' => $finalCandidates,
            'applied_profile_allergens' => $allergyResult['profile_allergens'],
            'merged_allergens' => $allergyResult['merged_allergens'],
            'filter_summary' => [
                'total_available' => $totalAvailable,
                'removed_by_allergy' => $removedByAllergy,
                'removed_by_price' => $removedByPrice,
                'removed_by_calories' => $removedByCalories,
                'removed_by_temperature' => $removedByTemperature,
                'temperature_relaxed' => $temperatureRelaxed,
                'remaining_candidates' => $finalCandidates->count(),
            ],
        ];
    }
}
