<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Recommendation\ExperimentBucketer;
use Tests\TestCase;

class ExperimentBucketerTest extends TestCase
{
    public function test_bucketing_is_deterministic_per_user_and_experiment_key(): void
    {
        $bucketer = new ExperimentBucketer;

        $first = $bucketer->bucketForUser(42, 'exp_v1');
        $second = $bucketer->bucketForUser(42, 'exp_v1');

        $this->assertSame($first, $second);
        $this->assertGreaterThanOrEqual(0, $first);
        $this->assertLessThan(100, $first);
    }

    public function test_resolve_variant_returns_null_when_disabled(): void
    {
        config(['recommendation.ab_testing.enabled' => false]);
        $bucketer = new ExperimentBucketer;

        $user = new User;
        $user->id = 15;

        $this->assertNull($bucketer->resolveVariant($user));
    }

    public function test_resolve_variant_maps_traffic_split_consistently(): void
    {
        config([
            'recommendation.ab_testing.enabled' => true,
            'recommendation.ab_testing.experiment_key' => 'exp_v1',
            'recommendation.ab_testing.traffic_split' => [
                'control_rule' => 20,
                'treatment_hybrid' => 30,
                'treatment_hybrid_llm' => 50,
            ],
        ]);
        $bucketer = new ExperimentBucketer;

        $counts = [
            'control_rule' => 0,
            'treatment_hybrid' => 0,
            'treatment_hybrid_llm' => 0,
        ];

        for ($id = 1; $id <= 300; $id++) {
            $user = new User;
            $user->id = $id;
            $variant = $bucketer->resolveVariant($user);
            $this->assertArrayHasKey($variant, $counts);
            $this->assertSame($variant, $bucketer->resolveVariant($user));
            $counts[$variant]++;
        }

        $this->assertGreaterThan(0, $counts['control_rule']);
        $this->assertGreaterThan(0, $counts['treatment_hybrid']);
        $this->assertGreaterThan(0, $counts['treatment_hybrid_llm']);

        $this->assertSame('rule_based', $bucketer->strategyForVariant('control_rule'));
        $this->assertSame('hybrid', $bucketer->strategyForVariant('treatment_hybrid'));
        $this->assertSame('hybrid_llm', $bucketer->strategyForVariant('treatment_hybrid_llm'));
    }
}
