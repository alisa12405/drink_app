<?php

namespace App\Services\Vector;

use App\Contracts\VectorIndexInterface;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Services\Telemetry\ExternalCallLogger;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

class QdrantVectorIndex implements VectorIndexInterface
{
    public function __construct(
        private readonly RedisNormalizedVectorIndex $fallbackIndex,
        private readonly ExternalCallLogger $callLogger,
    ) {}

    public function driverName(): string
    {
        return 'qdrant';
    }

    public function scoreCandidates(array $queryVector, array $candidateDrinkIds, array $fallbackVectors = []): array
    {
        $unitQuery = RedisNormalizedVectorIndex::normalizeL2($queryVector);
        if ($unitQuery === [] || $candidateDrinkIds === []) {
            return [];
        }

        $startedAt = hrtime(true);

        try {
            $response = $this->client()->post("/collections/{$this->collection()}/points/search", [
                'vector' => $unitQuery,
                'limit' => max(10, count($candidateDrinkIds)),
                'with_payload' => false,
                'filter' => [
                    'must' => [
                        ['has_id' => array_values(array_map('intval', $candidateDrinkIds))],
                    ],
                ],
            ])->throw();

            $latencyMs = $this->elapsedMs($startedAt);
            $this->callLogger->logSuccess('qdrant', 'search', $response->status(), $latencyMs);

            $scores = array_fill_keys(array_map('intval', $candidateDrinkIds), 0.0);
            foreach ((array) $response->json('result', []) as $hit) {
                if (is_array($hit) && isset($hit['id'], $hit['score'])) {
                    $id = (int) $hit['id'];
                    $scores[$id] = max(0.0, min(1.0, (float) $hit['score']));
                }
            }

            return $scores;
        } catch (Throwable $exception) {
            $this->callLogger->logFailure('qdrant', 'search', null, $this->elapsedMs($startedAt), $exception);

            return $this->fallbackIndex->scoreCandidates($queryVector, $candidateDrinkIds, $fallbackVectors);
        }
    }

    public function hasIndexedVectors(array $candidateDrinkIds, array $fallbackVectors = []): bool
    {
        if ($this->stats()['healthy'] === true) {
            return true;
        }

        return $this->fallbackIndex->hasIndexedVectors($candidateDrinkIds, $fallbackVectors);
    }

    public function upsertDrink(Drink $drink): void
    {
        $this->fallbackIndex->invalidateCache();

        $unit = is_array($drink->description_embedding)
            ? RedisNormalizedVectorIndex::normalizeL2($drink->description_embedding)
            : [];
        if ($unit === []) {
            return;
        }

        $startedAt = hrtime(true);

        try {
            $response = $this->client()->put("/collections/{$this->collection()}/points", [
                'points' => [[
                    'id' => (int) $drink->id,
                    'vector' => $unit,
                    'payload' => [
                        'drink_id' => (int) $drink->id,
                        'category' => $drink->category,
                        'temperature_type' => $drink->temperature_type instanceof TemperatureType
                            ? $drink->temperature_type->value
                            : $drink->temperature_type,
                        'allergens' => $drink->allergens ?? [],
                        'is_available' => (bool) $drink->is_available,
                    ],
                ]],
            ])->throw();

            $this->callLogger->logSuccess('qdrant', 'upsert', $response->status(), $this->elapsedMs($startedAt));
        } catch (Throwable $exception) {
            $this->callLogger->logFailure('qdrant', 'upsert', null, $this->elapsedMs($startedAt), $exception);
        }
    }

    public function deleteDrink(int $drinkId): void
    {
        $this->fallbackIndex->invalidateCache();
        $startedAt = hrtime(true);

        try {
            $response = $this->client()->post("/collections/{$this->collection()}/points/delete", [
                'points' => [$drinkId],
            ])->throw();

            $this->callLogger->logSuccess('qdrant', 'delete', $response->status(), $this->elapsedMs($startedAt));
        } catch (Throwable $exception) {
            $this->callLogger->logFailure('qdrant', 'delete', null, $this->elapsedMs($startedAt), $exception);
        }
    }

    public function invalidateCache(): void
    {
        $this->fallbackIndex->invalidateCache();
    }

    public function stats(): array
    {
        try {
            $response = $this->client(1)->get("/collections/{$this->collection()}");
            if ($response->successful()) {
                return [
                    'driver' => $this->driverName(),
                    'indexed_count' => (int) ($response->json('result.points_count') ?? 0),
                    'healthy' => true,
                ];
            }
        } catch (Throwable) {
            // Fall through to degraded Qdrant stats
        }

        return [
            'driver' => $this->driverName(),
            'indexed_count' => $this->fallbackIndex->stats()['indexed_count'],
            'healthy' => false,
        ];
    }

    private function client(?int $timeoutOverride = null): PendingRequest
    {
        $request = Http::baseUrl(rtrim((string) config('recommendation.vector.qdrant.url', 'http://qdrant:6333'), '/'))
            ->acceptJson()
            ->timeout($timeoutOverride ?? max(1, (int) config('recommendation.vector.qdrant.timeout', 2)))
            ->connectTimeout(1);

        $apiKey = trim((string) config('recommendation.vector.qdrant.api_key', ''));
        if ($apiKey !== '') {
            $request = $request->withHeaders(['api-key' => $apiKey]);
        }

        return $request;
    }

    private function collection(): string
    {
        return (string) config('recommendation.vector.qdrant.collection', 'drinks');
    }

    private function elapsedMs(int $startedAt): int
    {
        return max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));
    }
}
