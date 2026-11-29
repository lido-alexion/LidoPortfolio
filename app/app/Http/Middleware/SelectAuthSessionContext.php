<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Cookie\CookieJar;
use Symfony\Component\HttpFoundation\Response;

/** Select the browser session cookie before Laravel starts the session. */
class SelectAuthSessionContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = $request->header('X-Stox-Auth-Context', 'investor');
        if (! in_array($context, ['investor', 'admin'], true)) {
            abort(400, 'Invalid authentication context.');
        }

        $request->attributes->set('auth_session_context', $context);
        // Keep the legacy investor cookie name so existing native sessions survive.
        if (! app()->bound('stox.base_session_cookie')) {
            app()->instance('stox.base_session_cookie', (string) config('session.cookie'));
        }
        $legacyBase = (string) app('stox.base_session_cookie');
        $cookieName = $context === 'admin' ? $legacyBase.'-admin' : $legacyBase;
        $selector = $request->header('X-Stox-Session-Selector');
        $selectorParts = null;
        if ($selector !== null && $request->bearerToken() === null) {
            // v2.<namespace>.<lease-expiry>.<role-bound-mac>.<generation>.
            if (! preg_match('/\\Av2\\.([a-f0-9]{64})\\.([1-9][0-9]{9})\\.([a-f0-9]{64})\\.([1-9][0-9]{0,18})\\z/', $selector, $parts)) {
                abort(400, 'Invalid session selector.');
            }
            $expectedLease = hash_hmac('sha256', 'stox-auth-lease-v1|'.$context.'|'.$parts[1].'|'.$parts[2], (string) config('app.key'));
            if ((int) $parts[2] <= now()->timestamp || ! hash_equals($expectedLease, $parts[3])) {
                abort(409, 'This session namespace lease expired. Sign in again.');
            }
            $state = DB::table('auth_transition_generations')
                ->where('context_hash', hash('sha256', $parts[1]))
                ->where('role_context', $context)->where('expires_at', '>', now())->first();
            if (! $state || strtotime($state->expires_at) !== (int) $parts[2] || (string) $state->generation !== $parts[4]) {
                abort(409, 'This session selector is stale. Refresh authentication state.');
            }
            $activeGeneration = (int) $state->active_generation;
            $usesAttemptSession = $this->usesAttemptSession($request);
            // Ordinary API calls keep using the last successfully activated
            // session while a newer login attempt is in progress. Login and
            // challenge/CSRF bootstrap explicitly use the new attempt alias.
            $request->attributes->set('auth_session_selector', $selector);
            $request->attributes->set('auth_transition_generation', (int) $parts[4]);
            $request->attributes->set('auth_session_namespace_hash', substr(hash('sha256', $parts[1].'|'.$parts[2]), 0, 20));
            $request->attributes->set('auth_transition_lease_expires', (int) $parts[2]);
            // Until this browser has successfully used a versioned session,
            // keep legacy sessions canonical. This lets an existing browser
            // logout (or a failed login attempt) continue to address its old
            // investor cookie; guest auth mutations still get attempt aliases.
            if ($usesAttemptSession || $activeGeneration > 0) {
                $sessionGeneration = $usesAttemptSession ? (int) $parts[4] : $activeGeneration;
                $cookieName .= '-v2-'.substr(hash('sha256', $parts[1].'|'.$parts[2]), 0, 20).'-g'.$sessionGeneration;
                $request->attributes->set('auth_session_generation', $sessionGeneration);
            }
            $selectorParts = $parts;
        }
        config(['session.cookie' => $cookieName]);
        $previousCookieName = app()->bound('stox.selected_session_cookie')
            ? app('stox.selected_session_cookie')
            : null;
        $previousContext = app()->bound('stox.auth_session_context')
            ? app('stox.auth_session_context')
            : null;
        $resetContextState = ! app()->runningUnitTests()
            || ($previousContext !== null && $previousContext !== $context)
            || ($previousCookieName !== null && $previousCookieName !== $cookieName);
        if ($resetContextState) {
            // Reset on real requests for worker safety, and whenever a test switches
            // contexts. Same-context test requests retain Laravel's cookie-less
            // session behavior unless the test explicitly supplies browser cookies.
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
            // TestCase::actingAs installs an in-memory principal before the
            // request; retain that explicit fixture while still resetting
            // session stores when a feature test changes role context.
            $testAuthContext = app()->bound('stox.test_auth_override')
                ? app('stox.test_auth_override')
                : null;
            if (! app()->runningUnitTests() || $testAuthContext !== $context) {
                app('auth')->forgetGuards();
            }
        }
        app()->instance('stox.auth_session_context', $context);
        app()->instance('stox.selected_session_cookie', $cookieName);

        $response = $next($request);

        // Retire only earlier aliases for this namespace and role. This is
        // safe even when an older response arrives last: it cannot expire a
        // cookie at a newer generation. Keep the legacy cookie untouched for
        // headerless native clients and rollback.
        if ($selectorParts !== null) {
            $namespace = substr(hash('sha256', $selectorParts[1].'|'.$selectorParts[2]), 0, 20);
            $activeGeneration = (int) DB::table('auth_transition_generations')
                ->where('context_hash', hash('sha256', $selectorParts[1]))
                ->where('role_context', $context)->value('active_generation');
            $cookieJar = app(CookieJar::class);
            $selectedLegacyName = $legacyBase.($context === 'admin' ? '-admin' : '');
            $recallerPattern = $context === 'admin'
                ? '/^remember_admin_web_[a-f0-9]{40}_v2_'.$namespace.'_g([1-9][0-9]{0,18})$/'
                : '/^remember_web_[a-f0-9]{40}_v2_'.$namespace.'_g([1-9][0-9]{0,18})$/';
            foreach (array_keys($request->cookies->all()) as $name) {
                if (preg_match('/^'.preg_quote($selectedLegacyName, '/').'-v2-'.$namespace.'-g([1-9][0-9]{0,18})$/', $name, $match)
                    && $activeGeneration > 0 && (int) $match[1] < $activeGeneration) {
                    $response->headers->setCookie($cookieJar->forget($name));
                }
                if (preg_match($recallerPattern, $name, $match)
                    && $activeGeneration > 0 && (int) $match[1] < $activeGeneration) {
                    $response->headers->setCookie($cookieJar->forget($name));
                }
            }
        }

        return $response;
    }

    private function usesAttemptSession(Request $request): bool
    {
        if ($request->header('X-Stox-Session-Mode') === 'transition'
            && $request->is('sanctum/csrf-cookie', 'api/auth/csrf-token')) return true;
        if ($request->is('api/auth/login', 'api/auth/google/login')) return true;
        return $request->is('api/auth/google/challenge')
            && $request->exists('transition_id')
            && $request->exists('transition_generation');
    }
}
