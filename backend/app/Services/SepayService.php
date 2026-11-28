<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use SePay\Builders\CheckoutBuilder;
use SePay\SePayClient;
use Throwable;

class SepayService
{
    private const ALLOWED_PG_PAYMENT_METHODS = [
        'BANK_TRANSFER',
        'CARD',
        'NAPAS_BANK_TRANSFER',
    ];

    public function pgMerchantId(): string
    {
        return trim((string) config('services.sepay.pg_merchant_id', ''));
    }

    public function pgSecretKey(): string
    {
        return trim((string) config('services.sepay.pg_secret_key', ''));
    }

    public function pgEnvironment(): string
    {
        $env = strtolower(trim((string) config('services.sepay.pg_env', 'sandbox')));

        return $env === SePayClient::ENVIRONMENT_PRODUCTION
            ? SePayClient::ENVIRONMENT_PRODUCTION
            : SePayClient::ENVIRONMENT_SANDBOX;
    }

    public function pgPaymentMethod(): string
    {
        $method = strtoupper(trim((string) config('services.sepay.pg_payment_method', 'BANK_TRANSFER')));

        return in_array($method, self::ALLOWED_PG_PAYMENT_METHODS, true)
            ? $method
            : 'BANK_TRANSFER';
    }

    public function isGatewayConfigured(): bool
    {
        return $this->pgMerchantId() !== '' && $this->pgSecretKey() !== '';
    }

    public function isBankConfigured(): bool
    {
        $bankCode = trim((string) config('services.sepay.bank_code', ''));
        $accountNumber = trim((string) config('services.sepay.account_number', ''));

        return $bankCode !== '' && $accountNumber !== '';
    }

    /**
     * Chế độ thanh toán online đang bật:
     * - 'gateway': Cổng thanh toán SePay chính thức (sepay/sepay-pg SDK)
     * - 'vietqr': Chuyển khoản trực tiếp VietQR + webhook ngân hàng
     * - 'demo': Chưa cấu hình thông tin merchant/ngân hàng
     */
    public function mode(): string
    {
        if ($this->isGatewayConfigured()) {
            return 'gateway';
        }

        if ($this->isBankConfigured()) {
            return 'vietqr';
        }

        return 'demo';
    }

    public function makeGatewayClient(): SePayClient
    {
        if (app()->bound(SePayClient::class)) {
            return app(SePayClient::class);
        }

        return new SePayClient(
            $this->pgMerchantId(),
            $this->pgSecretKey(),
            $this->pgEnvironment(),
        );
    }

    /**
     * Tạo Payment đang chờ thanh toán SePay cho đơn hàng online_qr.
     */
    public function createPayment(Order $order): Payment
    {
        $prefix = preg_replace('/[^A-Za-z0-9]/', '', (string) config('services.sepay.code_prefix', 'SD')) ?: 'SD';
        $transactionCode = strtoupper($prefix).$order->id.'A'.strtoupper(Str::random(6));
        $expireMinutes = max(5, (int) config('services.sepay.expire_minutes', 15));

        $checkoutUrl = match ($this->mode()) {
            'gateway' => $this->makeGatewayClient()->checkout()->getCheckoutUrl($this->pgEnvironment()),
            'vietqr' => $this->buildVietQrUrl((int) round((float) $order->total_price), $transactionCode),
            default => null,
        };

        return Payment::create([
            'order_id' => $order->id,
            'provider' => 'sepay',
            'transaction_code' => $transactionCode,
            'amount' => $order->total_price,
            'status' => PaymentStatus::PendingPayment,
            'checkout_url' => $checkoutUrl,
            'expires_at' => now()->addMinutes($expireMinutes),
        ]);
    }

    /**
     * Tạo payload form checkout đã ký HMAC-SHA256 bằng SDK sepay/sepay-pg.
     *
     * @return array{action_url: string, environment: string, payment_method: string, fields: array<string, mixed>}|null
     */
    public function buildGatewayCheckout(Payment $payment, Order $order): ?array
    {
        if (! $this->isGatewayConfigured() || $payment->status !== PaymentStatus::PendingPayment) {
            return null;
        }

        $returnBase = rtrim(trim((string) config('services.sepay.pg_return_base_url', '')), '/');
        if ($returnBase === '') {
            $returnBase = rtrim((string) config('app.url', 'http://localhost'), '/');
        }

        $trackingToken = (string) $order->tracking_token;
        $trackUrl = $trackingToken !== ''
            ? "{$returnBase}/track/{$trackingToken}"
            : $returnBase;

        $paymentMethod = $this->pgPaymentMethod();
        $amount = max(1, (int) round((float) $payment->amount));

        $builder = CheckoutBuilder::make()
            ->paymentMethod($paymentMethod)
            ->currency('VND')
            ->orderInvoiceNumber($payment->transaction_code)
            ->orderAmount($amount)
            ->operation('PURCHASE')
            ->orderDescription("Thanh toan don {$payment->transaction_code} - Smart Drink")
            ->successUrl("{$trackUrl}?payment=success")
            ->errorUrl("{$trackUrl}?payment=error")
            ->cancelUrl("{$trackUrl}?payment=cancel");

        if ($order->user_id !== null) {
            $builder->customerId((string) $order->user_id);
        }

        $checkoutData = $builder->build();
        $client = $this->makeGatewayClient();
        $fields = $client->checkout()->generateFormFields($checkoutData);
        $actionUrl = $client->checkout()->getCheckoutUrl($this->pgEnvironment());

        return [
            'action_url' => $actionUrl,
            'environment' => $this->pgEnvironment(),
            'payment_method' => $paymentMethod,
            'fields' => $fields,
        ];
    }

    /**
     * Tạo URL ảnh VietQR chính thức từ SePay (`https://qr.sepay.vn/img`).
     */
    public function buildVietQrUrl(int $amount, string $transactionCode): ?string
    {
        $bankCode = trim((string) config('services.sepay.bank_code', ''));
        $accountNumber = trim((string) config('services.sepay.account_number', ''));

        if ($bankCode === '' || $accountNumber === '') {
            return null;
        }

        $baseUrl = rtrim((string) config('services.sepay.qr_base_url', 'https://qr.sepay.vn/img'), '/');
        $template = trim((string) config('services.sepay.qr_template', 'compact')) ?: 'compact';

        $query = http_build_query([
            'acc' => $accountNumber,
            'bank' => $bankCode,
            'amount' => $amount,
            'des' => $transactionCode,
            'template' => $template,
        ]);

        return "{$baseUrl}?{$query}";
    }

    /**
     * Xác thực chữ ký API Key của SePay Bank Webhook (`Authorization: Apikey <key>`).
     */
    public function verifyApiKey(?string $authorizationHeader): bool
    {
        $expectedKey = trim((string) config('services.sepay.webhook_api_key', ''));
        if ($expectedKey === '' || $authorizationHeader === null) {
            return false;
        }

        $trimmed = trim($authorizationHeader);
        if (! preg_match('/^Apikey\s+(.+)$/i', $trimmed, $matches)) {
            return false;
        }

        return hash_equals($expectedKey, trim($matches[1]));
    }

    /**
     * Xác thực header `X-Secret-Key` từ IPN Cổng thanh toán SePay PG.
     */
    public function verifyGatewaySecretKey(?string $secretKeyHeader): bool
    {
        $expectedSecret = $this->pgSecretKey();
        if ($expectedSecret === '' || $secretKeyHeader === null) {
            return false;
        }

        return hash_equals($expectedSecret, trim($secretKeyHeader));
    }

    /**
     * Xử lý webhook SePay PG IPN (`X-Secret-Key` + `notification_type=ORDER_PAID`)
     * hoặc SePay Bank Transfer Webhook (`Authorization: Apikey` + `transferType=in`).
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     success: bool,
     *     message: string,
     *     ignored: bool,
     *     already_confirmed: bool,
     *     payment: Payment|null,
     *     http_status: int
     * }
     */
    public function handleWebhook(
        array $payload,
        ?string $authorizationHeader = null,
        ?string $secretKeyHeader = null,
    ): array {
        if ($this->isGatewayIpnPayload($payload, $secretKeyHeader)) {
            return $this->handleGatewayIpn($payload, $secretKeyHeader);
        }

        return $this->handleBankWebhook($payload, $authorizationHeader);
    }

    /**
     * Kiểm tra lại trạng thái đơn hàng trực tiếp trên API SePay PG (khi khách redirect từ trang thanh toán).
     *
     * @return array{
     *     verified: bool,
     *     already_confirmed: bool,
     *     status: string,
     *     message: string,
     *     order: Order,
     *     http_status: int
     * }
     */
    public function verifyTrackedOrderPayment(Order $order): array
    {
        $order->loadMissing('latestPayment');
        $payment = $order->latestPayment;

        if (! $payment || $payment->provider !== 'sepay') {
            return [
                'verified' => false,
                'already_confirmed' => false,
                'status' => $order->payment_status?->value ?? PaymentStatus::Unpaid->value,
                'message' => 'Đơn hàng không sử dụng thanh toán trực tuyến SePay.',
                'order' => $order->load(['items.drink', 'latestPayment']),
                'http_status' => 422,
            ];
        }

        if ($payment->status === PaymentStatus::Paid) {
            return [
                'verified' => true,
                'already_confirmed' => true,
                'status' => PaymentStatus::Paid->value,
                'message' => 'Đơn hàng đã được xác nhận thanh toán.',
                'order' => $order->load(['items.drink', 'latestPayment']),
                'http_status' => 200,
            ];
        }

        if (! $this->isGatewayConfigured()) {
            return [
                'verified' => false,
                'already_confirmed' => false,
                'status' => $payment->status->value,
                'message' => 'Hệ thống chưa bật chế độ Cổng thanh toán SePay PG.',
                'order' => $order->load(['items.drink', 'latestPayment']),
                'http_status' => 200,
            ];
        }

        if ($payment->status !== PaymentStatus::PendingPayment) {
            return [
                'verified' => false,
                'already_confirmed' => false,
                'status' => $payment->status->value,
                'message' => 'Giao dịch không còn ở trạng thái chờ thanh toán.',
                'order' => $order->load(['items.drink', 'latestPayment']),
                'http_status' => 200,
            ];
        }

        try {
            $response = $this->makeGatewayClient()->orders()->retrieve($payment->transaction_code);
        } catch (Throwable $e) {
            Log::warning('SePay PG verify order failed', [
                'transaction_code' => $payment->transaction_code,
                'error' => $e->getMessage(),
            ]);

            return [
                'verified' => false,
                'already_confirmed' => false,
                'status' => $payment->status->value,
                'message' => 'Chưa thể đối soát ngay với SePay, hệ thống sẽ tiếp tục chờ IPN tự động.',
                'order' => $order->load(['items.drink', 'latestPayment']),
                'http_status' => 200,
            ];
        }

        $orderData = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $orderStatus = strtoupper((string) ($orderData['order_status'] ?? ''));
        $invoiceNumber = (string) ($orderData['order_invoice_number'] ?? $payment->transaction_code);

        if ($orderStatus !== 'CAPTURED' || strtoupper($invoiceNumber) !== strtoupper($payment->transaction_code)) {
            return [
                'verified' => false,
                'already_confirmed' => false,
                'status' => $payment->status->value,
                'message' => 'Giao dịch trên SePay chưa ở trạng thái đã thanh toán.',
                'order' => $order->load(['items.drink', 'latestPayment']),
                'http_status' => 200,
            ];
        }

        $receivedAmount = (float) ($orderData['order_amount'] ?? $payment->amount);
        $providerRef = (string) ($orderData['id'] ?? $orderData['order_id'] ?? ('PG-VERIFY-'.$payment->transaction_code));

        $result = $this->confirmPaymentPaid(
            transactionCode: $payment->transaction_code,
            providerRef: $providerRef,
            receivedAmount: $receivedAmount,
            sanitizedPayload: $this->sanitizePayload(['source' => 'pg_retrieve', 'order' => $orderData]),
        );

        return [
            'verified' => $result['success'] && ! $result['ignored'],
            'already_confirmed' => $result['already_confirmed'],
            'status' => $result['payment']?->status->value ?? $payment->status->value,
            'message' => $result['message'],
            'order' => $order->refresh()->load(['items.drink', 'latestPayment']),
            'http_status' => $result['http_status'] === 200 ? 200 : $result['http_status'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function extractTransactionCode(array $payload): ?string
    {
        $prefix = preg_replace('/[^A-Za-z0-9]/', '', (string) config('services.sepay.code_prefix', 'SD')) ?: 'SD';
        $pattern = '/('.preg_quote($prefix, '/').'[0-9A-Za-z]{6,20})/i';

        foreach (['code', 'content'] as $key) {
            $value = (string) ($payload[$key] ?? '');
            if ($value !== '' && preg_match($pattern, $value, $matches)) {
                return strtoupper($matches[1]);
            }
        }

        $invoiceNumber = (string) ($payload['order']['order_invoice_number'] ?? '');
        if ($invoiceNumber !== '' && preg_match($pattern, $invoiceNumber, $matches)) {
            return strtoupper($matches[1]);
        }

        return null;
    }

    /**
     * Payload giả lập webhook cho môi trường sandbox/local dev.
     *
     * @return array<string, mixed>
     */
    public function buildSandboxWebhookPayload(Payment $payment): array
    {
        if ($this->mode() === 'gateway') {
            return [
                'timestamp' => now()->timestamp,
                'notification_type' => 'ORDER_PAID',
                'order' => [
                    'id' => 'pg-sim-'.$payment->id,
                    'order_id' => 'pg-sim-'.$payment->id,
                    'order_status' => 'CAPTURED',
                    'order_currency' => 'VND',
                    'order_amount' => number_format((float) $payment->amount, 2, '.', ''),
                    'order_invoice_number' => $payment->transaction_code,
                ],
                'transaction' => [
                    'id' => 'pg-tx-sim-'.$payment->id,
                    'payment_method' => $this->pgPaymentMethod(),
                    'transaction_id' => 'PG-SIM-'.$payment->transaction_code,
                    'transaction_status' => 'APPROVED',
                    'transaction_amount' => (string) (int) round((float) $payment->amount),
                ],
            ];
        }

        return [
            'id' => (int) ('9'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT)),
            'gateway' => trim((string) config('services.sepay.bank_code', '')) ?: 'MBBank',
            'transactionDate' => now()->format('Y-m-d H:i:s'),
            'accountNumber' => trim((string) config('services.sepay.account_number', '')) ?: '0000000000',
            'code' => $payment->transaction_code,
            'content' => 'Thanh toan '.$payment->transaction_code,
            'transferType' => 'in',
            'transferAmount' => (int) round((float) $payment->amount),
            'accumulated' => (int) round((float) $payment->amount),
            'subAccount' => null,
            'referenceCode' => 'SIM-'.$payment->transaction_code,
            'description' => 'Sandbox simulate payment for '.$payment->transaction_code,
        ];
    }

    public function sandboxAuthorizationHeader(): ?string
    {
        if ($this->mode() === 'gateway') {
            return null;
        }

        $apiKey = trim((string) config('services.sepay.webhook_api_key', ''));

        return $apiKey !== '' ? 'Apikey '.$apiKey : null;
    }

    /**
     * @return array{authorization: string|null, secret_key: string|null}
     */
    public function sandboxHeaders(): array
    {
        if ($this->mode() === 'gateway') {
            return [
                'authorization' => null,
                'secret_key' => $this->pgSecretKey(),
            ];
        }

        return [
            'authorization' => $this->sandboxAuthorizationHeader(),
            'secret_key' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isGatewayIpnPayload(array $payload, ?string $secretKeyHeader): bool
    {
        if ($secretKeyHeader !== null && trim($secretKeyHeader) !== '') {
            return true;
        }

        return isset($payload['notification_type'])
            || (is_array($payload['order'] ?? null) && isset($payload['order']['order_invoice_number']));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     success: bool,
     *     message: string,
     *     ignored: bool,
     *     already_confirmed: bool,
     *     payment: Payment|null,
     *     http_status: int
     * }
     */
    private function handleGatewayIpn(array $payload, ?string $secretKeyHeader): array
    {
        if (! $this->verifyGatewaySecretKey($secretKeyHeader)) {
            return [
                'success' => false,
                'message' => 'X-Secret-Key không hợp lệ.',
                'ignored' => false,
                'already_confirmed' => false,
                'payment' => null,
                'http_status' => 401,
            ];
        }

        $notificationType = strtoupper(trim((string) ($payload['notification_type'] ?? '')));
        if ($notificationType !== 'ORDER_PAID') {
            return [
                'success' => true,
                'message' => "Bỏ qua sự kiện IPN ({$notificationType}).",
                'ignored' => true,
                'already_confirmed' => false,
                'payment' => null,
                'http_status' => 200,
            ];
        }

        $orderPayload = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $txPayload = is_array($payload['transaction'] ?? null) ? $payload['transaction'] : [];

        $invoiceNumber = strtoupper(trim((string) ($orderPayload['order_invoice_number'] ?? '')));
        if ($invoiceNumber === '') {
            return [
                'success' => true,
                'message' => 'Không tìm thấy order_invoice_number trong IPN.',
                'ignored' => true,
                'already_confirmed' => false,
                'payment' => null,
                'http_status' => 200,
            ];
        }

        $orderStatus = strtoupper(trim((string) ($orderPayload['order_status'] ?? '')));
        if ($orderStatus !== '' && $orderStatus !== 'CAPTURED') {
            return [
                'success' => true,
                'message' => "Trạng thái đơn SePay PG ({$orderStatus}) chưa hoàn tất.",
                'ignored' => true,
                'already_confirmed' => false,
                'payment' => null,
                'http_status' => 200,
            ];
        }

        $receivedAmount = (float) ($orderPayload['order_amount'] ?? ($txPayload['transaction_amount'] ?? 0));
        $providerRef = (string) ($txPayload['transaction_id']
            ?? $txPayload['id']
            ?? $orderPayload['id']
            ?? $orderPayload['order_id']
            ?? ('PG-'.$invoiceNumber));

        return $this->confirmPaymentPaid(
            transactionCode: $invoiceNumber,
            providerRef: $providerRef,
            receivedAmount: $receivedAmount,
            sanitizedPayload: $this->sanitizePayload($payload),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     success: bool,
     *     message: string,
     *     ignored: bool,
     *     already_confirmed: bool,
     *     payment: Payment|null,
     *     http_status: int
     * }
     */
    private function handleBankWebhook(array $payload, ?string $authorizationHeader): array
    {
        if (! $this->verifyApiKey($authorizationHeader)) {
            return [
                'success' => false,
                'message' => 'API key webhook SePay không hợp lệ.',
                'ignored' => false,
                'already_confirmed' => false,
                'payment' => null,
                'http_status' => 401,
            ];
        }

        $transferType = strtolower((string) ($payload['transferType'] ?? ''));
        if ($transferType !== 'in') {
            return [
                'success' => true,
                'message' => 'Bỏ qua giao dịch không phải tiền vào.',
                'ignored' => true,
                'already_confirmed' => false,
                'payment' => null,
                'http_status' => 200,
            ];
        }

        $transactionCode = $this->extractTransactionCode($payload);
        if ($transactionCode === null) {
            return [
                'success' => true,
                'message' => 'Không tìm thấy mã giao dịch Smart Drink trong nội dung chuyển khoản.',
                'ignored' => true,
                'already_confirmed' => false,
                'payment' => null,
                'http_status' => 200,
            ];
        }

        $receivedAmount = (float) ($payload['transferAmount'] ?? 0);
        $providerRef = (string) ($payload['referenceCode'] ?? ($payload['id'] ?? ''));

        return $this->confirmPaymentPaid(
            transactionCode: $transactionCode,
            providerRef: $providerRef !== '' ? $providerRef : ('BANK-'.$transactionCode),
            receivedAmount: $receivedAmount,
            sanitizedPayload: $this->sanitizePayload($payload),
        );
    }

    /**
     * @param  array<string, mixed>  $sanitizedPayload
     * @return array{
     *     success: bool,
     *     message: string,
     *     ignored: bool,
     *     already_confirmed: bool,
     *     payment: Payment|null,
     *     http_status: int
     * }
     */
    private function confirmPaymentPaid(
        string $transactionCode,
        string $providerRef,
        float $receivedAmount,
        array $sanitizedPayload,
    ): array {
        $dispatchedOrder = null;
        $previousOrderStatus = null;

        /** @var array{
         *     success: bool,
         *     message: string,
         *     ignored: bool,
         *     already_confirmed: bool,
         *     payment: Payment|null,
         *     http_status: int
         * } $outcome
         */
        $outcome = DB::transaction(function () use (
            $transactionCode,
            $providerRef,
            $receivedAmount,
            $sanitizedPayload,
            &$dispatchedOrder,
            &$previousOrderStatus
        ): array {
            /** @var Payment|null $existing */
            $existing = Payment::query()
                ->where('transaction_code', $transactionCode)
                ->lockForUpdate()
                ->first();

            if (! $existing) {
                return [
                    'success' => true,
                    'message' => 'Không tìm thấy giao dịch tương ứng trong hệ thống.',
                    'ignored' => true,
                    'already_confirmed' => false,
                    'payment' => null,
                    'http_status' => 200,
                ];
            }

            if ($existing->status === PaymentStatus::Paid) {
                return [
                    'success' => true,
                    'message' => 'Giao dịch đã được xác nhận trước đó.',
                    'ignored' => false,
                    'already_confirmed' => true,
                    'payment' => $existing->load('order'),
                    'http_status' => 200,
                ];
            }

            if ($existing->status !== PaymentStatus::PendingPayment) {
                return [
                    'success' => false,
                    'message' => 'Giao dịch không còn ở trạng thái chờ thanh toán.',
                    'ignored' => false,
                    'already_confirmed' => false,
                    'payment' => $existing->load('order'),
                    'http_status' => 422,
                ];
            }

            if (abs($receivedAmount - (float) $existing->amount) > 0.01) {
                return [
                    'success' => false,
                    'message' => 'Số tiền thanh toán không khớp giá trị đơn hàng.',
                    'ignored' => false,
                    'already_confirmed' => false,
                    'payment' => $existing->load('order'),
                    'http_status' => 422,
                ];
            }

            /** @var Order|null $order */
            $order = Order::query()->whereKey($existing->order_id)->lockForUpdate()->first();
            if (! $order || $order->status === OrderStatus::Cancelled) {
                return [
                    'success' => false,
                    'message' => 'Đơn hàng đã bị hủy hoặc không tồn tại.',
                    'ignored' => false,
                    'already_confirmed' => false,
                    'payment' => $existing->load('order'),
                    'http_status' => 422,
                ];
            }

            $existing->forceFill([
                'status' => PaymentStatus::Paid,
                'provider_ref' => $providerRef,
                'raw_webhook_payload' => $sanitizedPayload,
                'paid_at' => now(),
            ])->save();

            $previousOrderStatus = $order->status->value;
            $order->forceFill([
                'payment_status' => PaymentStatus::Paid,
            ])->save();

            $dispatchedOrder = $order->refresh();

            return [
                'success' => true,
                'message' => 'Xác nhận thanh toán SePay thành công.',
                'ignored' => false,
                'already_confirmed' => false,
                'payment' => $existing->refresh()->load('order'),
                'http_status' => 200,
            ];
        });

        if ($dispatchedOrder instanceof Order) {
            $dispatchedOrder->loadMissing(['user', 'items.drink', 'latestPayment']);

            try {
                $admins = User::query()->where('role', 'admin')->get();
                Notification::send($admins, new NewOrderNotification($dispatchedOrder));
                $dispatchedOrder->user?->notify(new OrderPlacedNotification($dispatchedOrder));
            } catch (Throwable $e) {
                Log::warning('Could not create paid order notifications.', [
                    'order_id' => $dispatchedOrder->id,
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                OrderCreated::dispatch($dispatchedOrder);
            } catch (Throwable $e) {
                Log::warning('Could not broadcast OrderCreated after payment.', [
                    'order_id' => $dispatchedOrder->id,
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                OrderStatusUpdated::dispatch($dispatchedOrder, $previousOrderStatus);
            } catch (Throwable $e) {
                Log::warning('Could not broadcast OrderStatusUpdated after payment.', [
                    'order_id' => $dispatchedOrder->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        return collect($payload)
            ->except(['secret_key', 'api_key', 'token'])
            ->all();
    }
}
