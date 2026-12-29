<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeSellResume
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->bearerToken() !== null, 400, 'Browser session required.');

        // Route priority can otherwise move Authenticate ahead of our stricter
        // CSRF check. Preserve the stateful API's CSRF-before-auth ordering.
        return app(Pipeline::class)->send($request)->through([
            RequireSessionCsrfToken::class,
            function (Request $request, Closure $next) {
                // Fail closed even if a late save restored the retired payload,
                // or some earlier component already cached the guard principal.
                if (app(\App\Services\LegacyAuthCredentialMigration::class)->isRetiredSession(
                    $request->session()->getId(),
                    (string) $request->attributes->get('auth_session_context', 'investor'),
                )) {
                    throw new \Illuminate\Auth\AuthenticationException('This session was revoked.');
                }
                return $next($request);
            },
            EnsureCurrentAuthTransition::class,
            \Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
            Authenticate::class.':sanctum',
            EnsureAuthSessionRole::class,
        ])->then($next);
    }
}
