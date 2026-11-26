<?php

namespace Tests\Unit;

use App\Models\Drink;
use App\Services\EmbeddingService;
use App\Services\Evaluation\RankingMetricsService;
use PHPUnit\Framework\TestCase;

class RankingMetricsTest extends TestCase
{
    private RankingMetricsService $metrics;

    private EmbeddingService $embedding;

    protected function setUp(): void
    {
        parent::setUp();
        $this->metrics = new RankingMetricsService;
        $this->embedding = new EmbeddingService;
    }

    public function test_hit_rate_precision_recall_ndcg_and_mrr(): void
    {
        $recommended = [10, 20, 30, 40, 50];
        $groundTruth = [20, 40];

        $this->assertEqualsWithDelta(1.0, $this->metrics->hitRateAtK($recommended, $groundTruth, 5), 0.0001);
        $this->assertEqualsWithDelta(0.4, $this->metrics->precisionAtK($recommended, $groundTruth, 5), 0.0001);
        $this->assertEqualsWithDelta(1.0, $this->metrics->recallAtK($recommended, $groundTruth, 5), 0.0001);
        $this->assertEqualsWithDelta(0.5, $this->metrics->mrr($recommended, $groundTruth, 5), 0.0001);

        // Hits at ranks 2 (index 1) and 4 (index 3): DCG = 1/log2(3) + 1/log2(5), IDCG = 1/log2(2) + 1/log2(3)
        $dcg = (1 / log(3, 2)) + (1 / log(5, 2));
        $idcg = 1.0 + (1 / log(3, 2));
        $this->assertEqualsWithDelta($dcg / $idcg, $this->metrics->ndcgAtK($recommended, $groundTruth, 5), 0.0001);
    }

    public function test_ranking_metrics_handle_no_hits_and_empty_inputs(): void
    {
        $this->assertSame(0.0, $this->metrics->hitRateAtK([1, 2, 3], [4, 5], 5));
        $this->assertSame(0.0, $this->metrics->precisionAtK([], [1], 5));
        $this->assertSame(0.0, $this->metrics->recallAtK([1, 2], [], 5));
        $this->assertSame(0.0, $this->metrics->ndcgAtK([1, 2], [9], 5));
        $this->assertSame(0.0, $this->metrics->mrr([1, 2], [9], 5));
    }

    public function test_intra_list_diversity_uses_embeddings_and_metadata_fallback(): void
    {
        $drinkA = new Drink([
            'category' => 'Cà phê',
            'tags' => ['coffee'],
            'description_embedding' => [1.0, 0.0],
        ]);
        $drinkB = new Drink([
            'category' => 'Trà trái cây',
            'tags' => ['fruit_tea'],
            'description_embedding' => [0.0, 1.0],
        ]);
        // Orthogonal vectors => similarity 0 => ILD 1.0
        $this->assertEqualsWithDelta(1.0, $this->metrics->intraListDiversity([$drinkA, $drinkB], $this->embedding), 0.0001);

        // Metadata fallback when no embeddings: different category & no overlapping tags => similarity 0 => ILD 1.0
        $metaA = new Drink(['category' => 'Cà phê', 'tags' => ['coffee']]);
        $metaB = new Drink(['category' => 'Cà phê', 'tags' => ['coffee']]);
        // Identical category (0.6) + identical tags (0.4) => similarity 1.0 => ILD 0.0
        $this->assertEqualsWithDelta(0.0, $this->metrics->intraListDiversity([$metaA, $metaB], $this->embedding), 0.0001);
        $this->assertSame(0.0, $this->metrics->intraListDiversity([$metaA], $this->embedding));
    }

    public function test_catalog_coverage_and_percentiles(): void
    {
        $this->assertEqualsWithDelta(20.0, $this->metrics->catalogCoverage([1, 2, 2, 3, 4, 5, 6, 7, 8, 9, 10], 50), 0.0001);
        $this->assertSame(0.0, $this->metrics->catalogCoverage([1, 2], 0));

        $values = [10, 20, 30, 40, 50];
        $this->assertEqualsWithDelta(30.0, $this->metrics->percentile($values, 50.0), 0.0001);
        $this->assertEqualsWithDelta(48.0, $this->metrics->percentile($values, 95.0), 0.0001);
        $this->assertSame(0.0, $this->metrics->percentile([], 50.0));
    }
}
