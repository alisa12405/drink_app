<?php

namespace App\Services\Report;

use App\Enums\OrderStatus;
use App\Enums\TemperatureType;
use App\Models\Order;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BusinessReportService
{
    public function timezone(): string
    {
        return (string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function overview(array $filters): array
    {
        $tz = $this->timezone();
        $from = $this->normalizeDateString($filters['from'] ?? null);
        $to = $this->normalizeDateString($filters['to'] ?? null);
        $requestedGranularity = (string) ($filters['granularity'] ?? 'auto');

        $currentOrders = $this->applyTimezoneDateRange(
            Order::query()->select(['id', 'status', 'total_price', 'created_at']),
            'created_at',
            $from,
            $to,
            $tz,
        )->get();

        $currentKpis = $this->calculateKpis($currentOrders);

        $previousPeriod = null;
        $changes = [
            'revenue_pct' => null,
            'completed_orders_pct' => null,
            'aov_pct' => null,
            'cancellation_rate_delta' => null,
        ];

        if ($from !== null && $to !== null) {
            $fromDate = Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay();
            $toDate = Carbon::createFromFormat('Y-m-d', $to, $tz)->startOfDay();
            $days = (int) $fromDate->diffInDays($toDate) + 1;

            $prevToDate = $fromDate->copy()->subDay();
            $prevFromDate = $prevToDate->copy()->subDays($days - 1);
            $prevFrom = $prevFromDate->toDateString();
            $prevTo = $prevToDate->toDateString();

            $prevOrders = $this->applyTimezoneDateRange(
                Order::query()->select(['id', 'status', 'total_price', 'created_at']),
                'created_at',
                $prevFrom,
                $prevTo,
                $tz,
            )->get();

            $prevKpis = $this->calculateKpis($prevOrders);
            $previousPeriod = [
                'from' => $prevFrom,
                'to' => $prevTo,
                'kpis' => $prevKpis,
            ];

            $changes = [
                'revenue_pct' => $this->percentageChange($currentKpis['total_revenue'], $prevKpis['total_revenue']),
                'completed_orders_pct' => $this->percentageChange($currentKpis['completed_orders'], $prevKpis['completed_orders']),
                'aov_pct' => $this->percentageChange($currentKpis['aov'], $prevKpis['aov']),
                'cancellation_rate_delta' => round($currentKpis['cancellation_rate'] - $prevKpis['cancellation_rate'], 2),
            ];
        }

        $doneOrders = $currentOrders->where('status', OrderStatus::Done)->values();
        $granularity = $this->resolveGranularity($requestedGranularity, $from, $to, $doneOrders, $tz);
        $series = $this->buildRevenueSeries($doneOrders, $from, $to, $granularity, $tz);

        return [
            'data' => [
                'kpis' => $currentKpis,
                'previous_period' => $previousPeriod,
                'changes' => $changes,
                'series' => $series,
            ],
            'meta' => [
                'from' => $from,
                'to' => $to,
                'granularity' => $granularity,
                'timezone' => $tz,
                'status_counted' => OrderStatus::Done->value,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function peakHours(array $filters): array
    {
        $tz = $this->timezone();
        $from = $this->normalizeDateString($filters['from'] ?? null);
        $to = $this->normalizeDateString($filters['to'] ?? null);

        $orders = $this->applyTimezoneDateRange(
            Order::query()
                ->where('status', OrderStatus::Done->value)
                ->select(['id', 'total_price', 'created_at']),
            'created_at',
            $from,
            $to,
            $tz,
        )->get();

        /** @var array<int, array{hour: int, label: string, orders_count: int, revenue: float}> $hours */
        $hours = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $hours[$hour] = [
                'hour' => $hour,
                'label' => sprintf('%02d:00', $hour),
                'orders_count' => 0,
                'revenue' => 0.0,
            ];
        }

        $shifts = [
            'morning' => [
                'key' => 'morning',
                'label' => 'Sáng (06:00–10:59)',
                'orders_count' => 0,
                'revenue' => 0.0,
            ],
            'noon' => [
                'key' => 'noon',
                'label' => 'Trưa (11:00–13:59)',
                'orders_count' => 0,
                'revenue' => 0.0,
            ],
            'afternoon' => [
                'key' => 'afternoon',
                'label' => 'Chiều (14:00–17:59)',
                'orders_count' => 0,
                'revenue' => 0.0,
            ],
            'evening' => [
                'key' => 'evening',
                'label' => 'Tối & Đêm (18:00–05:59)',
                'orders_count' => 0,
                'revenue' => 0.0,
            ],
        ];

        foreach ($orders as $order) {
            if ($order->created_at === null) {
                continue;
            }

            $hour = (int) $order->created_at->copy()->timezone($tz)->format('G');
            $revenue = (float) $order->total_price;

            $hours[$hour]['orders_count']++;
            $hours[$hour]['revenue'] += $revenue;

            $shiftKey = match (true) {
                $hour >= 6 && $hour <= 10 => 'morning',
                $hour >= 11 && $hour <= 13 => 'noon',
                $hour >= 14 && $hour <= 17 => 'afternoon',
                default => 'evening',
            };
            $shifts[$shiftKey]['orders_count']++;
            $shifts[$shiftKey]['revenue'] += $revenue;
        }

        foreach ($hours as &$hourRow) {
            $hourRow['revenue'] = round($hourRow['revenue'], 2);
        }
        unset($hourRow);

        foreach ($shifts as &$shiftRow) {
            $shiftRow['revenue'] = round($shiftRow['revenue'], 2);
        }
        unset($shiftRow);

        $peakHour = null;
        $maxOrders = 0;
        foreach ($hours as $hourRow) {
            if ($hourRow['orders_count'] > $maxOrders || ($hourRow['orders_count'] > 0 && $hourRow['orders_count'] === $maxOrders && $peakHour !== null && $hourRow['revenue'] > $peakHour['revenue'])) {
                $maxOrders = $hourRow['orders_count'];
                $peakHour = $hourRow;
            }
        }

        return [
            'data' => [
                'hours' => array_values($hours),
                'shifts' => array_values($shifts),
                'peak_hour' => $peakHour,
            ],
            'meta' => [
                'from' => $from,
                'to' => $to,
                'timezone' => $tz,
                'total_orders' => $orders->count(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function weatherCorrelation(array $filters): array
    {
        $tz = $this->timezone();
        $from = $this->normalizeDateString($filters['from'] ?? null);
        $to = $this->normalizeDateString($filters['to'] ?? null);

        $orders = $this->applyTimezoneDateRange(
            Order::query()
                ->where('status', OrderStatus::Done->value)
                ->select(['id', 'context_snapshot', 'created_at'])
                ->with([
                    'items:id,order_id,drink_id,quantity,subtotal',
                    'items.drink' => fn ($query) => $query->withTrashed()->select(['id', 'name', 'category', 'temperature_type']),
                ]),
            'created_at',
            $from,
            $to,
            $tz,
        )->get();

        $bands = [
            'cool' => $this->emptyWeatherBand('cool', 'Mát / Lạnh (≤ 20°C)'),
            'mild' => $this->emptyWeatherBand('mild', 'Dễ chịu (21–27°C)'),
            'hot' => $this->emptyWeatherBand('hot', 'Nóng (≥ 28°C)'),
            'unknown' => $this->emptyWeatherBand('unknown', 'Chưa rõ nhiệt độ'),
        ];

        $categoryTotals = [];
        $totalItems = 0;

        foreach ($orders as $order) {
            $snapshot = is_array($order->context_snapshot) ? $order->context_snapshot : [];
            $temperature = $snapshot['temperature'] ?? null;

            $bandKey = match (true) {
                is_numeric($temperature) && (float) $temperature <= 20.0 => 'cool',
                is_numeric($temperature) && (float) $temperature < 28.0 => 'mild',
                is_numeric($temperature) && (float) $temperature >= 28.0 => 'hot',
                default => 'unknown',
            };

            $bands[$bandKey]['orders_count']++;

            foreach ($order->items as $item) {
                $qty = max(1, (int) $item->quantity);
                $bands[$bandKey]['items_count'] += $qty;
                $totalItems += $qty;

                $drink = $item->drink;
                $tempType = $drink?->temperature_type instanceof TemperatureType
                    ? $drink->temperature_type->value
                    : (string) ($drink?->temperature_type ?? TemperatureType::Both->value);

                if (! isset($bands[$bandKey]['temperature_counts'][$tempType])) {
                    $tempType = TemperatureType::Both->value;
                }
                $bands[$bandKey]['temperature_counts'][$tempType] += $qty;

                $category = trim((string) ($drink?->category ?? 'Khác'));
                if ($category === '') {
                    $category = 'Khác';
                }
                $bands[$bandKey]['category_counts'][$category] = ($bands[$bandKey]['category_counts'][$category] ?? 0) + $qty;
                $categoryTotals[$category] = ($categoryTotals[$category] ?? 0) + $qty;
            }
        }

        arsort($categoryTotals);
        $categories = array_keys($categoryTotals);

        $formattedBands = [];
        foreach ($bands as $band) {
            $bandItems = max(1, (int) $band['items_count']);
            $hasItems = $band['items_count'] > 0;

            $byTempType = [];
            foreach ([TemperatureType::Cold->value, TemperatureType::Hot->value, TemperatureType::Both->value] as $tempKey) {
                $count = (int) $band['temperature_counts'][$tempKey];
                $byTempType[$tempKey] = [
                    'count' => $count,
                    'percent' => $hasItems ? round(($count / $bandItems) * 100, 1) : 0.0,
                ];
            }

            $byCategory = [];
            foreach ($categories as $category) {
                $count = (int) ($band['category_counts'][$category] ?? 0);
                $byCategory[$category] = [
                    'count' => $count,
                    'percent' => $hasItems ? round(($count / $bandItems) * 100, 1) : 0.0,
                ];
            }

            $formattedBands[] = [
                'band' => $band['band'],
                'label' => $band['label'],
                'orders_count' => $band['orders_count'],
                'items_count' => $band['items_count'],
                'by_temperature_type' => $byTempType,
                'by_category' => $byCategory,
            ];
        }

        return [
            'data' => [
                'bands' => $formattedBands,
                'categories' => $categories,
            ],
            'meta' => [
                'from' => $from,
                'to' => $to,
                'timezone' => $tz,
                'total_orders' => $orders->count(),
                'total_items' => $totalItems,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function bestSellingDrinks(array $filters): array
    {
        $limit = min(max(1, (int) ($filters['limit'] ?? 10)), 50);
        $from = $this->normalizeDateString($filters['from'] ?? null);
        $to = $this->normalizeDateString($filters['to'] ?? null);

        // Keep ratings in a separately aggregated query so each rating never
        // multiplies an order item when calculating quantities or revenue.
        $ratings = DB::table('ratings')
            ->when(
                $from !== null,
                fn (QueryBuilder $query) => $query->whereDate('ratings.created_at', '>=', $from),
            )
            ->when(
                $to !== null,
                fn (QueryBuilder $query) => $query->whereDate('ratings.created_at', '<=', $to),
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
                $from !== null,
                fn (QueryBuilder $query) => $query->whereDate('orders.created_at', '>=', $from),
            )
            ->when(
                $to !== null,
                fn (QueryBuilder $query) => $query->whereDate('orders.created_at', '<=', $to),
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
                $from !== null,
                fn (QueryBuilder $query) => $query->whereDate('orders.created_at', '>=', $from),
            )
            ->when(
                $to !== null,
                fn (QueryBuilder $query) => $query->whereDate('orders.created_at', '<=', $to),
            )
            ->sum('order_items.subtotal');

        return [
            'data' => $rows,
            'meta' => [
                'status_counted' => OrderStatus::Done->value,
                'total_revenue' => (float) $totalRevenue,
                'from' => $from,
                'to' => $to,
                'limit' => $limit,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function exportSalesCsv(array $filters): StreamedResponse
    {
        $overview = $this->overview($filters);
        $bestSellers = $this->bestSellingDrinks([...$filters, 'limit' => 50]);

        $fromLabel = $overview['meta']['from'] ?? 'all';
        $toLabel = $overview['meta']['to'] ?? 'today';
        $filename = "smart-drink-report-{$fromLabel}-to-{$toLabel}.csv";

        return response()->streamDownload(function () use ($overview, $bestSellers): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM so Microsoft Excel on Windows opens Vietnamese text without mojibake.
            fwrite($handle, "\xEF\xBB\xBF");

            $kpis = $overview['data']['kpis'];
            $changes = $overview['data']['changes'];

            $this->writeCsvRow($handle, ['BÁO CÁO KINH DOANH SMART DRINK']);
            $this->writeCsvRow($handle, ['Từ ngày', $overview['meta']['from'] ?? 'Tất cả', 'Đến ngày', $overview['meta']['to'] ?? 'Hiện tại']);
            $this->writeCsvRow($handle, []);

            $this->writeCsvRow($handle, ['CHỈ SỐ KPI', 'GIÁ TRỊ', 'SO VỚI KỲ TRƯỚC']);
            $this->writeCsvRow($handle, ['Tổng doanh thu (đơn hoàn tất)', $kpis['total_revenue'], $this->formatDeltaCsv($changes['revenue_pct'], '%')]);
            $this->writeCsvRow($handle, ['Số đơn hoàn tất', $kpis['completed_orders'], $this->formatDeltaCsv($changes['completed_orders_pct'], '%')]);
            $this->writeCsvRow($handle, ['Giá trị đơn trung bình (AOV)', $kpis['aov'], $this->formatDeltaCsv($changes['aov_pct'], '%')]);
            $this->writeCsvRow($handle, ['Tổng đơn tạo trong kỳ', $kpis['total_orders'], '']);
            $this->writeCsvRow($handle, ['Số đơn hủy', $kpis['cancelled_orders'], '']);
            $this->writeCsvRow($handle, ['Tỉ lệ hủy (%)', $kpis['cancellation_rate'], $this->formatDeltaCsv($changes['cancellation_rate_delta'], ' điểm %')]);
            $this->writeCsvRow($handle, []);

            $this->writeCsvRow($handle, ['DOANH THU & SỐ ĐƠN THEO THỜI GIAN']);
            $this->writeCsvRow($handle, ['Mốc thời gian', 'Nhãn hiển thị', 'Số đơn hoàn tất', 'Doanh thu (VND)']);
            foreach ($overview['data']['series'] as $point) {
                $this->writeCsvRow($handle, [
                    $point['bucket'],
                    $point['label'],
                    $point['orders_count'],
                    $point['revenue'],
                ]);
            }
            $this->writeCsvRow($handle, []);

            $this->writeCsvRow($handle, ['TOP MÓN BÁN CHẠY (ĐƠN HOÀN TẤT)']);
            $this->writeCsvRow($handle, ['Hạng', 'Mã món', 'Tên món', 'Danh mục', 'Số lượng bán', 'Đánh giá TB', 'Doanh thu (VND)']);
            foreach ($bestSellers['data'] as $index => $row) {
                $this->writeCsvRow($handle, [
                    $index + 1,
                    $row['drink_id'],
                    $row['drink_name'],
                    $row['drink_category'],
                    $row['total_quantity'],
                    $row['average_rating'] !== null ? number_format((float) $row['average_rating'], 1) : '',
                    $row['total_revenue'],
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{total_revenue: float, completed_orders: int, aov: float, total_orders: int, cancelled_orders: int, cancellation_rate: float}
     */
    private function calculateKpis(Collection $orders): array
    {
        $totalOrders = $orders->count();
        $completed = $orders->where('status', OrderStatus::Done);
        $cancelledCount = $orders->where('status', OrderStatus::Cancelled)->count();

        $completedCount = $completed->count();
        $totalRevenue = round((float) $completed->sum(fn (Order $order): float => (float) $order->total_price), 2);
        $aov = $completedCount > 0 ? round($totalRevenue / $completedCount, 0) : 0.0;
        $cancellationRate = $totalOrders > 0 ? round(($cancelledCount / $totalOrders) * 100, 2) : 0.0;

        return [
            'total_revenue' => $totalRevenue,
            'completed_orders' => $completedCount,
            'aov' => $aov,
            'total_orders' => $totalOrders,
            'cancelled_orders' => $cancelledCount,
            'cancellation_rate' => $cancellationRate,
        ];
    }

    private function percentageChange(float|int $current, float|int $previous): ?float
    {
        $cur = (float) $current;
        $prev = (float) $previous;

        if ($prev <= 0.0) {
            return $cur > 0.0 ? 100.0 : null;
        }

        return round((($cur - $prev) / $prev) * 100, 1);
    }

    /**
     * @param  Collection<int, Order>  $doneOrders
     */
    private function resolveGranularity(
        string $requested,
        ?string $from,
        ?string $to,
        Collection $doneOrders,
        string $tz,
    ): string {
        if (in_array($requested, ['day', 'week', 'month'], true)) {
            return $requested;
        }

        if ($from !== null && $to !== null) {
            $days = Carbon::createFromFormat('Y-m-d', $from, $tz)->diffInDays(Carbon::createFromFormat('Y-m-d', $to, $tz)) + 1;
        } elseif ($doneOrders->isNotEmpty()) {
            $minCreated = $doneOrders->min('created_at');
            $maxCreated = $doneOrders->max('created_at');
            $days = ($minCreated instanceof CarbonInterface && $maxCreated instanceof CarbonInterface)
                ? $minCreated->copy()->timezone($tz)->startOfDay()->diffInDays($maxCreated->copy()->timezone($tz)->startOfDay()) + 1
                : 1;
        } else {
            return 'day';
        }

        if ($days <= 31) {
            return 'day';
        }
        if ($days <= 120) {
            return 'week';
        }

        return 'month';
    }

    /**
     * @param  Collection<int, Order>  $doneOrders
     * @return list<array{bucket: string, label: string, orders_count: int, revenue: float}>
     */
    private function buildRevenueSeries(
        Collection $doneOrders,
        ?string $from,
        ?string $to,
        string $granularity,
        string $tz,
    ): array {
        $start = $from !== null
            ? Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay()
            : null;
        $end = $to !== null
            ? Carbon::createFromFormat('Y-m-d', $to, $tz)->startOfDay()
            : null;

        if (($start === null || $end === null) && $doneOrders->isNotEmpty()) {
            $dates = $doneOrders
                ->pluck('created_at')
                ->filter(fn ($dt): bool => $dt instanceof CarbonInterface)
                ->map(fn (CarbonInterface $dt): Carbon => Carbon::instance($dt)->timezone($tz)->startOfDay());

            if ($dates->isNotEmpty()) {
                $start ??= $dates->min()->copy();
                $end ??= $dates->max()->copy();
            }
        }

        /** @var array<string, array{bucket: string, label: string, orders_count: int, revenue: float}> $buckets */
        $buckets = [];

        if ($start !== null && $end !== null && $start->lte($end)) {
            $cursor = match ($granularity) {
                'week' => $start->copy()->startOfWeek(CarbonInterface::MONDAY),
                'month' => $start->copy()->startOfMonth(),
                default => $start->copy(),
            };

            $limitGuard = 0;
            while ($cursor->lte($end) && $limitGuard < 400) {
                $limitGuard++;
                [$key, $label] = $this->bucketKeyAndLabel($cursor, $granularity);
                $buckets[$key] ??= [
                    'bucket' => $key,
                    'label' => $label,
                    'orders_count' => 0,
                    'revenue' => 0.0,
                ];

                $cursor = match ($granularity) {
                    'week' => $cursor->addWeek(),
                    'month' => $cursor->addMonth(),
                    default => $cursor->addDay(),
                };
            }
        }

        foreach ($doneOrders as $order) {
            if ($order->created_at === null) {
                continue;
            }

            $localTime = $order->created_at->copy()->timezone($tz);
            [$key, $label] = $this->bucketKeyAndLabel($localTime, $granularity);

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'bucket' => $key,
                    'label' => $label,
                    'orders_count' => 0,
                    'revenue' => 0.0,
                ];
            }

            $buckets[$key]['orders_count']++;
            $buckets[$key]['revenue'] += (float) $order->total_price;
        }

        ksort($buckets);

        return array_values(array_map(static function (array $row): array {
            $row['revenue'] = round($row['revenue'], 2);

            return $row;
        }, $buckets));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function bucketKeyAndLabel(CarbonInterface $date, string $granularity): array
    {
        return match ($granularity) {
            'week' => [
                $date->copy()->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d'),
                'Tuần '.$date->copy()->startOfWeek(CarbonInterface::MONDAY)->format('d/m'),
            ],
            'month' => [
                $date->format('Y-m'),
                $date->format('m/Y'),
            ],
            default => [
                $date->format('Y-m-d'),
                $date->format('d/m'),
            ],
        };
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function applyTimezoneDateRange(
        Builder $query,
        string $column,
        ?string $from,
        ?string $to,
        string $tz,
    ): Builder {
        if ($from !== null) {
            $fromUtc = Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay()->utc();
            $query->where($column, '>=', $fromUtc);
        }

        if ($to !== null) {
            $toUtc = Carbon::createFromFormat('Y-m-d', $to, $tz)->endOfDay()->utc();
            $query->where($column, '<=', $toUtc);
        }

        return $query;
    }

    private function normalizeDateString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * @return array{
     *     band: string,
     *     label: string,
     *     orders_count: int,
     *     items_count: int,
     *     temperature_counts: array<string, int>,
     *     category_counts: array<string, int>
     * }
     */
    private function emptyWeatherBand(string $band, string $label): array
    {
        return [
            'band' => $band,
            'label' => $label,
            'orders_count' => 0,
            'items_count' => 0,
            'temperature_counts' => [
                TemperatureType::Cold->value => 0,
                TemperatureType::Hot->value => 0,
                TemperatureType::Both->value => 0,
            ],
            'category_counts' => [],
        ];
    }

    /**
     * @param  resource  $handle
     * @param  list<mixed>  $fields
     */
    private function writeCsvRow($handle, array $fields): void
    {
        $sanitized = array_map(fn ($value): string => $this->sanitizeCsvCell($value), $fields);
        fputcsv($handle, $sanitized);
    }

    private function sanitizeCsvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $text = (string) $value;
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }

    private function formatDeltaCsv(mixed $value, string $suffix): string
    {
        if (! is_numeric($value)) {
            return 'Không có kỳ trước';
        }

        $num = (float) $value;
        $sign = $num > 0 ? '+' : '';

        return "{$sign}{$num}{$suffix}";
    }
}
