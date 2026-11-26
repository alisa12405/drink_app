<?php

namespace App\Services\Recommendation;

use App\Enums\OrderStatus;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rating;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\EmbeddingService;
use Illuminate\Support\Collection;

class HybridScoringService
{
    public function __construct(
        private readonly EmbeddingService $embeddingService,
        private readonly CollaborativeSignalService $collaborativeService,
        private readonly ContextPopularityService $contextPopularityService,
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
        $doneOrderCount = Order::query()
            ->where('user_id', $user->id)
            ->where('status', OrderStatus::Done->value)
            ->count();
        $userRatings = Rating::query()
            ->where('user_id', $user->id)
            ->get(['drink_id', 'rating']);

        $userTier = $this->resolveUserTier($preference, $doneOrderCount, $userRatings->count());
        $weights = $this->weightsForTier($userTier);

        $profileVector = $preference?->profile_embedding ?? [];
        $tasteTags = array_values(array_filter($preference?->taste_tags ?? []));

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

        $personalHighBonus = (float) config('recommendation.rating.personal_high_bonus', 0.25);
        $noveltyPenaltyValue = (float) config('recommendation.penalties.recent_24h_novelty', 0.10);

        $candidates = $drinks
            ->map(function (Drink $drink) use (
                $profileVector,
                $tasteTags,
                $hasSemanticRanking,
                $cfScores,
                $ctxScores,
                $globalRatings,
                $highRatedIds,
                $lowRatedMap,
                $recent24hIds,
                $weights,
                $personalHighBonus,
                $noveltyPenaltyValue,
            ): array {
                $semantic = $hasSemanticRanking
                    ? max(0.0, $this->embeddingService->cosineSimilarity($profileVector, $drink->description_embedding ?? []))
                    : $this->tagOverlapScore($tasteTags, $drink->tags ?? []);
                $collaborative = (float) ($cfScores[$drink->id] ?? 0.0);
                $contextPopularity = (float) ($ctxScores[$drink->id] ?? 0.0);

                $ratingBase = (float) ($globalRatings[$drink->id] ?? 0.8);
                $rating = min(1.0, $ratingBase + (in_array($drink->id, $highRatedIds, true) ? $personalHighBonus : 0.0));

                $negativePenalty = $this->negativeRatingPenalty($lowRatedMap[$drink->id] ?? null);
                $noveltyPenalty = in_array($drink->id, $recent24hIds, true) ? $noveltyPenaltyValue : 0.0;
                $totalPenalty = $negativePenalty + $noveltyPenalty;

                $weightedTotal = ($weights['semantic'] * $semantic)
                    + ($weights['collaborative'] * $collaborative)
                    + ($weights['context_popularity'] * $contextPopularity)
                    + ($weights['rating'] * $rating)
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

        return [
            'user_tier' => $userTier,
            'weights' => $weights,
            'candidates' => $candidates,
        ];
    }

    /**
     * @return array{semantic: float, collaborative: float, context_popularity: float, rating: float}
     */
    public function weightsForTier(string $tier): array
    {
        $configured = config("recommendation.weights.{$tier}");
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
}
