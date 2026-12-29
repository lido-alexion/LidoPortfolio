<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

class ThrottleSellResume
{
    public function handle(Request $request, Closure $next): Response
    {
        // Before selector validation, web CSRF and any guard resolution. Named
        // limiter is isolated and keyed by IP, never unverified account input.
        if ($request->isMethod('POST') && $request->is('api/auth/sell-resume')) {
            return app(ThrottleRequests::class)->handle($request, $next, 'sell-resume');
        }
        return $next($request);
    }
}
