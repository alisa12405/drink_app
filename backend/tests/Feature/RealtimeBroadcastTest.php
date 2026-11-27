<?php

namespace Tests\Feature;

use App\Enums\AppSurface;
use App\Enums\OrderStatus;
use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Models\Drink;
use App\Models\Order;
use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class RealtimeBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        config([
            'app.surface' => AppSurface::All->value,
            'broadcasting.default' => 'null',
        ]);

        parent::tearDown();
    }

    public function test_order_store_dispatches_order_created_on_private_admin_channel(): void
    {
        Event::fake([OrderCreated::class]);

        $drink = Drink::factory()->create(['is_available' => true, 'price' => 45000]);

        $response = $this->postJson('/api/orders', [
            'customer_name' => 'Khách Demo',
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])->assertCreated();

        $orderId = $response->json('data.id');

        Event::assertDispatched(OrderCreated::class, function (OrderCreated $event) use ($orderId): bool {
            $channels = array_map(fn (Channel $c): string => $c->name, $event->broadcastOn());

            return $event->order->id === $orderId
                && $event->broadcastAs() === 'order.created'
                && $channels === ['private-admin.orders'];
        });
    }

    public function test_status_update_and_cancel_dispatch_order_status_updated_across_channels(): void
    {
        Event::fake([OrderStatusUpdated::class]);

        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;
        $customerToken = $customer->createToken('auth:public', ['surface:public'])->plainTextToken;

        $customerOrder = Order::query()->create([
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'tracking_token' => 'tok_customer_1234567890abcdef12',
            'status' => OrderStatus::Pending,
            'total_price' => 45000,
        ]);

        $guestOrder = Order::query()->create([
            'user_id' => null,
            'customer_name' => 'Khách bàn B01',
            'tracking_token' => 'tok_guest_1234567890abcdef12345',
            'status' => OrderStatus::Pending,
            'total_price' => 40000,
        ]);

        $this->withToken($adminToken)
            ->patchJson("/api/admin/orders/{$customerOrder->id}/status", [
                'status' => OrderStatus::Confirmed->value,
            ])
            ->assertOk();

        Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $event) use ($customerOrder, $customer): bool {
            $channels = array_map(fn (Channel $c): string => $c->name, $event->broadcastOn());

            return $event->order->id === $customerOrder->id
                && $event->previousStatus === 'pending'
                && $channels === [
                    'private-admin.orders',
                    "private-user.{$customer->id}.orders",
                    'order.track.tok_customer_1234567890abcdef12',
                ];
        });

        $this->withToken($adminToken)
            ->patchJson("/api/admin/orders/{$guestOrder->id}/status", [
                'status' => OrderStatus::Confirmed->value,
            ])
            ->assertOk();

        Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $event) use ($guestOrder): bool {
            $channels = array_map(fn (Channel $c): string => $c->name, $event->broadcastOn());

            return $event->order->id === $guestOrder->id
                && $channels === [
                    'private-admin.orders',
                    'order.track.tok_guest_1234567890abcdef12345',
                ];
        });

        $cancelOrder = Order::query()->create([
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'tracking_token' => 'tok_cancel_1234567890abcdef1234',
            'status' => OrderStatus::Pending,
            'total_price' => 35000,
        ]);

        $this->withToken($customerToken)
            ->patchJson("/api/orders/{$cancelOrder->id}/cancel")
            ->assertOk();

        Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $event) use ($cancelOrder): bool {
            return $event->order->id === $cancelOrder->id
                && $event->order->status === OrderStatus::Cancelled
                && $event->previousStatus === 'pending';
        });
    }

    public function test_broadcast_channel_authorization_respects_surface_isolation(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $otherCustomer = User::factory()->create();

        $adminAdminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;
        $adminPublicToken = $admin->createToken('auth:public', ['surface:public'])->plainTextToken;
        $customerPublicToken = $customer->createToken('auth:public', ['surface:public'])->plainTextToken;

        // 1. Admin surface: admin token được phép vào private-admin.orders
        config(['app.surface' => AppSurface::Admin->value]);
        $this->app['auth']->forgetGuards();

        $this->withToken($adminAdminToken)
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => 'private-admin.orders',
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);

        // Cross-surface token bị chặn
        $this->app['auth']->forgetGuards();
        $this->withToken($customerPublicToken)
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => 'private-admin.orders',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();

        // 2. Public surface: private-admin.orders bị từ chối tuyệt đối (kể cả user là admin)
        config(['app.surface' => AppSurface::Public->value]);
        $this->app['auth']->forgetGuards();

        $this->withToken($customerPublicToken)
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => 'private-admin.orders',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($adminPublicToken)
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => 'private-admin.orders',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();

        // 3. Public surface: customer chỉ được vào kênh user của chính mình
        $this->app['auth']->forgetGuards();
        $this->withToken($customerPublicToken)
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => "private-user.{$customer->id}.orders",
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->withToken($customerPublicToken)
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => "private-user.{$otherCustomer->id}.orders",
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();

        $this->assertInstanceOf(PrivateChannel::class, new PrivateChannel('admin.orders'));
    }
}
