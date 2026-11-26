<?php

namespace App\Services\Recommendation;

use App\Enums\OrderStatus;
use App\Models\Drink;
use App\Models\DrinkSimilarity;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\EmbeddingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CollaborativeSignalService
{
    public function __construct(private readonly EmbeddingService $embeddingService) {}

    /**
     * Recompute the offline Item-Item co-occurrence similarity matrix from completed orders.
     *
     * Formula: sim_item(i, j) = |U_i ∩ U_j| / sqrt(|U_i| * |U_j| + alpha)
     *
     * @return array{baskets_analyzed: int, drinks_processed: int, pairs_stored: int}
     */
    public function recomputeSimilarities(): array
    {
        $alpha = (float) config('recommendation.collaborative.smoothing_alpha', 3.0);
        $topK = max(1, (int) config('recommendation.collaborative.top_k_per_drink', 10));

        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('drinks', 'drinks.id', '=', 'order_items.drink_id')
            ->where('orders.status', OrderStatus::Done->value)
            ->whereNull('drinks.deleted_at')
            ->select(['orders.id as order_id', 'orders.user_id', 'order_items.drink_id'])
            ->get();

        /** @var array<string, array<int, true>> $baskets */
        $baskets = [];
        foreach ($rows as $row) {
            $basketKey = $row->user_id !== null
                ? 'u:'.(int) $row->user_id
                : 'o:'.(int) $row->order_id;
            $baskets[$basketKey][(int) $row->drink_id] = true;
        }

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

        $now = now();
        $records = [];

        foreach ($coCounts as $drinkId => $neighbors) {
            $scored = [];
            $countA = $drinkCounts[$drinkId] ?? 0;

            foreach ($neighbors as $similarId => $coCount) {
                $countB = $drinkCounts[$similarId] ?? 0;
                $denominator = sqrt(($countA * $countB) + $alpha);
                if ($denominator <= 0.0) {
                    continue;
                }

                $score = min(1.0, $coCount / $denominator);
                $scored[] = [
                    'drink_id' => $drinkId,
                    'similar_drink_id' => $similarId,
                    'score' => round($score, 4),
                    'co_order_count' => $coCount,
                    'computed_at' => $now,
                ];
            }

            usort(
                $scored,
                static fn (array $left, array $right): int => $right['score'] <=> $left['score']
                    ?: $right['co_order_count'] <=> $left['co_order_count']
                    ?: $left['similar_drink_id'] <=> $right['similar_drink_id'],
            );

            foreach (array_slice($scored, 0, $topK) as $entry) {
                $records[] = $entry;
            }
        }

        DB::transaction(function () use ($records): void {
            DrinkSimilarity::query()->delete();

            foreach (array_chunk($records, 200) as $chunk) {
                DrinkSimilarity::query()->insert($chunk);
            }
        });

        return [
            'baskets_analyzed' => count($baskets),
            'drinks_processed' => count($drinkCounts),
            'pairs_stored' => count($records),
        ];
    }

    /**
     * Compute time-decayed collaborative co-occurrence scores S_cf(u, d) in [0, 1].
     *
     * @param  Collection<int, Drink>  $candidateDrinks
     * @return array<int, float>
     */
    public function scoresForUser(User $user, Collection $candidateDrinks): array
    {
        if ($candidateDrinks->isEmpty()) {
            return [];
        }

        $history = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.user_id', $user->id)
            ->where('orders.status', OrderStatus::Done->value)
            ->selectRaw('order_items.drink_id, MAX(orders.created_at) as last_ordered_at')
            ->groupBy('order_items.drink_id')
            ->get();

        if ($history->isEmpty()) {
            return [];
        }

        $lambda = (float) config('recommendation.collaborative.time_decay_lambda', 0.05);
        $now = now();

        /** @var array<int, float> $decayByDrink */
        $decayByDrink = [];
        foreach ($history as $row) {
            $lastOrderedAt = $row->last_ordered_at ? Carbon::parse((string) $row->last_ordered_at) : $now;
            $deltaDays = max(0.0, $lastOrderedAt->diffInSeconds($now, false) / 86400);
            $decayByDrink[(int) $row->drink_id] = exp(-$lambda * $deltaDays);
        }

        $candidateIds = $candidateDrinks->pluck('id')->all();
        $similarities = DrinkSimilarity::query()
            ->whereIn('drink_id', array_keys($decayByDrink))
            ->whereIn('similar_drink_id', $candidateIds)
            ->get(['drink_id', 'similar_drink_id', 'score']);

        /** @var array<int, float> $scores */
        $scores = [];
        foreach ($similarities as $row) {
            $sourceWeight = $decayByDrink[(int) $row->drink_id] ?? 0.0;
            $weighted = min(1.0, max(0.0, $sourceWeight * (float) $row->score));
            $targetId = (int) $row->similar_drink_id;

            if (! isset($scores[$targetId]) || $weighted > $scores[$targetId]) {
                $scores[$targetId] = round($weighted, 4);
            }
        }

        return $scores;
    }

    /**
     * Find related available drinks for a given drink (Collaborative first, then Semantic/Tag fallback).
     *
     * @return array{drinks: Collection<int, Drink>, source: string}
     */
    public function relatedDrinks(Drink $drink, ?int $limit = null): array
    {
        $limit ??= max(1, (int) config('recommendation.collaborative.related_limit', 4));

        $simRows = DrinkSimilarity::query()
            ->where('drink_id', $drink->id)
            ->where('similar_drink_id', '!=', $drink->id)
            ->orderByDesc('score')
            ->orderByDesc('co_order_count')
            ->limit($limit * 2)
            ->pluck('similar_drink_id')
            ->all();

        $selected = collect();
        if ($simRows !== []) {
            $byId = Drink::query()
                ->available()
                ->whereIn('id', $simRows)
                ->get()
                ->keyBy('id');

            foreach ($simRows as $similarId) {
                if ($byId->has($similarId)) {
                    $selected->push($byId->get($similarId));
                    if ($selected->count() === $limit) {
                        break;
                    }
                }
            }
        }

        $source = $selected->isNotEmpty() ? 'collaborative' : 'fallback';
        if ($selected->count() >= $limit) {
            return [
                'drinks' => $selected->values(),
                'source' => $source,
            ];
        }

        $excludedIds = $selected->pluck('id')->push($drink->id)->all();
        $remaining = Drink::query()
            ->available()
            ->whereNotIn('id', $excludedIds)
            ->orderBy('id')
            ->get();

        if ($remaining->isEmpty()) {
            return [
                'drinks' => $selected->values(),
                'source' => $source,
            ];
        }

        $sourceVector = is_array($drink->description_embedding) ? $drink->description_embedding : [];
        $hasSemantic = $sourceVector !== [] && $remaining->contains(
            static fn (Drink $candidate): bool => is_array($candidate->description_embedding)
                && count($candidate->description_embedding) === count($sourceVector),
        );

        if ($source !== 'collaborative' && $hasSemantic) {
            $source = 'semantic';
        }

        $sourceTags = array_values(array_filter($drink->tags ?? []));

        $ranked = $remaining
            ->map(function (Drink $candidate) use ($drink, $sourceVector, $sourceTags, $hasSemantic): array {
                if ($hasSemantic) {
                    $score = $this->embeddingService->cosineSimilarity(
                        $sourceVector,
                        $candidate->description_embedding ?? [],
                    );
                } else {
                    $score = $candidate->category === $drink->category ? 0.50 : 0.0;
                    $candTags = array_values(array_filter($candidate->tags ?? []));
                    $union = array_unique(array_merge($sourceTags, $candTags));
                    if ($union !== []) {
                        $score += 0.35 * (count(array_intersect($sourceTags, $candTags)) / count($union));
                    }
                    if (in_array('best_seller', $candTags, true)) {
                        $score += 0.15;
                    }
                }

                return [
                    'drink' => $candidate,
                    'score' => $score,
                ];
            })
            ->sort(static fn (array $left, array $right): int => $right['score'] <=> $left['score']
                ?: $left['drink']->id <=> $right['drink']->id)
            ->take($limit - $selected->count())
            ->pluck('drink');

        return [
            'drinks' => $selected->concat($ranked)->values(),
            'source' => $source,
        ];
    }
}
