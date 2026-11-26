<?php

namespace App\Http\Resources;

use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderItem
 */
class OrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'drink_id' => $this->drink_id,
            'drink_name' => $this->whenLoaded('drink', fn () => $this->drink->name),
            'drink_category' => $this->whenLoaded('drink', fn () => $this->drink->category),
            'quantity' => $this->quantity,
            'serving_temperature' => $this->serving_temperature,
            'sugar_level' => $this->sugar_level->value,
            'ice_level' => $this->ice_level->value,
            'note' => $this->note,
            'unit_price' => $this->unit_price,
            'subtotal' => $this->subtotal,
        ];
    }
}
