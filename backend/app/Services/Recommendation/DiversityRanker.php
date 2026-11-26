<?php

namespace App\Services\Recommendation;

use App\Models\Drink;
use App\Services\EmbeddingService;
use Illuminate\Support\Collection;

class DiversityRanker
{
    public function __construct(private readonly EmbeddingService $embeddingService) {}

    /**
     * Select up to $limit diverse candidates using Maximal Marginal Relevance (MMR)
     * combined with a per-category cap (relaxed gracefully only if fewer than $limit drinks remain).
     *
     * MMR(d) = lambda * S(u, d, c) - (1 - lambda) * max_{d_j in Selected} sim(d, d_j)
     *
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @return Collection<int, array<string, mixed>>
     */
    public function select(
        Collection $candidates,
        ?int $limit = null,
        ?float $lambda = null,
        ?int $maxPerCategory = null,
    ): Collection {
        $limit ??= max(1, (int) config('recommendation.diversity.candidate_limit', 10));
        $lambda ??= (float) config('recommendation.diversity.mmr_lambda', 0.80);
        $maxPerCategory ??= max(1, (int) config('recommendation.diversity.max_per_category', 3));

        if ($candidates->count() <= 1) {
            return $candidates->values();
        }

        $remaining = $candidates->values()->all();
        $selected = [];
        /** @var array<string, int> $categoryCounts */
        $categoryCounts = [];

        while (count($selected) < $limit && $remaining !== []) {
            $eligibleIndexes = [];
            foreach ($remaining as $index => $candidate) {
                $cat = mb_strtolower((string) ($candidate['category'] ?? ''), 'UTF-8');
                if (($categoryCounts[$cat] ?? 0) < $maxPerCategory) {
                    $eligibleIndexes[] = $index;
                }
            }

            // Relax category cap only when no remaining candidate fits within cap.
            if ($eligibleIndexes === []) {
                $eligibleIndexes = array_keys($remaining);
            }

            $bestIndex = $eligibleIndexes[0];
            $bestMmr = -INF;

            foreach ($eligibleIndexes as $index) {
                $candidate = $remaining[$index];
                $relevance = (float) ($candidate['score'] ?? 0.0);

                if ($selected === []) {
                    $mmr = $relevance;
                } else {
                    $maxSim = 0.0;
                    foreach ($selected as $chosen) {
                        $sim = $this->pairSimilarity($candidate, $chosen);
                        if ($sim > $maxSim) {
                            $maxSim = $sim;
                        }
                    }
                    $mmr = ($lambda * $relevance) - ((1.0 - $lambda) * $maxSim);
                }

                if (
                    $mmr > $bestMmr + 1e-9
                    || (
                        abs($mmr - $bestMmr) <= 1e-9
                        && (
                            ($candidate['score'] ?? 0.0) > ($remaining[$bestIndex]['score'] ?? 0.0)
                            || (
                                ($candidate['score'] ?? 0.0) === ($remaining[$bestIndex]['score'] ?? 0.0)
                                && ($candidate['drink_id'] ?? 0) < ($remaining[$bestIndex]['drink_id'] ?? 0)
                            )
                        )
                    )
                ) {
                    $bestMmr = $mmr;
                    $bestIndex = $index;
                }
            }

            $picked = $remaining[$bestIndex];
            $selected[] = $picked;
            $pickedCat = mb_strtolower((string) ($picked['category'] ?? ''), 'UTF-8');
            $categoryCounts[$pickedCat] = ($categoryCounts[$pickedCat] ?? 0) + 1;

            array_splice($remaining, $bestIndex, 1);
        }

        return collect($selected)->values();
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function pairSimilarity(array $left, array $right): float
    {
        /** @var Drink|null $leftDrink */
        $leftDrink = $left['drink'] ?? null;
        /** @var Drink|null $rightDrink */
        $rightDrink = $right['drink'] ?? null;

        $leftVec = is_array($leftDrink?->description_embedding) ? $leftDrink->description_embedding : [];
        $rightVec = is_array($rightDrink?->description_embedding) ? $rightDrink->description_embedding : [];

        if ($leftVec !== [] && count($leftVec) === count($rightVec)) {
            return max(0.0, $this->embeddingService->cosineSimilarity($leftVec, $rightVec));
        }

        $sameCategory = mb_strtolower((string) ($left['category'] ?? ''), 'UTF-8')
            === mb_strtolower((string) ($right['category'] ?? ''), 'UTF-8')
            ? 0.60
            : 0.0;

        $leftTags = array_values(array_unique(array_filter($left['tags'] ?? [])));
        $rightTags = array_values(array_unique(array_filter($right['tags'] ?? [])));
        $union = array_unique(array_merge($leftTags, $rightTags));
        $jaccard = $union === [] ? 0.0 : count(array_intersect($leftTags, $rightTags)) / count($union);

        return min(1.0, $sameCategory + (0.40 * $jaccard));
    }
}
