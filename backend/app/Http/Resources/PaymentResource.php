<?php

namespace App\Http\Resources;

use App\Enums\AppSurface;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\SepayService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isSepay = $this->provider === 'sepay';
        $sepayService = app(SepayService::class);
        $mode = $isSepay ? $sepayService->mode() : 'cash';

        $bankCode = trim((string) config('services.sepay.bank_code', ''));
        $accountNumber = trim((string) config('services.sepay.account_number', ''));
        $accountName = trim((string) config('services.sepay.account_name', ''));
        $isConfigured = $isSepay && ($mode === 'gateway' || $mode === 'vietqr');

        $gatewayCheckout = null;
        if (
            $isSepay
            && $mode === 'gateway'
            && $this->status === PaymentStatus::PendingPayment
            && $this->relationLoaded('order')
            && $this->order instanceof Order
        ) {
            $gatewayCheckout = $sepayService->buildGatewayCheckout($this->resource, $this->order);
        }

        $canSimulatePaid = AppSurface::current()->allowsAdmin()
            && (bool) config('services.sepay.sandbox_simulate', false)
            && $isSepay
            && $this->status === PaymentStatus::PendingPayment;

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'provider' => $this->provider,
            'mode' => $mode,
            'transaction_code' => $this->transaction_code,
            'transfer_content' => $isSepay ? $this->transaction_code : null,
            'bank_code' => $isSepay && $bankCode !== '' ? $bankCode : null,
            'account_number' => $isSepay && $accountNumber !== '' ? $accountNumber : null,
            'account_name' => $isSepay && $accountName !== '' ? $accountName : null,
            'is_configured' => $isConfigured,
            'gateway_checkout' => $gatewayCheckout,
            'provider_ref' => $this->provider_ref,
            'amount' => $this->amount,
            'status' => $this->status->value,
            'checkout_url' => $this->checkout_url,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'can_simulate_paid' => $canSimulatePaid,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
