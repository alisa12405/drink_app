<?php

namespace App\Http\Middleware;

use App\Enums\AppSurface;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSurfaceAllowsRoute
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $surface): Response
    {
        $required = AppSurface::from($surface);

        if (! AppSurface::current()->allows($required)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return $next($request);
    }
}
