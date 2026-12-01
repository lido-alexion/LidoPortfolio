<?php

namespace App\Http\Middleware;

use App\Models\PortfolioProfile;
use App\Services\PortfolioProfileService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveActivePortfolio
{
    public function __construct(
        protected PortfolioProfileService $portfolios,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Account identity management is independent of investor portfolio
        // state. These routes also support administrator sessions.
        if ($request->is(
            'api/auth/transition',
            'api/auth/google/config',
            'api/auth/google/challenge',
            'api/auth/google/login',
            'api/auth/google/identity',
            'api/auth/google/link',
        )) {
            $request->attributes->set('active_portfolio', null);

            return $next($request);
        }

        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if ($user->is_admin) {
            if ($this->isAdminOrSharedRoute($request)) {
                $request->attributes->set('active_portfolio', null);

                return $next($request);
            }

            // Preserve the portfolio ownership API contract: a caller naming
            // a portfolio they cannot own gets the same not-found response as
            // any foreign portfolio, while other investor routes remain
            // explicitly barred to administrator accounts.
            if ($request->is('api/portfolios/*')) {
                abort(404, 'Portfolio not found.');
            }

            abort(403, 'Investor application access is not available to Admin accounts.');
        }

        $portfolioId = $request->header('X-Profile-Id')
            ?? $request->header('X-Portfolio-Id')
            ?? $request->query('portfolio_id');

        if ($portfolioId !== null && $portfolioId !== '') {
            $profile = PortfolioProfile::query()
                ->where('user_id', $user->id)
                ->where('id', (int) $portfolioId)
                ->first();

            if ($profile === null) {
                abort(404, 'Portfolio not found.');
            }
        } else {
            $profile = $this->portfolios->defaultForUser($user);

            if ($profile === null) {
                $profile = $this->portfolios->createDefaultForUser($user);
            }
        }

        $request->attributes->set('active_portfolio', $profile);

        return $next($request);
    }

    protected function isAdminOrSharedRoute(Request $request): bool
    {
        $middleware = $request->route()?->gatherMiddleware() ?? [];
        if (in_array('admin', $middleware, true)) {
            return true;
        }

        return $request->is(
            'api/auth/me',
            'api/auth/csrf-token',
            'api/auth/logout',
            'api/auth/access-requests',
            'api/auth/access-requests/*',
            'api/auth/sessions',
            'api/auth/sessions/*',
            'api/profile',
            'api/profile/*',
            'api/logs/frontend',
            'api/settings',
            'api/calendar/*',
            'api/v1/artifacts/indicator',
            'api/v1/artifacts/indicator/*',
            'api/notification-center',
            'api/notification-center/*',
            'api/notification-settings',
            'api/notification-settings/*',
        );
    }
}
