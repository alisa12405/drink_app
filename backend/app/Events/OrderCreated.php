<?php

namespace App\Events;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OrderCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Order $order,
    ) {
        $this->order->loadMissing('items.drink');
    }

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('admin.orders'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'order' => self::formatOrderPayload($this->order),
        ];
    }

    /**
     * Chuẩn hóa payload không chứa PII nhạy cảm (email, lat/lon) cho cả KDS và Tracking.
     *
     * @return array<string, mixed>
     */
    public static function formatOrderPayload(Order $order): array
    {
        $order->loadMissing('items.drink');
        $snapshot = is_array($order->context_snapshot) ? $order->context_snapshot : [];

        return [
            'id' => $order->id,
            'customer_name' => $order->customer_name,
            'is_guest' => $order->user_id === null,
            'status' => $order->status->value,
            'total_price' => $order->total_price,
            'dining_table_id' => $order->dining_table_id,
            'table_label' => $order->table_label,
            'context_snapshot' => array_filter([
                'order_type' => $snapshot['order_type'] ?? null,
                'occasion' => $snapshot['occasion'] ?? null,
                'table_code' => $snapshot['table_code'] ?? null,
                'table_label' => $snapshot['table_label'] ?? null,
            ], fn (mixed $value): bool => $value !== null),
            'items' => $order->items->map(fn (OrderItem $item): array => [
                'id' => $item->id,
                'drink_id' => $item->drink_id,
                'drink_name' => $item->drink?->name,
                'drink_category' => $item->drink?->category,
                'quantity' => $item->quantity,
                'serving_temperature' => $item->serving_temperature,
                'sugar_level' => $item->sugar_level->value,
                'ice_level' => $item->ice_level->value,
                'note' => $item->note,
                'unit_price' => $item->unit_price,
                'subtotal' => $item->subtotal,
            ])->values()->all(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }
}
