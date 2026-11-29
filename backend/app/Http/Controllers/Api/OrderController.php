<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppSurface;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\AdminOrderIndexRequest;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Requests\Order\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\OrderTrackingResource;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusUpdatedNotification;
use App\Services\OrderPricingService;
use App\Services\SepayService;
use App\Services\UserProfileTextService;
use App\Services\WeatherService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function __construct(
        private readonly WeatherService $weatherService,
        private readonly UserProfileTextService $profileTextService,
        private readonly OrderPricingService $pricingService,
        private readonly SepayService $sepayService,
    ) {}

    /**
     * UC-05 + SPEC-06: Tạo đơn hàng — server tự tính giá (Size + Topping), Idempotency-Key & SePay VietQR.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $user = $request->user();
        $idempotencyKey = $this->extractIdempotencyKey($request);

        if ($idempotencyKey !== null) {
            $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $this->respondIdempotentReplay($existing, $user);
            }
        }

        $callback = fn (): JsonResponse => $this->createOrderWithOptionalIdempotency($request, $user, $idempotencyKey);

        if ($idempotencyKey === null) {
            return $callback();
        }

        return Cache::lock("order_idempotency:{$idempotencyKey}", 10)->block(3, function () use ($user, $idempotencyKey, $callback): JsonResponse {
            $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $this->respondIdempotentReplay($existing, $user);
            }

            return $callback();
        });
    }

    /**
     * UC-06: Lịch sử đơn hàng của user hiện tại.
     */
    public function history(Request $request): AnonymousResourceCollection
    {
        $orders = $request->user()
            ->orders()
            ->with(['items.drink', 'latestPayment'])
            ->latest()
            ->paginate(10);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order): OrderResource
    {
        $this->authorizeOwner($order, $request->user());

        return new OrderResource($order->load(['items.drink', 'latestPayment']));
    }

    /**
     * Huỷ đơn — chỉ hợp lệ khi đơn còn ở trạng thái `pending` (mục 1.5 SPEC).
     * Đơn online đã thanh toán (`paid`) không cho khách tự huỷ để đảm bảo đối soát hoàn tiền.
     */
    public function cancel(Request $request, Order $order): OrderResource
    {
        $this->authorizeOwner($order, $request->user());

        abort_unless(
            $order->status === OrderStatus::Pending,
            422,
            'Chỉ có thể huỷ đơn khi đang ở trạng thái chờ xác nhận.',
        );

        abort_if(
            $order->payment_method === PaymentMethod::OnlineQr && $order->payment_status === PaymentStatus::Paid,
            422,
            'Đơn hàng đã thanh toán online, vui lòng liên hệ quầy để được hỗ trợ hoàn tiền.',
        );

        $previousStatus = $order->status->value;

        DB::transaction(function () use ($order): void {
            $updates = ['status' => OrderStatus::Cancelled];
            if ($order->payment_status === PaymentStatus::PendingPayment) {
                $updates['payment_status'] = PaymentStatus::Failed;
            }
            $order->update($updates);

            Payment::query()
                ->where('order_id', $order->id)
                ->where('status', PaymentStatus::PendingPayment->value)
                ->update(['status' => PaymentStatus::Failed->value]);
        });

        $order->refresh()->load(['items.drink', 'latestPayment']);
        $this->broadcastSafely(new OrderStatusUpdated($order, $previousStatus), $order->id);

        return new OrderResource($order);
    }

    private function createOrderWithOptionalIdempotency(StoreOrderRequest $request, ?User $user, ?string $idempotencyKey): JsonResponse
    {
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
        $paymentMethod = PaymentMethod::from((string) ($request->validated('payment_method') ?? PaymentMethod::Cash->value));
        $initialPaymentStatus = $paymentMethod === PaymentMethod::OnlineQr
            ? PaymentStatus::PendingPayment
            : PaymentStatus::Unpaid;

        try {
            $order = DB::transaction(function () use (
                $request,
                $user,
                $preference,
                $now,
                $lat,
                $lon,
                $weather,
                $table,
                $orderType,
                $paymentMethod,
                $initialPaymentStatus,
                $idempotencyKey,
            ) {
                $pricing = $this->pricingService->priceItems(
                    $request->validated('items'),
                    $preference,
                    $weather['temperature'] ?? null,
                );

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
                    'idempotency_key' => $idempotencyKey,
                    'customer_name' => $user?->name ?? trim((string) $request->validated('customer_name')),
                    'status' => OrderStatus::Pending,
                    'payment_method' => $paymentMethod,
                    'payment_status' => $initialPaymentStatus,
                    'total_price' => $pricing['total_price'],
                    'context_snapshot' => $snapshot,
                ]);

                foreach ($pricing['items'] as $lineItem) {
                    $order->items()->create($lineItem);
                }

                if ($paymentMethod === PaymentMethod::OnlineQr) {
                    $this->sepayService->createPayment($order);
                } else {
                    Payment::query()->create([
                        'order_id' => $order->id,
                        'provider' => 'cash',
                        'transaction_code' => 'CASH-'.$order->id.'-'.strtoupper(bin2hex(random_bytes(4))),
                        'amount' => $pricing['total_price'],
                        'status' => PaymentStatus::Unpaid,
                    ]);
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey !== null) {
                $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    return $this->respondIdempotentReplay($existing, $user);
                }
            }

            throw $exception;
        }

        $order->load(['items.drink', 'latestPayment']);

        if ($paymentMethod === PaymentMethod::Cash) {
            $this->notifyOrderCreated($order, $user);
            $this->broadcastSafely(new OrderCreated($order), $order->id);
        }

        return (new OrderResource($order))
            ->response()
            ->setStatusCode(201);
    }

    private function extractIdempotencyKey(Request $request): ?string
    {
        $raw = $request->header('Idempotency-Key');
        if ($raw === null) {
            return null;
        }

        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > 64) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Header Idempotency-Key không được vượt quá 64 ký tự.',
            ]);
        }

        return $trimmed;
    }

    private function respondIdempotentReplay(Order $existing, ?User $user): JsonResponse
    {
        if ($user !== null) {
            abort_if($existing->user_id !== $user->id, 409, 'Idempotency-Key đã được sử dụng cho tài khoản khác.');
        } else {
            abort_if($existing->user_id !== null, 409, 'Idempotency-Key không hợp lệ cho phiên khách hiện tại.');
        }

        $existing->load(['items.drink', 'latestPayment']);

        return (new OrderResource($existing))
            ->response()
            ->setStatusCode(200)
            ->header('X-Idempotent-Replay', 'true');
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
    public function adminIndex(AdminOrderIndexRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $orders = Order::query()
            ->with(['user:id,name,email', 'items.drink', 'latestPayment'])
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', $validated['status']),
            )
            ->when(
                isset($validated['user_id']),
                fn ($query) => $query->where('user_id', (int) $validated['user_id']),
            )
            ->latest()
            ->paginate(15);

        return OrderResource::collection($orders);
    }

    public function adminShow(Order $order): OrderResource
    {
        return new OrderResource($order->load(['user:id,name,email', 'items.drink', 'latestPayment']));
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
            $updates = ['status' => $targetStatus];

            if (
                $targetStatus === OrderStatus::Done
                && $order->payment_method === PaymentMethod::Cash
                && $order->payment_status !== PaymentStatus::Paid
            ) {
                $updates['payment_status'] = PaymentStatus::Paid;
            }

            $order->update($updates);

            if ($targetStatus === OrderStatus::Done && $order->payment_method === PaymentMethod::Cash) {
                $cashPayment = $order->payments()->where('provider', 'cash')->lockForUpdate()->first();
                if ($cashPayment !== null && $cashPayment->status !== PaymentStatus::Paid) {
                    $cashPayment->update([
                        'status' => PaymentStatus::Paid,
                        'paid_at' => $cashPayment->paid_at ?? now(),
                    ]);
                }
            }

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

        $order->refresh()->load(['user:id,name,email', 'items.drink', 'latestPayment']);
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
            ->with(['items.drink', 'latestPayment'])
            ->firstOrFail();

        return new OrderTrackingResource($order);
    }

    /**
     * Admin KDS: lấy toàn bộ đơn pending, confirmed (FIFO, chỉ đơn tiền mặt hoặc online đã thanh toán)
     * và done trong 30 phút gần nhất.
     */
    public function kdsIndex(): AnonymousResourceCollection
    {
        $now = now();
        $activeOrders = Order::query()
            ->with(['user:id,name,email', 'items.drink', 'latestPayment'])
            ->whereIn('status', [OrderStatus::Pending->value, OrderStatus::Confirmed->value])
            ->where(function ($query): void {
                $query
                    ->where('payment_method', '!=', PaymentMethod::OnlineQr->value)
                    ->orWhere('payment_status', PaymentStatus::Paid->value);
            })
            ->oldest('created_at')
            ->get();

        $recentDoneOrders = Order::query()
            ->with(['user:id,name,email', 'items.drink', 'latestPayment'])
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
