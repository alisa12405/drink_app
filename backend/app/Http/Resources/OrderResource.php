<?php

namespace App\Http\Resources;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_name' => $this->customer_name,
            'is_guest' => $this->user_id === null,
            'dining_table_id' => $this->dining_table_id,
            'table_label' => $this->table_label,
            'tracking_token' => $this->tracking_token,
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
            'context_snapshot' => $this->context_snapshot,
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'user' => $this->when(
                $this->relationLoaded('user') && $this->user !== null,
                fn () => [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'email' => $this->user->email,
                ],
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
