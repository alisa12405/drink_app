<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateSanctumIfPresent;
use App\Http\Middleware\EnsureSurfaceAllowsRoute;
use App\Http\Middleware\EnsureTokenMatchesSurface;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum', 'active', 'surface.token']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(null);
        $middleware->api(prepend: [
            AssignRequestId::class,
        ]);

        $middleware->alias([
            'auth.optional' => AuthenticateSanctumIfPresent::class,
            'active' => EnsureUserIsActive::class,
            'role' => EnsureUserHasRole::class,
            'surface' => EnsureSurfaceAllowsRoute::class,
            'surface.token' => EnsureTokenMatchesSurface::class,
        ]);

        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsureSurfaceAllowsRoute::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, AuthenticateSanctumIfPresent::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
