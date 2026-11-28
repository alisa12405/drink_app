<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Models\Drink;
use App\Models\Payment;
use App\Models\User;
use App\Services\SepayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery;
use SePay\Resources\OrderResource as SePayOrderResource;
use SePay\SePayClient;
use Tests\TestCase;

class PaymentWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sepay.pg_env' => 'sandbox',
            'services.sepay.pg_merchant_id' => '',
            'services.sepay.pg_secret_key' => '',
            'services.sepay.pg_payment_method' => 'BANK_TRANSFER',
            'services.sepay.pg_return_base_url' => 'https://drinks.hmmh.click',
            'services.sepay.bank_code' => 'MBBank',
            'services.sepay.account_number' => '0987654321',
            'services.sepay.account_name' => 'SMART DRINK SHOP',
            'services.sepay.webhook_api_key' => 'sepay_test_api_key_123456',
            'services.sepay.code_prefix' => 'SD',
            'services.sepay.sandbox_simulate' => true,
        ]);
    }

    public function test_sepay_checkout_webhook_auth_amount_and_idempotency(): void
    {
        Event::fake([OrderCreated::class, OrderStatusUpdated::class]);

        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;
        $customer = User::factory()->create();
        $customerToken = $customer->createToken('auth:public', ['surface:public'])->plainTextToken;
        $drink = Drink::factory()->create(['price' => 45000]);

        $createRes = $this->withToken($customerToken)
            ->postJson('/api/orders', [
                'payment_method' => PaymentMethod::OnlineQr->value,
                'items' => [['drink_id' => $drink->id, 'quantity' => 1, 'size' => 'M']],
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment_method', 'online_qr')
            ->assertJsonPath('data.payment_status', 'pending_payment')
            ->assertJsonPath('data.payment.provider', 'sepay')
            ->assertJsonPath('data.payment.is_configured', true)
            ->assertJsonPath('data.total_price', '50000.00');

        $orderId = $createRes->json('data.id');
        $paymentId = $createRes->json('data.payment.id');
        $transactionCode = $createRes->json('data.payment.transaction_code');
        $checkoutUrl = $createRes->json('data.payment.checkout_url');

        $this->assertStringStartsWith('SD'.$orderId.'A', $transactionCode);
        $this->assertStringContainsString('https://qr.sepay.vn/img?', $checkoutUrl);
        $this->assertStringContainsString('amount=50000', $checkoutUrl);
        $this->assertStringContainsString("des={$transactionCode}", $checkoutUrl);

        // Chưa thanh toán -> chưa bắn OrderCreated lên KDS & chưa xuất hiện trên KDS queue
        Event::assertNotDispatched(OrderCreated::class);
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->getJson('/api/admin/kds/orders')->assertOk()->assertJsonCount(0, 'data');

        $payment = Payment::query()->findOrFail($paymentId);
        $sepay = app(SepayService::class);
        $validPayload = $sepay->buildSandboxWebhookPayload($payment);
        $validPayload['code'] = null;
        $validPayload['content'] = "MBVCB.123456.{$transactionCode}.CT";

        // 1. Sai hoặc thiếu Authorization: Apikey -> 401
        $this->postJson('/api/payments/webhook/sepay', $validPayload)
            ->assertUnauthorized()
            ->assertJsonPath('success', false);

        $this->withHeaders(['Authorization' => 'Apikey wrong-key'])
            ->postJson('/api/payments/webhook/sepay', $validPayload)
            ->assertUnauthorized()
            ->assertJsonPath('success', false);

        // 2. Tiền ra (transferType: out) -> bỏ qua an toàn 200
        $outPayload = $validPayload;
        $outPayload['transferType'] = 'out';
        $this->withHeaders(['Authorization' => 'Apikey sepay_test_api_key_123456'])
            ->postJson('/api/payments/webhook/sepay', $outPayload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('ignored', true);

        // 3. Giao dịch không khớp mã đơn -> bỏ qua an toàn 200
        $unknownPayload = $validPayload;
        $unknownPayload['content'] = 'Chuyen tien ca nhan';
        $this->withHeaders(['Authorization' => 'Apikey sepay_test_api_key_123456'])
            ->postJson('/api/payments/webhook/sepay', $unknownPayload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('ignored', true);

        // 4. Lệch số tiền -> 422, DB giữ nguyên pending_payment
        $wrongAmount = $validPayload;
        $wrongAmount['transferAmount'] = 10000;
        $this->withHeaders(['Authorization' => 'Apikey sepay_test_api_key_123456'])
            ->postJson('/api/payments/webhook/sepay', $wrongAmount)
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        // 5. Hợp lệ -> 200 paid + bắn OrderCreated & OrderStatusUpdated
        $this->withHeaders(['Authorization' => 'Apikey sepay_test_api_key_123456'])
            ->postJson('/api/payments/webhook/sepay', $validPayload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment.status', 'paid');

        Event::assertDispatchedTimes(OrderCreated::class, 1);
        Event::assertDispatchedTimes(OrderStatusUpdated::class, 1);

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'payment_status' => PaymentStatus::Paid->value,
        ]);

        // Đã paid -> KDS queue hiện đơn và Customer không tự huỷ được nữa
        $this->withToken($adminToken)->getJson('/api/admin/kds/orders')->assertOk()->assertJsonCount(1, 'data');

        $this->app['auth']->forgetGuards();
        $this->withToken($customerToken)->patchJson("/api/orders/{$orderId}/cancel")->assertUnprocessable();

        // 6. Webhook lặp lại -> idempotent 200 (already_confirmed: true), không bắn event trùng
        $this->withHeaders(['Authorization' => 'Apikey sepay_test_api_key_123456'])
            ->postJson('/api/payments/webhook/sepay', $validPayload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_confirmed', true);

        Event::assertDispatchedTimes(OrderCreated::class, 1);
    }

    public function test_admin_sepay_simulator_and_cash_payment_flow(): void
    {
        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;
        $drink = Drink::factory()->create(['price' => 40000]);

        // Khi chưa cấu hình bank trong env -> checkout_url null, is_configured false nhưng vẫn tạo đơn & simulate được
        config(['services.sepay.bank_code' => '', 'services.sepay.account_number' => '']);

        $sepayOrder = $this->postJson('/api/orders', [
            'customer_name' => 'Khách SePay Simulator',
            'payment_method' => PaymentMethod::OnlineQr->value,
            'items' => [['drink_id' => $drink->id, 'quantity' => 1, 'size' => 'S']],
        ])
            ->assertCreated()
            ->assertJsonPath('data.payment.is_configured', false)
            ->assertJsonPath('data.payment.checkout_url', null);

        $paymentId = $sepayOrder->json('data.payment.id');

        // Tắt sandbox_simulate -> Admin simulator bị chặn 403
        config(['services.sepay.sandbox_simulate' => false]);
        $this->withToken($adminToken)
            ->postJson("/api/admin/payments/{$paymentId}/simulate-paid")
            ->assertForbidden();

        // Bật lại -> Admin simulator chạy qua đường webhook Apikey thật
        config(['services.sepay.sandbox_simulate' => true]);
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson("/api/admin/payments/{$paymentId}/simulate-paid")
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.order.payment_status', 'paid');

        // Cash order flow: markCashPaid & auto-paid on Done
        $cashOrder = $this->postJson('/api/orders', [
            'customer_name' => 'Khách Tiền Mặt',
            'payment_method' => PaymentMethod::Cash->value,
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'unpaid');

        $cashOrderId = $cashOrder->json('data.id');

        $this->withToken($adminToken)
            ->patchJson("/api/admin/orders/{$cashOrderId}/payment")
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.payment.status', 'paid');

        // Chuyển done cho đơn cash chưa thu tiền -> tự động đánh dấu đã thu tiền
        $cashAutoDone = $this->postJson('/api/orders', [
            'customer_name' => 'Khách Tiền Mặt Done',
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])->assertCreated();

        $cashDoneId = $cashAutoDone->json('data.id');
        $this->withToken($adminToken)
            ->patchJson("/api/admin/orders/{$cashDoneId}/status", ['status' => OrderStatus::Confirmed->value])
            ->assertOk();
        $this->withToken($adminToken)
            ->patchJson("/api/admin/orders/{$cashDoneId}/status", ['status' => OrderStatus::Done->value])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid');
    }

    public function test_sepay_payment_gateway_sdk_checkout_ipn_and_verify_payment(): void
    {
        Event::fake([OrderCreated::class, OrderStatusUpdated::class]);

        config([
            'services.sepay.pg_env' => 'sandbox',
            'services.sepay.pg_merchant_id' => 'SP-TEST-SDK123',
            'services.sepay.pg_secret_key' => 'spsk_test_sdk_secret_key_999',
            'services.sepay.pg_payment_method' => 'BANK_TRANSFER',
            'services.sepay.pg_return_base_url' => 'https://drinks.hmmh.click',
            'services.sepay.sandbox_simulate' => true,
        ]);

        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;
        $customer = User::factory()->create();
        $customerToken = $customer->createToken('auth:public', ['surface:public'])->plainTextToken;
        $drink = Drink::factory()->create(['price' => 45000]);

        $createRes = $this->withToken($customerToken)
            ->postJson('/api/orders', [
                'payment_method' => PaymentMethod::OnlineQr->value,
                'items' => [['drink_id' => $drink->id, 'quantity' => 1, 'size' => 'S']],
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment.mode', 'gateway')
            ->assertJsonPath('data.payment.is_configured', true)
            ->assertJsonPath('data.payment.checkout_url', 'https://pay-sandbox.sepay.vn/v1/checkout/init')
            ->assertJsonPath('data.payment.gateway_checkout.environment', 'sandbox')
            ->assertJsonPath('data.payment.gateway_checkout.payment_method', 'BANK_TRANSFER')
            ->assertJsonPath('data.payment.gateway_checkout.fields.merchant', 'SP-TEST-SDK123')
            ->assertJsonPath('data.payment.gateway_checkout.fields.currency', 'VND');

        $trackingToken = $createRes->json('data.tracking_token');
        $transactionCode = $createRes->json('data.payment.transaction_code');
        $fields = $createRes->json('data.payment.gateway_checkout.fields');

        $this->assertNotEmpty($fields['signature']);
        $this->assertStringContainsString("/track/{$trackingToken}?payment=success", $fields['success_url']);

        $sdkClient = new SePayClient('SP-TEST-SDK123', 'spsk_test_sdk_secret_key_999', 'sandbox');
        $this->assertTrue($sdkClient->checkout()->verifySignature($fields, $fields['signature']));

        // Track endpoint cũng trả gateway_checkout để khách bấm thanh toán lại khi chưa trả
        $this->getJson("/api/orders/track/{$trackingToken}")
            ->assertOk()
            ->assertJsonPath('data.payment.mode', 'gateway')
            ->assertJsonPath('data.payment.gateway_checkout.fields.order_invoice_number', $transactionCode);

        $ipnPayload = [
            'timestamp' => now()->timestamp,
            'notification_type' => 'ORDER_PAID',
            'order' => [
                'id' => 'pg-order-001',
                'order_status' => 'CAPTURED',
                'order_currency' => 'VND',
                'order_amount' => '45000.00',
                'order_invoice_number' => $transactionCode,
            ],
            'transaction' => [
                'id' => 'pg-tx-001',
                'payment_method' => 'BANK_TRANSFER',
                'transaction_id' => 'PG-REF-001',
                'transaction_status' => 'APPROVED',
                'transaction_amount' => '45000',
            ],
        ];

        // Sai X-Secret-Key -> 401
        $this->postJson('/api/payments/webhook/sepay', $ipnPayload, [
            'X-Secret-Key' => 'wrong-secret',
        ])->assertStatus(401);

        // Sự kiện khác ORDER_PAID -> 200 ignored
        $this->postJson('/api/payments/webhook/sepay', [
            ...$ipnPayload,
            'notification_type' => 'TRANSACTION_VOID',
        ], [
            'X-Secret-Key' => 'spsk_test_sdk_secret_key_999',
        ])->assertOk()->assertJsonPath('ignored', true);

        // Sai số tiền -> 422
        $wrongAmount = $ipnPayload;
        $wrongAmount['order']['order_amount'] = '10000.00';
        $this->postJson('/api/payments/webhook/sepay', $wrongAmount, [
            'X-Secret-Key' => 'spsk_test_sdk_secret_key_999',
        ])->assertStatus(422);

        // IPN ORDER_PAID hợp lệ -> 200 & đánh dấu đã thanh toán
        $this->postJson('/api/payments/webhook/sepay', $ipnPayload, [
            'X-Secret-Key' => 'spsk_test_sdk_secret_key_999',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_confirmed', false)
            ->assertJsonPath('data.payment.status', PaymentStatus::Paid->value)
            ->assertJsonPath('data.payment.provider_ref', 'PG-REF-001');

        Event::assertDispatched(OrderStatusUpdated::class);

        // Idempotent replay IPN -> 200 already_confirmed
        $this->postJson('/api/payments/webhook/sepay', $ipnPayload, [
            'X-Secret-Key' => 'spsk_test_sdk_secret_key_999',
        ])
            ->assertOk()
            ->assertJsonPath('already_confirmed', true);

        // Đơn đã thanh toán -> verify-payment trả verified=true mà không cần gọi API ngoài
        $this->postJson("/api/orders/track/{$trackingToken}/verify-payment")
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('already_confirmed', true);

        // Admin simulator hoạt động đúng trong gateway mode
        $this->app['auth']->forgetGuards();
        $simOrder = $this->withToken($customerToken)
            ->postJson('/api/orders', [
                'payment_method' => PaymentMethod::OnlineQr->value,
                'items' => [['drink_id' => $drink->id, 'quantity' => 1, 'size' => 'S']],
            ])->assertCreated();

        $simPaymentId = $simOrder->json('data.payment.id');
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson("/api/admin/payments/{$simPaymentId}/simulate-paid")
            ->assertOk()
            ->assertJsonPath('data.payment.status', PaymentStatus::Paid->value)
            ->assertJsonPath('data.order.payment_status', PaymentStatus::Paid->value);

        // Đối soát chủ động qua SePayClient::orders()->retrieve() khi redirect ?payment=success trước IPN
        $this->app['auth']->forgetGuards();
        $verifyOrder = $this->withToken($customerToken)
            ->postJson('/api/orders', [
                'payment_method' => PaymentMethod::OnlineQr->value,
                'items' => [['drink_id' => $drink->id, 'quantity' => 1, 'size' => 'S']],
            ])->assertCreated();

        $verifyTrackingToken = $verifyOrder->json('data.tracking_token');
        $verifyTxCode = $verifyOrder->json('data.payment.transaction_code');

        $mockOrders = Mockery::mock(SePayOrderResource::class);
        $mockOrders->shouldReceive('retrieve')
            ->once()
            ->with($verifyTxCode)
            ->andReturn([
                'data' => [
                    'id' => 'pg-verify-003',
                    'order_status' => 'CAPTURED',
                    'order_amount' => '45000.00',
                    'order_invoice_number' => $verifyTxCode,
                ],
            ]);

        $mockClient = Mockery::mock(SePayClient::class);
        $mockClient->shouldReceive('orders')->once()->andReturn($mockOrders);
        $this->app->instance(SePayClient::class, $mockClient);

        $this->postJson("/api/orders/track/{$verifyTrackingToken}/verify-payment")
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('already_confirmed', false)
            ->assertJsonPath('data.payment_status', PaymentStatus::Paid->value);
    }
}
