<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuthAuditService;
use App\Services\PortfolioProfileService;
use App\Services\SessionManagementService;
use App\Services\UserInviteService;
use App\Services\AuthTransitionService;
use App\Telemetry\LidoTelemetry;
use App\Telemetry\LidoTelemetryCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        protected AuthAuditService $authAudit,
        protected SessionManagementService $sessions,
        protected UserInviteService $invites,
        protected PortfolioProfileService $portfolios,
        protected AuthTransitionService $transitions,
    ) {}

    public function beginTransition(Request $request): JsonResponse
    {
        return response()->json($this->transitions->advance($request));
    }

    public function login(Request $request): JsonResponse
    {
        $this->transitions->assertCurrent($request);
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $pendingInvite = $this->invites->pendingForEmail($validated['email']);
        if ($pendingInvite !== null) {
            return response()->json([
                'message' => 'An invitation is pending for this email. Please use the invitation link provided by your administrator.',
                'invite_setup_required' => true,
            ], 422);
        }

        $remember = $request->boolean('remember');

        // Always use the session (web) guard — after auth:sanctum routes the default
        // driver may be the Sanctum RequestGuard, which does not implement attempt().
        if (! Auth::guard('web')->attempt([
            'email' => $validated['email'],
            'password' => $validated['password'],
        ], $remember)) {
            $this->authAudit->logLoginFailure($request, $validated['email']);
            app(LidoTelemetry::class)->recordBusinessEvent(LidoTelemetryCatalog::BUSINESS_AUTH_LOGIN_FAILED, [
                'reason' => 'invalid_credentials',
            ]);
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        Auth::shouldUse('web');

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $expectedAdmin = $request->attributes->get('auth_session_context') === 'admin';
        if ((bool) $user->is_admin !== $expectedAdmin) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Auth::forgetGuards();
            Auth::shouldUse('web');
            return response()->json(['message' => 'Use the matching sign-in context for this account.'], 403);
        }
        if ($request->header('X-Stox-Session-Selector') !== null) {
            app(\App\Services\LegacyAuthCredentialMigration::class)->migrateSuccessfulLogin(
                $request, $request->session()->getId(), (int) $user->getAuthIdentifier(),
            );
        }
        $request->session()->put('logged_in_at', now()->timestamp);
        $request->session()->regenerate();
        Auth::guard('web')->bindRememberCredentialToCurrentSession($request->session()->getId());
        $this->transitions->stampSession($request);

        $this->authAudit->logLoginSuccess($user, $request);
        app(LidoTelemetry::class)->recordBusinessEvent(LidoTelemetryCatalog::BUSINESS_AUTH_LOGIN_SUCCEEDED, [
            'role' => $user->is_admin ? 'admin' : 'investor',
        ]);

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->transitions->activate($request);
        $user = Auth::guard('web')->user() ?? $request->user();
        app(\App\Services\LegacyAuthCredentialMigration::class)
            ->retireLogoutCredentials(
                $request, $request->session()->getId(), $user?->id,
                $request->header('X-Stox-Session-Selector') !== null,
            );
        if ($user) {
            $this->authAudit->logLogout($user, $request, 'current');
        }

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        // Clear Sanctum RequestGuard cache left by auth:sanctum (needed for tests/Octane).
        Auth::forgetGuards();
        Auth::shouldUse('web');

        return response()->json(['message' => 'Logged out successfully']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdminContext = $request->attributes->get('auth_session_context') === 'admin';
        if ($user !== null && (bool) $user->is_admin !== $isAdminContext) {
            $user = null;
        }

        // Preserve the original guest probe for legacy/native clients. The
        // versioned selector opts into the stricter transition contract used
        // by the modern browser: a missing or wrong-role principal is 401.
        if ($user === null) {
            if ($request->header('X-Stox-Session-Selector') === null) {
                return response()->json(['user' => null]);
            }

            return response()->json(['message' => 'Unauthenticated.', 'user' => null], 401);
        }

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function userPayload(User $user): array
    {
        $payload = $user->toArray();
        $payload['default_portfolio_id'] = $this->portfolios->defaultForUser($user)?->id;
        $payload['totp_enabled'] = $user->totpIsActive();
        $payload['automated_execution_entitled'] = $user->automatedExecutionEntitled();

        return $payload;
    }

    public function resumeSell(Request $request): JsonResponse
    {
        // Cookie/session workflow only. Tokens have a different usage/expiry
        // contract and must not silently substitute for browser authentication.
        abort_if($request->bearerToken() !== null, 400, 'Browser session required.');
        $user = $request->user();
        abort_if($user->is_admin, 403, 'An investor account is required.');

        $validated = $request->validate(['shell_diagnostic' => ['nullable', 'string', 'max:12000']]);
        if (! empty($validated['shell_diagnostic'])) {
            try {
                $diagnostic = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($validated['shell_diagnostic']), true, flags: JSON_THROW_ON_ERROR);
                if (($diagnostic['purpose'] ?? null) !== 'sell-shell-failure-v1'
                    || ! is_int($diagnostic['expires'] ?? null) || $diagnostic['expires'] < time()) {
                    throw new \UnexpectedValueException;
                }
            } catch (\Throwable) {
                throw ValidationException::withMessages(['shell_diagnostic' => 'This diagnostic expired or is invalid. Retry the sale page to obtain a new report.']);
            }
            app(\App\Services\PortfolioLoggerService::class)->api('error', $diagnostic['message'], [
                'exception' => $diagnostic['type'], 'file' => $diagnostic['file'], 'line' => $diagnostic['line'],
                'deferred_from' => 'sell-shell',
            ]);
        }

        return response()->json([
            'user' => $this->userPayload($user),
            'portfolios' => $this->portfolios->listForUser($user),
            'token' => $request->session()->token(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function csrfToken(Request $request): JsonResponse
    {
        return response()->json(['token' => $request->session()->token()]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $list = $this->sessions->listForUser($user->id, $request->session()->getId());

        return response()->json(['data' => $list]);
    }

    public function logoutOtherSessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $deleted = $this->sessions->destroyOtherSessions($user->id, $request->session()->getId());
        $this->authAudit->logLogout($user, $request, 'others');

        return response()->json([
            'message' => 'Other sessions logged out',
            'sessions_removed' => $deleted,
        ]);
    }

    public function logoutSession(Request $request, string $sessionId): JsonResponse
    {
        $user = $request->user();

        if ($sessionId === $request->session()->getId()) {
            return $this->logout($request);
        }

        if (! $this->sessions->destroySession($user->id, $sessionId, $request->session()->getId())) {
            $this->authAudit->logSuspicious($request, 'Attempt to revoke foreign session');
            throw ValidationException::withMessages([
                'session' => ['Session not found.'],
            ]);
        }

        $this->authAudit->logLogout($user, $request, 'remote');

        return response()->json(['message' => 'Session revoked']);
    }
}
