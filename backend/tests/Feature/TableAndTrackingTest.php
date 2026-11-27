<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\DiningTable;
use App\Models\Drink;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DiningTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TableAndTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_crud_dining_tables_and_cannot_delete_table_with_active_orders(): void
    {
        $admin = User::factory()->admin()->create();
        $token = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;

        $createResponse = $this->withToken($token)
            ->postJson('/api/admin/tables', [
                'code' => ' b12 ',
                'name' => 'Bàn 12 - Ban công',
                'capacity' => 6,
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'B12')
            ->assertJsonPath('data.name', 'Bàn 12 - Ban công')
            ->assertJsonPath('data.capacity', 6);

        $tableId = $createResponse->json('data.id');

        $this->withToken($token)
            ->postJson('/api/admin/tables', [
                'code' => 'B12',
                'name' => 'Bàn trùng mã',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->withToken($token)
            ->putJson("/api/admin/tables/{$tableId}", [
                'code' => 'B12',
                'name' => 'Bàn 12 - Sân thượng',
                'capacity' => 8,
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Bàn 12 - Sân thượng')
            ->assertJsonPath('data.capacity', 8);

        $order = Order::query()->create([
            'user_id' => null,
            'dining_table_id' => $tableId,
            'table_label' => 'Bàn 12 - Sân thượng',
            'tracking_token' => bin2hex(random_bytes(16)),
            'customer_name' => 'Khách bàn 12',
            'status' => OrderStatus::Pending,
            'total_price' => 45000,
        ]);

        $this->withToken($token)
            ->getJson('/api/admin/tables')
            ->assertOk()
            ->assertJsonPath('data.0.active_orders_count', 1);

        $this->withToken($token)
            ->deleteJson("/api/admin/tables/{$tableId}")
            ->assertUnprocessable();

        $order->update(['status' => OrderStatus::Done]);

        $this->withToken($token)
            ->deleteJson("/api/admin/tables/{$tableId}")
            ->assertOk();

        $this->assertDatabaseMissing('dining_tables', ['id' => $tableId]);
        $this->assertNull($order->fresh()->dining_table_id);
        $this->assertSame('Bàn 12 - Sân thượng', $order->fresh()->table_label);
    }

    public function test_public_table_lookup_returns_active_table_and_404_for_inactive_or_missing(): void
    {
        DiningTable::factory()->create([
            'code' => 'B01',
            'name' => 'Bàn 01 - Tầng 1',
            'is_active' => true,
        ]);

        DiningTable::factory()->inactive()->create([
            'code' => 'B99',
            'name' => 'Bàn bảo trì',
        ]);

        $this->getJson('/api/tables/b01')
            ->assertOk()
            ->assertJsonPath('data.code', 'B01')
            ->assertJsonPath('data.name', 'Bàn 01 - Tầng 1');

        $this->getJson('/api/tables/B99')->assertNotFound();
        $this->getJson('/api/tables/UNKNOWN')->assertNotFound();
    }

    public function test_guest_and_customer_orders_bind_table_generate_tracking_token_and_hide_pii_on_track(): void
    {
        $table = DiningTable::factory()->create([
            'code' => 'B01',
            'name' => 'Bàn 01 - Tầng 1',
            'is_active' => true,
        ]);
        $inactiveTable = DiningTable::factory()->inactive()->create(['code' => 'B02']);
        $drink = Drink::factory()->create(['price' => 45000, 'is_available' => true]);

        $this->postJson('/api/orders', [
            'customer_name' => 'Khách vãng lai',
            'table_code' => $inactiveTable->code,
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['table_code']);

        $response = $this->postJson('/api/orders', [
            'customer_name' => 'Chị Lan',
            'table_code' => 'b01',
            'order_type' => 'takeaway',
            'items' => [['drink_id' => $drink->id, 'quantity' => 2]],
            'lat' => 10.7769,
            'lon' => 106.7009,
        ])->assertCreated();

        $token = $response->json('data.tracking_token');

        $this->assertNotNull($token);
        $this->assertSame(32, strlen($token));
        $response
            ->assertJsonPath('data.dining_table_id', $table->id)
            ->assertJsonPath('data.table_label', 'Bàn 01 - Tầng 1')
            ->assertJsonPath('data.context_snapshot.order_type', 'dine_in')
            ->assertJsonPath('data.context_snapshot.table_code', 'B01');

        $trackResponse = $this->getJson("/api/orders/track/{$token}")
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'Chị Lan')
            ->assertJsonPath('data.table_label', 'Bàn 01 - Tầng 1')
            ->assertJsonPath('data.order_type', 'dine_in')
            ->assertJsonPath('data.status', 'pending');

        $payload = $trackResponse->json('data');
        $this->assertArrayNotHasKey('user', $payload);
        $this->assertArrayNotHasKey('tracking_token', $payload);
        $this->assertArrayNotHasKey('lat', $payload);
        $this->assertArrayNotHasKey('lon', $payload);

        $this->getJson('/api/orders/track/nonexistent-token')->assertNotFound();
    }

    public function test_kds_orders_endpoint_returns_active_orders_and_recent_done_only(): void
    {
        $admin = User::factory()->admin()->create();
        $token = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;

        $pending = Order::query()->create([
            'customer_name' => 'Đơn chờ',
            'status' => OrderStatus::Pending,
            'total_price' => 40000,
        ]);
        $confirmed = Order::query()->create([
            'customer_name' => 'Đơn đang pha',
            'status' => OrderStatus::Confirmed,
            'total_price' => 45000,
        ]);
        $recentDone = Order::query()->create([
            'customer_name' => 'Đơn vừa xong',
            'status' => OrderStatus::Done,
            'total_price' => 50000,
        ]);

        $oldDone = Order::query()->create([
            'customer_name' => 'Đơn xong lâu',
            'status' => OrderStatus::Done,
            'total_price' => 55000,
        ]);
        Order::query()->whereKey($oldDone->id)->update([
            'updated_at' => Carbon::now()->subMinutes(45),
        ]);

        Order::query()->create([
            'customer_name' => 'Đơn huỷ',
            'status' => OrderStatus::Cancelled,
            'total_price' => 30000,
        ]);

        $response = $this->withToken($token)
            ->getJson('/api/admin/kds/orders')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['server_time']]);

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($pending->id, $ids);
        $this->assertContains($confirmed->id, $ids);
        $this->assertContains($recentDone->id, $ids);
        $this->assertNotContains($oldDone->id, $ids);
        $this->assertCount(3, $ids);
    }

    public function test_dining_table_seeder_is_idempotent_with_ten_tables(): void
    {
        $this->seed(DiningTableSeeder::class);
        $this->seed(DiningTableSeeder::class);

        $this->assertSame(10, DiningTable::query()->count());
        $this->assertDatabaseHas('dining_tables', ['code' => 'B01', 'name' => 'Bàn 01 - Tầng 1']);
        $this->assertDatabaseHas('dining_tables', ['code' => 'B10', 'name' => 'Bàn 10 - Tầng 2']);
    }
}
