<?php

namespace Database\Seeders;

use App\Models\Topping;
use Illuminate\Database\Seeder;

class ToppingSeeder extends Seeder
{
    /**
     * @return list<array{name: string, price: int, allergens: list<string>, is_available: bool}>
     */
    public static function definitions(): array
    {
        return [
            ['name' => 'Trân châu đen', 'price' => 8000, 'allergens' => [], 'is_available' => true],
            ['name' => 'Trân châu trắng', 'price' => 8000, 'allergens' => [], 'is_available' => true],
            ['name' => 'Kem phô mai', 'price' => 12000, 'allergens' => ['dairy'], 'is_available' => true],
            ['name' => 'Thạch dừa', 'price' => 7000, 'allergens' => [], 'is_available' => true],
            ['name' => 'Thạch vải', 'price' => 8000, 'allergens' => [], 'is_available' => true],
            ['name' => 'Pudding trứng', 'price' => 10000, 'allergens' => ['dairy'], 'is_available' => true],
            ['name' => 'Thạch cà phê', 'price' => 8000, 'allergens' => ['caffeine'], 'is_available' => true],
            ['name' => 'Hạnh nhân lát rang', 'price' => 10000, 'allergens' => ['nuts'], 'is_available' => true],
        ];
    }

    public function run(): void
    {
        foreach (self::definitions() as $definition) {
            Topping::query()->withTrashed()->firstOrCreate(
                ['name' => $definition['name']],
                $definition,
            );
        }
    }
}
