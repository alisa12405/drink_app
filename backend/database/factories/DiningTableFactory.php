<?php

namespace Database\Factories;

use App\Models\DiningTable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiningTable>
 */
class DiningTableFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99);
        $padded = str_pad((string) $number, 2, '0', STR_PAD_LEFT);

        return [
            'code' => "T{$padded}",
            'name' => "Bàn {$padded} - Tầng 1",
            'capacity' => fake()->randomElement([2, 4, 6]),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
