<?php

namespace App\Console\Commands;

use App\Services\Evaluation\OfflineEvaluationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class EvaluateRecommendationsCommand extends Command
{
    protected $signature = 'recommendations:evaluate
        {--models=popular,rule,semantic,hybrid,hybrid_llm : Comma-separated list of models to evaluate}
        {--k=5 : Cutoff K for Top-K ranking metrics}
        {--llm-sample=30 : Number of test cases sampled for hybrid_llm}
        {--min-orders=4 : Minimum completed orders per user to enter temporal split}
        {--train-ratio=0.8 : Fraction of oldest user orders allocated to Train}
        {--source=all : Dataset source (all|real|benchmark)}
        {--seed=42 : Deterministic random seed for LLM sampling}
        {--export= : Optional JSON output path}
        {--export-csv= : Optional CSV output path}
        {--export-md= : Optional Markdown output path}';

    protected $description = 'Run offline temporal train/test evaluation across M1..M5 recommendation strategies.';

    public function handle(OfflineEvaluationService $evaluationService): int
    {
        $models = array_values(array_filter(array_map(
            static fn (string $v): string => trim($v),
            explode(',', (string) $this->option('models')),
        )));

        $k = max(1, (int) $this->option('k'));
        $llmSample = max(0, (int) $this->option('llm-sample'));
        $minOrders = max(2, (int) $this->option('min-orders'));
        $trainRatio = (float) $this->option('train-ratio');
        $source = (string) $this->option('source');
        $seed = (int) $this->option('seed');

        if (! in_array($source, ['all', 'real', 'benchmark'], true)) {
            $this->error("Invalid --source '{$source}'. Allowed: all, real, benchmark.");

            return self::FAILURE;
        }

        $report = $evaluationService->evaluate([
            'models' => $models,
            'k' => $k,
            'llm_sample' => $llmSample,
            'min_orders' => $minOrders,
            'train_ratio' => $trainRatio,
            'source' => $source,
            'seed' => $seed,
        ]);

        $meta = $report['meta'];
        $results = $report['models'];

        if ($results === []) {
            $this->warn('No eligible users/orders found for offline evaluation (check --source or --min-orders).');
        } else {
            $this->info(sprintf(
                'Evaluated %d test cases across %d users (%d train orders, catalog=%d, source=%s, K=%d).',
                $meta['test_cases'],
                $meta['eligible_users'],
                $meta['train_orders'],
                $meta['catalog_size'],
                $meta['source'],
                $k,
            ));

            $this->table(
                [
                    'Model',
                    'Cases',
                    "HR@{$k}",
                    "P@{$k}",
                    "R@{$k}",
                    "NDCG@{$k}",
                    'MRR',
                    "ILD@{$k}",
                    'Coverage',
                    'Allergy Viol.',
                    'p50 (ms)',
                    'p95 (ms)',
                    'Cost/1k ($)',
                ],
                array_map(static fn (array $row): array => [
                    $row['label'],
                    $row['sampled'] ? "{$row['cases_evaluated']}*" : (string) $row['cases_evaluated'],
                    number_format((float) $row['hr_at_k'], 4),
                    number_format((float) $row['precision_at_k'], 4),
                    number_format((float) $row['recall_at_k'], 4),
                    number_format((float) $row['ndcg_at_k'], 4),
                    number_format((float) $row['mrr'], 4),
                    number_format((float) $row['ild_at_k'], 4),
                    number_format((float) $row['catalog_coverage_percent'], 2).'%',
                    number_format((float) $row['allergy_violation_rate_percent'], 2).'%',
                    number_format((float) $row['latency_p50_ms'], 2),
                    number_format((float) $row['latency_p95_ms'], 2),
                    number_format((float) $row['estimated_cost_per_1k_usd'], 4),
                ], array_values($results)),
            );

            $this->newLine();
            $this->line($report['markdown_table']);
        }

        if ($jsonPath = $this->resolveExportPath($this->option('export'))) {
            File::ensureDirectoryExists(dirname($jsonPath));
            File::put($jsonPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $this->info("Exported JSON report to {$jsonPath}");
        }

        if ($csvPath = $this->resolveExportPath($this->option('export-csv'))) {
            File::ensureDirectoryExists(dirname($csvPath));
            File::put($csvPath, $this->toCsv($results));
            $this->info("Exported CSV report to {$csvPath}");
        }

        if ($mdPath = $this->resolveExportPath($this->option('export-md'))) {
            File::ensureDirectoryExists(dirname($mdPath));
            File::put($mdPath, $this->toMarkdownDocument($report));
            $this->info("Exported Markdown report to {$mdPath}");
        }

        return self::SUCCESS;
    }

    private function resolveExportPath(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        if (str_starts_with($trimmed, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $trimmed) === 1) {
            return $trimmed;
        }

        return base_path($trimmed);
    }

    /**
     * @param  array<string, array<string, mixed>>  $results
     */
    private function toCsv(array $results): string
    {
        $headers = [
            'model',
            'label',
            'cases_evaluated',
            'sampled',
            'hr_at_k',
            'precision_at_k',
            'recall_at_k',
            'ndcg_at_k',
            'mrr',
            'ild_at_k',
            'catalog_coverage_percent',
            'allergy_violation_rate_percent',
            'latency_p50_ms',
            'latency_p95_ms',
            'total_prompt_tokens',
            'total_completion_tokens',
            'total_cost_usd',
            'estimated_cost_per_1k_usd',
            'llm_failures',
        ];

        $lines = [implode(',', $headers)];
        foreach ($results as $row) {
            $values = array_map(static function (string $col) use ($row): string {
                $val = $row[$col] ?? '';
                if (is_bool($val)) {
                    return $val ? 'true' : 'false';
                }
                $str = (string) $val;

                return str_contains($str, ',') ? '"'.str_replace('"', '""', $str).'"' : $str;
            }, $headers);
            $lines[] = implode(',', $values);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function toMarkdownDocument(array $report): string
    {
        $meta = $report['meta'];
        $header = [
            '# Báo cáo Thực nghiệm Đánh giá Offline (SPEC-03)',
            '',
            '- **Thời điểm chạy:** '.($meta['evaluated_at'] ?? ''),
            '- **Nguồn dữ liệu (`--source`):** '.($meta['source'] ?? 'all'),
            '- **Số user đủ điều kiện:** '.($meta['eligible_users'] ?? 0),
            '- **Số đơn Train:** '.($meta['train_orders'] ?? 0).' | **Số phiên Test:** '.($meta['test_cases'] ?? 0).' (Temporal Split '.((float) ($meta['train_ratio'] ?? 0.8) * 100).'%)',
            '- **Cutoff K:** '.($meta['k'] ?? 5).' | **LLM sample (`hybrid_llm`):** '.($meta['llm_sample_requested'] ?? 30).' | **Zero Data Leakage:** Có',
            '',
            '## Bảng so sánh 5 chiến lược',
            '',
            $report['markdown_table'] ?? '',
            '',
            '> *Ghi chú: Dấu `*` thể hiện chiến lược `M5 (Hybrid + LLM Re-rank)` được chạy trên mẫu ngẫu nhiên xác định (`seed = '.($meta['seed'] ?? 42).'`) để kiểm soát chi phí OpenAI API.* ',
            '',
        ];

        return implode("\n", $header);
    }
}
