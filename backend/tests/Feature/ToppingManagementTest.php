<?php

namespace Tests\Feature;

use App\Enums\AllergenTag;
use App\Models\Topping;
use App\Models\User;
use Database\Seeders\ToppingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ToppingManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_topping_seeder_is_idempotent_and_public_only_lists_available_toppings(): void
    {
        $this->seed(ToppingSeeder::class);
        $this->seed(ToppingSeeder::class);

        $this->assertDatabaseCount('toppings', 8);

        Topping::factory()->unavailable()->create(['name' => 'Topping hết hàng']);

        $response = $this->getJson('/api/toppings')
            ->assertOk()
            ->assertJsonCount(8, 'data')
            ->assertJsonMissing(['name' => 'Topping hết hàng']);

        $cheeseFoam = collect($response->json('data'))->firstWhere('name', 'Kem phô mai');
        $this->assertNotNull($cheeseFoam);
        $this->assertSame(['dairy'], $cheeseFoam['allergens']);
    }

    public function test_admin_can_crud_toppings_and_non_admin_is_blocked(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();

        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;
        $customerToken = $customer->createToken('auth:public', ['surface:public'])->plainTextToken;

        $this->postJson('/api/admin/toppings', ['name' => 'Test', 'price' => 5000])->assertUnauthorized();
        $this->withToken($customerToken)->postJson('/api/admin/toppings', ['name' => 'Test', 'price' => 5000])->assertForbidden();

        $this->app['auth']->forgetGuards();

        $created = $this->withToken($adminToken)
            ->postJson('/api/admin/toppings', [
                'name' => 'Trân châu đường đen',
                'price' => 11000,
                'allergens' => [AllergenTag::Dairy->value],
                'is_available' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Trân châu đường đen')
            ->assertJsonPath('data.price', '11000.00');

        $toppingId = $created->json('data.id');

        $this->withToken($adminToken)
            ->putJson("/api/admin/toppings/{$toppingId}", [
                'price' => 13000,
                'is_available' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.price', '13000.00')
            ->assertJsonPath('data.is_available', false);

        $this->getJson('/api/toppings')->assertOk()->assertJsonCount(0, 'data');

        $this->withToken($adminToken)->getJson('/api/admin/toppings')->assertOk()->assertJsonCount(1, 'data');

        $this->withToken($adminToken)->deleteJson("/api/admin/toppings/{$toppingId}")->assertNoContent();
        $this->assertSoftDeleted('toppings', ['id' => $toppingId]);
    }
}
