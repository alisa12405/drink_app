<?php

namespace App\Http\Controllers\Api;

use App\Contracts\VectorIndexInterface;
use App\Http\Controllers\Controller;
use App\Services\Cache\DrinkCatalogCacheService;
use App\Services\Telemetry\LlmBudgetGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class SystemHealthController extends Controller
{
    public function publicHealth(): JsonResponse
    {
        $dbOk = false;
        $cacheOk = false;

        try {
            DB::select('SELECT 1');
            $dbOk = true;
        } catch (Throwable) {
            $dbOk = false;
        }

        try {
            Cache::get('health:ping');
            $cacheOk = true;
        } catch (Throwable) {
            $cacheOk = false;
        }

        $status = ($dbOk && $cacheOk) ? 'ok' : 'degraded';

        return response()->json([
            'status' => $status,
            'timestamp' => now()->toIso8601String(),
        ], $dbOk ? 200 : 503);
    }

    public function adminHealth(
        VectorIndexInterface $vectorIndex,
        DrinkCatalogCacheService $catalogCache,
        LlmBudgetGuard $budgetGuard,
    ): JsonResponse {
        $db = $this->checkDatabase();
        $redis = $this->checkRedis();
        $queue = $this->checkQueues();
        $vectorStats = [
            ...$vectorIndex->stats(),
            'menu_version' => $catalogCache->menuVersion(),
        ];

        $overallOk = $db['status'] === 'ok' && $redis['status'] === 'ok';

        return response()->json([
            'data' => [
                'status' => $overallOk ? 'ok' : 'degraded',
                'timestamp' => now()->toIso8601String(),
                'database' => $db,
                'redis' => $redis,
                'queue' => $queue,
                'vector_index' => $vectorStats,
                'circuit_breakers' => [
                    'openai_reranker_open' => Cache::get('openai:reranker:unavailable') === true,
                    'openai_barista_extractor_open' => Cache::get('openai:barista_extractor:unavailable') === true,
                ],
                'llm_budget' => $budgetGuard->status(),
            ],
        ], $overallOk ? 200 : 503);
    }

    /**
     * @return array{status: string, latency_ms: int|null}
     */
    private function checkDatabase(): array
    {
        $startedAt = hrtime(true);

        try {
            DB::select('SELECT 1');

            return [
                'status' => 'ok',
                'latency_ms' => max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000)),
            ];
        } catch (Throwable) {
            return [
                'status' => 'error',
                'latency_ms' => null,
            ];
        }
    }

    /**
     * @return array{status: string, driver: string, latency_ms: int|null}
     */
    private function checkRedis(): array
    {
        $driver = (string) config('cache.default', 'array');
        $startedAt = hrtime(true);

        try {
            if ($driver === 'redis') {
                Redis::connection()->ping();
            } else {
                Cache::get('health:ping');
            }

            return [
                'status' => 'ok',
                'driver' => $driver,
                'latency_ms' => max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000)),
            ];
        } catch (Throwable) {
            return [
                'status' => 'error',
                'driver' => $driver,
                'latency_ms' => null,
            ];
        }
    }

    /**
     * @return array{connection: string, embeddings_pending: int, default_pending: int, failed_jobs: int|null}
     */
    private function checkQueues(): array
    {
        $connection = (string) config('queue.default', 'sync');
        $embeddingsPending = 0;
        $defaultPending = 0;
        $failedJobs = null;

        if ($connection === 'redis') {
            try {
                $embeddingsPending = (int) Redis::connection()->llen('queues:embeddings');
                $defaultPending = (int) Redis::connection()->llen('queues:default');
            } catch (Throwable) {
                $embeddingsPending = 0;
                $defaultPending = 0;
            }
        }

        try {
            $failedJobs = DB::table('failed_jobs')->count();
        } catch (Throwable) {
            $failedJobs = null;
        }

        return [
            'connection' => $connection,
            'embeddings_pending' => $embeddingsPending,
            'default_pending' => $defaultPending,
            'failed_jobs' => $failedJobs,
        ];
    }
}
