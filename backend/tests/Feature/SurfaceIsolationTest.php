<?php

namespace Tests\Feature;

use App\Enums\AppSurface;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Drink;
use App\Models\Order;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class SurfaceIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        config(['app.surface' => AppSurface::All->value]);

        parent::tearDown();
    }

    public function test_public_surface_blocks_admin_routes_with_404(): void
    {
        config(['app.surface' => AppSurface::Public->value]);

        $admin = User::factory()->admin()->create();
        $publicToken = $admin->createToken('auth:public', ['surface:public'])->plainTextToken;

        $this->getJson('/api/admin/drinks')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/drinks')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/orders')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/users')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/kds/orders')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/tables')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/toppings')->assertNotFound();
        $this->withToken($publicToken)->patchJson('/api/admin/orders/1/payment')->assertNotFound();
        $this->withToken($publicToken)->postJson('/api/admin/payments/1/simulate-paid')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/reports/overview')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/reports/peak-hours')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/reports/weather-correlation')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/reports/best-selling-drinks')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/reports/recommendation-logs')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/reports/recommendation-logs/1')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/reports/export')->assertNotFound();
        $this->withToken($publicToken)->getJson('/api/admin/system/health')->assertNotFound();
    }

    public function test_public_surface_allows_admin_ai_demo_mode_but_strips_order_and_notification_privileges(): void
    {
        config(['app.surface' => AppSurface::Public->value]);

        $admin = User::factory()->admin()->create(['password' => 'password123']);
        $customer = User::factory()->create();
        $drink = Drink::factory()->create(['is_available' => true]);

        $customerOrder = Order::query()->create([
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'status' => OrderStatus::Pending,
            'total_price' => 45000,
        ]);

        $adminOrder = Order::query()->create([
            'user_id' => $admin->id,
            'customer_name' => $admin->name,
            'status' => OrderStatus::Pending,
            'total_price' => 45000,
        ]);

        $admin->notify(new NewOrderNotification($customerOrder));
        $admin->notify(new OrderPlacedNotification($adminOrder));

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'password123',
        ])->assertOk();

        $publicToken = $loginResponse->json('token');
        $storedToken = PersonalAccessToken::findToken($publicToken);

        $this->assertNotNull($storedToken);
        $this->assertStringStartsWith('auth:public', $storedToken->name);
        $this->assertSame(['surface:public'], $storedToken->abilities);

        // Demo AI strategy override & exempt rate limit still work on public surface
        $this->withToken($publicToken)
            ->getJson('/api/recommendations?strategy_override=popular')
            ->assertOk()
            ->assertJsonPath('meta.strategy', 'popular')
            ->assertJsonPath('meta.experiment_variant', 'admin_override');

        // Admin cannot view or cancel another customer's order via public endpoints
        $this->withToken($publicToken)->getJson("/api/orders/{$customerOrder->id}")->assertForbidden();
        $this->withToken($publicToken)->patchJson("/api/orders/{$customerOrder->id}/cancel")->assertForbidden();

        // Admin still owns orders they placed themselves
        $this->withToken($publicToken)->getJson("/api/orders/{$adminOrder->id}")->assertOk();
        $this->withToken($publicToken)->patchJson("/api/orders/{$adminOrder->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Cancelled->value);

        // Public notification feed filters out NewOrderNotification and never marks it read
        $notificationsResponse = $this->withToken($publicToken)
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'order_placed');

        $newOrderNotification = $admin->notifications()
            ->where('type', NewOrderNotification::class)
            ->sole();

        $this->withToken($publicToken)
            ->patchJson("/api/notifications/{$newOrderNotification->id}/read")
            ->assertNotFound();

        $this->withToken($publicToken)
            ->patchJson('/api/notifications/read-all')
            ->assertOk();

        $this->assertNull($newOrderNotification->fresh()->read_at);
        $this->assertNotNull(
            $admin->notifications()->whereKey($notificationsResponse->json('data.0.id'))->sole()->read_at
        );
    }

    public function test_admin_surface_rejects_customer_login_and_hides_customer_routes(): void
    {
        config(['app.surface' => AppSurface::Admin->value]);

        $customer = User::factory()->create(['password' => 'password123']);
        $drink = Drink::factory()->create(['is_available' => true]);

        $this->postJson('/api/auth/login', [
            'email' => $customer->email,
            'password' => 'password123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/auth/register', [
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertNotFound();

        $this->getJson('/api/drinks')->assertNotFound();
        $this->getJson('/api/toppings')->assertNotFound();
        $this->getJson("/api/drinks/{$drink->id}")->assertNotFound();
        $this->getJson('/api/tables/B01')->assertNotFound();
        $this->getJson('/api/orders/track/some-token')->assertNotFound();
        $this->postJson('/api/orders/track/some-token/verify-payment')->assertNotFound();
        $this->postJson('/api/payments/webhook/sepay')->assertNotFound();
        $this->getJson('/api/recommendation-context')->assertNotFound();
        $this->postJson('/api/orders', [
            'customer_name' => 'Guest',
            'items' => [['drink_id' => $drink->id, 'quantity' => 1]],
        ])->assertNotFound();

        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('auth:admin', ['surface:admin'])->plainTextToken;
        $this->withToken($adminToken)->getJson('/api/recommendations')->assertNotFound();
    }

    public function test_tokens_are_isolated_per_surface_and_cannot_be_used_cross_surface(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'password123']);
        $customer = User::factory()->create();
        $order = Order::query()->create([
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'status' => OrderStatus::Pending,
            'total_price' => 45000,
        ]);

        // 1. Login on public
        config(['app.surface' => AppSurface::Public->value]);
        $publicToken = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'password123',
        ])->assertOk()->json('token');

        // 2. Login on admin does NOT revoke public session
        config(['app.surface' => AppSurface::Admin->value]);
        $adminToken = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'password123',
        ])->assertOk()->json('token');

        $this->assertNotNull(PersonalAccessToken::findToken($publicToken));
        $this->assertNotNull(PersonalAccessToken::findToken($adminToken));

        // 3. Cross-surface token usage is rejected with 403
        $this->app['auth']->forgetGuards();
        $this->withToken($publicToken)->getJson('/api/admin/orders')->assertForbidden();
        $this->withToken($publicToken)->getJson('/api/auth/me')->assertForbidden();

        config(['app.surface' => AppSurface::Public->value]);
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->getJson('/api/auth/me')->assertForbidden();
        $this->withToken($adminToken)->getJson('/api/recommendations')->assertForbidden();

        // 4. Logout on public revokes only public token
        $this->app['auth']->forgetGuards();
        $this->withToken($publicToken)->postJson('/api/auth/logout')->assertOk();
        $this->assertNull(PersonalAccessToken::findToken($publicToken));
        $this->assertNotNull(PersonalAccessToken::findToken($adminToken));

        // 5. Admin token continues working on admin surface (including notifications & drink image)
        Storage::fake('public');
        Storage::disk('public')->put('drinks/sample.png', 'png-bytes');
        $drink = Drink::factory()->create(['image_path' => 'drinks/sample.png']);
        $admin->notify(new NewOrderNotification($order));
        $admin->notify(new OrderPlacedNotification($order));

        config(['app.surface' => AppSurface::Admin->value]);
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->getJson('/api/admin/orders')->assertOk();
        $this->withToken($adminToken)->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'new_order');
        $this->get("/api/drinks/{$drink->id}/image")->assertOk();

        // 6. Capping public logins at 5 must never evict active admin surface token
        config(['app.surface' => AppSurface::Public->value]);
        for ($i = 1; $i <= 6; $i++) {
            $this->withHeaders(['X-Device-Name' => "Public Phone {$i}"])
                ->postJson('/api/auth/login', [
                    'email' => $admin->email,
                    'password' => 'password123',
                ])
                ->assertOk();
        }

        $this->assertNotNull(PersonalAccessToken::findToken($adminToken));
        $this->assertSame(
            5,
            $admin->tokens()->where('name', 'like', 'auth:public%')->count(),
        );
    }

    public function test_demoting_admin_role_revokes_tokens_on_both_surfaces(): void
    {
        $actor = User::factory()->admin()->create();
        $target = User::factory()->admin()->create();

        $publicToken = $target->createToken('auth:public', ['surface:public'])->plainTextToken;
        $adminToken = $target->createToken('auth:admin', ['surface:admin'])->plainTextToken;

        config(['app.surface' => AppSurface::Admin->value]);
        $actorToken = $actor->createToken('auth:admin', ['surface:admin'])->plainTextToken;

        $this->withToken($actorToken)
            ->putJson("/api/admin/users/{$target->id}", [
                'name' => $target->name,
                'email' => $target->email,
                'role' => UserRole::Customer->value,
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.role', UserRole::Customer->value);

        $this->assertNull(PersonalAccessToken::findToken($publicToken));
        $this->assertNull(PersonalAccessToken::findToken($adminToken));
    }
}
