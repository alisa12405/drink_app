<?php

namespace App\Services\Recommendation;

use App\Models\User;

class ExperimentBucketer
{
    public function isEnabled(): bool
    {
        return (bool) config('recommendation.ab_testing.enabled', false);
    }

    public function experimentKey(): string
    {
        return (string) config('recommendation.ab_testing.experiment_key', 'exp_v1');
    }

    /**
     * Deterministic bucket in [0, 99] across both 32-bit and 64-bit PHP runtimes.
     */
    public function bucketForUser(int $userId, ?string $experimentKey = null): int
    {
        $key = $experimentKey ?? $this->experimentKey();
        $unsigned = (int) sprintf('%u', crc32("{$key}:{$userId}"));

        return $unsigned % 100;
    }

    public function resolveVariant(User $user): ?string
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $split = config('recommendation.ab_testing.traffic_split', [
            'control_rule' => 20,
            'treatment_hybrid' => 30,
            'treatment_hybrid_llm' => 50,
        ]);

        if (! is_array($split) || $split === []) {
            return 'treatment_hybrid_llm';
        }

        $bucket = $this->bucketForUser((int) $user->id);
        $cumulative = 0;
        $lastVariant = 'treatment_hybrid_llm';

        foreach ($split as $variant => $percentage) {
            $weight = max(0, (int) $percentage);
            if ($weight === 0) {
                continue;
            }
            $lastVariant = (string) $variant;
            $cumulative += $weight;
            if ($bucket < $cumulative) {
                return (string) $variant;
            }
        }

        return $lastVariant;
    }

    public function strategyForVariant(string $variant): string
    {
        return match ($variant) {
            'control_rule' => 'rule_based',
            'treatment_hybrid' => 'hybrid',
            default => 'hybrid_llm',
        };
    }
}
