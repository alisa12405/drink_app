<?php

namespace Tests\Unit\Services;

use App\Models\Drink;
use App\Services\EmbeddingService;
use App\Services\Recommendation\DiversityRanker;
use Tests\TestCase;

class DiversityRankerTest extends TestCase
{
    public function test_mmr_and_category_cap_pull_other_categories_into_top_10(): void
    {
        $ranker = new DiversityRanker(new EmbeddingService);

        $candidates = collect();

        // 10 identical-category coffee drinks with slightly higher base scores (0.90 down to 0.81).
        for ($i = 1; $i <= 10; $i++) {
            $drink = new Drink([
                'name' => "Cà phê {$i}",
                'category' => 'cà phê',
                'tags' => ['coffee'],
                'description_embedding' => [1.0, 0.0, 0.0],
            ]);
            $candidates->push([
                'drink' => $drink,
                'drink_id' => $i,
                'name' => $drink->name,
                'category' => 'cà phê',
                'tags' => ['coffee'],
                'score' => round(0.91 - ($i * 0.01), 4),
            ]);
        }

        // 4 drinks in other categories with slightly lower scores (0.78 down to 0.75).
        $otherCategories = ['trà trái cây', 'nước ép', 'latte', 'chocolate'];
        foreach ($otherCategories as $idx => $cat) {
            $id = 11 + $idx;
            $drink = new Drink([
                'name' => "Món khác {$id}",
                'category' => $cat,
                'tags' => ['fresh'],
                'description_embedding' => [0.0, 1.0, 0.0],
            ]);
            $candidates->push([
                'drink' => $drink,
                'drink_id' => $id,
                'name' => $drink->name,
                'category' => $cat,
                'tags' => ['fresh'],
                'score' => round(0.78 - ($idx * 0.01), 4),
            ]);
        }

        $selected = $ranker->select($candidates, limit: 10, lambda: 0.80, maxPerCategory: 3);

        $this->assertCount(10, $selected);
        $coffeeCount = $selected->where('category', 'cà phê')->count();
        $otherCount = $selected->where('category', '!=', 'cà phê')->count();

        // All 4 other-category drinks must be pulled into Top 10 before cap relaxation fills the remaining 3 slots.
        $this->assertSame(4, $otherCount);
        $this->assertSame(6, $coffeeCount);
        // The first 7 picks respect the <=3 per category cap strictly (3 coffee + 4 other categories).
        $this->assertSame(3, $selected->take(7)->where('category', 'cà phê')->count());
    }
}
