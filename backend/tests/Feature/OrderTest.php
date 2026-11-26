<?php

namespace Tests\Feature;

use App\Enums\IceLevel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SugarLevel;
use App\Enums\TemperatureType;
use App\Models\Drink;
use App\Models\Order;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_place_order_with_name_but_cannot_view_history(): void
    {
        $drink = Drink::factory()->create(['price' => 42000]);

        $this->postJson('/api/orders', [
            'customer_name' => 'Khách tại quán',
            'items' => [['drink_id' => $drink->id, 'quantity' => 2]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.customer_name', 'Khách tại quán')
            ->assertJsonPath('data.is_guest', true)
            ->assertJsonPath('data.total_price', '84000.00');

        $this->assertDatabaseHas('orders', [
            'user_id' => null,
            'customer_name' => 'Khách tại quán',
            'total_price' => 84000,
        ]);
        $this->getJson('/api/orders/history')->assertUnauthorized();
    }

    public function test_guest_name_is_required_for_checkout(): void
    {
        $drink = Drink::factory()->create();

        $this->postJson('/api/orders', [
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['customer_name']);
    }

    public function test_optional_auth_uses_valid_bearer_token(): void
    {
        $user = User::factory()->create(['name' => 'Khách có tài khoản']);
        $drink = Drink::factory()->create();
        $token = $user->createToken('order-test')->plainTextToken;

        $this->withToken($token)->postJson('/api/orders', [
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.customer_name', 'Khách có tài khoản')
            ->assertJsonPath('data.is_guest', false);

    }

    public function test_optional_auth_rejects_invalid_bearer_token(): void
    {
        $drink = Drink::factory()->create();

        $this->withToken('invalid-token')->postJson('/api/orders', [
            'customer_name' => 'Không được dùng như guest',
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])->assertUnauthorized();
    }

    public function test_user_can_place_order_with_snapshot_pricing_and_default_preferences(): void
    {
        $user = User::factory()->create(['name' => 'Nguyễn Văn A']);
        UserPreference::query()->create([
            'user_id' => $user->id,
            'sugar_level_default' => SugarLevel::Fifty,
            'ice_level_default' => IceLevel::LessIce,
        ]);
        Sanctum::actingAs($user);

        $tra = Drink::factory()->create(['name' => 'Trà đào', 'price' => 39000, 'temperature_type' => TemperatureType::Cold]);
        $cafe = Drink::factory()->create(['name' => 'Cà phê sữa', 'price' => 25000, 'temperature_type' => TemperatureType::Both]);

        $response = $this->postJson('/api/orders', [
            'items' => [
                ['drink_id' => $tra->id, 'quantity' => 2],
                ['drink_id' => $cafe->id, 'quantity' => 1, 'sugar_level' => SugarLevel::Zero->value, 'note' => 'Ít đường giúp em'],
            ],
            'occasion' => 'sau khi tập gym',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', OrderStatus::Pending->value)
            ->assertJsonPath('data.customer_name', 'Nguyễn Văn A')
            ->assertJsonPath('data.is_guest', false)
            ->assertJsonPath('data.total_price', '103000.00')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.unit_price', '39000.00')
            ->assertJsonPath('data.items.0.sugar_level', SugarLevel::Fifty->value)
            ->assertJsonPath('data.items.0.ice_level', IceLevel::LessIce->value)
            ->assertJsonPath('data.items.1.sugar_level', SugarLevel::Zero->value)
            ->assertJsonPath('data.items.1.note', 'Ít đường giúp em')
            ->assertJsonPath('data.context_snapshot.occasion', 'sau khi tập gym');

        $this->assertDatabaseHas('orders', ['user_id' => $user->id, 'total_price' => 103000]);
        $this->assertDatabaseCount('order_items', 2);
    }

    public function test_order_type_is_stored_in_context_snapshot_without_new_column(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $drink = Drink::factory()->create();

        $response = $this->postJson('/api/orders', [
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            'order_type' => OrderType::Takeaway->value,
            'occasion' => 'sinh nhật bạn',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.context_snapshot.order_type', OrderType::Takeaway->value)
            ->assertJsonPath('data.context_snapshot.occasion', 'sinh nhật bạn');
    }

    public function test_order_type_rejects_invalid_value(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $drink = Drink::factory()->create();

        $this->postJson('/api/orders', [
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            'order_type' => 'delivery',
        ])->assertUnprocessable()->assertJsonValidationErrors(['order_type']);
    }

    public function test_cannot_order_unavailable_or_missing_drink(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $unavailable = Drink::factory()->unavailable()->create();

        $this->postJson('/api/orders', [
            'items' => [['drink_id' => $unavailable->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.drink_id']);

        $this->postJson('/api/orders', [
            'items' => [['drink_id' => 999999, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.drink_id']);
    }

    public function test_order_requires_at_least_one_item(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/orders', ['items' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);
    }

    public function test_user_can_view_own_order_history_and_detail(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $drink = Drink::factory()->create();

        $this->postJson('/api/orders', ['items' => [['drink_id' => $drink->id, 'quantity' => 1]]])->assertCreated();
        $this->postJson('/api/orders', ['items' => [['drink_id' => $drink->id, 'quantity' => 3]]])->assertCreated();

        $this->getJson('/api/orders/history')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $order = $user->orders()->first();
        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $order->id);
    }

    public function test_user_cannot_view_or_cancel_other_users_order(): void
    {
        $owner = User::factory()->create();
        $order = Order::query()->create([
            'user_id' => $owner->id,
            'status' => OrderStatus::Pending,
            'total_price' => 10000,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/orders/{$order->id}")->assertForbidden();
        $this->patchJson("/api/orders/{$order->id}/cancel")->assertForbidden();
    }

    public function test_user_can_cancel_pending_order_but_not_confirmed_order(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $drink = Drink::factory()->create();

        $created = $this->postJson('/api/orders', ['items' => [['drink_id' => $drink->id, 'quantity' => 1]]]);
        $orderId = $created->json('data.id');

        $this->patchJson("/api/orders/{$orderId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Cancelled->value);

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => OrderStatus::Cancelled->value]);

        $confirmedOrder = Order::query()->create([
            'user_id' => $user->id,
            'status' => OrderStatus::Confirmed,
            'total_price' => 20000,
        ]);

        $this->patchJson("/api/orders/{$confirmedOrder->id}/cancel")
            ->assertStatus(422);
    }

    public function test_order_captures_real_weather_snapshot_when_coordinates_provided(): void
    {
        Cache::flush();
        config([
            'services.weather.provider' => 'openweather',
            'services.weather.key' => 'weather-test-key',
        ]);
        Http::fake([
            'api.openweathermap.org/*' => Http::response([
                'weather' => [['main' => 'Rain']],
                'main' => ['temp' => 24.5],
            ]),
        ]);

        Sanctum::actingAs(User::factory()->create());
        $drink = Drink::factory()->create();

        $response = $this->postJson('/api/orders', [
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            'lat' => 10.7769,
            'lon' => 106.7009,
        ])
            ->assertCreated()
            ->assertJsonPath('data.context_snapshot.weather', 'rain')
            ->assertJsonPath('data.context_snapshot.temperature', 24.5);

        $this->assertNotNull($response->json('data.context_snapshot.weather_captured_at'));
    }

    public function test_order_still_succeeds_when_weather_provider_fails(): void
    {
        Cache::flush();
        config([
            'services.weather.provider' => 'openweather',
            'services.weather.key' => 'weather-test-key',
        ]);
        Http::fake([
            'api.openweathermap.org/*' => Http::response(['message' => 'error'], 500),
        ]);

        Sanctum::actingAs(User::factory()->create());
        $drink = Drink::factory()->create();

        $this->postJson('/api/orders', [
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            'lat' => 10.7769,
            'lon' => 106.7009,
        ])
            ->assertCreated()
            ->assertJsonPath('data.context_snapshot.weather', null)
            ->assertJsonPath('data.context_snapshot.temperature', null)
            ->assertJsonPath('data.context_snapshot.weather_captured_at', null);
    }

    public function test_order_items_resolve_serving_temperature_and_force_no_ice_for_hot_drinks(): void
    {
        Cache::flush();
        config([
            'services.weather.provider' => 'openweather',
            'services.weather.key' => 'weather-test-key',
        ]);
        Http::fake([
            'api.openweathermap.org/*' => Http::response([
                'weather' => [['main' => 'Clouds']],
                'main' => ['temp' => 20.0],
            ]),
        ]);

        Sanctum::actingAs(User::factory()->create());

        $bothDrink = Drink::factory()->create(['temperature_type' => TemperatureType::Both]);
        $hotDrink = Drink::factory()->create(['temperature_type' => TemperatureType::Hot]);

        // 1. Both-temp drink with explicit hot + normal_ice -> forced to no_ice
        $this->postJson('/api/orders', [
            'items' => [[
                'drink_id' => $bothDrink->id,
                'quantity' => 1,
                'serving_temperature' => 'hot',
                'ice_level' => IceLevel::NormalIce->value,
            ]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.serving_temperature', 'hot')
            ->assertJsonPath('data.items.0.ice_level', IceLevel::NoIce->value);

        // 2. Both-temp drink with explicit cold + no_ice -> stays cold + no_ice (cold != hot)
        $this->postJson('/api/orders', [
            'items' => [[
                'drink_id' => $bothDrink->id,
                'quantity' => 1,
                'serving_temperature' => 'cold',
                'ice_level' => IceLevel::NoIce->value,
            ]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.serving_temperature', 'cold')
            ->assertJsonPath('data.items.0.ice_level', IceLevel::NoIce->value);

        // 3. Both-temp drink without serving_temperature in cold weather (20°C) -> defaults to hot + no_ice
        $this->postJson('/api/orders', [
            'items' => [[
                'drink_id' => $bothDrink->id,
                'quantity' => 1,
                'ice_level' => IceLevel::NormalIce->value,
            ]],
            'lat' => 21.0285,
            'lon' => 105.8542,
        ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.serving_temperature', 'hot')
            ->assertJsonPath('data.items.0.ice_level', IceLevel::NoIce->value);

        // 4. Hot-only drink always stores hot + no_ice
        $this->postJson('/api/orders', [
            'items' => [[
                'drink_id' => $hotDrink->id,
                'quantity' => 1,
                'serving_temperature' => 'cold',
                'ice_level' => IceLevel::NormalIce->value,
            ]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.serving_temperature', 'hot')
            ->assertJsonPath('data.items.0.ice_level', IceLevel::NoIce->value);
    }
}
