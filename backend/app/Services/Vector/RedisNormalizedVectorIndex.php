<?php

namespace App\Services\Vector;

use App\Contracts\VectorIndexInterface;
use App\Models\Drink;
use Illuminate\Support\Facades\Cache;

class RedisNormalizedVectorIndex implements VectorIndexInterface
{
    public const CACHE_KEY = 'drinks:available:vectors:v1';

    public function driverName(): string
    {
        return 'php_redis';
    }

    /**
     * Normalize a vector to unit L2 length so cosine similarity reduces to a dot product.
     *
     * @param  array<int, mixed>  $vector
     * @return list<float>
     */
    public static function normalizeL2(array $vector): array
    {
        if ($vector === []) {
            return [];
        }

        $floats = [];
        $normSq = 0.0;

        foreach ($vector as $value) {
            if (! is_numeric($value)) {
                return [];
            }

            $floatVal = (float) $value;
            if (! is_finite($floatVal)) {
                return [];
            }

            $floats[] = $floatVal;
            $normSq += $floatVal * $floatVal;
        }

        if ($normSq <= 0.0) {
            return [];
        }

        $invNorm = 1.0 / sqrt($normSq);

        return array_map(static fn (float $value): float => $value * $invNorm, $floats);
    }

    /**
     * Compute the dot product between two L2-normalized vectors.
     *
     * @param  float[]  $unitA
     * @param  float[]  $unitB
     */
    public static function dotProduct(array $unitA, array $unitB): float
    {
        $dim = count($unitA);
        if ($dim === 0 || $dim !== count($unitB)) {
            return 0.0;
        }

        $sum = 0.0;
        for ($i = 0; $i < $dim; $i++) {
            $sum += $unitA[$i] * $unitB[$i];
        }

        return $sum;
    }

    public function scoreCandidates(array $queryVector, array $candidateDrinkIds, array $fallbackVectors = []): array
    {
        $unitQuery = self::normalizeL2($queryVector);
        if ($unitQuery === [] || $candidateDrinkIds === []) {
            return [];
        }

        $queryDim = count($unitQuery);
        $cachedVectors = $this->loadNormalizedVectors();
        $scores = [];

        foreach ($candidateDrinkIds as $drinkId) {
            $id = (int) $drinkId;
            $unitDrink = $cachedVectors[$id] ?? null;

            if ($unitDrink === null && isset($fallbackVectors[$id]) && is_array($fallbackVectors[$id])) {
                $unitDrink = self::normalizeL2($fallbackVectors[$id]);
            }

            if (! is_array($unitDrink) || count($unitDrink) !== $queryDim) {
                continue;
            }

            $scores[$id] = max(0.0, min(1.0, self::dotProduct($unitQuery, $unitDrink)));
        }

        return $scores;
    }

    public function hasIndexedVectors(array $candidateDrinkIds, array $fallbackVectors = []): bool
    {
        if ($candidateDrinkIds === []) {
            return false;
        }

        $cachedVectors = $this->loadNormalizedVectors();

        foreach ($candidateDrinkIds as $drinkId) {
            $id = (int) $drinkId;
            if (! empty($cachedVectors[$id]) || ! empty($fallbackVectors[$id])) {
                return true;
            }
        }

        return false;
    }

    public function upsertDrink(Drink $drink): void
    {
        $this->invalidateCache();
    }

    public function deleteDrink(int $drinkId): void
    {
        $this->invalidateCache();
    }

    public function invalidateCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function stats(): array
    {
        $vectors = $this->loadNormalizedVectors();

        return [
            'driver' => $this->driverName(),
            'indexed_count' => count($vectors),
            'healthy' => true,
        ];
    }

    /**
     * @return array<int, list<float>>
     */
    public function loadNormalizedVectors(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        $drinks = Drink::query()
            ->available()
            ->whereNotNull('description_embedding')
            ->get(['id', 'description_embedding']);

        /** @var array<int, list<float>> $normalizedMap */
        $normalizedMap = [];
        foreach ($drinks as $drink) {
            $raw = $drink->description_embedding;
            if (! is_array($raw) || $raw === []) {
                continue;
            }

            $unit = self::normalizeL2($raw);
            if ($unit !== []) {
                $normalizedMap[(int) $drink->id] = $unit;
            }
        }

        $ttl = max(60, (int) config('recommendation.cache.vectors_ttl', 900));
        Cache::put(self::CACHE_KEY, $normalizedMap, $ttl);

        return $normalizedMap;
    }
}
