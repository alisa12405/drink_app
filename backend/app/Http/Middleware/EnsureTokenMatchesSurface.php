<?php

namespace App\Http\Middleware;

use App\Enums\AppSurface;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenMatchesSurface
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requiredAbility = AppSurface::current()->requiredAbility();
        $user = $request->user();

        if ($requiredAbility !== null && $user !== null && ! $user->tokenCan($requiredAbility)) {
            abort(Response::HTTP_FORBIDDEN, 'Phiên đăng nhập không hợp lệ cho cổng truy cập này.');
        }

        return $next($request);
    }
}
