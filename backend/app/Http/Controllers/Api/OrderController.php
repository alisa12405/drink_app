<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppSurface;
use App\Enums\IceLevel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SugarLevel;
use App\Enums\TemperatureType;
use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Requests\Order\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\OrderTrackingResource;
use App\Models\DiningTable;
use App\Models\Drink;
use App\Models\Order;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusUpdatedNotification;
use App\Services\UserProfileTextService;
use App\Services\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class OrderController extends Controller
{
    public function __construct(
        private readonly WeatherService $weatherService,
        private readonly UserProfileTextService $profileTextService,
    ) {}

    /**
     * UC-05: Tạo đơn hàng — snapshot giá món + ngữ cảnh tại thời điểm đặt.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $user = $request->user();
        $preference = $user?->preference;
        $now = now((string) config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh'));
        $lat = $request->validated('lat');
        $lon = $request->validated('lon');
        $weather = null;

        if ($lat !== null && $lon !== null) {
            try {
                $weather = $this->weatherService->getCurrentWeather((float) $lat, (float) $lon);
            } catch (\Throwable $exception) {
                Log::warning('Could not capture order weather snapshot.', [
                    'exception' => $exception::class,
                ]);
            }
        }

        $tableCode = $request->validated('table_code');
        $table = $tableCode !== null
            ? DiningTable::query()->where('code', $tableCode)->where('is_active', true)->first()
            : null;
        $orderType = $table !== null
            ? OrderType::DineIn->value
            : $request->validated('order_type');

        $order = DB::transaction(function () use ($request, $user, $preference, $now, $lat, $lon, $weather, $table, $orderType) {
            $snapshot = [
                'hour' => (int) $now->format('G'),
                'weather' => $weather['weather'] ?? null,
                'temperature' => $weather['temperature'] ?? null,
                'weather_captured_at' => $weather !== null ? $now->toIso8601String() : null,
                'order_type' => $orderType,
                'occasion' => $request->validated('occasion'),
                'lat' => $lat,
                'lon' => $lon,
            ];

            if ($table !== null) {
                $snapshot['table_code'] = $table->code;
                $snapshot['table_label'] = $table->name;
            }

            $order = Order::query()->create([
                'user_id' => $user?->id,
                'dining_table_id' => $table?->id,
                'table_label' => $table?->name,
                'tracking_token' => bin2hex(random_bytes(16)),
                'customer_name' => $user?->name ?? trim((string) $request->validated('customer_name')),
                'status' => OrderStatus::Pending,
                'total_price' => 0,
                'context_snapshot' => $snapshot,
            ]);

            $total = 0;

            foreach ($request->validated('items') as $item) {
                $drink = Drink::query()->findOrFail($item['drink_id']);
                $quantity = (int) $item['quantity'];
                $subtotal = $drink->price * $quantity;
                $servingTemp = $this->resolveServingTemperature(
                    $drink,
                    $item['serving_temperature'] ?? null,
                    $weather['temperature'] ?? null,
                );
                $iceLevel = $servingTemp === 'hot'
                    ? IceLevel::NoIce
                    : ($item['ice_level'] ?? $preference?->ice_level_default ?? IceLevel::NormalIce);

                $order->items()->create([
                    'drink_id' => $drink->id,
                    'quantity' => $quantity,
                    'serving_temperature' => $servingTemp,
                    'sugar_level' => $item['sugar_level'] ?? $preference?->sugar_level_default ?? SugarLevel::Hundred,
                    'ice_level' => $iceLevel,
                    'note' => $item['note'] ?? null,
                    'unit_price' => $drink->price,
                    'subtotal' => $subtotal,
                ]);

                $total += $subtotal;
            }

            $order->update(['total_price' => $total]);

            return $order;
        });

        $this->notifyOrderCreated($order, $user);

        $order->load('items.drink');
        $this->broadcastSafely(new OrderCreated($order), $order->id);

        return (new OrderResource($order))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * UC-06: Lịch sử đơn hàng của user hiện tại.
     */
    public function history(Request $request): AnonymousResourceCollection
    {
        $orders = $request->user()
            ->orders()
            ->with('items.drink')
            ->latest()
            ->paginate(10);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order): OrderResource
    {
        $this->authorizeOwner($order, $request->user());

        return new OrderResource($order->load('items.drink'));
    }

    /**
     * Huỷ đơn — chỉ hợp lệ khi đơn còn ở trạng thái `pending` (mục 1.5 SPEC).
     */
    public function cancel(Request $request, Order $order): OrderResource
    {
        $this->authorizeOwner($order, $request->user());

        abort_unless(
            $order->status === OrderStatus::Pending,
            422,
            'Chỉ có thể huỷ đơn khi đang ở trạng thái chờ xác nhận.',
        );

        $previousStatus = $order->status->value;
        $order->update(['status' => OrderStatus::Cancelled]);

        $order->load('items.drink');
        $this->broadcastSafely(new OrderStatusUpdated($order, $previousStatus), $order->id);

        return new OrderResource($order);
    }

    private function authorizeOwner(Order $order, User $user): void
    {
        if (AppSurface::current() === AppSurface::Public) {
            abort_unless($order->user_id === $user->id, 403);

            return;
        }

        abort_unless($order->user_id === $user->id || $user->isAdmin(), 403);
    }

    /**
     * UC-09: Admin xem toàn bộ đơn hàng — lọc theo trạng thái/khách hàng.
     */
    public function adminIndex(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->with(['user:id,name,email', 'items.drink'])
            ->when(
                $request->filled('status'),
                fn ($query) => $query->where('status', $request->string('status')->toString()),
            )
            ->when(
                $request->filled('user_id'),
                fn ($query) => $query->where('user_id', $request->integer('user_id')),
            )
            ->latest()
            ->paginate(15);

        return OrderResource::collection($orders);
    }

    public function adminShow(Order $order): OrderResource
    {
        return new OrderResource($order->load(['user:id,name,email', 'items.drink']));
    }

    /**
     * UC-09: Admin đổi trạng thái đơn hàng theo đúng chiều nghiệp vụ
     * (pending -> confirmed -> done, hoặc pending/confirmed -> cancelled).
     */
    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): OrderResource
    {
        $targetStatus = OrderStatus::from($request->validated('status'));

        abort_unless(
            $order->status->canTransitionTo($targetStatus),
            422,
            "Không thể chuyển đơn từ trạng thái '{$order->status->value}' sang '{$targetStatus->value}'.",
        );

        $previousStatus = $order->status->value;

        DB::transaction(function () use ($order, $targetStatus): void {
            $order->update(['status' => $targetStatus]);

            if ($targetStatus === OrderStatus::Done && $order->user !== null) {
                $customer = $order->user;

                DB::afterCommit(function () use ($customer, $order): void {
                    try {
                        $preference = $customer->preference()->firstOrCreate([])->fresh();
                        $this->profileTextService->sync($preference, $customer);
                    } catch (\Throwable $exception) {
                        Log::warning('Could not sync implicit user profile after order completion.', [
                            'order_id' => $order->id,
                            'user_id' => $customer->id,
                            'exception' => $exception::class,
                        ]);
                    }
                });
            }
        });

        if ($order->user !== null) {
            try {
                $order->user->notify(new OrderStatusUpdatedNotification($order, $targetStatus));
            } catch (\Throwable $exception) {
                Log::warning('Could not create order status notification.', [
                    'order_id' => $order->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        $order->load(['user:id,name,email', 'items.drink']);
        $this->broadcastSafely(new OrderStatusUpdated($order, $previousStatus), $order->id);

        return new OrderResource($order);
    }

    /**
     * Public: theo dõi tiến trình đơn hàng bằng tracking_token.
     */
    public function track(string $trackingToken): OrderTrackingResource
    {
        $order = Order::query()
            ->where('tracking_token', $trackingToken)
            ->with('items.drink')
            ->firstOrFail();

        return new OrderTrackingResource($order);
    }

    /**
     * Admin KDS: lấy toàn bộ đơn pending, confirmed (FIFO) và done trong 30 phút gần nhất.
     */
    public function kdsIndex(): AnonymousResourceCollection
    {
        $now = now();
        $activeOrders = Order::query()
            ->with(['user:id,name,email', 'items.drink'])
            ->whereIn('status', [OrderStatus::Pending->value, OrderStatus::Confirmed->value])
            ->oldest('created_at')
            ->get();

        $recentDoneOrders = Order::query()
            ->with(['user:id,name,email', 'items.drink'])
            ->where('status', OrderStatus::Done->value)
            ->where('updated_at', '>=', $now->copy()->subMinutes(30))
            ->latest('updated_at')
            ->get();

        return OrderResource::collection($activeOrders->merge($recentDoneOrders))
            ->additional([
                'meta' => [
                    'server_time' => $now->toIso8601String(),
                ],
            ]);
    }

    private function resolveServingTemperature(Drink $drink, ?string $requested, mixed $weatherTemperature): string
    {
        if ($drink->temperature_type === TemperatureType::Hot) {
            return 'hot';
        }

        if ($drink->temperature_type === TemperatureType::Cold) {
            return 'cold';
        }

        if ($requested === 'hot' || $requested === 'cold') {
            return $requested;
        }

        $coldMax = (float) config('recommendation.context_popularity.cold_max_temp', 22.0);
        if (is_numeric($weatherTemperature) && (float) $weatherTemperature <= $coldMax) {
            return 'hot';
        }

        return 'cold';
    }

    private function notifyOrderCreated(Order $order, ?User $customer): void
    {
        try {
            $admins = User::query()->where('role', 'admin')->get();
            Notification::send($admins, new NewOrderNotification($order));

            $customer?->notify(new OrderPlacedNotification($order));
        } catch (\Throwable $exception) {
            Log::warning('Could not create order notifications.', [
                'order_id' => $order->id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function broadcastSafely(object $event, int $orderId): void
    {
        try {
            event($event);
        } catch (\Throwable $exception) {
            Log::warning('Could not broadcast order event.', [
                'order_id' => $orderId,
                'event' => $event::class,
                'exception' => $exception::class,
            ]);
        }
    }
}
