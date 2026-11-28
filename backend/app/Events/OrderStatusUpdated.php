<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OrderStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Order $order,
        public ?string $previousStatus = null,
    ) {
        $this->order->loadMissing(['items.drink', 'latestPayment']);
    }

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('admin.orders'),
        ];

        if ($this->order->user_id !== null) {
            $channels[] = new PrivateChannel("user.{$this->order->user_id}.orders");
        }

        if (is_string($this->order->tracking_token) && $this->order->tracking_token !== '') {
            $channels[] = new Channel("order.track.{$this->order->tracking_token}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'order.status.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'order' => OrderCreated::formatOrderPayload($this->order),
            'previous_status' => $this->previousStatus,
        ];
    }
}
