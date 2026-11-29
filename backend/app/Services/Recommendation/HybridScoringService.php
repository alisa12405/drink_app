<?php

namespace App\Services\Recommendation;

use App\Contracts\VectorIndexInterface;
use App\Enums\OrderStatus;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rating;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\DrinkAllergyFilterService;
use App\Services\EmbeddingService;
use Illuminate\Support\Collection;

class HybridScoringService
{
    public function __construct(
        private readonly EmbeddingService $embeddingService,
        private readonly CollaborativeSignalService $collaborativeService,
        private readonly ContextPopularityService $contextPopularityService,
        private readonly DrinkAllergyFilterService $allergyFilterService,
        private readonly VectorIndexInterface $vectorIndex,
    ) {}

    public function resolveUserTier(?UserPreference $preference, int $doneOrderCount, int $ratingCount): string
    {
        $hasEmbedding = is_array($preference?->profile_embedding) && $preference->profile_embedding !== [];
        $warmMinOrders = (int) config('recommendation.tiers.warm_min_orders', 2);
        $activeMinOrders = (int) config('recommendation.tiers.active_min_orders', 5);
        $activeMinRatings = (int) config('recommendation.tiers.active_min_ratings', 3);

        if ($hasEmbedding && ($doneOrderCount >= $activeMinOrders || $ratingCount >= $activeMinRatings)) {
            return 'active';
        }

        if (! $hasEmbedding && $doneOrderCount < $warmMinOrders) {
            return 'cold';
        }

        return 'warm';
    }

    /**
     * Score all allergy-safe candidates with 4 normalized signals + penalties and return score breakdowns.
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $context
     * @return array{
     *     user_tier: string,
     *     weights: array<string, float>,
     *     candidates: Collection<int, array<string, mixed>>
     * }
     */
    public function scoreCandidates(
        User $user,
        ?UserPreference $preference,
        Collection $drinks,
        array $context,
        bool $hasSemanticRanking,
    ): array {
        $shared = $this->collectScoringContext($user, $preference, $drinks, $context, 'recommendation.weights');
        $profileVector = $preference?->profile_embedding ?? [];
        $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
        $semanticScores = $hasSemanticRanking
            ? $this->vectorIndex->scoreCandidates(
                $profileVector,
                $drinks->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
                $this->extractFallbackVectors($drinks),
            )
            : [];

        $candidates = $this->buildScoredCandidates(
            $drinks,
            $shared,
            function (Drink $drink) use ($semanticScores, $tasteTags, $hasSemanticRanking): float {
                return $hasSemanticRanking
                    ? (float) ($semanticScores[$drink->id] ?? 0.0)
                    : $this->tagOverlapScore($tasteTags, $drink->tags ?? []);
            },
        );

        return [
            'user_tier' => $shared['user_tier'],
            'weights' => $shared['weights'],
            'candidates' => $candidates,
        ];
    }

    /**
     * Query-aware multi-signal hybrid scoring for natural-language AI Barista (SPEC-04).
     *
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $constraints
     * @param  float[]|null  $blendedQueryVector
     * @return array{
     *     user_tier: string,
     *     weights: array<string, float>,
     *     candidates: Collection<int, array<string, mixed>>
     * }
     */
    public function scoreCandidatesForQuery(
        User $user,
        ?UserPreference $preference,
        Collection $drinks,
        array $context,
        array $constraints,
        ?array $blendedQueryVector = null,
    ): array {
        $shared = $this->collectScoringContext($user, $preference, $drinks, $context, 'recommendation.barista.weights');
        $semanticQuery = trim((string) ($constraints['semantic_query'] ?? ''));
        $queryTokens = $this->tokenizeVietnamese($semanticQuery);
        $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));
        $vectorDim = is_array($blendedQueryVector) ? count($blendedQueryVector) : 0;
        $semanticScores = ($vectorDim > 0 && is_array($blendedQueryVector))
            ? $this->vectorIndex->scoreCandidates(
                $blendedQueryVector,
                $drinks->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
                $this->extractFallbackVectors($drinks),
            )
            : [];

        $candidates = $this->buildScoredCandidates(
            $drinks,
            $shared,
            function (Drink $drink) use ($semanticScores, $queryTokens, $tasteTags): float {
                if (array_key_exists((int) $drink->id, $semanticScores)) {
                    return (float) $semanticScores[(int) $drink->id];
                }

                return $this->queryKeywordScore($drink, $queryTokens, $tasteTags);
            },
            fn (Drink $drink): float => $this->constraintSoftBonus($drink, $constraints),
        );

        return [
            'user_tier' => $shared['user_tier'],
            'weights' => $shared['weights'],
            'candidates' => $candidates,
        ];
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function collectScoringContext(
        User $user,
        ?UserPreference $preference,
        Collection $drinks,
        array $context,
        string $weightsConfigPrefix,
    ): array {
        $doneOrderCount = Order::query()
            ->where('user_id', $user->id)
            ->where('status', OrderStatus::Done->value)
            ->count();
        $userRatings = Rating::query()
            ->where('user_id', $user->id)
            ->get(['drink_id', 'rating']);

        $userTier = $this->resolveUserTier($preference, $doneOrderCount, $userRatings->count());
        $weights = $this->weightsForTier($userTier, $weightsConfigPrefix);

        $cfScores = $weights['collaborative'] > 0.0
            ? $this->collaborativeService->scoresForUser($user, $drinks)
            : [];
        $ctxScores = $this->contextPopularityService->scoresForContext($drinks, $context);
        $globalRatings = $this->globalBayesianRatingScores($drinks);

        $highRatedIds = $userRatings
            ->where('rating', '>=', 4)
            ->pluck('drink_id')
            ->unique()
            ->all();
        $lowRatedMap = $userRatings
            ->where('rating', '<=', 2)
            ->groupBy('drink_id')
            ->map(static fn (Collection $group): int => (int) $group->min('rating'))
            ->all();

        $applyNovelty = $drinks->count() >= (int) config('recommendation.penalties.novelty_min_candidates', 8);
        $recent24hIds = $applyNovelty
            ? OrderItem::query()
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.user_id', $user->id)
                ->where('orders.status', OrderStatus::Done->value)
                ->where('orders.created_at', '>=', now()->subHours(24))
                ->pluck('order_items.drink_id')
                ->unique()
                ->all()
            : [];

        return [
            'user_tier' => $userTier,
            'weights' => $weights,
            'cfScores' => $cfScores,
            'ctxScores' => $ctxScores,
            'globalRatings' => $globalRatings,
            'highRatedIds' => $highRatedIds,
            'lowRatedMap' => $lowRatedMap,
            'recent24hIds' => $recent24hIds,
            'personalHighBonus' => (float) config('recommendation.rating.personal_high_bonus', 0.25),
            'noveltyPenaltyValue' => (float) config('recommendation.penalties.recent_24h_novelty', 0.10),
        ];
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @param  array<string, mixed>  $shared
     * @param  callable(Drink): float  $semanticResolver
     * @param  (callable(Drink): float)|null  $bonusResolver
     * @return Collection<int, array<string, mixed>>
     */
    private function buildScoredCandidates(
        Collection $drinks,
        array $shared,
        callable $semanticResolver,
        ?callable $bonusResolver = null,
    ): Collection {
        $weights = $shared['weights'];

        return $drinks
            ->map(function (Drink $drink) use ($shared, $weights, $semanticResolver, $bonusResolver): array {
                $semantic = min(1.0, max(0.0, (float) $semanticResolver($drink)));
                $collaborative = (float) ($shared['cfScores'][$drink->id] ?? 0.0);
                $contextPopularity = (float) ($shared['ctxScores'][$drink->id] ?? 0.0);

                $ratingBase = (float) ($shared['globalRatings'][$drink->id] ?? 0.8);
                $rating = min(
                    1.0,
                    $ratingBase + (in_array($drink->id, $shared['highRatedIds'], true) ? $shared['personalHighBonus'] : 0.0),
                );

                $negativePenalty = $this->negativeRatingPenalty($shared['lowRatedMap'][$drink->id] ?? null);
                $noveltyPenalty = in_array($drink->id, $shared['recent24hIds'], true) ? $shared['noveltyPenaltyValue'] : 0.0;
                $totalPenalty = $negativePenalty + $noveltyPenalty;
                $softBonus = $bonusResolver !== null ? (float) $bonusResolver($drink) : 0.0;

                $weightedTotal = ($weights['semantic'] * $semantic)
                    + ($weights['collaborative'] * $collaborative)
                    + ($weights['context_popularity'] * $contextPopularity)
                    + ($weights['rating'] * $rating)
                    + $softBonus
                    - $totalPenalty;

                $finalScore = round(max(0.0, min(1.0, $weightedTotal)), 4);

                return [
                    'drink' => $drink,
                    'drink_id' => $drink->id,
                    'name' => $drink->name,
                    'category' => $drink->category,
                    'tags' => $drink->tags ?? [],
                    'temperature_type' => $drink->temperature_type->value,
                    'low_rated' => $negativePenalty > 0.0,
                    'score' => $finalScore,
                    'score_breakdown' => [
                        'semantic' => round($semantic, 3),
                        'collaborative' => round($collaborative, 3),
                        'context_popularity' => round($contextPopularity, 3),
                        'rating' => round($rating, 3),
                        'penalty' => round($totalPenalty, 3),
                    ],
                ];
            })
            ->sort(static fn (array $left, array $right): int => $right['score'] <=> $left['score']
                ?: $left['drink_id'] <=> $right['drink_id'])
            ->values();
    }

    /**
     * @return list<string>
     */
    private function tokenizeVietnamese(string $text): array
    {
        $normalized = $this->allergyFilterService->normalizeText($text);
        if ($normalized === '') {
            return [];
        }

        $stopWords = ['do', 'uong', 'mon', 'nuoc', 'muon', 'thich', 'can', 'cho', 'duoi', 'tren', 'nay', 'hom', 'khong', 'co', 'va', 'nhung'];
        $tokens = array_filter(
            explode(' ', $normalized),
            static fn (string $token): bool => mb_strlen($token) >= 2 && ! in_array($token, $stopWords, true),
        );

        return array_values(array_unique($tokens));
    }

    /**
     * @param  list<string>  $queryTokens
     * @param  list<string>  $tasteTags
     */
    private function queryKeywordScore(Drink $drink, array $queryTokens, array $tasteTags): float
    {
        $tagScore = $this->tagOverlapScore($tasteTags, $drink->tags ?? []);
        if ($queryTokens === []) {
            return $tagScore;
        }

        $haystack = $this->allergyFilterService->normalizeText(implode(' ', array_filter([
            $drink->name,
            $drink->category,
            $drink->description ?? '',
            $drink->ingredients ?? '',
            implode(' ', $drink->tags ?? []),
        ])));

        $matched = 0;
        foreach ($queryTokens as $token) {
            if (str_contains($haystack, $token)) {
                $matched++;
            }
        }

        $queryOverlap = min(1.0, $matched / max(1, count($queryTokens)));

        return min(1.0, (0.75 * $queryOverlap) + (0.25 * $tagScore));
    }

    /**
     * @param  array<string, mixed>  $constraints
     */
    private function constraintSoftBonus(Drink $drink, array $constraints): float
    {
        $bonus = 0.0;
        $tags = array_map('strtolower', $drink->tags ?? []);
        $allergens = is_array($drink->allergens) ? $drink->allergens : [];

        if (($constraints['caffeine_preference'] ?? null) === 'high') {
            if (in_array('caffeine', $allergens, true) || array_intersect(['coffee', 'matcha', 'ca_phe'], $tags) !== []) {
                $bonus += 0.08;
            }
        }

        $sweetness = $constraints['sweetness_preference'] ?? null;
        if (in_array($sweetness, ['less_sweet', 'no_sugar'], true)) {
            if (array_intersect(['less_sweet', 'no_added_sugar', 'refreshing', 'fresh'], $tags) !== []) {
                $bonus += 0.06;
            }
        } elseif ($sweetness === 'sweet') {
            if (array_intersect(['sweet', 'milky', 'chocolate'], $tags) !== []) {
                $bonus += 0.06;
            }
        }

        return min(0.12, $bonus);
    }

    /**
     * @return array{semantic: float, collaborative: float, context_popularity: float, rating: float}
     */
    public function weightsForTier(string $tier, string $configPrefix = 'recommendation.weights'): array
    {
        $configured = config("{$configPrefix}.{$tier}");
        if (is_array($configured)) {
            return [
                'semantic' => (float) ($configured['semantic'] ?? 0.40),
                'collaborative' => (float) ($configured['collaborative'] ?? 0.20),
                'context_popularity' => (float) ($configured['context_popularity'] ?? 0.25),
                'rating' => (float) ($configured['rating'] ?? 0.15),
            ];
        }

        return [
            'semantic' => 0.40,
            'collaborative' => 0.20,
            'context_popularity' => 0.25,
            'rating' => 0.15,
        ];
    }

    /**
     * @param  list<string>  $tasteTags
     * @param  array<int, string>  $drinkTags
     */
    private function tagOverlapScore(array $tasteTags, array $drinkTags): float
    {
        if ($tasteTags === [] || $drinkTags === []) {
            return 0.0;
        }

        $normalizedUser = array_values(array_unique(array_map('strtolower', $tasteTags)));
        $normalizedDrink = array_values(array_unique(array_map('strtolower', $drinkTags)));
        $matches = count(array_intersect($normalizedUser, $normalizedDrink));

        return min(1.0, $matches / count($normalizedUser));
    }

    /**
     * Global Bayesian Average rating normalized to [0, 1].
     *
     * R_bayes(d) = (v_d * r_bar_d + m * C_global) / (v_d + m)
     *
     * @param  Collection<int, Drink>  $drinks
     * @return array<int, float>
     */
    private function globalBayesianRatingScores(Collection $drinks): array
    {
        $m = (float) config('recommendation.rating.bayesian_m', 5.0);
        $defaultMean = (float) config('recommendation.rating.default_global_mean', 4.0);

        $stats = Rating::query()
            ->selectRaw('drink_id, COUNT(*) as rating_count, AVG(rating) as avg_rating')
            ->groupBy('drink_id')
            ->get()
            ->keyBy('drink_id');

        $globalAvg = Rating::query()->avg('rating');
        $cGlobal = is_numeric($globalAvg) ? (float) $globalAvg : $defaultMean;

        /** @var array<int, float> $scores */
        $scores = [];
        foreach ($drinks as $drink) {
            $row = $stats->get($drink->id);
            $v = $row !== null ? (int) $row->rating_count : 0;
            $rBar = $row !== null ? (float) $row->avg_rating : $cGlobal;

            $bayesian = (($v * $rBar) + ($m * $cGlobal)) / ($v + $m);
            $scores[$drink->id] = max(0.0, min(1.0, $bayesian / 5.0));
        }

        return $scores;
    }

    private function negativeRatingPenalty(?int $rating): float
    {
        return match ($rating) {
            1 => (float) config('recommendation.penalties.one_star', 0.35),
            2 => (float) config('recommendation.penalties.two_star', 0.20),
            default => 0.0,
        };
    }

    /**
     * @param  Collection<int, Drink>  $drinks
     * @return array<int, float[]>
     */
    private function extractFallbackVectors(Collection $drinks): array
    {
        $vectors = [];
        foreach ($drinks as $drink) {
            $vec = $drink->description_embedding;
            if (is_array($vec) && $vec !== []) {
                $vectors[(int) $drink->id] = $vec;
            }
        }

        return $vectors;
    }
}
