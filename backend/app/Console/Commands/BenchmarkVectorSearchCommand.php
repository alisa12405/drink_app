<?php

namespace App\Console\Commands;

use App\Services\EmbeddingService;
use App\Services\Vector\RedisNormalizedVectorIndex;
use Illuminate\Console\Command;

class BenchmarkVectorSearchCommand extends Command
{
    protected $signature = 'recommendations:benchmark-vector
        {--sizes=50,1000,10000 : Danh sách kích thước catalog giả lập cách nhau bởi dấu phẩy}
        {--dim=1536 : Số chiều vector embedding}
        {--iterations=5 : Số lần lặp mỗi mốc để tính trung bình và p95}';

    protected $description = 'Benchmark tốc độ tìm kiếm vector giữa MySQL JSON Cosine truyền thống và PHP Redis L2-Normalized Dot-Product';

    public function handle(EmbeddingService $embeddingService): int
    {
        $dim = max(8, (int) $this->option('dim'));
        $iterations = max(1, (int) $this->option('iterations'));
        $sizes = array_values(array_filter(array_map(
            static fn (string $v): int => max(1, (int) trim($v)),
            explode(',', (string) $this->option('sizes')),
        )));

        if ($sizes === []) {
            $sizes = [50, 1000, 10000];
        }

        $query = $this->randomVector($dim);
        $unitQuery = RedisNormalizedVectorIndex::normalizeL2($query);

        $rows = [];

        foreach ($sizes as $size) {
            $jsonPayloads = [];
            $normalizedVectors = [];

            for ($i = 0; $i < $size; $i++) {
                $vec = $this->randomVector($dim);
                $jsonPayloads[] = json_encode($vec, JSON_THROW_ON_ERROR);
                $normalizedVectors[] = RedisNormalizedVectorIndex::normalizeL2($vec);
            }

            $mysqlTimes = [];
            $redisTimes = [];

            for ($iter = 0; $iter < $iterations; $iter++) {
                $startMysql = hrtime(true);
                foreach ($jsonPayloads as $json) {
                    /** @var list<float> $decoded */
                    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                    $embeddingService->cosineSimilarity($query, $decoded);
                }
                $mysqlTimes[] = (hrtime(true) - $startMysql) / 1_000_000;

                $startRedis = hrtime(true);
                foreach ($normalizedVectors as $unit) {
                    RedisNormalizedVectorIndex::dotProduct($unitQuery, $unit);
                }
                $redisTimes[] = (hrtime(true) - $startRedis) / 1_000_000;
            }

            $mysqlAvg = array_sum($mysqlTimes) / count($mysqlTimes);
            $redisAvg = array_sum($redisTimes) / count($redisTimes);
            sort($redisTimes);
            $p95Idx = max(0, min(count($redisTimes) - 1, (int) ceil(0.95 * count($redisTimes)) - 1));
            $redisP95 = $redisTimes[$p95Idx];
            $speedup = $redisAvg > 0.0 ? $mysqlAvg / $redisAvg : 0.0;

            $rows[] = [
                number_format($size),
                number_format($mysqlAvg, 2).' ms',
                number_format($redisAvg, 2).' ms',
                number_format($redisP95, 2).' ms',
                number_format($speedup, 2).'x',
            ];
        }

        $this->table(
            ['Catalog Size', 'mysql_json avg', 'php_redis avg', 'php_redis p95', 'Speedup'],
            $rows,
        );

        return self::SUCCESS;
    }

    /**
     * @return list<float>
     */
    private function randomVector(int $dim): array
    {
        $vector = [];
        for ($i = 0; $i < $dim; $i++) {
            $vector[] = (mt_rand(-1000, 1000)) / 1000.0;
        }

        return $vector;
    }
}
