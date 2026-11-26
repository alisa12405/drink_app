<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Report\AbComparisonReportRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RecommendationEvent;
use App\Models\RecommendationLog;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * UC-10: Món bán nhiều nhất — tính trên order_items của các đơn đã hoàn tất (`done`),
     * có thể lọc theo khoảng ngày tạo đơn. Dùng query builder (không qua Eloquent scope
     * soft-delete của Drink) để vẫn thống kê được cả món đã bị xoá khỏi menu.
     */
    public function bestSellingDrinks(Request $request): JsonResponse
    {
        $limit = min($request->integer('limit', 10), 50);
        // Keep ratings in a separately aggregated query so each rating never
        // multiplies an order item when calculating quantities or revenue.
        $ratings = DB::table('ratings')
            ->when(
                $request->filled('from'),
                fn ($query) => $query->whereDate('ratings.created_at', '>=', $request->date('from')),
            )
            ->when(
                $request->filled('to'),
                fn ($query) => $query->whereDate('ratings.created_at', '<=', $request->date('to')),
            )
            ->select('ratings.drink_id')
            ->selectRaw('AVG(ratings.rating) as average_rating')
            ->groupBy('ratings.drink_id');

        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('drinks', 'drinks.id', '=', 'order_items.drink_id')
            ->leftJoinSub($ratings, 'rating_summary', function (JoinClause $join): void {
                $join->on('rating_summary.drink_id', '=', 'order_items.drink_id');
            })
            ->where('orders.status', OrderStatus::Done->value)
            ->when(
                $request->filled('from'),
                fn ($query) => $query->whereDate('orders.created_at', '>=', $request->date('from')),
            )
            ->when(
                $request->filled('to'),
                fn ($query) => $query->whereDate('orders.created_at', '<=', $request->date('to')),
            )
            ->selectRaw('order_items.drink_id')
            ->selectRaw('drinks.name as drink_name')
            ->selectRaw('drinks.category as drink_category')
            ->selectRaw('SUM(order_items.quantity) as total_quantity')
            ->selectRaw('SUM(order_items.subtotal) as total_revenue')
            ->selectRaw('MAX(rating_summary.average_rating) as average_rating')
            ->groupBy('order_items.drink_id', 'drinks.name', 'drinks.category')
            ->orderByDesc('total_quantity')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'drink_id' => (int) $row->drink_id,
                'drink_name' => $row->drink_name,
                'drink_category' => $row->drink_category,
                'total_quantity' => (int) $row->total_quantity,
                'average_rating' => $row->average_rating === null ? null : (float) $row->average_rating,
                'total_revenue' => (float) $row->total_revenue,
            ]);

        $totalRevenue = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Done->value)
            ->when(
                $request->filled('from'),
                fn ($query) => $query->whereDate('orders.created_at', '>=', $request->date('from')),
            )
            ->when(
                $request->filled('to'),
                fn ($query) => $query->whereDate('orders.created_at', '<=', $request->date('to')),
            )
            ->sum('order_items.subtotal');

        return response()->json([
            'data' => $rows,
            'meta' => [
                'status_counted' => OrderStatus::Done->value,
                'total_revenue' => (float) $totalRevenue,
                'from' => $request->string('from')->toString() ?: null,
                'to' => $request->string('to')->toString() ?: null,
                'limit' => $limit,
            ],
        ]);
    }

    /**
     * UC-10 + SPEC-03: Hiệu quả gợi ý — đối chiếu `recommendation_logs.final_ranked_ids`
     * với đơn hàng trong cửa sổ thời gian sau đó:
     * - `conversion_rate` (tính mọi đơn chưa hủy: status != 'cancelled')
     * - `completed_conversion_rate` (chỉ tính đơn hoàn tất: status == 'done')
     */
    public function recommendationEffectiveness(Request $request): JsonResponse
    {
        $windowHours = min($request->integer('window_hours', 24), 24 * 30);
        $limit = min($request->integer('limit', 500), 2000);

        $logs = RecommendationLog::query()
            ->when(
                $request->filled('from'),
                fn ($query) => $query->whereDate('created_at', '>=', $request->date('from')),
            )
            ->when(
                $request->filled('to'),
                fn ($query) => $query->whereDate('created_at', '<=', $request->date('to')),
            )
            ->latest()
            ->limit($limit)
            ->get(['id', 'user_id', 'final_ranked_ids', 'created_at'])
            ->filter(fn (RecommendationLog $log): bool => ! empty($log->final_ranked_ids))
            ->values();

        $totalLogs = $logs->count();
        $convertedLogs = 0;
        $completedLogs = 0;
        $positionCounts = [];

        foreach ($logs as $log) {
            $rankedIds = $log->final_ranked_ids ?? [];

            if (empty($rankedIds)) {
                continue;
            }

            $windowEnd = $log->created_at->copy()->addHours($windowHours);

            $purchasedDrinkId = OrderItem::query()
                ->whereIn('drink_id', $rankedIds)
                ->whereHas('order', fn ($query) => $query
                    ->where('user_id', $log->user_id)
                    ->where('status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('created_at', [$log->created_at, $windowEnd]))
                ->value('drink_id');

            if ($purchasedDrinkId !== null) {
                $convertedLogs++;
                $position = array_search($purchasedDrinkId, $rankedIds, true);
                if ($position !== false) {
                    $positionCounts[$position] = ($positionCounts[$position] ?? 0) + 1;
                }
            }

            $completedMatchExists = OrderItem::query()
                ->whereIn('drink_id', $rankedIds)
                ->whereHas('order', fn ($query) => $query
                    ->where('user_id', $log->user_id)
                    ->where('status', OrderStatus::Done->value)
                    ->whereBetween('created_at', [$log->created_at, $windowEnd]))
                ->exists();

            if ($completedMatchExists) {
                $completedLogs++;
            }
        }

        ksort($positionCounts);

        return response()->json([
            'data' => [
                'total_recommendations' => $totalLogs,
                'converted_recommendations' => $convertedLogs,
                'conversion_rate' => $totalLogs > 0 ? round($convertedLogs / $totalLogs * 100, 2) : 0.0,
                'completed_recommendations' => $completedLogs,
                'completed_conversion_rate' => $totalLogs > 0 ? round($completedLogs / $totalLogs * 100, 2) : 0.0,
                'conversion_by_position' => (object) $positionCounts,
            ],
            'meta' => [
                'window_hours' => $windowHours,
                'from' => $request->string('from')->toString() ?: null,
                'to' => $request->string('to')->toString() ?: null,
                'logs_analyzed' => $totalLogs,
            ],
        ]);
    }

    /**
     * SPEC-03: So sánh hiệu quả A/B giữa các chiến lược gợi ý
     * (Impressions, CTR, Add-to-Cart, Order Conversion, Completed Conversion, Latency, Cost).
     */
    public function abComparison(AbComparisonReportRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $windowHours = (int) ($validated['window_hours'] ?? 24);
        $limit = (int) ($validated['limit'] ?? 2000);

        $logs = RecommendationLog::query()
            ->when(
                $request->filled('from'),
                fn ($query) => $query->whereDate('created_at', '>=', $request->date('from')),
            )
            ->when(
                $request->filled('to'),
                fn ($query) => $query->whereDate('created_at', '<=', $request->date('to')),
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
            return response()->json([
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
                    'from' => $validated['from'] ?? null,
                    'to' => $validated['to'] ?? null,
                    'window_hours' => $windowHours,
                    'logs_analyzed' => 0,
                    'ab_enabled' => (bool) config('recommendation.ab_testing.enabled', false),
                    'experiment_key' => (string) config('recommendation.ab_testing.experiment_key', 'exp_v1'),
                ],
            ]);
        }

        $logIds = $logs->pluck('id')->all();
        $userIds = $logs->pluck('user_id')->unique()->values()->all();
        $minTime = $logs->min('created_at');
        $maxTime = $logs->max('created_at')?->copy()->addHours($windowHours);

        $eventsByLog = RecommendationEvent::query()
            ->whereIn('recommendation_log_id', $logIds)
            ->get(['recommendation_log_id', 'event_type'])
            ->groupBy('recommendation_log_id');

        $ordersByUser = Order::query()
            ->whereIn('user_id', $userIds)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->when(
                $minTime !== null && $maxTime !== null,
                fn ($query) => $query->whereBetween('created_at', [$minTime, $maxTime]),
            )
            ->with('items:id,order_id,drink_id')
            ->get(['id', 'user_id', 'status', 'created_at'])
            ->groupBy('user_id');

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

            $rankedIds = array_map('intval', is_array($log->final_ranked_ids) ? $log->final_ranked_ids : []);
            if ($rankedIds !== [] && $log->created_at !== null) {
                $windowEnd = $log->created_at->copy()->addHours($windowHours);
                $userOrders = $ordersByUser->get($log->user_id, collect());

                $hasOrderMatch = false;
                $hasDoneMatch = false;

                foreach ($userOrders as $order) {
                    if ($order->created_at === null || $order->created_at->lt($log->created_at) || $order->created_at->gt($windowEnd)) {
                        continue;
                    }

                    $orderDrinkIds = $order->items->pluck('drink_id')->map(static fn ($id): int => (int) $id)->all();
                    if (array_intersect($rankedIds, $orderDrinkIds) === []) {
                        continue;
                    }

                    $hasOrderMatch = true;
                    if ($order->status === OrderStatus::Done) {
                        $hasDoneMatch = true;
                        break;
                    }
                }

                if ($hasOrderMatch) {
                    $buckets[$groupKey]['order_conversions']++;
                }
                if ($hasDoneMatch) {
                    $buckets[$groupKey]['completed_conversions']++;
                }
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

        return response()->json([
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
                'from' => $validated['from'] ?? null,
                'to' => $validated['to'] ?? null,
                'window_hours' => $windowHours,
                'logs_analyzed' => $totalImpressions,
                'ab_enabled' => (bool) config('recommendation.ab_testing.enabled', false),
                'experiment_key' => (string) config('recommendation.ab_testing.experiment_key', 'exp_v1'),
            ],
        ]);
    }
}
