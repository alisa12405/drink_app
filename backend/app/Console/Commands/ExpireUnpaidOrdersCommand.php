<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Events\OrderStatusUpdated;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Tự động huỷ các đơn thanh toán online quá hạn 15 phút chưa thanh toán';

    public function handle(): int
    {
        $now = now();
        $cutoff = $now->copy()->subMinutes(max(1, (int) config('services.sepay.expire_minutes', 15)));

        $candidateIds = Order::query()
            ->where('payment_method', PaymentMethod::OnlineQr->value)
            ->where('payment_status', PaymentStatus::PendingPayment->value)
            ->where('status', OrderStatus::Pending->value)
            ->where(function ($query) use ($now, $cutoff): void {
                $query->whereHas('payments', function ($paymentQuery) use ($now): void {
                    $paymentQuery
                        ->where('status', PaymentStatus::PendingPayment->value)
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', $now);
                })->orWhere(function ($fallbackQuery) use ($cutoff): void {
                    $fallbackQuery->whereDoesntHave('payments')->where('created_at', '<=', $cutoff);
                });
            })
            ->pluck('id');

        $expiredCount = 0;

        foreach ($candidateIds as $orderId) {
            $wasExpired = DB::transaction(function () use ($orderId, $now): bool {
                /** @var Order|null $order */
                $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
                if ($order === null) {
                    return false;
                }

                if (
                    $order->payment_method !== PaymentMethod::OnlineQr
                    || $order->payment_status !== PaymentStatus::PendingPayment
                    || $order->status !== OrderStatus::Pending
                ) {
                    return false;
                }

                $previousStatus = $order->status->value;

                Payment::query()
                    ->where('order_id', $order->id)
                    ->where('status', PaymentStatus::PendingPayment->value)
                    ->where(function ($query) use ($now): void {
                        $query->whereNull('expires_at')->orWhere('expires_at', '<=', $now);
                    })
                    ->lockForUpdate()
                    ->update(['status' => PaymentStatus::Expired->value]);

                $order->update([
                    'payment_status' => PaymentStatus::Expired,
                    'status' => OrderStatus::Cancelled,
                ]);

                DB::afterCommit(function () use ($order, $previousStatus): void {
                    $freshOrder = $order->fresh(['items.drink', 'latestPayment']);
                    if ($freshOrder === null) {
                        return;
                    }

                    try {
                        event(new OrderStatusUpdated($freshOrder, $previousStatus));
                    } catch (\Throwable $exception) {
                        Log::warning('Could not broadcast expired order update.', [
                            'order_id' => $freshOrder->id,
                            'exception' => $exception::class,
                        ]);
                    }
                });

                return true;
            });

            if ($wasExpired) {
                $expiredCount++;
            }
        }

        $this->info("Expired {$expiredCount} unpaid order(s).");

        return self::SUCCESS;
    }
}
