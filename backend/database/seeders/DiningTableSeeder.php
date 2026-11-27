<?php

namespace Database\Seeders;

use App\Models\DiningTable;
use Illuminate\Database\Seeder;

class DiningTableSeeder extends Seeder
{
    /**
     * @return list<array{code: string, name: string, capacity: int, is_active: bool}>
     */
    public static function definitions(): array
    {
        return [
            ['code' => 'B01', 'name' => 'Bàn 01 - Tầng 1', 'capacity' => 2, 'is_active' => true],
            ['code' => 'B02', 'name' => 'Bàn 02 - Tầng 1', 'capacity' => 2, 'is_active' => true],
            ['code' => 'B03', 'name' => 'Bàn 03 - Tầng 1', 'capacity' => 4, 'is_active' => true],
            ['code' => 'B04', 'name' => 'Bàn 04 - Tầng 1', 'capacity' => 4, 'is_active' => true],
            ['code' => 'B05', 'name' => 'Bàn 05 - Tầng 1', 'capacity' => 4, 'is_active' => true],
            ['code' => 'B06', 'name' => 'Bàn 06 - Tầng 1', 'capacity' => 4, 'is_active' => true],
            ['code' => 'B07', 'name' => 'Bàn 07 - Tầng 2', 'capacity' => 4, 'is_active' => true],
            ['code' => 'B08', 'name' => 'Bàn 08 - Tầng 2', 'capacity' => 4, 'is_active' => true],
            ['code' => 'B09', 'name' => 'Bàn 09 - Tầng 2', 'capacity' => 6, 'is_active' => true],
            ['code' => 'B10', 'name' => 'Bàn 10 - Tầng 2', 'capacity' => 6, 'is_active' => true],
        ];
    }

    public function run(): void
    {
        foreach (self::definitions() as $table) {
            DiningTable::query()->firstOrCreate(
                ['code' => $table['code']],
                $table,
            );
        }
    }
}
