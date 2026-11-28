<?php

namespace Tests\Feature;

use App\Enums\DrinkSize;
use App\Models\Drink;
use App\Models\Topping;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class OrderPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_backend_calculates_size_and_toppings_and_snapshots_values(): void
    {
        $drink = Drink::factory()->create(['price' => 35000, 'is_available' => true]);
        $pearl = Topping::factory()->create(['name' => 'Trân châu đen', 'price' => 8000, 'is_available' => true]);
        $cheese = Topping::factory()->create(['name' => 'Kem phô mai', 'price' => 12000, 'is_available' => true]);

        // (35000 base + 10000 Size L + 8000 + 12000) * 2 = 130000
        $response = $this->postJson('/api/orders', [
            'customer_name' => 'Khách Size L',
            'items' => [
                [
                    'drink_id' => $drink->id,
                    'quantity' => 2,
                    'size' => DrinkSize::L->value,
                    'topping_ids' => [$pearl->id, $cheese->id],
                    'unit_price' => 1000,
                    'subtotal' => 2000,
                ],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.total_price', '130000.00')
            ->assertJsonPath('data.items.0.size', 'L')
            ->assertJsonPath('data.items.0.size_surcharge', '10000.00')
            ->assertJsonPath('data.items.0.unit_price', '35000.00')
            ->assertJsonPath('data.items.0.subtotal', '130000.00')
            ->assertJsonCount(2, 'data.items.0.toppings_snapshot');

        $orderId = $response->json('data.id');

        // Đổi giá topping về sau không làm thay đổi lịch sử đơn đã tạo
        $pearl->update(['price' => 19000]);

        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;

        $this->withToken($adminToken)
            ->getJson("/api/admin/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.total_price', '130000.00')
            ->assertJsonPath('data.items.0.toppings_snapshot.0.price', 8000);
    }

    public function test_custom_drink_size_options_and_topping_validation_rules(): void
    {
        Bus::fake();
        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;

        $espressoResp = $this->withToken($adminToken)
            ->postJson('/api/admin/drinks', [
                'name' => 'Espresso Nóng',
                'category' => 'cà phê',
                'price' => 30000,
                'size_options' => ['M' => 0, 'L' => 8000],
                'temperature_type' => 'hot',
                'is_available' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.custom_size_options.M', 0)
            ->assertJsonPath('data.size_options.L', 8000);

        $espressoId = $espressoResp->json('data.id');

        $t1 = Topping::factory()->create();
        $t2 = Topping::factory()->create();
        $t3 = Topping::factory()->create();
        $t4 = Topping::factory()->create();
        $hiddenTopping = Topping::factory()->unavailable()->create();

        // Espresso không hỗ trợ size S
        $this->postJson('/api/orders', [
            'customer_name' => 'Khách Espresso',
            'items' => [
                ['drink_id' => $espressoId, 'quantity' => 1, 'size' => 'S'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.size']);

        // > 3 toppings bị từ chối
        $this->postJson('/api/orders', [
            'customer_name' => 'Khách Nhiều Topping',
            'items' => [
                [
                    'drink_id' => $espressoId,
                    'quantity' => 1,
                    'size' => 'M',
                    'topping_ids' => [$t1->id, $t2->id, $t3->id, $t4->id],
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.topping_ids']);

        // Topping đã ẩn bị từ chối
        $this->postJson('/api/orders', [
            'customer_name' => 'Khách Topping Ẩn',
            'items' => [
                [
                    'drink_id' => $espressoId,
                    'quantity' => 1,
                    'size' => 'M',
                    'topping_ids' => [$hiddenTopping->id],
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.topping_ids.0']);

        // Mặc định bỏ qua size -> tự lấy size đầu tiên của món (M +0)
        $this->postJson('/api/orders', [
            'customer_name' => 'Khách Default Size',
            'items' => [
                ['drink_id' => $espressoId, 'quantity' => 1],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.size', 'M')
            ->assertJsonPath('data.total_price', '30000.00');
    }

    public function test_menu_scale_prices_command_scales_drinks_sizes_and_toppings_reversibly(): void
    {
        $drinkDefault = Drink::factory()->create(['price' => 35000]);
        $drinkCustom = Drink::factory()->create([
            'price' => 45000,
            'size_options' => ['S' => 0, 'M' => 5000, 'L' => 8000],
        ]);
        $topping = Topping::factory()->create(['price' => 12000]);

        $this->artisan('menu:scale-prices', ['factor' => '0'])
            ->assertExitCode(1);

        $this->artisan('menu:scale-prices', ['factor' => '0.1'])
            ->assertExitCode(0);

        $this->assertSame('3500.00', $drinkDefault->fresh()->price);
        $this->assertSame('4500.00', $drinkCustom->fresh()->price);
        $this->assertSame(['S' => 0, 'M' => 500, 'L' => 800], $drinkCustom->fresh()->size_options);
        $this->assertSame('1200.00', $topping->fresh()->price);

        $this->artisan('menu:scale-prices', ['factor' => '10'])
            ->assertExitCode(0);

        $this->assertSame('35000.00', $drinkDefault->fresh()->price);
        $this->assertSame('45000.00', $drinkCustom->fresh()->price);
        $this->assertSame(['S' => 0, 'M' => 5000, 'L' => 8000], $drinkCustom->fresh()->size_options);
        $this->assertSame('12000.00', $topping->fresh()->price);
    }
}
