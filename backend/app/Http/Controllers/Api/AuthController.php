<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppSurface;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const MAX_TOKENS_PER_SURFACE = 5;

    public function register(RegisterRequest $request): JsonResponse
    {
        $surface = AppSurface::current();

        $user = User::query()->create([
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'password' => $request->validated('password'),
            'role' => UserRole::Customer,
        ]);

        $tokenName = $surface->tokenNameForDevice(
            $request->userAgent(),
            $request->header('X-Device-Name'),
        );
        $plainTextToken = $user->createToken($tokenName, $surface->tokenAbilities())->plainTextToken;

        return (new UserResource($user))
            ->additional(['token' => $plainTextToken])
            ->response()
            ->setStatusCode(201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $surface = AppSurface::current();
        $user = User::query()->where('email', $request->validated('email'))->first();

        if ($user === null || ! $user->is_active || ! Hash::check($request->validated('password'), $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Email hoặc mật khẩu không đúng.'],
            ]);
        }

        if ($surface === AppSurface::Admin && ! $user->isAdmin()) {
            throw ValidationException::withMessages([
                'email' => ['Email hoặc mật khẩu không đúng.'],
            ]);
        }

        $tokenName = $surface->tokenNameForDevice(
            $request->userAgent(),
            $request->header('X-Device-Name'),
        );
        $plainTextToken = $user->createToken($tokenName, $surface->tokenAbilities())->plainTextToken;
        $this->pruneExcessSurfaceTokens($user, $surface);

        return (new UserResource($user))
            ->additional(['token' => $plainTextToken])
            ->response();
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json([
            'message' => 'Đã đăng xuất.',
        ]);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    private function pruneExcessSurfaceTokens(User $user, AppSurface $surface): void
    {
        $prefix = $surface->tokenNamePrefix();

        $excessTokenIds = $user->tokens()
            ->when(
                $surface !== AppSurface::All,
                fn ($query) => $query->where(function ($subQuery) use ($prefix): void {
                    $subQuery
                        ->where('name', $prefix)
                        ->orWhere('name', 'like', $prefix.' | %');
                }),
                fn ($query) => $query->where(function ($subQuery) use ($prefix): void {
                    $subQuery
                        ->where('name', $prefix)
                        ->orWhere('name', 'like', $prefix.' | %');
                }),
            )
            ->orderByDesc('id')
            ->skip(self::MAX_TOKENS_PER_SURFACE)
            ->take(1000)
            ->pluck('id');

        if ($excessTokenIds->isNotEmpty()) {
            $user->tokens()->whereIn('id', $excessTokenIds)->delete();
        }
    }
}
