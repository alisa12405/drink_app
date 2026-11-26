<?php

namespace App\Services\Evaluation;

use App\Models\Drink;
use App\Services\EmbeddingService;

class RankingMetricsService
{
    /**
     * @param  array<int, int|string>  $recommendedIds
     * @param  array<int, int|string>  $groundTruthIds
     */
    public function hitRateAtK(array $recommendedIds, array $groundTruthIds, int $k = 5): float
    {
        $topK = $this->topKUniqueInts($recommendedIds, $k);
        $truth = $this->uniqueInts($groundTruthIds);

        if ($topK === [] || $truth === []) {
            return 0.0;
        }

        return array_intersect($topK, $truth) !== [] ? 1.0 : 0.0;
    }

    /**
     * @param  array<int, int|string>  $recommendedIds
     * @param  array<int, int|string>  $groundTruthIds
     */
    public function precisionAtK(array $recommendedIds, array $groundTruthIds, int $k = 5): float
    {
        if ($k <= 0) {
            return 0.0;
        }

        $topK = $this->topKUniqueInts($recommendedIds, $k);
        $truth = $this->uniqueInts($groundTruthIds);

        if ($topK === [] || $truth === []) {
            return 0.0;
        }

        $hits = count(array_intersect($topK, $truth));

        return $hits / $k;
    }

    /**
     * @param  array<int, int|string>  $recommendedIds
     * @param  array<int, int|string>  $groundTruthIds
     */
    public function recallAtK(array $recommendedIds, array $groundTruthIds, int $k = 5): float
    {
        $topK = $this->topKUniqueInts($recommendedIds, $k);
        $truth = $this->uniqueInts($groundTruthIds);

        if ($topK === [] || $truth === []) {
            return 0.0;
        }

        $hits = count(array_intersect($topK, $truth));

        return $hits / count($truth);
    }

    /**
     * @param  array<int, int|string>  $recommendedIds
     * @param  array<int, int|string>  $groundTruthIds
     */
    public function ndcgAtK(array $recommendedIds, array $groundTruthIds, int $k = 5): float
    {
        if ($k <= 0) {
            return 0.0;
        }

        $topK = $this->topKUniqueInts($recommendedIds, $k);
        $truth = $this->uniqueInts($groundTruthIds);

        if ($topK === [] || $truth === []) {
            return 0.0;
        }

        $truthSet = array_flip($truth);
        $dcg = 0.0;
        foreach ($topK as $index => $drinkId) {
            if (isset($truthSet[$drinkId])) {
                $dcg += 1.0 / log($index + 2, 2);
            }
        }

        $idealCount = min($k, count($truth));
        $idcg = 0.0;
        for ($i = 0; $i < $idealCount; $i++) {
            $idcg += 1.0 / log($i + 2, 2);
        }

        return $idcg > 0.0 ? ($dcg / $idcg) : 0.0;
    }

    /**
     * @param  array<int, int|string>  $recommendedIds
     * @param  array<int, int|string>  $groundTruthIds
     */
    public function mrr(array $recommendedIds, array $groundTruthIds, int $k = 5): float
    {
        $topK = $this->topKUniqueInts($recommendedIds, $k);
        $truth = $this->uniqueInts($groundTruthIds);

        if ($topK === [] || $truth === []) {
            return 0.0;
        }

        $truthSet = array_flip($truth);
        foreach ($topK as $index => $drinkId) {
            if (isset($truthSet[$drinkId])) {
                return 1.0 / ($index + 1);
            }
        }

        return 0.0;
    }

    /**
     * Intra-List Diversity: 1 - average pairwise similarity across recommended drinks.
     *
     * @param  array<int, Drink>  $recommendedDrinks
     */
    public function intraListDiversity(array $recommendedDrinks, EmbeddingService $embeddingService): float
    {
        $drinks = array_values($recommendedDrinks);
        $count = count($drinks);
        if ($count < 2) {
            return 0.0;
        }

        $totalSim = 0.0;
        $pairCount = 0;

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $totalSim += $this->drinkPairSimilarity($drinks[$i], $drinks[$j], $embeddingService);
                $pairCount++;
            }
        }

        if ($pairCount === 0) {
            return 0.0;
        }

        return max(0.0, min(1.0, 1.0 - ($totalSim / $pairCount)));
    }

    /**
     * Catalog coverage percentage [0, 100].
     *
     * @param  array<int, int|string>  $recommendedDrinkIds
     */
    public function catalogCoverage(array $recommendedDrinkIds, int $totalCatalogSize): float
    {
        if ($totalCatalogSize <= 0) {
            return 0.0;
        }

        $uniqueCount = count($this->uniqueInts($recommendedDrinkIds));

        return min(100.0, ($uniqueCount / $totalCatalogSize) * 100.0);
    }

    /**
     * Linear-interpolated percentile (e.g., 50 or 95).
     *
     * @param  array<int, int|float>  $values
     */
    public function percentile(array $values, float $p): float
    {
        if ($values === []) {
            return 0.0;
        }

        $numeric = array_map('floatval', array_values($values));
        sort($numeric, SORT_NUMERIC);
        $count = count($numeric);

        if ($count === 1) {
            return $numeric[0];
        }

        $rank = (max(0.0, min(100.0, $p)) / 100.0) * ($count - 1);
        $lower = (int) floor($rank);
        $upper = (int) ceil($rank);
        $fraction = $rank - $lower;

        return $numeric[$lower] + (($numeric[$upper] - $numeric[$lower]) * $fraction);
    }

    private function drinkPairSimilarity(Drink $left, Drink $right, EmbeddingService $embeddingService): float
    {
        $leftVec = is_array($left->description_embedding) ? $left->description_embedding : [];
        $rightVec = is_array($right->description_embedding) ? $right->description_embedding : [];

        if ($leftVec !== [] && count($leftVec) === count($rightVec)) {
            return max(0.0, min(1.0, $embeddingService->cosineSimilarity($leftVec, $rightVec)));
        }

        $sameCategory = mb_strtolower((string) $left->category, 'UTF-8')
            === mb_strtolower((string) $right->category, 'UTF-8')
            ? 0.60
            : 0.0;

        $leftTags = array_values(array_unique(array_filter($left->tags ?? [])));
        $rightTags = array_values(array_unique(array_filter($right->tags ?? [])));
        $union = array_unique(array_merge($leftTags, $rightTags));
        $jaccard = $union === [] ? 0.0 : count(array_intersect($leftTags, $rightTags)) / count($union);

        return min(1.0, $sameCategory + (0.40 * $jaccard));
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return list<int>
     */
    private function topKUniqueInts(array $ids, int $k): array
    {
        if ($k <= 0) {
            return [];
        }

        return array_slice($this->uniqueInts($ids), 0, $k);
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return list<int>
     */
    private function uniqueInts(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }
}
