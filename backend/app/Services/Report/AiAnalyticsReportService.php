<?php

namespace App\Services\Report;

use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\RecommendationEvent;
use App\Models\RecommendationLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AiAnalyticsReportService
{
    public function timezone(): string
    {
        return (string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh');
    }

    public static function maskEmail(?string $email): ?string
    {
        if ($email === null || trim($email) === '') {
            return null;
        }

        $atPos = strrpos($email, '@');
        if ($atPos === false) {
            return mb_substr($email, 0, 3, 'UTF-8').'***';
        }

        $local = substr($email, 0, $atPos);
        $domain = substr($email, $atPos + 1);
        $prefix = mb_substr($local, 0, 3, 'UTF-8');

        return "{$prefix}***@{$domain}";
    }

    /**
     * UC-10 + SPEC-03 + SPEC-07: Hiệu quả gợi ý (tối ưu còn 2 queries, loại bỏ N+1).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function recommendationEffectiveness(array $filters): array
    {
        $windowHours = min(max(1, (int) ($filters['window_hours'] ?? 24)), 24 * 30);
        $limit = min(max(1, (int) ($filters['limit'] ?? 500)), 2000);
        $from = $this->normalizeString($filters['from'] ?? null);
        $to = $this->normalizeString($filters['to'] ?? null);

        $logs = RecommendationLog::query()
            ->when(
                $from !== null,
                fn (Builder $query) => $query->whereDate('created_at', '>=', $from),
            )
            ->when(
                $to !== null,
                fn (Builder $query) => $query->whereDate('created_at', '<=', $to),
            )
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'user_id', 'final_ranked_ids', 'created_at'])
            ->filter(fn (RecommendationLog $log): bool => ! empty($log->final_ranked_ids))
            ->values();

        $totalLogs = $logs->count();
        if ($totalLogs === 0) {
            return [
                'data' => [
                    'total_recommendations' => 0,
                    'converted_recommendations' => 0,
                    'conversion_rate' => 0.0,
                    'completed_recommendations' => 0,
                    'completed_conversion_rate' => 0.0,
                    'conversion_by_position' => (object) [],
                ],
                'meta' => [
                    'window_hours' => $windowHours,
                    'from' => $from,
                    'to' => $to,
                    'logs_analyzed' => 0,
                ],
            ];
        }

        $ordersByUser = $this->loadOrdersForLogs($logs, $windowHours);

        $convertedLogs = 0;
        $completedLogs = 0;
        $positionCounts = [];

        foreach ($logs as $log) {
            $match = $this->resolveConversionForLog($log, $ordersByUser->get($log->user_id, collect()), $windowHours);
            if ($match['is_converted']) {
                $convertedLogs++;
                if ($match['matched_position'] !== null) {
                    $pos = $match['matched_position'];
                    $positionCounts[$pos] = ($positionCounts[$pos] ?? 0) + 1;
                }
            }
            if ($match['is_completed']) {
                $completedLogs++;
            }
        }

        ksort($positionCounts);

        return [
            'data' => [
                'total_recommendations' => $totalLogs,
                'converted_recommendations' => $convertedLogs,
                'conversion_rate' => round($convertedLogs / $totalLogs * 100, 2),
                'completed_recommendations' => $completedLogs,
                'completed_conversion_rate' => round($completedLogs / $totalLogs * 100, 2),
                'conversion_by_position' => (object) $positionCounts,
            ],
            'meta' => [
                'window_hours' => $windowHours,
                'from' => $from,
                'to' => $to,
                'logs_analyzed' => $totalLogs,
            ],
        ];
    }

    /**
     * SPEC-03: So sánh hiệu quả A/B giữa các chiến lược gợi ý.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function abComparison(array $filters): array
    {
        $windowHours = (int) ($filters['window_hours'] ?? 24);
        $limit = (int) ($filters['limit'] ?? 2000);
        $from = $this->normalizeString($filters['from'] ?? null);
        $to = $this->normalizeString($filters['to'] ?? null);

        $logs = RecommendationLog::query()
            ->when(
                $from !== null,
                fn (Builder $query) => $query->whereDate('created_at', '>=', $from),
            )
            ->when(
                $to !== null,
                fn (Builder $query) => $query->whereDate('created_at', '<=', $to),
            )
            ->latest('id')
            ->limit($limit)
            ->get([
                'id',
                'user_id',
                'strategy',
                'experiment_variant',
                'final_ranked_ids',
                'latency_ms',
                'llm_latency_ms',
                'prompt_tokens',
                'completion_tokens',
                'estimated_cost_usd',
                'created_at',
            ]);

        if ($logs->isEmpty()) {
            return [
                'data' => [],
                'summary' => [
                    'impressions' => 0,
                    'clicks' => 0,
                    'ctr_percent' => 0.0,
                    'add_to_carts' => 0,
                    'add_to_cart_rate' => 0.0,
                    'order_conversions' => 0,
                    'order_conversion_rate' => 0.0,
                    'completed_conversions' => 0,
                    'completed_conversion_rate' => 0.0,
                    'avg_latency_ms' => null,
                    'total_cost_usd' => 0.0,
                ],
                'meta' => [
                    'from' => $from,
                    'to' => $to,
                    'window_hours' => $windowHours,
                    'logs_analyzed' => 0,
                    'ab_enabled' => (bool) config('recommendation.ab_testing.enabled', false),
                    'experiment_key' => (string) config('recommendation.ab_testing.experiment_key', 'exp_v1'),
                ],
            ];
        }

        $logIds = $logs->pluck('id')->all();
        $eventsByLog = RecommendationEvent::query()
            ->whereIn('recommendation_log_id', $logIds)
            ->get(['recommendation_log_id', 'event_type'])
            ->groupBy('recommendation_log_id');

        $ordersByUser = $this->loadOrdersForLogs($logs, $windowHours);

        /** @var array<string, array<string, mixed>> $buckets */
        $buckets = [];

        foreach ($logs as $log) {
            $strategy = $log->strategy ?: 'unknown';
            $variant = $log->experiment_variant ?: 'default';
            $groupKey = "{$strategy}|{$variant}";

            if (! isset($buckets[$groupKey])) {
                $buckets[$groupKey] = [
                    'strategy' => $strategy,
                    'experiment_variant' => $variant,
                    'impressions' => 0,
                    'clicks' => 0,
                    'click_events' => 0,
                    'add_to_carts' => 0,
                    'add_to_cart_events' => 0,
                    'order_conversions' => 0,
                    'completed_conversions' => 0,
                    'latency_sum' => 0,
                    'latency_count' => 0,
                    'llm_latency_sum' => 0,
                    'llm_latency_count' => 0,
                    'total_prompt_tokens' => 0,
                    'total_completion_tokens' => 0,
                    'total_cost_usd' => 0.0,
                ];
            }

            $buckets[$groupKey]['impressions']++;

            if ($log->latency_ms !== null) {
                $buckets[$groupKey]['latency_sum'] += (int) $log->latency_ms;
                $buckets[$groupKey]['latency_count']++;
            }
            if ($log->llm_latency_ms !== null) {
                $buckets[$groupKey]['llm_latency_sum'] += (int) $log->llm_latency_ms;
                $buckets[$groupKey]['llm_latency_count']++;
            }
            $buckets[$groupKey]['total_prompt_tokens'] += (int) ($log->prompt_tokens ?? 0);
            $buckets[$groupKey]['total_completion_tokens'] += (int) ($log->completion_tokens ?? 0);
            $buckets[$groupKey]['total_cost_usd'] += (float) ($log->estimated_cost_usd ?? 0.0);

            $logEvents = $eventsByLog->get($log->id, collect());
            $clickCount = $logEvents->where('event_type', 'click')->count();
            $cartCount = $logEvents->where('event_type', 'add_to_cart')->count();

            if ($clickCount > 0) {
                $buckets[$groupKey]['clicks']++;
                $buckets[$groupKey]['click_events'] += $clickCount;
            }
            if ($cartCount > 0) {
                $buckets[$groupKey]['add_to_carts']++;
                $buckets[$groupKey]['add_to_cart_events'] += $cartCount;
            }

            $match = $this->resolveConversionForLog($log, $ordersByUser->get($log->user_id, collect()), $windowHours);
            if ($match['is_converted']) {
                $buckets[$groupKey]['order_conversions']++;
            }
            if ($match['is_completed']) {
                $buckets[$groupKey]['completed_conversions']++;
            }
        }

        $groups = collect(array_values($buckets))
            ->map(function (array $row): array {
                $imp = max(1, (int) $row['impressions']);

                return [
                    'strategy' => $row['strategy'],
                    'experiment_variant' => $row['experiment_variant'],
                    'impressions' => (int) $row['impressions'],
                    'clicks' => (int) $row['clicks'],
                    'click_events' => (int) $row['click_events'],
                    'ctr_percent' => round(((int) $row['clicks'] / $imp) * 100, 2),
                    'add_to_carts' => (int) $row['add_to_carts'],
                    'add_to_cart_events' => (int) $row['add_to_cart_events'],
                    'add_to_cart_rate' => round(((int) $row['add_to_carts'] / $imp) * 100, 2),
                    'order_conversions' => (int) $row['order_conversions'],
                    'order_conversion_rate' => round(((int) $row['order_conversions'] / $imp) * 100, 2),
                    'completed_conversions' => (int) $row['completed_conversions'],
                    'completed_conversion_rate' => round(((int) $row['completed_conversions'] / $imp) * 100, 2),
                    'avg_latency_ms' => $row['latency_count'] > 0
                        ? round($row['latency_sum'] / $row['latency_count'], 1)
                        : null,
                    'avg_llm_latency_ms' => $row['llm_latency_count'] > 0
                        ? round($row['llm_latency_sum'] / $row['llm_latency_count'], 1)
                        : null,
                    'total_prompt_tokens' => (int) $row['total_prompt_tokens'],
                    'total_completion_tokens' => (int) $row['total_completion_tokens'],
                    'total_cost_usd' => round((float) $row['total_cost_usd'], 6),
                ];
            })
            ->sort(static fn (array $a, array $b): int => $b['impressions'] <=> $a['impressions']
                ?: strcmp($a['strategy'], $b['strategy']))
            ->values()
            ->all();

        $totalImpressions = array_sum(array_column($buckets, 'impressions'));
        $totalClicks = array_sum(array_column($buckets, 'clicks'));
        $totalAddToCarts = array_sum(array_column($buckets, 'add_to_carts'));
        $totalOrderConv = array_sum(array_column($buckets, 'order_conversions'));
        $totalDoneConv = array_sum(array_column($buckets, 'completed_conversions'));
        $totalLatencySum = array_sum(array_column($buckets, 'latency_sum'));
        $totalLatencyCount = array_sum(array_column($buckets, 'latency_count'));
        $totalCost = array_sum(array_column($buckets, 'total_cost_usd'));

        return [
            'data' => $groups,
            'summary' => [
                'impressions' => $totalImpressions,
                'clicks' => $totalClicks,
                'ctr_percent' => $totalImpressions > 0 ? round($totalClicks / $totalImpressions * 100, 2) : 0.0,
                'add_to_carts' => $totalAddToCarts,
                'add_to_cart_rate' => $totalImpressions > 0 ? round($totalAddToCarts / $totalImpressions * 100, 2) : 0.0,
                'order_conversions' => $totalOrderConv,
                'order_conversion_rate' => $totalImpressions > 0 ? round($totalOrderConv / $totalImpressions * 100, 2) : 0.0,
                'completed_conversions' => $totalDoneConv,
                'completed_conversion_rate' => $totalImpressions > 0 ? round($totalDoneConv / $totalImpressions * 100, 2) : 0.0,
                'avg_latency_ms' => $totalLatencyCount > 0 ? round($totalLatencySum / $totalLatencyCount, 1) : null,
                'total_cost_usd' => round($totalCost, 6),
            ],
            'meta' => [
                'from' => $from,
                'to' => $to,
                'window_hours' => $windowHours,
                'logs_analyzed' => $totalImpressions,
                'ab_enabled' => (bool) config('recommendation.ab_testing.enabled', false),
                'experiment_key' => (string) config('recommendation.ab_testing.experiment_key', 'exp_v1'),
            ],
        ];
    }

    /**
     * SPEC-07: Danh sách lịch sử phiên gợi ý phục vụ AI Pipeline Inspector.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listRecommendationLogs(array $filters): array
    {
        $tz = $this->timezone();
        $from = $this->normalizeString($filters['from'] ?? null);
        $to = $this->normalizeString($filters['to'] ?? null);
        $strategy = $this->normalizeString($filters['strategy'] ?? null);
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        $source = $this->normalizeString($filters['source'] ?? null);
        $converted = $this->normalizeString($filters['converted'] ?? null);
        $windowHours = min(max(1, (int) ($filters['window_hours'] ?? 24)), 720);
        $perPage = min(max(1, (int) ($filters['per_page'] ?? 15)), 50);
        $page = max(1, (int) ($filters['page'] ?? 1));

        $baseQuery = RecommendationLog::query()
            ->with([
                'user:id,name,email',
                'events:id,recommendation_log_id,event_type',
            ])
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay()->utc()))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<=', Carbon::createFromFormat('Y-m-d', $to, $tz)->endOfDay()->utc()))
            ->when($strategy !== null, fn (Builder $query) => $query->where('strategy', $strategy))
            ->when($userId !== null && $userId > 0, fn (Builder $query) => $query->where('user_id', $userId))
            ->when($source === 'profile', fn (Builder $query) => $query->whereNull('query_text'))
            ->when($source === 'ai_barista', fn (Builder $query) => $query->whereNotNull('query_text'))
            ->latest('id');

        if ($converted === 'yes' || $converted === 'no') {
            $allLogs = $baseQuery->limit(2000)->get();
            $ordersByUser = $this->loadOrdersForLogs($allLogs, $windowHours);

            $resolved = $allLogs->map(function (RecommendationLog $log) use ($ordersByUser, $windowHours): array {
                return [
                    'log' => $log,
                    'conversion' => $this->resolveConversionForLog($log, $ordersByUser->get($log->user_id, collect()), $windowHours),
                ];
            })->filter(function (array $entry) use ($converted): bool {
                $isConverted = $entry['conversion']['is_converted'];

                return $converted === 'yes' ? $isConverted : ! $isConverted;
            })->values();

            $total = $resolved->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $currentPage = min($page, $lastPage);
            $pageItems = $resolved->forPage($currentPage, $perPage)->values();

            $pageLogs = $pageItems->pluck('log');
            $conversionsByLogId = $pageItems->mapWithKeys(fn (array $entry): array => [$entry['log']->id => $entry['conversion']])->all();
        } else {
            $paginator = $baseQuery->paginate($perPage, ['*'], 'page', $page);
            $total = $paginator->total();
            $lastPage = $paginator->lastPage();
            $currentPage = $paginator->currentPage();
            /** @var Collection<int, RecommendationLog> $pageLogs */
            $pageLogs = collect($paginator->items());
            $ordersByUser = $this->loadOrdersForLogs($pageLogs, $windowHours);
            $conversionsByLogId = $pageLogs->mapWithKeys(fn (RecommendationLog $log): array => [
                $log->id => $this->resolveConversionForLog($log, $ordersByUser->get($log->user_id, collect()), $windowHours),
            ])->all();
        }

        $matchedDrinkIds = collect($conversionsByLogId)
            ->pluck('matched_drink_id')
            ->filter(fn ($id): bool => is_int($id) && $id > 0)
            ->unique()
            ->values()
            ->all();

        $drinkNames = $matchedDrinkIds !== []
            ? Drink::withTrashed()->whereIn('id', $matchedDrinkIds)->pluck('name', 'id')->all()
            : [];

        $rows = $pageLogs->map(function (RecommendationLog $log) use ($conversionsByLogId, $drinkNames): array {
            $conv = $conversionsByLogId[$log->id] ?? $this->emptyConversion();
            $ctx = is_array($log->context_snapshot) ? $log->context_snapshot : [];
            $matchedId = $conv['matched_drink_id'];

            return [
                'id' => $log->id,
                'created_at' => $log->created_at?->toIso8601String(),
                'source' => $log->query_text !== null ? 'ai_barista' : 'profile',
                'strategy' => $log->strategy ?: 'unknown',
                'experiment_variant' => $log->experiment_variant,
                'query_text' => $log->query_text,
                'user' => $log->user !== null ? [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                    'email' => $log->user->email,
                    'masked_email' => self::maskEmail($log->user->email),
                ] : null,
                'context_summary' => [
                    'temperature' => $ctx['temperature'] ?? null,
                    'weather' => $ctx['weather'] ?? null,
                    'hour' => $ctx['hour'] ?? null,
                    'current_time' => $ctx['current_time'] ?? null,
                    'location_name' => $ctx['location_name'] ?? null,
                    'occasion' => $ctx['occasion'] ?? null,
                    'user_tier' => $ctx['user_tier'] ?? null,
                ],
                'candidate_count' => is_array($log->candidate_drink_ids) ? count($log->candidate_drink_ids) : 0,
                'final_count' => is_array($log->final_ranked_ids) ? count($log->final_ranked_ids) : 0,
                'latency_ms' => $log->latency_ms,
                'llm_latency_ms' => $log->llm_latency_ms,
                'prompt_tokens' => $log->prompt_tokens,
                'completion_tokens' => $log->completion_tokens,
                'estimated_cost_usd' => $log->estimated_cost_usd,
                'events_summary' => [
                    'clicks' => $log->events->where('event_type', 'click')->count(),
                    'add_to_carts' => $log->events->where('event_type', 'add_to_cart')->count(),
                ],
                'conversion' => [
                    'is_converted' => $conv['is_converted'],
                    'is_completed' => $conv['is_completed'],
                    'matched_drink_id' => $matchedId,
                    'matched_drink_name' => $matchedId !== null ? ($drinkNames[$matchedId] ?? "Món #{$matchedId}") : null,
                    'matched_rank' => $conv['matched_rank'],
                    'order_id' => $conv['order_id'],
                ],
            ];
        })->values()->all();

        $availableStrategies = RecommendationLog::query()
            ->whereNotNull('strategy')
            ->distinct()
            ->orderBy('strategy')
            ->pluck('strategy')
            ->values()
            ->all();

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'window_hours' => $windowHours,
                'available_strategies' => $availableStrategies,
            ],
        ];
    }

    /**
     * SPEC-07: Soi chi tiết 4 giai đoạn pipeline của 1 phiên gợi ý.
     *
     * @return array<string, mixed>
     */
    public function inspectRecommendationLog(RecommendationLog $log, int $windowHours = 24): array
    {
        $log->load(['user.preference', 'events']);

        $candidateIds = array_values(array_map('intval', is_array($log->candidate_drink_ids) ? $log->candidate_drink_ids : []));
        $finalIds = array_values(array_map('intval', is_array($log->final_ranked_ids) ? $log->final_ranked_ids : []));

        $ordersByUser = $this->loadOrdersForLogs(collect([$log]), $windowHours);
        $conversion = $this->resolveConversionForLog($log, $ordersByUser->get($log->user_id, collect()), $windowHours);

        $allDrinkIds = collect([...$candidateIds, ...$finalIds, $conversion['matched_drink_id']])
            ->merge($log->events->pluck('drink_id'))
            ->filter(fn ($id): bool => is_int($id) && $id > 0)
            ->unique()
            ->values()
            ->all();

        $drinksById = $allDrinkIds !== []
            ? Drink::withTrashed()->whereIn('id', $allDrinkIds)->get()->keyBy('id')
            : collect();

        $ctx = is_array($log->context_snapshot) ? $log->context_snapshot : [];
        $scoreBreakdown = is_array($log->score_breakdown) ? $log->score_breakdown : [];
        [$explanationsById, $legacyExplanationText] = $this->parseExplanations($log->llm_explanation);

        $preRankMap = [];
        foreach ($candidateIds as $index => $drinkId) {
            $preRankMap[$drinkId] = $index + 1;
        }
        $finalSet = array_flip($finalIds);

        $stage3Candidates = [];
        foreach ($candidateIds as $index => $drinkId) {
            $entry = is_array($scoreBreakdown[(string) $drinkId] ?? null) ? $scoreBreakdown[(string) $drinkId] : [];
            $hasSignals = array_intersect(
                array_keys($entry),
                ['semantic', 'collaborative', 'context_popularity', 'rating', 'penalty']
            ) !== [];

            $stage3Candidates[] = [
                'pre_rank' => $index + 1,
                'drink' => $this->serializeDrink($drinksById->get($drinkId), $drinkId),
                'score' => isset($entry['score']) ? (float) $entry['score'] : null,
                'score_breakdown' => $hasSignals ? [
                    'semantic' => isset($entry['semantic']) ? (float) $entry['semantic'] : 0.0,
                    'collaborative' => isset($entry['collaborative']) ? (float) $entry['collaborative'] : 0.0,
                    'context_popularity' => isset($entry['context_popularity']) ? (float) $entry['context_popularity'] : 0.0,
                    'rating' => isset($entry['rating']) ? (float) $entry['rating'] : 0.0,
                    'penalty' => isset($entry['penalty']) ? (float) $entry['penalty'] : 0.0,
                ] : null,
                'selected_in_final' => isset($finalSet[$drinkId]),
            ];
        }

        $stage4Rerank = [];
        foreach ($finalIds as $index => $drinkId) {
            $finalRank = $index + 1;
            $preRank = $preRankMap[$drinkId] ?? null;
            $entry = is_array($scoreBreakdown[(string) $drinkId] ?? null) ? $scoreBreakdown[(string) $drinkId] : [];

            $stage4Rerank[] = [
                'final_rank' => $finalRank,
                'pre_rank' => $preRank,
                'rank_delta' => $preRank !== null ? ($preRank - $finalRank) : null,
                'drink' => $this->serializeDrink($drinksById->get($drinkId), $drinkId),
                'score' => isset($entry['score']) ? (float) $entry['score'] : null,
                'explanation' => $explanationsById[$drinkId] ?? null,
            ];
        }

        $matchedDrinkId = $conversion['matched_drink_id'];
        $matchedDrink = $matchedDrinkId !== null ? $drinksById->get($matchedDrinkId) : null;
        $preference = $log->user?->preference;

        return [
            'data' => [
                'summary' => [
                    'id' => $log->id,
                    'created_at' => $log->created_at?->toIso8601String(),
                    'source' => $log->query_text !== null ? 'ai_barista' : 'profile',
                    'strategy' => $log->strategy ?: 'unknown',
                    'experiment_variant' => $log->experiment_variant,
                    'latency_ms' => $log->latency_ms,
                    'llm_latency_ms' => $log->llm_latency_ms,
                    'prompt_tokens' => $log->prompt_tokens,
                    'completion_tokens' => $log->completion_tokens,
                    'estimated_cost_usd' => $log->estimated_cost_usd,
                    'events_summary' => [
                        'clicks' => $log->events->where('event_type', 'click')->count(),
                        'add_to_carts' => $log->events->where('event_type', 'add_to_cart')->count(),
                    ],
                    'conversion' => [
                        'is_converted' => $conversion['is_converted'],
                        'is_completed' => $conversion['is_completed'],
                        'matched_drink_id' => $matchedDrinkId,
                        'matched_drink_name' => $matchedDrinkId !== null
                            ? ($matchedDrink?->name ?? "Món #{$matchedDrinkId}")
                            : null,
                        'matched_rank' => $conversion['matched_rank'],
                        'order_id' => $conversion['order_id'],
                    ],
                ],
                'stage_1_input' => [
                    'user' => $log->user !== null ? [
                        'id' => $log->user->id,
                        'name' => $log->user->name,
                        'email' => $log->user->email,
                        'masked_email' => self::maskEmail($log->user->email),
                    ] : null,
                    'user_tier' => $ctx['user_tier'] ?? null,
                    'preference' => $preference !== null ? [
                        'taste_tags' => array_values($preference->taste_tags ?? []),
                        'avoid_allergens' => array_values($preference->avoid_allergens ?? []),
                        'sugar_level_default' => $preference->sugar_level_default?->value,
                        'ice_level_default' => $preference->ice_level_default?->value,
                    ] : null,
                    'context' => [
                        'hour' => $ctx['hour'] ?? null,
                        'current_time' => $ctx['current_time'] ?? null,
                        'current_date' => $ctx['current_date'] ?? null,
                        'weather' => $ctx['weather'] ?? null,
                        'temperature' => $ctx['temperature'] ?? null,
                        'location_name' => $ctx['location_name'] ?? null,
                        'occasion' => $ctx['occasion'] ?? null,
                    ],
                    'query_text' => $log->query_text,
                    'extracted_constraints' => $log->extracted_constraints,
                ],
                'stage_2_prefilter' => $this->buildPreFilterFunnel($ctx['filter_summary'] ?? null),
                'stage_3_candidates' => $stage3Candidates,
                'stage_4_rerank' => [
                    'used_llm' => $explanationsById !== [] || $log->llm_latency_ms !== null || $legacyExplanationText !== null,
                    'items' => $stage4Rerank,
                    'legacy_explanation_text' => $legacyExplanationText,
                    'llm_latency_ms' => $log->llm_latency_ms,
                    'prompt_tokens' => $log->prompt_tokens,
                    'completion_tokens' => $log->completion_tokens,
                    'estimated_cost_usd' => $log->estimated_cost_usd,
                ],
            ],
        ];
    }

    /**
     * @param  Collection<int, RecommendationLog>  $logs
     * @return Collection<int, Collection<int, Order>>
     */
    private function loadOrdersForLogs(Collection $logs, int $windowHours): Collection
    {
        $userIds = $logs->pluck('user_id')->filter()->unique()->values()->all();
        $minTime = $logs->min('created_at');
        $maxTime = $logs->max('created_at')?->copy()->addHours($windowHours);

        if ($userIds === [] || $minTime === null || $maxTime === null) {
            return collect();
        }

        return Order::query()
            ->whereIn('user_id', $userIds)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->whereBetween('created_at', [$minTime, $maxTime])
            ->with('items:id,order_id,drink_id')
            ->get(['id', 'user_id', 'status', 'created_at'])
            ->groupBy('user_id');
    }

    /**
     * @param  Collection<int, Order>  $userOrders
     * @return array{
     *     is_converted: bool,
     *     is_completed: bool,
     *     matched_drink_id: int|null,
     *     matched_position: int|null,
     *     matched_rank: int|null,
     *     order_id: int|null
     * }
     */
    private function resolveConversionForLog(RecommendationLog $log, Collection $userOrders, int $windowHours): array
    {
        $rankedIds = array_values(array_map('intval', is_array($log->final_ranked_ids) ? $log->final_ranked_ids : []));
        if ($rankedIds === [] || $log->created_at === null) {
            return $this->emptyConversion();
        }

        $windowEnd = $log->created_at->copy()->addHours($windowHours);
        $matchedDrinkId = null;
        $matchedPosition = null;
        $matchedOrderId = null;
        $isCompleted = false;

        foreach ($userOrders->sortBy('created_at') as $order) {
            if ($order->created_at === null || $order->created_at->lt($log->created_at) || $order->created_at->gt($windowEnd)) {
                continue;
            }

            $orderDrinkIds = $order->items->pluck('drink_id')->map(static fn ($id): int => (int) $id)->all();
            $intersect = array_values(array_intersect($rankedIds, $orderDrinkIds));
            if ($intersect === []) {
                continue;
            }

            if ($matchedDrinkId === null) {
                $matchedDrinkId = (int) $intersect[0];
                $pos = array_search($matchedDrinkId, $rankedIds, true);
                $matchedPosition = $pos !== false ? (int) $pos : null;
                $matchedOrderId = $order->id;
            }

            if ($order->status === OrderStatus::Done) {
                $isCompleted = true;
            }
        }

        return [
            'is_converted' => $matchedDrinkId !== null,
            'is_completed' => $isCompleted,
            'matched_drink_id' => $matchedDrinkId,
            'matched_position' => $matchedPosition,
            'matched_rank' => $matchedPosition !== null ? $matchedPosition + 1 : null,
            'order_id' => $matchedOrderId,
        ];
    }

    /**
     * @return array{
     *     is_converted: false,
     *     is_completed: false,
     *     matched_drink_id: null,
     *     matched_position: null,
     *     matched_rank: null,
     *     order_id: null
     * }
     */
    private function emptyConversion(): array
    {
        return [
            'is_converted' => false,
            'is_completed' => false,
            'matched_drink_id' => null,
            'matched_position' => null,
            'matched_rank' => null,
            'order_id' => null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $filterSummary
     * @return array<string, mixed>
     */
    private function buildPreFilterFunnel(mixed $filterSummary): array
    {
        if (! is_array($filterSummary) || ! array_key_exists('total_available', $filterSummary)) {
            return [
                'available' => false,
                'summary' => null,
                'temperature_relaxed' => false,
                'funnel_steps' => [],
            ];
        }

        $total = max(0, (int) ($filterSummary['total_available'] ?? 0));
        $base = max(1, $total);
        $current = $total;
        $steps = [
            [
                'key' => 'total_available',
                'label' => 'Menu đang phục vụ',
                'count' => $current,
                'removed' => 0,
                'percent_of_total' => $total > 0 ? 100.0 : 0.0,
            ],
        ];

        $filters = [
            ['key' => 'removed_by_allergy', 'label' => 'Sau lọc dị ứng'],
            ['key' => 'removed_by_price', 'label' => 'Sau lọc ngân sách'],
            ['key' => 'removed_by_calories', 'label' => 'Sau lọc mức calo'],
            ['key' => 'removed_by_temperature', 'label' => 'Sau lọc nhiệt độ'],
        ];

        foreach ($filters as $stepDef) {
            if (! array_key_exists($stepDef['key'], $filterSummary)) {
                continue;
            }

            $removed = max(0, (int) $filterSummary[$stepDef['key']]);
            $current = max(0, $current - $removed);

            $steps[] = [
                'key' => $stepDef['key'],
                'label' => $stepDef['label'],
                'count' => $current,
                'removed' => $removed,
                'percent_of_total' => $total > 0 ? round(($current / $base) * 100, 1) : 0.0,
            ];
        }

        $remaining = array_key_exists('remaining_candidates', $filterSummary)
            ? max(0, (int) $filterSummary['remaining_candidates'])
            : $current;

        $steps[] = [
            'key' => 'remaining_candidates',
            'label' => 'Ứng viên đạt chuẩn đưa vào chấm điểm',
            'count' => $remaining,
            'removed' => 0,
            'percent_of_total' => $total > 0 ? round(($remaining / $base) * 100, 1) : 0.0,
        ];

        return [
            'available' => true,
            'summary' => $filterSummary,
            'temperature_relaxed' => (bool) ($filterSummary['temperature_relaxed'] ?? false),
            'funnel_steps' => $steps,
        ];
    }

    /**
     * @return array{0: array<int, string>, 1: string|null}
     */
    private function parseExplanations(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [[], null];
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $mapped = [];
            foreach ($decoded as $drinkId => $text) {
                if (is_numeric($drinkId) && is_string($text)) {
                    $mapped[(int) $drinkId] = $text;
                }
            }

            return [$mapped, null];
        }

        return [[], $raw];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDrink(?Drink $drink, int $fallbackId): array
    {
        if ($drink === null) {
            return [
                'id' => $fallbackId,
                'name' => "Món #{$fallbackId} (không còn dữ liệu)",
                'category' => null,
                'price' => null,
                'temperature_type' => null,
                'is_deleted' => true,
            ];
        }

        return [
            'id' => $drink->id,
            'name' => $drink->name,
            'category' => $drink->category,
            'price' => (float) $drink->price,
            'temperature_type' => $drink->temperature_type instanceof TemperatureType
                ? $drink->temperature_type->value
                : $drink->temperature_type,
            'is_deleted' => $drink->trashed(),
        ];
    }

    private function normalizeString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
