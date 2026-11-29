<?php

namespace App\Contracts;

use App\Models\Drink;

interface VectorIndexInterface
{
    public function driverName(): string;

    /**
     * Compute similarity scores in [0.0, 1.0] for the given candidate drink IDs.
     *
     * @param  float[]  $queryVector
     * @param  list<int>  $candidateDrinkIds
     * @param  array<int, float[]>  $fallbackVectors
     * @return array<int, float>
     */
    public function scoreCandidates(array $queryVector, array $candidateDrinkIds, array $fallbackVectors = []): array;

    /**
     * @param  list<int>  $candidateDrinkIds
     * @param  array<int, float[]>  $fallbackVectors
     */
    public function hasIndexedVectors(array $candidateDrinkIds, array $fallbackVectors = []): bool;

    public function upsertDrink(Drink $drink): void;

    public function deleteDrink(int $drinkId): void;

    public function invalidateCache(): void;

    /**
     * @return array{driver: string, indexed_count: int, healthy: bool}
     */
    public function stats(): array;
}
