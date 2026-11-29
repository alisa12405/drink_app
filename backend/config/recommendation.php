<?php

return [
    /*
    |--------------------------------------------------------------------------
    | User Maturity Tiers (Adaptive Weighting / Cold-Start)
    |--------------------------------------------------------------------------
    |
    | - cold:   no profile_embedding AND < warm_min_orders completed orders
    | - active: has profile_embedding AND (>= active_min_orders completed orders
    |           OR >= active_min_ratings ratings)
    | - warm:   all other users
    |
    */
    'tiers' => [
        'warm_min_orders' => 2,
        'active_min_orders' => 5,
        'active_min_ratings' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Signal Hybrid Weights per User Tier
    |--------------------------------------------------------------------------
    |
    | S(u, d, c) = w_sem * S_sem(u, d)
    |            + w_cf  * S_cf(u, d)
    |            + w_ctx * S_ctx(d, c)
    |            + w_rat * S_rat(u, d)
    |            - P_neg(u, d)
    |
    */
    'weights' => [
        'cold' => [
            'semantic' => 0.15,
            'collaborative' => 0.00,
            'context_popularity' => 0.55,
            'rating' => 0.30,
        ],
        'warm' => [
            'semantic' => 0.40,
            'collaborative' => 0.20,
            'context_popularity' => 0.25,
            'rating' => 0.15,
        ],
        'active' => [
            'semantic' => 0.45,
            'collaborative' => 0.30,
            'context_popularity' => 0.15,
            'rating' => 0.10,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Collaborative Filtering (Item-Item Co-occurrence)
    |--------------------------------------------------------------------------
    |
    | sim_item(i, j) = |U_i ∩ U_j| / sqrt(|U_i| * |U_j| + smoothing_alpha)
    | S_cf(u, d)     = max_{i in H_u}(exp(-time_decay_lambda * delta_days) * sim_item(i, d))
    |
    */
    'collaborative' => [
        'smoothing_alpha' => 3.0,
        'time_decay_lambda' => 0.05,
        'top_k_per_drink' => 20,
        'related_limit' => 4,
    ],

    /*
    |--------------------------------------------------------------------------
    | Context-Aware Popularity (Time Slot x Temperature Bucket)
    |--------------------------------------------------------------------------
    |
    | cold_max_temp = 22.0 aligns with Hanoi/Vietnam cold-weather UX in SPEC-01.
    |
    */
    'context_popularity' => [
        'cache_ttl' => 3600,
        'min_bucket_orders' => 10,
        'laplace_alpha' => 1.0,
        'cold_max_temp' => 22.0,
        'hot_min_temp' => 28.0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Global Bayesian Rating & Personal Rating Signal
    |--------------------------------------------------------------------------
    |
    | R_bayes(d) = (v_d * r_bar_d + m * C_global) / (v_d + m)
    |
    */
    'rating' => [
        'bayesian_m' => 5.0,
        'default_global_mean' => 4.0,
        'personal_high_bonus' => 0.25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Negative Rating & Recent Purchase Novelty Penalties
    |--------------------------------------------------------------------------
    */
    'penalties' => [
        'one_star' => 0.35,
        'two_star' => 0.20,
        'recent_24h_novelty' => 0.10,
        'novelty_min_candidates' => 8,
    ],

    /*
    |--------------------------------------------------------------------------
    | Candidate Diversity (MMR + Category Cap)
    |--------------------------------------------------------------------------
    |
    | MMR(d) = lambda * S(u, d, c) - (1 - lambda) * max_{d_j in Selected} sim(d, d_j)
    |
    */
    'diversity' => [
        'mmr_lambda' => 0.80,
        'max_per_category' => 3,
        'candidate_limit' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Online A/B Testing & Experiment Bucketing (SPEC-03)
    |--------------------------------------------------------------------------
    */
    'ab_testing' => [
        'enabled' => (bool) env('RECOMMENDATION_AB_ENABLED', false),
        'experiment_key' => env('RECOMMENDATION_AB_EXPERIMENT_KEY', 'exp_v1'),
        'traffic_split' => [
            'control_rule' => 20,
            'treatment_hybrid' => 30,
            'treatment_hybrid_llm' => 50,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | LLM Rerank Cost Estimation (USD per 1M tokens — gpt-4o-mini defaults)
    |--------------------------------------------------------------------------
    */
    'llm_pricing' => [
        'input_per_1m_usd' => (float) env('OPENAI_RERANK_INPUT_COST_PER_1M', 0.15),
        'output_per_1m_usd' => (float) env('OPENAI_RERANK_OUTPUT_COST_PER_1M', 0.60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Natural-Language AI Barista (SPEC-04: Constraint-First RAG)
    |--------------------------------------------------------------------------
    */
    'barista' => [
        'query_embedding_cache_ttl' => 600,
        'query_vector_weight' => 0.65,
        'profile_vector_weight' => 0.35,
        'extractor_timeout' => (int) env('OPENAI_BARISTA_EXTRACTOR_TIMEOUT', 6),
        'rerank_timeout' => (int) env('OPENAI_BARISTA_RERANK_TIMEOUT', 12),
        'weights' => [
            'cold' => [
                'semantic' => 0.60,
                'collaborative' => 0.00,
                'context_popularity' => 0.25,
                'rating' => 0.15,
            ],
            'warm' => [
                'semantic' => 0.55,
                'collaborative' => 0.15,
                'context_popularity' => 0.15,
                'rating' => 0.15,
            ],
            'active' => [
                'semantic' => 0.55,
                'collaborative' => 0.15,
                'context_popularity' => 0.15,
                'rating' => 0.15,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tier Caching (SPEC-08 / PERF-01)
    |--------------------------------------------------------------------------
    */
    'cache' => [
        'enabled' => (bool) env('RECOMMENDATION_CACHE_ENABLED', true),
        'catalog_ttl' => (int) env('DRINK_CATALOG_CACHE_TTL', 900),
        'vectors_ttl' => (int) env('DRINK_VECTORS_CACHE_TTL', 900),
        'response_ttl' => (int) env('RECOMMENDATION_CACHE_TTL', 900),
    ],

    /*
    |--------------------------------------------------------------------------
    | Vector Search Index Abstraction (SPEC-08)
    |--------------------------------------------------------------------------
    */
    'vector' => [
        'driver' => env('VECTOR_DRIVER', 'php_redis'),
        'qdrant' => [
            'url' => env('QDRANT_URL', 'http://qdrant:6333'),
            'api_key' => env('QDRANT_API_KEY', ''),
            'collection' => env('QDRANT_COLLECTION', 'drinks'),
            'timeout' => (int) env('QDRANT_TIMEOUT', 2),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily LLM Cost Guardrail (SPEC-08 / OBS-01)
    |--------------------------------------------------------------------------
    */
    'budget' => [
        'enabled' => (bool) env('OPENAI_BUDGET_GUARD_ENABLED', true),
        'daily_limit_usd' => (float) env('OPENAI_DAILY_BUDGET_USD', 1.00),
        'embedding_per_1m_usd' => (float) env('OPENAI_EMBEDDING_COST_PER_1M', 0.02),
    ],

    /*
    |--------------------------------------------------------------------------
    | Configurable Endpoint Rate Limits (SPEC-09)
    |--------------------------------------------------------------------------
    */
    'rate_limits' => [
        'context_per_minute' => (int) env('CONTEXT_RATE_LIMIT_PER_MINUTE', 60),
        'orders_per_minute' => (int) env('ORDER_RATE_LIMIT_PER_MINUTE', 10),
    ],
];
