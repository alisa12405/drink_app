<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Nguyễn Văn A',
            'email' => 'vana@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'admin',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.email', 'vana@example.com')
            ->assertJsonPath('data.role', UserRole::Customer->value)
            ->assertJsonStructure(['data' => ['id', 'name', 'email', 'role'], 'token']);

        $this->assertDatabaseHas('users', [
            'email' => 'vana@example.com',
            'role' => UserRole::Customer->value,
        ]);
    }

    public function test_register_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'vana@example.com']);

        $this->postJson('/api/auth/register', [
            'name' => 'Người khác',
            'email' => 'vana@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertUnprocessable();
    }

    public function test_user_can_login(): void
    {
        User::factory()->create([
            'email' => 'vana@example.com',
            'password' => 'password123',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'vana@example.com',
            'password' => 'password123',
        ])
            ->assertOk()
            ->assertJsonPath('data.email', 'vana@example.com')
            ->assertJsonStructure(['data', 'token']);
    }

    public function test_login_rejects_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'vana@example.com',
            'password' => 'password123',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'vana@example.com',
            'password' => 'sai-mat-khau',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::factory()->create([
            'email' => 'inactive@example.com',
            'password' => 'password123',
            'is_active' => false,
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'inactive@example.com',
            'password' => 'password123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_authenticated_user_can_view_profile_and_logout(): void
    {
        $user = User::factory()->create(['password' => 'password123']);

        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', $user->email);

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($token));

        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_multi_device_login_keeps_other_sessions_active_and_caps_at_five_per_surface(): void
    {
        $user = User::factory()->create(['password' => 'password123']);

        $phoneResponse = $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1',
        ])->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertOk();

        $laptopResponse = $this->withHeaders([
            'X-Device-Name' => 'Work Laptop Chrome',
        ])->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertOk();

        $phoneToken = $phoneResponse->json('token');
        $laptopToken = $laptopResponse->json('token');

        $this->assertNotSame($phoneToken, $laptopToken);
        $this->assertSame('auth | Safari / iOS', PersonalAccessToken::findToken($phoneToken)->name);
        $this->assertSame('auth | Work Laptop Chrome', PersonalAccessToken::findToken($laptopToken)->name);

        // Both devices stay valid at the same time
        $this->withToken($phoneToken)->getJson('/api/auth/me')->assertOk();
        $this->withToken($laptopToken)->getJson('/api/auth/me')->assertOk();

        // Logging out from phone revokes ONLY phone token
        $this->withToken($phoneToken)->postJson('/api/auth/logout')->assertOk();
        $this->assertNull(PersonalAccessToken::findToken($phoneToken));
        $this->assertNotNull(PersonalAccessToken::findToken($laptopToken));

        $this->app['auth']->forgetGuards();
        $this->withToken($laptopToken)->getJson('/api/auth/me')->assertOk();

        // Issuing 5 additional logins keeps only the 5 newest tokens (evicts laptopToken)
        $latestTokens = [];
        for ($i = 1; $i <= 5; $i++) {
            $latestTokens[] = $this->withHeaders([
                'X-Device-Name' => "Device {$i}",
            ])->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'password123',
            ])->assertOk()->json('token');
        }

        $this->assertSame(5, $user->tokens()->count());
        $this->assertNull(PersonalAccessToken::findToken($laptopToken));
        foreach ($latestTokens as $activeToken) {
            $this->assertNotNull(PersonalAccessToken::findToken($activeToken));
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($laptopToken)->getJson('/api/auth/me')->assertUnauthorized();
    }
}
