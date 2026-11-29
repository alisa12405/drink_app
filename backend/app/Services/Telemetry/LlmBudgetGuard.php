<?php

namespace App\Services\Telemetry;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class LlmBudgetGuard
{
    public function isEnabled(): bool
    {
        return (bool) config('recommendation.budget.enabled', true);
    }

    public function dailyLimitUsd(): float
    {
        return max(0.0, (float) config('recommendation.budget.daily_limit_usd', 1.00));
    }

    public function currentDateKey(): string
    {
        $tz = (string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh');

        return now($tz)->format('Y-m-d');
    }

    public function currentDailyCostUsd(): float
    {
        return round((float) Cache::get($this->costCacheKey(), 0.0), 6);
    }

    public function isExceeded(): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $limit = $this->dailyLimitUsd();
        if ($limit <= 0.0) {
            return false;
        }

        return $this->currentDailyCostUsd() >= $limit;
    }

    public function canSpend(): bool
    {
        return ! $this->isExceeded();
    }

    public function recordCost(float $costUsd, string $operation = 'llm'): float
    {
        $current = $this->currentDailyCostUsd();
        if ($costUsd <= 0.0) {
            return $current;
        }

        $updated = round($current + $costUsd, 6);
        Cache::put($this->costCacheKey(), $updated, now()->addHours(48));

        if ($this->isEnabled() && $this->dailyLimitUsd() > 0.0 && $updated >= $this->dailyLimitUsd()) {
            $alertKey = $this->alertCacheKey();
            if (! Cache::has($alertKey)) {
                Cache::put($alertKey, true, now()->addHours(48));
                Log::critical('Daily OpenAI LLM budget exceeded; degrading to non-LLM hybrid fallback.', [
                    'date' => $this->currentDateKey(),
                    'operation' => $operation,
                    'daily_cost_usd' => $updated,
                    'daily_budget_usd' => $this->dailyLimitUsd(),
                ]);
            }
        }

        return $updated;
    }

    /**
     * @return array{
     *     enabled: bool,
     *     date: string,
     *     daily_cost_usd: float,
     *     daily_budget_usd: float,
     *     remaining_usd: float,
     *     usage_percent: float,
     *     exceeded: bool
     * }
     */
    public function status(): array
    {
        $cost = $this->currentDailyCostUsd();
        $limit = $this->dailyLimitUsd();
        $remaining = $limit > 0.0 ? round(max(0.0, $limit - $cost), 6) : 0.0;
        $usagePercent = $limit > 0.0 ? round(min(100.0, ($cost / $limit) * 100), 1) : 0.0;

        return [
            'enabled' => $this->isEnabled(),
            'date' => $this->currentDateKey(),
            'daily_cost_usd' => $cost,
            'daily_budget_usd' => $limit,
            'remaining_usd' => $remaining,
            'usage_percent' => $usagePercent,
            'exceeded' => $this->isExceeded(),
        ];
    }

    private function costCacheKey(): string
    {
        return 'openai:daily_cost:'.$this->currentDateKey();
    }

    private function alertCacheKey(): string
    {
        return 'openai:budget_alerted:'.$this->currentDateKey();
    }
}
