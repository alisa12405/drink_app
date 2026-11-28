<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Events\OrderStatusUpdated;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ExpireUnpaidOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_expire_unpaid_command_cancels_only_expired_online_orders(): void
    {
        Event::fake([OrderStatusUpdated::class]);

        $expiredOrder = Order::query()->create([
            'customer_name' => 'Khách Quá Hạn',
            'status' => OrderStatus::Pending,
            'payment_method' => PaymentMethod::OnlineQr,
            'payment_status' => PaymentStatus::PendingPayment,
            'total_price' => 45000,
        ]);
        $expiredPayment = Payment::query()->create([
            'order_id' => $expiredOrder->id,
            'provider' => 'sepay',
            'transaction_code' => 'SDEXP001',
            'amount' => 45000,
            'status' => PaymentStatus::PendingPayment,
            'expires_at' => now()->subMinute(),
        ]);

        $freshOnlineOrder = Order::query()->create([
            'customer_name' => 'Khách Còn Hạn',
            'status' => OrderStatus::Pending,
            'payment_method' => PaymentMethod::OnlineQr,
            'payment_status' => PaymentStatus::PendingPayment,
            'total_price' => 45000,
        ]);
        $freshPayment = Payment::query()->create([
            'order_id' => $freshOnlineOrder->id,
            'provider' => 'sepay',
            'transaction_code' => 'SDEXP002',
            'amount' => 45000,
            'status' => PaymentStatus::PendingPayment,
            'expires_at' => now()->addMinutes(10),
        ]);

        $paidOnlineOrder = Order::query()->create([
            'customer_name' => 'Khách Đã Trả',
            'status' => OrderStatus::Pending,
            'payment_method' => PaymentMethod::OnlineQr,
            'payment_status' => PaymentStatus::Paid,
            'total_price' => 45000,
        ]);
        Payment::query()->create([
            'order_id' => $paidOnlineOrder->id,
            'provider' => 'sepay',
            'transaction_code' => 'SDEXP003',
            'amount' => 45000,
            'status' => PaymentStatus::Paid,
            'expires_at' => now()->subMinutes(5),
            'paid_at' => now()->subMinutes(10),
        ]);

        $cashOrder = Order::query()->create([
            'customer_name' => 'Khách Tiền Mặt',
            'status' => OrderStatus::Pending,
            'payment_method' => PaymentMethod::Cash,
            'payment_status' => PaymentStatus::Unpaid,
            'total_price' => 45000,
        ]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutput('Expired 1 unpaid order(s).')
            ->assertExitCode(0);

        $this->assertSame(OrderStatus::Cancelled, $expiredOrder->fresh()->status);
        $this->assertSame(PaymentStatus::Expired, $expiredOrder->fresh()->payment_status);
        $this->assertSame(PaymentStatus::Expired, $expiredPayment->fresh()->status);

        $this->assertSame(OrderStatus::Pending, $freshOnlineOrder->fresh()->status);
        $this->assertSame(PaymentStatus::PendingPayment, $freshPayment->fresh()->status);

        $this->assertSame(OrderStatus::Pending, $paidOnlineOrder->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $paidOnlineOrder->fresh()->payment_status);

        $this->assertSame(OrderStatus::Pending, $cashOrder->fresh()->status);

        Event::assertDispatchedTimes(OrderStatusUpdated::class, 1);
    }
}
