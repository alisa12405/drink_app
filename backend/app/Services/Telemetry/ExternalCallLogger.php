<?php

namespace App\Services\Telemetry;

use Illuminate\Support\Facades\Log;
use Throwable;

class ExternalCallLogger
{
    /**
     * Log a structured telemetry event for an external provider call without secrets or PII.
     *
     * @param  array<string, mixed>  $metrics
     */
    public function logSuccess(
        string $provider,
        string $operation,
        int $statusCode,
        int $latencyMs,
        array $metrics = [],
    ): void {
        Log::info('External API call completed.', [
            'provider' => $provider,
            'operation' => $operation,
            'status_code' => $statusCode,
            'latency_ms' => max(0, $latencyMs),
            'tokens_in' => $metrics['tokens_in'] ?? null,
            'tokens_out' => $metrics['tokens_out'] ?? null,
            'estimated_cost_usd' => $metrics['estimated_cost_usd'] ?? null,
            'fallback_used' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function logFailure(
        string $provider,
        string $operation,
        ?int $statusCode,
        int $latencyMs,
        Throwable $exception,
        bool $fallbackUsed = true,
        array $extra = [],
    ): void {
        Log::warning('External API call failed.', [
            'provider' => $provider,
            'operation' => $operation,
            'status_code' => $statusCode,
            'latency_ms' => max(0, $latencyMs),
            'fallback_used' => $fallbackUsed,
            'error_class' => $exception::class,
            ...$extra,
        ]);
    }
}
