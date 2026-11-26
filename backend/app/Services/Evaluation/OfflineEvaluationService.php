<?php

namespace App\Services\Evaluation;

use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\Rating;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\DrinkAllergyFilterService;
use App\Services\EmbeddingService;
use App\Services\Recommendation\ContextPopularityService;
use App\Services\Recommendation\DiversityRanker;
use App\Services\Recommendation\HybridScoringService;
use App\Services\RecommendationReranker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

class OfflineEvaluationService
{
    public const VALID_MODELS = ['popular', 'rule', 'semantic', 'hybrid', 'hybrid_llm'];

    public const MODEL_LABELS = [
        'popular' => 'M1: Global Popularity',
        'rule' => 'M2: Rule-based Context',
        'semantic' => 'M3: Semantic Only',
        'hybrid' => 'M4: Hybrid Multi-Signal',
        'hybrid_llm' => 'M5: Hybrid + LLM Re-rank',
    ];

    public function __construct(
        private readonly EmbeddingService $embeddingService,
        private readonly DrinkAllergyFilterService $allergyFilterService,
        private readonly DiversityRanker $diversityRanker,
        private readonly HybridScoringService $hybridScoringService,
        private readonly ContextPopularityService $contextPopularityService,
        private readonly RecommendationReranker $reranker,
        private readonly RankingMetricsService $metricsService,
    ) {}

    /**
     * @param  array{
     *     models?: list<string>,
     *     k?: int,
     *     min_orders?: int,
     *     train_ratio?: float,
     *     llm_sample?: int,
     *     source?: string,
     *     seed?: int
     * }  $options
     * @return array<string, mixed>
     */
    public function evaluate(array $options = []): array
    {
        $models = array_values(array_intersect(
            $options['models'] ?? self::VALID_MODELS,
            self::VALID_MODELS,
        ));
        if ($models === []) {
            $models = self::VALID_MODELS;
        }

        $k = max(1, (int) ($options['k'] ?? 5));
        $minOrders = max(2, (int) ($options['min_orders'] ?? 4));
        $trainRatio = max(0.5, min(0.95, (float) ($options['train_ratio'] ?? 0.8)));
        $llmSample = max(0, (int) ($options['llm_sample'] ?? 30));
        $source = (string) ($options['source'] ?? 'all');
        $seed = (int) ($options['seed'] ?? 42);

        $catalog = Drink::query()->available()->orderBy('id')->get();
        $catalogById = $catalog->keyBy('id');
        $catalogSize = $catalog->count();

        if ($catalog->isEmpty()) {
            return $this->emptyReport($models, $k, $minOrders, $trainRatio, $source);
        }

        $usersQuery = User::query()->with('preference');
        if ($source === 'benchmark') {
            $usersQuery->where('email', 'like', '%@benchmark.smartdrink.local');
        } elseif ($source === 'real') {
            $usersQuery
                ->where('email', 'not like', '%@benchmark.smartdrink.local')
                ->where('email', 'not like', '%@demo.smartdrink.local');
        }

        $users = $usersQuery->orderBy('id')->get()->keyBy('id');
        if ($users->isEmpty()) {
            return $this->emptyReport($models, $k, $minOrders, $trainRatio, $source);
        }

        $doneOrders = Order::query()
            ->where('status', OrderStatus::Done->value)
            ->whereIn('user_id', $users->keys()->all())
            ->with('items:id,order_id,drink_id,quantity')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        $ratingsByOrderId = Rating::query()
            ->whereIn('user_id', $users->keys()->all())
            ->get(['user_id', 'order_id', 'drink_id', 'rating'])
            ->groupBy('order_id');

        $trainOrders = collect();
        /** @var array<int, array<int, Order>> $userTrainOrders */
        $userTrainOrders = [];
        /** @var array<int, array<int, int>> $userTrainOrderIds */
        $userTrainOrderIds = [];
        /** @var array<int, array<string, mixed>> $testCases */
        $testCases = [];

        foreach ($doneOrders as $userId => $userOrders) {
            if ($userOrders->count() < $minOrders) {
                continue;
            }

            /** @var User|null $user */
            $user = $users->get((int) $userId);
            if ($user === null) {
                continue;
            }

            $total = $userOrders->count();
            $trainCount = min($total - 1, max(1, (int) floor($total * $trainRatio)));
            $trainSlice = $userOrders->slice(0, $trainCount)->values();
            $testSlice = $userOrders->slice($trainCount)->values();

            $userTrainOrders[(int) $userId] = $trainSlice->all();
            $userTrainOrderIds[(int) $userId] = $trainSlice->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            foreach ($trainSlice as $order) {
                $trainOrders->push($order);
            }

            foreach ($testSlice as $order) {
                $groundTruthIds = $order->items
                    ->pluck('drink_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->filter(fn (int $id): bool => $catalogById->has($id))
                    ->unique()
                    ->values()
                    ->all();

                if ($groundTruthIds === []) {
                    continue;
                }

                $snapshot = is_array($order->context_snapshot) ? $order->context_snapshot : [];
                $timezone = (string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh');
                $hour = isset($snapshot['hour']) && is_numeric($snapshot['hour'])
                    ? (int) $snapshot['hour']
                    : (int) ($order->created_at?->copy()->timezone($timezone)->format('G') ?? 12);

                $testCases[] = [
                    'user' => $user,
                    'preference' => $user->preference,
                    'order' => $order,
                    'order_timestamp' => $order->created_at ?? now(),
                    'context' => [
                        'hour' => $hour,
                        'weather' => $snapshot['weather'] ?? null,
                        'temperature' => $snapshot['temperature'] ?? null,
                        'occasion' => $snapshot['occasion'] ?? null,
                    ],
                    'ground_truth_ids' => $groundTruthIds,
                ];
            }
        }

        if ($testCases === []) {
            return $this->emptyReport($models, $k, $minOrders, $trainRatio, $source);
        }

        $trainState = $this->buildTrainState($catalog, $trainOrders, $userTrainOrders, $userTrainOrderIds, $ratingsByOrderId, $users);

        $llmSampleIndexes = $this->selectDeterministicSampleIndexes(count($testCases), $llmSample, $seed);
        $llmSampleSet = array_flip($llmSampleIndexes);

        $results = [];
        foreach ($models as $modelKey) {
            $results[$modelKey] = $this->evaluateModel(
                $modelKey,
                $catalog,
                $catalogById,
                $catalogSize,
                $testCases,
                $trainState,
                $k,
                $modelKey === 'hybrid_llm' ? $llmSampleSet : null,
            );
        }

        $markdownTable = $this->buildMarkdownTable($results, $k);

        return [
            'meta' => [
                'evaluated_at' => now()->toIso8601String(),
                'source' => $source,
                'k' => $k,
                'min_orders' => $minOrders,
                'train_ratio' => $trainRatio,
                'llm_sample_requested' => $llmSample,
                'seed' => $seed,
                'catalog_size' => $catalogSize,
                'eligible_users' => count($userTrainOrders),
                'train_orders' => $trainOrders->count(),
                'test_cases' => count($testCases),
                'zero_leakage' => true,
            ],
            'models' => $results,
            'markdown_table' => $markdownTable,
        ];
    }

    /**
     * Build 100% leak-free signals exclusively from the Train split.
     *
     * @param  Collection<int, Drink>  $catalog
     * @param  Collection<int, Order>  $trainOrders
     * @param  array<int, array<int, Order>>  $userTrainOrders
     * @param  array<int, array<int, int>>  $userTrainOrderIds
     * @param  Collection<int, Collection<int, Rating>>  $ratingsByOrderId
     * @param  Collection<int, User>  $users
     * @return array<string, mixed>
     */
    private function buildTrainState(
        Collection $catalog,
        Collection $trainOrders,
        array $userTrainOrders,
        array $userTrainOrderIds,
        Collection $ratingsByOrderId,
        Collection $users,
    ): array {
        /** @var array<int, int> $globalQty */
        $globalQty = [];
        /** @var array<int, array<int, true>> $baskets */
        $baskets = [];
        /** @var array<string, array<int, Order>> $contextOrders */
        $contextOrders = [];
        $timezone = (string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh');

        foreach ($trainOrders as $order) {
            $snapshot = is_array($order->context_snapshot) ? $order->context_snapshot : [];
            $hour = isset($snapshot['hour']) && is_numeric($snapshot['hour'])
                ? (int) $snapshot['hour']
                : (int) ($order->created_at?->copy()->timezone($timezone)->format('G') ?? 12);
            $timeSlot = $this->contextPopularityService->resolveTimeSlot($hour);
            $tempBucket = $this->contextPopularityService->resolveTempBucket($snapshot['temperature'] ?? null);
            $contextOrders["{$timeSlot}|{$tempBucket}"][] = $order;

            $userId = (int) $order->user_id;
            foreach ($order->items as $item) {
                $drinkId = (int) $item->drink_id;
                $qty = max(1, (int) $item->quantity);
                $globalQty[$drinkId] = ($globalQty[$drinkId] ?? 0) + $qty;
                $baskets[$userId][$drinkId] = true;
            }
        }

        // Train-only Item-Item co-occurrence matrix.
        $alphaCf = (float) config('recommendation.collaborative.smoothing_alpha', 3.0);
        $topK = max(1, (int) config('recommendation.collaborative.top_k_per_drink', 20));
        /** @var array<int, int> $drinkCounts */
        $drinkCounts = [];
        /** @var array<int, array<int, int>> $coCounts */
        $coCounts = [];

        foreach ($baskets as $drinkSet) {
            $drinkIds = array_keys($drinkSet);
            sort($drinkIds);
            $count = count($drinkIds);
            foreach ($drinkIds as $drinkId) {
                $drinkCounts[$drinkId] = ($drinkCounts[$drinkId] ?? 0) + 1;
            }
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $a = $drinkIds[$i];
                    $b = $drinkIds[$j];
                    $coCounts[$a][$b] = ($coCounts[$a][$b] ?? 0) + 1;
                    $coCounts[$b][$a] = ($coCounts[$b][$a] ?? 0) + 1;
                }
            }
        }

        /** @var array<int, array<int, float>> $itemSimilarities */
        $itemSimilarities = [];
        foreach ($coCounts as $drinkId => $neighbors) {
            $scored = [];
            $countA = $drinkCounts[$drinkId] ?? 0;
            foreach ($neighbors as $similarId => $coCount) {
                $countB = $drinkCounts[$similarId] ?? 0;
                $denom = sqrt(($countA * $countB) + $alphaCf);
                if ($denom > 0.0) {
                    $scored[] = ['id' => $similarId, 'score' => min(1.0, $coCount / $denom)];
                }
            }
            usort($scored, static fn (array $l, array $r): int => $r['score'] <=> $l['score'] ?: $l['id'] <=> $r['id']);
            foreach (array_slice($scored, 0, $topK) as $entry) {
                $itemSimilarities[$drinkId][$entry['id']] = round($entry['score'], 4);
            }
        }

        // Train-only Context Popularity buckets.
        $minBucketOrders = (int) config('recommendation.context_popularity.min_bucket_orders', 10);
        $alphaLaplace = (float) config('recommendation.context_popularity.laplace_alpha', 1.0);
        $catalogCount = max(1, $catalog->count());
        /** @var array<string, array{order_count: int, baseline: float, scores: array<int, float>}> $contextBuckets */
        $contextBuckets = [];

        foreach (ContextPopularityService::TIME_SLOTS as $slot) {
            foreach (ContextPopularityService::TEMP_BUCKETS as $tempBucket) {
                $bucketKey = "{$slot}|{$tempBucket}";
                $bucketList = $contextOrders[$bucketKey] ?? [];
                $sourceOrders = count($bucketList) >= $minBucketOrders ? $bucketList : $trainOrders->all();
                $contextBuckets[$bucketKey] = $this->computeBucketScores($sourceOrders, $alphaLaplace, $catalogCount);
            }
        }

        // Train-only Bayesian global rating + per-user rating stats.
        /** @var array<int, array{sum: float, count: int}> $drinkRatingStats */
        $drinkRatingStats = [];
        $allRatingSum = 0.0;
        $allRatingCount = 0;
        /** @var array<int, int> $userTrainRatingCounts */
        $userTrainRatingCounts = [];
        /** @var array<int, list<int>> $userHighRated */
        $userHighRated = [];
        /** @var array<int, array<int, int>> $userLowRated */
        $userLowRated = [];

        foreach ($userTrainOrderIds as $userId => $trainIds) {
            $userTrainRatingCounts[$userId] = 0;
            $userHighRated[$userId] = [];
            $userLowRated[$userId] = [];

            foreach ($trainIds as $orderId) {
                $orderRatings = $ratingsByOrderId->get($orderId, collect());
                foreach ($orderRatings as $rating) {
                    $score = (int) $rating->rating;
                    $drinkId = (int) $rating->drink_id;

                    $drinkRatingStats[$drinkId]['sum'] = ($drinkRatingStats[$drinkId]['sum'] ?? 0.0) + $score;
                    $drinkRatingStats[$drinkId]['count'] = ($drinkRatingStats[$drinkId]['count'] ?? 0) + 1;
                    $allRatingSum += $score;
                    $allRatingCount++;

                    $userTrainRatingCounts[$userId]++;
                    if ($score >= 4) {
                        $userHighRated[$userId][$drinkId] = true;
                    } elseif ($score <= 2) {
                        $existing = $userLowRated[$userId][$drinkId] ?? 5;
                        $userLowRated[$userId][$drinkId] = min($existing, $score);
                    }
                }
            }
        }

        $mBayes = (float) config('recommendation.rating.bayesian_m', 5.0);
        $defaultMean = (float) config('recommendation.rating.default_global_mean', 4.0);
        $cGlobal = $allRatingCount > 0 ? ($allRatingSum / $allRatingCount) : $defaultMean;
        /** @var array<int, float> $globalBayesianRatings */
        $globalBayesianRatings = [];
        foreach ($catalog as $drink) {
            $stat = $drinkRatingStats[$drink->id] ?? ['sum' => 0.0, 'count' => 0];
            $v = $stat['count'];
            $rBar = $v > 0 ? ($stat['sum'] / $v) : $cGlobal;
            $bayesian = (($v * $rBar) + ($mBayes * $cGlobal)) / ($v + $mBayes);
            $globalBayesianRatings[$drink->id] = max(0.0, min(1.0, $bayesian / 5.0));
        }

        // Train-only per-user history, last ordered timestamps, and leak-free semantic centroid vector.
        $catalogById = $catalog->keyBy('id');
        /** @var array<int, array<int, Carbon>> $userLastOrderedAt */
        $userLastOrderedAt = [];
        /** @var array<int, float[]> $userProfileVectors */
        $userProfileVectors = [];

        foreach ($userTrainOrders as $userId => $ordersList) {
            $drinkWeights = [];
            foreach ($ordersList as $order) {
                $orderTime = $order->created_at ?? now();
                foreach ($order->items as $item) {
                    $drinkId = (int) $item->drink_id;
                    $userLastOrderedAt[$userId][$drinkId] = $orderTime;

                    $w = isset($userHighRated[$userId][$drinkId]) ? 1.5
                        : (isset($userLowRated[$userId][$drinkId]) ? -0.25 : 1.0);
                    $drinkWeights[$drinkId] = ($drinkWeights[$drinkId] ?? 0.0) + $w;
                }
            }

            /** @var User|null $user */
            $user = $users->get($userId);
            $preference = $user?->preference;
            $userProfileVectors[$userId] = $this->buildTrainProfileVector(
                $catalog,
                $catalogById,
                $drinkWeights,
                $preference,
            );
        }

        return [
            'global_qty' => $globalQty,
            'max_global_qty' => $globalQty !== [] ? max($globalQty) : 0,
            'item_similarities' => $itemSimilarities,
            'context_buckets' => $contextBuckets,
            'global_bayesian_ratings' => $globalBayesianRatings,
            'user_train_orders' => $userTrainOrders,
            'user_train_rating_counts' => $userTrainRatingCounts,
            'user_high_rated' => array_map('array_keys', $userHighRated),
            'user_low_rated' => $userLowRated,
            'user_last_ordered_at' => $userLastOrderedAt,
            'user_profile_vectors' => $userProfileVectors,
        ];
    }

    /**
     * @param  array<int, Order>  $sourceOrders
     * @return array{order_count: int, baseline: float, scores: array<int, float>}
     */
    private function computeBucketScores(array $sourceOrders, float $alpha, int $catalogSize): array
    {
        if ($sourceOrders === []) {
            return ['order_count' => 0, 'baseline' => 0.0, 'scores' => []];
        }

        $quantities = [];
        $totalQty = 0;
        foreach ($sourceOrders as $order) {
            foreach ($order->items as $item) {
                $qty = max(1, (int) $item->quantity);
                $quantities[(int) $item->drink_id] = ($quantities[(int) $item->drink_id] ?? 0) + $qty;
                $totalQty += $qty;
            }
        }

        if ($totalQty === 0) {
            return ['order_count' => 0, 'baseline' => 0.0, 'scores' => []];
        }

        $effectiveSize = max(count($quantities), $catalogSize, 1);
        $denom = $totalQty + ($alpha * $effectiveSize);
        $maxSmoothed = (max($quantities) + $alpha) / $denom;
        $baseline = $maxSmoothed > 0.0 ? round(($alpha / $denom) / $maxSmoothed, 4) : 0.0;

        $scores = [];
        foreach ($quantities as $drinkId => $qty) {
            $smoothed = ($qty + $alpha) / $denom;
            $scores[$drinkId] = $maxSmoothed > 0.0 ? round($smoothed / $maxSmoothed, 4) : 0.0;
        }

        return [
            'order_count' => count($sourceOrders),
            'baseline' => $baseline,
            'scores' => $scores,
        ];
    }

    /**
     * @param  Collection<int, Drink>  $catalog
     * @param  Collection<int, Drink>  $catalogById
     * @param  array<int, float>  $drinkWeights
     * @return float[]
     */
    private function buildTrainProfileVector(
        Collection $catalog,
        Collection $catalogById,
        array $drinkWeights,
        ?UserPreference $preference,
    ): array {
        $acc = [];
        $dim = null;

        foreach ($drinkWeights as $drinkId => $weight) {
            /** @var Drink|null $drink */
            $drink = $catalogById->get($drinkId);
            $vec = is_array($drink?->description_embedding) ? $drink->description_embedding : [];
            if ($vec === []) {
                continue;
            }
            $dim ??= count($vec);
            if (count($vec) !== $dim) {
                continue;
            }
            if ($acc === []) {
                $acc = array_fill(0, $dim, 0.0);
            }
            foreach ($vec as $i => $val) {
                $acc[$i] += ((float) $val) * $weight;
            }
        }

        $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
        if ($tasteTags !== []) {
            foreach ($catalog as $drink) {
                if ($this->tagOverlap($tasteTags, $drink->tags ?? []) <= 0.0) {
                    continue;
                }
                $vec = is_array($drink->description_embedding) ? $drink->description_embedding : [];
                if ($vec === []) {
                    continue;
                }
                $dim ??= count($vec);
                if (count($vec) !== $dim) {
                    continue;
                }
                if ($acc === []) {
                    $acc = array_fill(0, $dim, 0.0);
                }
                foreach ($vec as $i => $val) {
                    $acc[$i] += ((float) $val) * 0.35;
                }
            }
        }

        if ($acc === []) {
            return is_array($preference?->profile_embedding) ? $preference->profile_embedding : [];
        }

        $normSq = 0.0;
        foreach ($acc as $v) {
            $normSq += $v * $v;
        }
        $norm = sqrt($normSq);
        if ($norm <= 0.0) {
            return is_array($preference?->profile_embedding) ? $preference->profile_embedding : [];
        }

        return array_map(static fn (float $v): float => $v / $norm, $acc);
    }

    /**
     * @param  Collection<int, Drink>  $catalog
     * @param  Collection<int, Drink>  $catalogById
     * @param  array<int, array<string, mixed>>  $testCases
     * @param  array<string, mixed>  $trainState
     * @param  array<int, int>|null  $sampleIndexSet
     * @return array<string, mixed>
     */
    private function evaluateModel(
        string $modelKey,
        Collection $catalog,
        Collection $catalogById,
        int $catalogSize,
        array $testCases,
        array $trainState,
        int $k,
        ?array $sampleIndexSet,
    ): array {
        $hrSum = 0.0;
        $pSum = 0.0;
        $rSum = 0.0;
        $ndcgSum = 0.0;
        $mrrSum = 0.0;
        $ildSum = 0.0;
        $casesEvaluated = 0;
        $allergyViolatedCases = 0;
        $allRecommendedIds = [];
        $latencies = [];
        $promptTokensTotal = 0;
        $completionTokensTotal = 0;
        $totalCostUsd = 0.0;
        $llmFailures = 0;

        foreach ($testCases as $index => $case) {
            if ($sampleIndexSet !== null && ! isset($sampleIndexSet[$index])) {
                continue;
            }

            $startedAt = hrtime(true);
            $usage = null;

            if ($modelKey === 'hybrid_llm') {
                $hybridTop10 = $this->scoreHybridCandidates($catalog, $case, $trainState);
                $recommendedDrinks = $this->rerankCandidatesWithLlm(
                    $hybridTop10,
                    $case,
                    $catalogById,
                    $k,
                    $usage,
                    $llmFailures,
                );
            } else {
                $recommendedDrinks = $this->recommendOffline(
                    $modelKey,
                    $catalog,
                    $case,
                    $trainState,
                    $k,
                );
            }

            $latencyMs = max(0.01, (hrtime(true) - $startedAt) / 1_000_000);
            $latencies[] = $latencyMs;

            if (is_array($usage)) {
                $promptTokensTotal += (int) ($usage['prompt_tokens'] ?? 0);
                $completionTokensTotal += (int) ($usage['completion_tokens'] ?? 0);
                $totalCostUsd += (float) ($usage['estimated_cost_usd'] ?? 0.0);
            }

            $recommendedIds = array_map(static fn (Drink $d): int => $d->id, $recommendedDrinks);
            $groundTruthIds = $case['ground_truth_ids'];
            /** @var UserPreference|null $preference */
            $preference = $case['preference'];

            $hrSum += $this->metricsService->hitRateAtK($recommendedIds, $groundTruthIds, $k);
            $pSum += $this->metricsService->precisionAtK($recommendedIds, $groundTruthIds, $k);
            $rSum += $this->metricsService->recallAtK($recommendedIds, $groundTruthIds, $k);
            $ndcgSum += $this->metricsService->ndcgAtK($recommendedIds, $groundTruthIds, $k);
            $mrrSum += $this->metricsService->mrr($recommendedIds, $groundTruthIds, $k);
            $ildSum += $this->metricsService->intraListDiversity($recommendedDrinks, $this->embeddingService);

            $violated = false;
            foreach ($recommendedDrinks as $drink) {
                if ($this->allergyFilterService->violates($drink, $preference)) {
                    $violated = true;
                    break;
                }
            }
            if ($violated) {
                $allergyViolatedCases++;
            }

            foreach ($recommendedIds as $id) {
                $allRecommendedIds[] = $id;
            }
            $casesEvaluated++;
        }

        $n = max(1, $casesEvaluated);
        $avgCost = $casesEvaluated > 0 ? ($totalCostUsd / $casesEvaluated) : 0.0;

        return [
            'model' => $modelKey,
            'label' => self::MODEL_LABELS[$modelKey] ?? $modelKey,
            'cases_evaluated' => $casesEvaluated,
            'sampled' => $sampleIndexSet !== null,
            'hr_at_k' => round($hrSum / $n, 4),
            'precision_at_k' => round($pSum / $n, 4),
            'recall_at_k' => round($rSum / $n, 4),
            'ndcg_at_k' => round($ndcgSum / $n, 4),
            'mrr' => round($mrrSum / $n, 4),
            'ild_at_k' => round($ildSum / $n, 4),
            'catalog_coverage_percent' => round($this->metricsService->catalogCoverage($allRecommendedIds, $catalogSize), 2),
            'allergy_violation_rate_percent' => round(($allergyViolatedCases / $n) * 100.0, 2),
            'latency_p50_ms' => round($this->metricsService->percentile($latencies, 50.0), 2),
            'latency_p95_ms' => round($this->metricsService->percentile($latencies, 95.0), 2),
            'total_prompt_tokens' => $promptTokensTotal,
            'total_completion_tokens' => $completionTokensTotal,
            'total_cost_usd' => round($totalCostUsd, 6),
            'estimated_cost_per_1k_usd' => round($avgCost * 1000.0, 4),
            'llm_failures' => $llmFailures,
        ];
    }

    /**
     * @param  Collection<int, Drink>  $catalog
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $trainState
     * @return list<Drink>
     */
    private function recommendOffline(
        string $modelKey,
        Collection $catalog,
        array $case,
        array $trainState,
        int $k,
    ): array {
        /** @var User $user */
        $user = $case['user'];
        /** @var UserPreference|null $preference */
        $preference = $case['preference'];
        $context = $case['context'];

        if ($modelKey === 'popular') {
            $globalQty = $trainState['global_qty'];

            return $catalog
                ->sort(static function (Drink $a, Drink $b) use ($globalQty): int {
                    $qtyDiff = ($globalQty[$b->id] ?? 0) <=> ($globalQty[$a->id] ?? 0);
                    if ($qtyDiff !== 0) {
                        return $qtyDiff;
                    }
                    $bestA = in_array('best_seller', $a->tags ?? [], true) ? 1 : 0;
                    $bestB = in_array('best_seller', $b->tags ?? [], true) ? 1 : 0;

                    return ($bestB <=> $bestA) ?: ($a->id <=> $b->id);
                })
                ->take($k)
                ->values()
                ->all();
        }

        if ($modelKey === 'rule') {
            $pool = $this->temperatureFilter($catalog, $context['temperature'] ?? null);
            $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
            $tempBucket = $this->contextPopularityService->resolveTempBucket($context['temperature'] ?? null);

            return $pool
                ->map(function (Drink $drink) use ($tasteTags, $tempBucket): array {
                    $tagScore = $this->tagOverlap($tasteTags, $drink->tags ?? []);
                    $tempScore = $this->temperatureAlignment($drink, $tempBucket);
                    $bestBonus = in_array('best_seller', $drink->tags ?? [], true) ? 0.10 : 0.0;

                    return [
                        'drink' => $drink,
                        'score' => (0.60 * $tagScore) + (0.30 * $tempScore) + $bestBonus,
                    ];
                })
                ->sort(static fn (array $l, array $r): int => $r['score'] <=> $l['score'] ?: $l['drink']->id <=> $r['drink']->id)
                ->take($k)
                ->pluck('drink')
                ->values()
                ->all();
        }

        // Strict Allergy Filter enforced for M3 (semantic), M4 (hybrid), and M5 (hybrid_llm).
        $safeDrinks = $this->allergyFilterService->filter($catalog, $preference)['safe'];
        if ($safeDrinks->isEmpty()) {
            return [];
        }

        if ($modelKey === 'semantic') {
            $pool = $this->temperatureFilter($safeDrinks, $context['temperature'] ?? null);
            $profileVector = $trainState['user_profile_vectors'][$user->id] ?? [];
            $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
            $hasVec = $profileVector !== [] && $pool->contains(
                static fn (Drink $d): bool => is_array($d->description_embedding)
                    && count($d->description_embedding) === count($profileVector),
            );

            return $pool
                ->map(function (Drink $drink) use ($profileVector, $tasteTags, $hasVec): array {
                    $score = $hasVec
                        ? max(0.0, $this->embeddingService->cosineSimilarity($profileVector, $drink->description_embedding ?? []))
                        : $this->tagOverlap($tasteTags, $drink->tags ?? []);

                    return ['drink' => $drink, 'score' => $score];
                })
                ->sort(static fn (array $l, array $r): int => $r['score'] <=> $l['score'] ?: $l['drink']->id <=> $r['drink']->id)
                ->take($k)
                ->pluck('drink')
                ->values()
                ->all();
        }

        // M4: Hybrid Multi-Signal (No LLM)
        return $this->scoreHybridCandidates($catalog, $case, $trainState)
            ->take($k)
            ->pluck('drink')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Drink>  $catalog
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $trainState
     * @return Collection<int, array<string, mixed>>
     */
    private function scoreHybridCandidates(Collection $catalog, array $case, array $trainState): Collection
    {
        /** @var User $user */
        $user = $case['user'];
        /** @var UserPreference|null $preference */
        $preference = $case['preference'];
        $context = $case['context'];
        /** @var Carbon $orderTimestamp */
        $orderTimestamp = $case['order_timestamp'];

        $safeDrinks = $this->allergyFilterService->filter($catalog, $preference)['safe'];
        if ($safeDrinks->isEmpty()) {
            return collect();
        }

        $pool = $this->temperatureFilter($safeDrinks, $context['temperature'] ?? null);
        $profileVector = $trainState['user_profile_vectors'][$user->id] ?? [];
        $hasSemantic = $profileVector !== [] && $pool->contains(
            static fn (Drink $d): bool => is_array($d->description_embedding)
                && count($d->description_embedding) === count($profileVector),
        );

        $trainOrderCount = count($trainState['user_train_orders'][$user->id] ?? []);
        $trainRatingCount = (int) ($trainState['user_train_rating_counts'][$user->id] ?? 0);

        $virtualPref = $preference !== null ? clone $preference : new UserPreference;
        $virtualPref->profile_embedding = $profileVector;
        $tier = $this->hybridScoringService->resolveUserTier($virtualPref, $trainOrderCount, $trainRatingCount);
        $weights = $this->hybridScoringService->weightsForTier($tier);

        $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
        $timeSlot = $this->contextPopularityService->resolveTimeSlot((int) ($context['hour'] ?? 12));
        $tempBucket = $this->contextPopularityService->resolveTempBucket($context['temperature'] ?? null);
        $bucketData = $trainState['context_buckets']["{$timeSlot}|{$tempBucket}"] ?? ['order_count' => 0, 'baseline' => 0.0, 'scores' => []];

        $userLastOrdered = $trainState['user_last_ordered_at'][$user->id] ?? [];
        $lambdaDecay = (float) config('recommendation.collaborative.time_decay_lambda', 0.05);
        $itemSimilarities = $trainState['item_similarities'];

        // Train-only CF score relative to test order timestamp.
        $cfScores = [];
        if ($weights['collaborative'] > 0.0 && $userLastOrdered !== []) {
            foreach ($userLastOrdered as $sourceDrinkId => $lastTime) {
                $deltaDays = max(0.0, $lastTime->diffInSeconds($orderTimestamp, false) / 86400);
                $decay = exp(-$lambdaDecay * $deltaDays);
                foreach ($itemSimilarities[$sourceDrinkId] ?? [] as $targetDrinkId => $simScore) {
                    $weighted = min(1.0, $decay * $simScore);
                    if (! isset($cfScores[$targetDrinkId]) || $weighted > $cfScores[$targetDrinkId]) {
                        $cfScores[$targetDrinkId] = $weighted;
                    }
                }
            }
        }

        $highRatedIds = $trainState['user_high_rated'][$user->id] ?? [];
        $lowRatedMap = $trainState['user_low_rated'][$user->id] ?? [];
        $globalRatings = $trainState['global_bayesian_ratings'];
        $personalHighBonus = (float) config('recommendation.rating.personal_high_bonus', 0.25);

        $applyNovelty = $pool->count() >= (int) config('recommendation.penalties.novelty_min_candidates', 8);
        $noveltyPenaltyVal = (float) config('recommendation.penalties.recent_24h_novelty', 0.10);
        $recent24hCutoff = $orderTimestamp->copy()->subHours(24);
        $recent24hIds = [];
        if ($applyNovelty) {
            foreach ($userLastOrdered as $drinkId => $lastTime) {
                if ($lastTime->gte($recent24hCutoff) && $lastTime->lte($orderTimestamp)) {
                    $recent24hIds[] = (int) $drinkId;
                }
            }
        }

        $scored = $pool->map(function (Drink $drink) use (
            $profileVector,
            $tasteTags,
            $hasSemantic,
            $cfScores,
            $bucketData,
            $tempBucket,
            $globalRatings,
            $highRatedIds,
            $lowRatedMap,
            $recent24hIds,
            $weights,
            $personalHighBonus,
            $noveltyPenaltyVal,
        ): array {
            $semantic = $hasSemantic
                ? max(0.0, $this->embeddingService->cosineSimilarity($profileVector, $drink->description_embedding ?? []))
                : $this->tagOverlap($tasteTags, $drink->tags ?? []);
            $collaborative = (float) ($cfScores[$drink->id] ?? 0.0);

            $tempMatch = $this->temperatureAlignment($drink, $tempBucket);
            $hasBucketHistory = ($bucketData['order_count'] ?? 0) > 0;
            $contextPop = $hasBucketHistory
                ? (0.65 * (float) ($bucketData['scores'][$drink->id] ?? $bucketData['baseline'] ?? 0.0)) + (0.35 * $tempMatch)
                : $tempMatch + (in_array('best_seller', $drink->tags ?? [], true) ? 0.15 : 0.0);
            $contextPop = max(0.0, min(1.0, $contextPop));

            $rating = min(
                1.0,
                (float) ($globalRatings[$drink->id] ?? 0.8) + (in_array($drink->id, $highRatedIds, true) ? $personalHighBonus : 0.0),
            );

            $lowRating = $lowRatedMap[$drink->id] ?? null;
            $negPenalty = match ($lowRating) {
                1 => (float) config('recommendation.penalties.one_star', 0.35),
                2 => (float) config('recommendation.penalties.two_star', 0.20),
                default => 0.0,
            };
            $novPenalty = in_array($drink->id, $recent24hIds, true) ? $noveltyPenaltyVal : 0.0;

            $total = ($weights['semantic'] * $semantic)
                + ($weights['collaborative'] * $collaborative)
                + ($weights['context_popularity'] * $contextPop)
                + ($weights['rating'] * $rating)
                - ($negPenalty + $novPenalty);

            return [
                'drink' => $drink,
                'drink_id' => $drink->id,
                'name' => $drink->name,
                'category' => $drink->category,
                'tags' => $drink->tags ?? [],
                'temperature_type' => $drink->temperature_type->value,
                'low_rated' => $negPenalty > 0.0,
                'score' => round(max(0.0, min(1.0, $total)), 4),
            ];
        })
            ->sort(static fn (array $l, array $r): int => $r['score'] <=> $l['score'] ?: $l['drink_id'] <=> $r['drink_id'])
            ->values();

        return $this->diversityRanker->select($scored);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $hybridTop10
     * @param  array<string, mixed>  $case
     * @param  Collection<int, Drink>  $catalogById
     * @return list<Drink>
     */
    private function rerankCandidatesWithLlm(
        Collection $hybridTop10,
        array $case,
        Collection $catalogById,
        int $k,
        ?array &$usage,
        int &$llmFailures,
    ): array {
        if ($hybridTop10->isEmpty()) {
            return [];
        }

        /** @var UserPreference|null $preference */
        $preference = $case['preference'];
        $context = $case['context'];

        try {
            $llmResult = $this->reranker->rerank(
                $hybridTop10->all(),
                $context,
                array_values(array_filter($preference?->taste_tags ?? [])),
                [
                    'sugar_level_default' => $preference?->sugar_level_default?->value,
                ],
            );
        } catch (Throwable) {
            $llmFailures++;

            return $hybridTop10->take($k)->pluck('drink')->values()->all();
        }

        if ($llmResult === null) {
            return $hybridTop10->take($k)->pluck('drink')->values()->all();
        }

        $usage = $llmResult['usage'] ?? null;
        $byId = $hybridTop10->keyBy('drink_id');
        $selected = [];

        foreach ($llmResult['recommendations'] ?? [] as $item) {
            $id = filter_var($item['drink_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || ! $byId->has($id) || ! $catalogById->has($id)) {
                continue;
            }
            $drink = $catalogById->get($id);
            if ($drink === null || in_array($drink, $selected, true)) {
                continue;
            }
            $selected[] = $drink;
            if (count($selected) === $k) {
                break;
            }
        }

        foreach ($hybridTop10 as $candidate) {
            if (count($selected) === $k) {
                break;
            }
            $drink = $candidate['drink'];
            if (! in_array($drink, $selected, true)) {
                $selected[] = $drink;
            }
        }

        return $selected;
    }

    /**
     * @return list<int>
     */
    private function selectDeterministicSampleIndexes(int $totalCases, int $sampleSize, int $seed): array
    {
        if ($totalCases === 0 || $sampleSize <= 0) {
            return [];
        }
        if ($sampleSize >= $totalCases) {
            return range(0, $totalCases - 1);
        }

        $indexes = range(0, $totalCases - 1);
        usort($indexes, static function (int $a, int $b) use ($seed): int {
            $hashA = sprintf('%u', crc32("{$seed}:{$a}"));
            $hashB = sprintf('%u', crc32("{$seed}:{$b}"));

            return $hashA <=> $hashB ?: $a <=> $b;
        });

        return array_slice($indexes, 0, $sampleSize);
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @return Collection<int, Drink>
     */
    private function temperatureFilter(Collection $drinks, mixed $temperature): Collection
    {
        if (! is_numeric($temperature)) {
            return $drinks;
        }

        $preferred = match (true) {
            (float) $temperature >= 28 => TemperatureType::Cold,
            (float) $temperature <= 22 => TemperatureType::Hot,
            default => null,
        };

        if ($preferred === null) {
            return $drinks;
        }

        $filtered = $drinks->filter(
            fn (Drink $drink): bool => in_array($drink->temperature_type, [$preferred, TemperatureType::Both], true),
        );

        return $filtered->count() >= 5 ? $filtered->values() : $drinks;
    }

    private function temperatureAlignment(Drink $drink, string $tempBucket): float
    {
        return match ($tempBucket) {
            'cold' => match ($drink->temperature_type) {
                TemperatureType::Hot => 1.00,
                TemperatureType::Both => 0.85,
                TemperatureType::Cold => 0.25,
            },
            'hot' => match ($drink->temperature_type) {
                TemperatureType::Cold => 1.00,
                TemperatureType::Both => 0.85,
                TemperatureType::Hot => 0.15,
            },
            default => 0.60,
        };
    }

    /**
     * @param  list<string>  $userTags
     * @param  array<int, string>  $drinkTags
     */
    private function tagOverlap(array $userTags, array $drinkTags): float
    {
        if ($userTags === [] || $drinkTags === []) {
            return 0.0;
        }

        $normalizedUser = array_values(array_unique(array_map('strtolower', $userTags)));
        $normalizedDrink = array_values(array_unique(array_map('strtolower', $drinkTags)));

        return min(1.0, count(array_intersect($normalizedUser, $normalizedDrink)) / count($normalizedUser));
    }

    /**
     * @param  array<string, array<string, mixed>>  $results
     */
    private function buildMarkdownTable(array $results, int $k): string
    {
        $lines = [
            "| Mô hình | Cases | HR@{$k} | P@{$k} | R@{$k} | NDCG@{$k} | MRR | ILD@{$k} | Coverage | Allergy Viol. | Latency p50/p95 | Est. Cost/1k |",
            '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|',
        ];

        foreach ($results as $row) {
            $casesLabel = $row['sampled'] ? "{$row['cases_evaluated']}*" : (string) $row['cases_evaluated'];
            $costLabel = $row['estimated_cost_per_1k_usd'] > 0
                ? '$'.number_format((float) $row['estimated_cost_per_1k_usd'], 4)
                : '$0.0000';
            $lines[] = sprintf(
                '| %s | %s | %.4f | %.4f | %.4f | %.4f | %.4f | %.4f | %.2f%% | %.2f%% | %.2f / %.2f ms | %s |',
                $row['label'],
                $casesLabel,
                $row['hr_at_k'],
                $row['precision_at_k'],
                $row['recall_at_k'],
                $row['ndcg_at_k'],
                $row['mrr'],
                $row['ild_at_k'],
                $row['catalog_coverage_percent'],
                $row['allergy_violation_rate_percent'],
                $row['latency_p50_ms'],
                $row['latency_p95_ms'],
                $costLabel,
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $models
     * @return array<string, mixed>
     */
    private function emptyReport(array $models, int $k, int $minOrders, float $trainRatio, string $source): array
    {
        return [
            'meta' => [
                'evaluated_at' => now()->toIso8601String(),
                'source' => $source,
                'k' => $k,
                'min_orders' => $minOrders,
                'train_ratio' => $trainRatio,
                'catalog_size' => 0,
                'eligible_users' => 0,
                'train_orders' => 0,
                'test_cases' => 0,
                'zero_leakage' => true,
                'requested_models' => $models,
            ],
            'models' => [],
            'markdown_table' => '',
        ];
    }
}
