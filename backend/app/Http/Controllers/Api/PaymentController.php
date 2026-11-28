<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Events\OrderStatusUpdated;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Resources\OrderTrackingResource;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\Payment;
use App\Services\SepayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(
        private readonly SepayService $sepayService,
    ) {}

    /**
     * Webhook chính thức từ SePay:
     * - Cổng thanh toán SePay PG IPN (`X-Secret-Key` + `notification_type=ORDER_PAID`)
     * - Hoặc SePay Bank Transfer Webhook (`Authorization: Apikey ...` + `transferType=in`).
     */
    public function webhook(Request $request, string $provider): JsonResponse
    {
        abort_unless(strtolower($provider) === 'sepay', 404);

        $result = $this->sepayService->handleWebhook(
            $request->all(),
            $request->header('Authorization'),
            $request->header('X-Secret-Key'),
        );

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'ignored' => $result['ignored'],
            'already_confirmed' => $result['already_confirmed'],
            'data' => $result['payment'] ? [
                'payment' => new PaymentResource($result['payment']),
            ] : null,
        ], $result['http_status']);
    }

    /**
     * Đối soát trực tiếp trạng thái đơn hàng với Cổng thanh toán SePay PG sau khi khách redirect về.
     */
    public function verifyTrackedPayment(string $trackingToken): JsonResponse
    {
        $order = Order::query()
            ->where('tracking_token', $trackingToken)
            ->firstOrFail();

        $result = $this->sepayService->verifyTrackedOrderPayment($order);

        return response()->json([
            'verified' => $result['verified'],
            'already_confirmed' => $result['already_confirmed'],
            'status' => $result['status'],
            'message' => $result['message'],
            'data' => new OrderTrackingResource($result['order']),
        ], $result['http_status']);
    }

    /**
     * Admin Sandbox Simulator — tạo payload IPN/webhook SePay kèm chữ ký thật để demo trên Cổng Quản trị Local.
     */
    public function simulatePaid(Payment $payment): JsonResponse
    {
        abort_unless(
            (bool) config('services.sepay.sandbox_simulate', false),
            403,
            'Chế độ giả lập thanh toán sandbox hiện đang tắt.',
        );

        abort_unless(
            $payment->provider === 'sepay',
            422,
            'Chỉ hỗ trợ giả lập callback cho giao dịch SePay.',
        );

        if ($payment->status === PaymentStatus::Paid) {
            $order = $payment->order()->with(['user:id,name,email', 'items.drink', 'latestPayment'])->first();

            return response()->json([
                'message' => 'Giao dịch này đã được xác nhận thanh toán trước đó.',
                'data' => [
                    'payment' => new PaymentResource($payment),
                    'order' => $order ? new OrderResource($order) : null,
                ],
            ]);
        }

        abort_if(
            $payment->status === PaymentStatus::Expired || $payment->order?->status === OrderStatus::Cancelled,
            422,
            'Không thể giả lập thanh toán cho đơn đã huỷ hoặc quá hạn.',
        );

        $payload = $this->sepayService->buildSandboxWebhookPayload($payment);
        $headers = $this->sepayService->sandboxHeaders();
        $result = $this->sepayService->handleWebhook(
            $payload,
            $headers['authorization'],
            $headers['secret_key'],
        );

        $order = ($result['payment']?->order ?? $payment->order)
            ?->loadMissing(['user:id,name,email', 'items.drink', 'latestPayment']);

        return response()->json([
            'message' => $result['http_status'] < 400
                ? 'Đã giả lập webhook SePay thành công (đã xác thực chữ ký & số tiền).'
                : $result['message'],
            'data' => [
                'payment' => $result['payment'] ? new PaymentResource($result['payment']) : null,
                'order' => $order ? new OrderResource($order) : null,
            ],
        ], $result['http_status']);
    }

    /**
     * Admin đánh dấu đã thu tiền mặt tại quầy.
     */
    public function markCashPaid(Order $order): OrderResource
    {
        abort_unless(
            $order->payment_method === PaymentMethod::Cash,
            422,
            'Chỉ áp dụng xác nhận thu tiền cho đơn thanh toán tiền mặt.',
        );

        abort_if(
            $order->status === OrderStatus::Cancelled,
            422,
            'Không thể xác nhận thu tiền cho đơn đã huỷ.',
        );

        $previousStatus = $order->status->value;

        DB::transaction(function () use ($order): void {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->payment_status !== PaymentStatus::Paid) {
                $lockedOrder->update(['payment_status' => PaymentStatus::Paid]);
            }

            $cashPayment = $lockedOrder->payments()->where('provider', 'cash')->lockForUpdate()->first();
            if ($cashPayment !== null) {
                $cashPayment->update([
                    'status' => PaymentStatus::Paid,
                    'paid_at' => $cashPayment->paid_at ?? now(),
                ]);
            } else {
                Payment::query()->create([
                    'order_id' => $lockedOrder->id,
                    'provider' => 'cash',
                    'transaction_code' => 'CASH-'.$lockedOrder->id.'-'.strtoupper(bin2hex(random_bytes(4))),
                    'amount' => round((float) $lockedOrder->total_price, 2),
                    'status' => PaymentStatus::Paid,
                    'paid_at' => now(),
                ]);
            }
        });

        $order->refresh()->load(['user:id,name,email', 'items.drink', 'latestPayment']);

        try {
            event(new OrderStatusUpdated($order, $previousStatus));
        } catch (\Throwable $exception) {
            Log::warning('Could not broadcast cash payment update.', [
                'order_id' => $order->id,
                'exception' => $exception::class,
            ]);
        }

        return new OrderResource($order);
    }
}
