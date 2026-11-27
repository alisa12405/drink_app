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
    public function register(RegisterRequest $request): JsonResponse
    {
        $surface = AppSurface::current();

        $user = User::query()->create([
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'password' => $request->validated('password'),
            'role' => UserRole::Customer,
        ]);

        return (new UserResource($user))
            ->additional(['token' => $user->createToken($surface->tokenName(), $surface->tokenAbilities())->plainTextToken])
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

        if ($surface === AppSurface::All) {
            $user->tokens()->delete();
        } else {
            $user->tokens()->where('name', $surface->tokenName())->delete();
        }

        return (new UserResource($user))
            ->additional(['token' => $user->createToken($surface->tokenName(), $surface->tokenAbilities())->plainTextToken])
            ->response();
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        } else {
            $surface = AppSurface::current();

            if ($surface === AppSurface::All) {
                $user->tokens()->delete();
            } else {
                $user->tokens()->where('name', $surface->tokenName())->delete();
            }
        }

        return response()->json([
            'message' => 'Đã đăng xuất.',
        ]);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
