<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'strategy',
    'experiment_variant',
    'query_text',
    'extracted_constraints',
    'context_snapshot',
    'candidate_drink_ids',
    'final_ranked_ids',
    'score_breakdown',
    'llm_explanation',
    'latency_ms',
    'llm_latency_ms',
    'prompt_tokens',
    'completion_tokens',
    'estimated_cost_usd',
])]
class RecommendationLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'extracted_constraints' => 'array',
            'context_snapshot' => 'array',
            'candidate_drink_ids' => 'array',
            'final_ranked_ids' => 'array',
            'score_breakdown' => 'array',
            'latency_ms' => 'integer',
            'llm_latency_ms' => 'integer',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'estimated_cost_usd' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(RecommendationEvent::class);
    }
}
