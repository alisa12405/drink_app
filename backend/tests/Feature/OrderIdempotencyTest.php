<?php

namespace Tests\Feature;

use App\Models\Drink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_idempotency_key_returns_same_order_without_duplicate_insert(): void
    {
        $drink = Drink::factory()->create(['price' => 45000]);
        $key = '11111111-2222-4333-8444-555555555555';

        $first = $this->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/orders', [
                'customer_name' => 'Khách Double Click',
                'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            ])
            ->assertCreated();

        $second = $this->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/orders', [
                'customer_name' => 'Khách Double Click',
                'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            ])
            ->assertOk()
            ->assertHeader('X-Idempotent-Replay', 'true');

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_reusing_another_users_idempotency_key_returns_conflict(): void
    {
        $drink = Drink::factory()->create(['price' => 45000]);
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $tokenA = $userA->createToken('auth:public', ['surface:public'])->plainTextToken;
        $tokenB = $userB->createToken('auth:public', ['surface:public'])->plainTextToken;
        $key = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

        $this->withToken($tokenA)
            ->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/orders', [
                'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            ])
            ->assertCreated();

        $this->app['auth']->forgetGuards();

        $this->withToken($tokenB)
            ->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/orders', [
                'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('orders', 1);
    }

    public function test_overlong_idempotency_key_is_rejected(): void
    {
        $drink = Drink::factory()->create();

        $this->withHeaders(['Idempotency-Key' => str_repeat('x', 65)])
            ->postJson('/api/orders', [
                'customer_name' => 'Khách Key Dài',
                'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    }
}
