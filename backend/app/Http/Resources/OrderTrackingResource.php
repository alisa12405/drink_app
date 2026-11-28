<?php

namespace App\Http\Resources;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource theo dõi đơn cho Guest/Customer — ẩn hoàn toàn PII nhạy cảm (email, lat/lon, tracking_token).
 *
 * @mixin Order
 */
class OrderTrackingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $snapshot = is_array($this->context_snapshot) ? $this->context_snapshot : [];

        return [
            'id' => $this->id,
            'customer_name' => $this->customer_name,
            'status' => $this->status->value,
            'payment_method' => $this->payment_method?->value ?? PaymentMethod::Cash->value,
            'payment_status' => $this->payment_status?->value ?? PaymentStatus::Unpaid->value,
            'payment' => $this->whenLoaded(
                'latestPayment',
                function () {
                    if ($this->latestPayment === null) {
                        return null;
                    }

                    $this->latestPayment->setRelation('order', $this->resource);

                    return new PaymentResource($this->latestPayment);
                },
            ),
            'total_price' => $this->total_price,
            'table_label' => $this->table_label,
            'order_type' => $snapshot['order_type'] ?? null,
            'occasion' => $snapshot['occasion'] ?? null,
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
