<?php

namespace Tests\Feature;

use App\Auth\ContextualSessionGuard;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthSessionContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->withHeaders([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost',
        ]);
        $this->withCredentials();
    }

    public function test_admin_and_investor_sessions_use_separate_cookies_and_remember_tokens(): void
    {
        $investor = $this->user(false);
        $admin = $this->user(true);

        $investorLogin = $this->postJson('/api/auth/login', [
            'email' => $investor->email,
            'password' => 'secret-password',
            'remember' => true,
        ])->assertOk();
        $investorSessionCookie = $investorLogin->getCookie(config('session.cookie'));
        $this->assertNotNull($investorSessionCookie);

        $adminLogin = $this->withHeader('X-Stox-Auth-Context', 'admin')->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'secret-password',
            'remember' => true,
        ])->assertOk();
        $adminSessionCookie = $adminLogin->getCookie(config('session.cookie'));
        $this->assertNotNull($adminSessionCookie);
        $this->assertNotSame($investorSessionCookie->getValue(), $adminSessionCookie->getValue());
        $this->assertNotNull($adminLogin->getCookie('remember_admin_web_'.sha1(ContextualSessionGuard::class), false));
        $this->assertNotNull($investorLogin->getCookie('remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class), false));
        $this->assertNotNull($investorLogin->getCookie('remember_web_'.sha1(SessionGuard::class), false));
        $legacyRecaller = $investorLogin->getCookie('remember_web_'.sha1(SessionGuard::class));
        $legacyRecallerParts = explode('|', $legacyRecaller->getValue());
        $this->assertCount(3, $legacyRecallerParts);
        $this->assertSame((string) $investor->id, $legacyRecallerParts[0]);
        $this->assertMatchesRegularExpression('/\Ad1\.[a-f0-9]{64}\.[a-f0-9]{64}\z/', $legacyRecallerParts[1]);
        $this->assertSame(
            hash_hmac('sha256', $investor->getAuthPassword(), config('app.key')),
            $legacyRecallerParts[2],
            'Device remember credentials retain Laravel’s password-hash HMAC binding.',
        );

        $this->withCookies([
            $this->baseCookieName() => $investorSessionCookie->getValue(),
            $this->baseCookieName().'-admin' => $adminSessionCookie->getValue(),
        ]);
        $this->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $investor->id);
        $this->withHeader('X-Stox-Auth-Context', 'admin')
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $admin->id);

        $this->withHeader('X-Stox-Auth-Context', 'investor')->postJson('/api/auth/logout')->assertOk();
        $this->withHeader('X-Stox-Auth-Context', 'admin')
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $admin->id);

        $this->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/portfolios')->assertUnauthorized();
    }

    public function test_investor_guard_reads_legacy_session_key_and_uses_framework_recaller_hmac(): void
    {
        $investor = $this->user(false);
        $guard = Auth::guard('web');
        $legacySessionKey = 'login_web_'.sha1(SessionGuard::class);

        $this->assertSame($legacySessionKey, $guard->getName());
        $this->assertSame('remember_web_'.sha1(SessionGuard::class), $guard->getRecallerName());

        // This is the session entry emitted by Laravel's built-in SessionGuard
        // before the contextual guard was installed.
        $this->withSession([$legacySessionKey => $investor->getAuthIdentifier()]);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $investor->id);

        $configuredKey = config('app.key');
        $this->assertSame(
            hash_hmac('sha256', $investor->getAuthPassword(), $configuredKey),
            Auth::guard('web')->hashPasswordForCookie($investor->getAuthPassword()),
            'The recaller HMAC must use Laravel’s configured application key.',
        );
    }

    public function test_wrong_role_cannot_be_established_in_selected_context(): void
    {
        $admin = $this->user(true);

        $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'secret-password',
        ])->assertForbidden();

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user', null);
        $transitionId = bin2hex(random_bytes(32));
        $transition = $this->postJson('/api/auth/transition', ['transition_id' => $transitionId])->assertOk()->json();
        $this->withHeader('X-Stox-Session-Selector', $this->authSelector($transitionId, $transition))
            ->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('user', null);
    }

    public function test_legacy_guest_probe_remains_200_while_versioned_guest_probe_is_401(): void
    {
        $this->getJson('/api/auth/me')->assertOk()->assertExactJson(['user' => null]);
        $this->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/auth/me')->assertOk()->assertExactJson(['user' => null]);

        $transitionId = bin2hex(random_bytes(32));
        $transition = $this->postJson('/api/auth/transition', ['transition_id' => $transitionId])->assertOk()->json();
        $this->withHeader('X-Stox-Session-Selector', $this->authSelector($transitionId, $transition))
            ->getJson('/api/auth/me')->assertUnauthorized()->assertExactJson([
                'message' => 'Unauthenticated.',
                'user' => null,
            ]);
    }

    public function test_headerless_legacy_native_login_and_logout_remain_supported(): void
    {
        $investor = $this->user(false);
        $login = parent::postJson('/api/auth/login', [
            'email' => $investor->email,
            'password' => 'secret-password',
        ])->assertOk();

        $sessionCookie = $login->getCookie(config('session.cookie'));
        $this->assertNotNull($sessionCookie);
        $this->withCookie($sessionCookie->getName(), $sessionCookie->getValue())
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $investor->id);
        parent::postJson('/api/auth/logout')->assertOk();
    }

    public function test_public_transition_state_creation_is_rate_limited(): void
    {
        RateLimiter::clear(md5('auth-transition127.0.0.1'));

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->postJson('/api/auth/transition', ['transition_id' => bin2hex(random_bytes(32))])
                ->assertOk();
        }

        $this->postJson('/api/auth/transition', ['transition_id' => bin2hex(random_bytes(32))])
            ->assertTooManyRequests();
        $this->assertSame(20, DB::table('auth_transition_generations')->count());
    }

    public function test_scheduled_auth_state_pruner_cleans_expired_rows_without_transition_traffic(): void
    {
        $user = $this->user(false);
        $contextHash = hash('sha256', Str::random(64));
        DB::table('auth_transition_generations')->insert([
            'context_hash' => $contextHash, 'role_context' => 'investor', 'generation' => 1,
            'active_generation' => 1, 'expires_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
        ]);
        $selector = bin2hex(random_bytes(32));
        DB::table('auth_remember_credentials')->insert([
            'selector' => $selector, 'user_id' => $user->id, 'role_context' => 'investor',
            'secret_hash' => hash('sha256', Str::random(64)), 'session_hash' => null,
            'created_at' => now()->subDays(2), 'last_used_at' => null,
            'expires_at' => now()->subMinute(), 'revoked_at' => null, 'updated_at' => now()->subDays(2),
        ]);
        $sessionHash = hash('sha256', Str::random(64));
        DB::table('auth_retired_sessions')->insert([
            'session_hash' => $sessionHash, 'role_context' => 'investor',
            'retired_at' => now()->subDays(402), 'expires_at' => now()->subDay(),
        ]);

        Artisan::call('auth:prune-expired-transition-state');

        $this->assertDatabaseMissing('auth_transition_generations', ['context_hash' => $contextHash]);
        $this->assertDatabaseMissing('auth_remember_credentials', ['selector' => $selector]);
        $this->assertDatabaseMissing('auth_retired_sessions', ['session_hash' => $sessionHash]);
    }

    public function test_versioned_browser_logout_can_clear_an_existing_legacy_session(): void
    {
        $user = $this->user(false);
        $legacyLogin = parent::postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password',
        ])->assertOk();
        $legacyCookieName = $this->baseCookieName();
        $legacyCookie = $legacyLogin->getCookie($legacyCookieName, false);
        $transitionId = bin2hex(random_bytes(32));
        $this->withUnencryptedCookie($legacyCookieName, $legacyCookie->getValue());
        $transition = parent::postJson('/api/auth/transition', ['transition_id' => $transitionId])->assertOk()->json();
        $selector = $this->authSelector($transitionId, $transition);

        $logout = $this->withUnencryptedCookie($legacyCookieName, $legacyCookie->getValue())
            ->withHeader('X-Stox-Session-Selector', $selector)
            ->withHeader('X-Stox-Auth-Context', 'investor')
            ->postJson('/api/auth/logout', [
                'transition_id' => $transitionId,
                'transition_generation' => $transition['transition_generation'],
                'transition_lease_expires' => $transition['transition_lease_expires'],
                'transition_lease_signature' => $transition['transition_lease_signature'],
            ])->assertOk();
        $rotatedCookie = $logout->getCookie($legacyCookieName, false);
        $this->assertNotNull($rotatedCookie);
        $this->assertNotSame($legacyCookie->getValue(), $rotatedCookie->getValue());
        $this->assertSame($transition['transition_generation'], (int) DB::table('auth_transition_generations')
            ->where('context_hash', hash('sha256', $transitionId))->value('active_generation'));
        $this->withUnencryptedCookie($legacyCookieName, $rotatedCookie->getValue())
            ->withHeader('X-Stox-Session-Selector', $selector)
            ->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('user', null);
    }

    public function test_versioned_migration_retires_only_presented_legacy_session_and_recaller(): void
    {
        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $user = $this->user(false);
        $otherDevice = $this->json('POST', '/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password',
        ])->assertOk();
        $otherDeviceCookie = $otherDevice->getCookie($this->baseCookieName());
        $this->assertDatabaseHas(config('session.table'), ['id' => $otherDeviceCookie->getValue()]);

        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $admin = $this->user(true);
        $adminLogin = $this->withHeader('X-Stox-Auth-Context', 'admin')->json('POST', '/api/auth/login', [
            'email' => $admin->email, 'password' => 'secret-password',
        ])->assertOk();
        $adminCookie = $adminLogin->getCookie($this->baseCookieName().'-admin');
        $this->assertNotNull($adminCookie);
        $this->withoutHeader('X-Stox-Auth-Context');

        // Model a pre-upgrade account-wide remember cookie exactly as Laravel
        // issued it before the per-device credential store existed.
        $legacyCookieName = 'remember_web_'.sha1(SessionGuard::class);
        $legacyToken = Str::random(60);
        $user->forceFill(['remember_token' => $legacyToken])->save();
        $legacyRecallerValue = $user->id.'|'.$legacyToken.'|'.hash_hmac('sha256', $user->getAuthPassword(), config('app.key'));
        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $legacyLogin = $this->json('POST', '/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password',
        ])->assertOk();
        $legacySessionCookie = $legacyLogin->getCookie($this->baseCookieName());
        $legacySessionId = $legacyLogin->getCookie($this->baseCookieName())->getValue();
        $this->assertNotSame($otherDeviceCookie->getValue(), $legacySessionCookie->getValue());

        // Login above does not remember, so explicitly submit the captured old
        // recaller on the upgrade request. The migration is committed by logout.
        $transitionId = bin2hex(random_bytes(32));
        $transition = $this->withCookie($this->baseCookieName(), $legacySessionCookie->getValue())
            ->withCookie($legacyCookieName, $legacyRecallerValue)
            ->postJson('/api/auth/transition', ['transition_id' => $transitionId])->assertOk()->json();
        $selector = $this->authSelector($transitionId, $transition);
        $this->withCookie($this->baseCookieName(), $legacySessionCookie->getValue())
            ->withCookie($legacyCookieName, $legacyRecallerValue)
            ->withHeader('X-Stox-Session-Selector', $selector)
            ->withHeader('X-Stox-Auth-Context', 'investor')
            ->postJson('/api/auth/logout', [
                'transition_id' => $transitionId,
                'transition_generation' => $transition['transition_generation'],
                'transition_lease_expires' => $transition['transition_lease_expires'],
                'transition_lease_signature' => $transition['transition_lease_signature'],
            ])->assertOk();

        $this->assertNotSame($legacyToken, $user->fresh()->getRememberToken(), 'Legacy rollback code must no longer accept the captured shared token.');
        $this->assertDatabaseHas('auth_legacy_remember_retirements', ['user_id' => $user->id]);
        $rotatedToken = $user->fresh()->getRememberToken();
        app(\App\Services\LegacyAuthCredentialMigration::class)->retireSession($legacySessionId, 'investor');
        $retryRequest = \Illuminate\Http\Request::create('/api/auth/logout', 'POST', [], [
            $legacyCookieName => $legacyRecallerValue,
        ]);
        $retryRequest->attributes->set('auth_session_context', 'investor');
        app(\App\Services\LegacyAuthCredentialMigration::class)->retirePresentedLegacyCredentials(
            $retryRequest, $legacySessionId,
        );
        $this->assertSame($rotatedToken, $user->fresh()->getRememberToken(), 'Retrying migration is idempotent under duplicate delivery.');
        $this->assertDatabaseMissing(config('session.table'), ['id' => $legacySessionId]);
        $this->assertDatabaseHas(config('session.table'), ['id' => $otherDeviceCookie->getValue()]);
        $retiredSessionReplay = $this->withoutHeader('X-Stox-Session-Selector')->withoutHeader('X-Stox-Auth-Context')
            ->withCookie($this->baseCookieName(), $legacySessionCookie->getValue())
            ->getJson('/api/auth/me');
        $this->assertSame(200, $retiredSessionReplay->status(), $retiredSessionReplay->getContent());
        $retiredSessionReplay->assertExactJson(['user' => null]);

        // A copied pre-upgrade recaller cannot restore the user on the native,
        // headerless canonical path; another active device session survives.
        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $recallerReplay = $this->withoutHeader('X-Stox-Session-Selector')->withoutHeader('X-Stox-Auth-Context')
            ->withCookie($legacyCookieName, $legacyRecallerValue)->getJson('/api/auth/me');
        $this->assertSame(200, $recallerReplay->status(), $recallerReplay->getContent());
        $recallerReplay->assertExactJson(['user' => null]);
        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $otherDeviceReplay = $this->withoutHeader('X-Stox-Session-Selector')->withoutHeader('X-Stox-Auth-Context')
            ->withCookie($this->baseCookieName(), $otherDeviceCookie->getValue())->getJson('/api/auth/me');
        $this->assertSame(200, $otherDeviceReplay->status(), $otherDeviceReplay->getContent());
        $this->assertSame($user->id, $otherDeviceReplay->json('user.id'), json_encode([
            'body' => $otherDeviceReplay->json(), 'other_id' => $otherDeviceCookie->getValue(),
            'legacy_id' => $legacySessionId,
            'payload' => DB::table(config('session.table'))->where('id', $otherDeviceCookie->getValue())->value('payload'),
        ]));
        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $adminReplay = $this->withoutHeader('X-Stox-Session-Selector')->withHeader('X-Stox-Auth-Context', 'admin')
            ->withCookie($this->baseCookieName().'-admin', $adminCookie->getValue())->getJson('/api/auth/me');
        $this->assertSame(200, $adminReplay->status(), $adminReplay->getContent());
        $adminReplay->assertJsonPath('user.id', $admin->id);
    }

    public function test_device_remember_recaller_rotates_once_and_is_bound_to_its_context(): void
    {
        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $user = $this->user(false);
        $login = $this->json('POST', '/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password', 'remember' => true,
        ])->assertOk();
        $cookieName = 'remember_web_'.sha1(SessionGuard::class);
        $recaller = $login->getCookie($cookieName);
        $this->assertNotNull($recaller);
        $parts = explode('|', $recaller->getValue());
        $this->assertSame((string) $user->id, $parts[0]);
        $this->assertStringStartsWith('d1.', $parts[1]);
        $this->assertDatabaseHas('auth_remember_credentials', ['user_id' => $user->id, 'role_context' => 'investor']);
        $deviceSelector = explode('.', explode('|', $recaller->getValue())[1])[1];
        $loginSessionId = $login->getCookie(config('session.cookie'))->getValue();
        $this->assertSame(hash('sha256', $loginSessionId), DB::table('auth_remember_credentials')->where('selector', $deviceSelector)->value('session_hash'));

        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $restored = $this->withCookie($cookieName, $recaller->getValue())->getJson('/api/auth/me')
            ->assertOk()->assertJsonPath('user.id', $user->id);
        $rotatedRecaller = $restored->getCookie($cookieName);
        $this->assertNotNull($rotatedRecaller);
        $this->assertNotSame($recaller->getValue(), $rotatedRecaller->getValue());

        $restoredSessionId = $restored->getCookie(config('session.cookie'))->getValue();
        $this->assertTrue(app(\App\Services\SessionManagementService::class)
            ->destroySession($user->id, $restoredSessionId, 'independent-session'));
        $this->assertNotNull(DB::table('auth_remember_credentials')->where('selector', $deviceSelector)->value('revoked_at'));

        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $this->withoutHeader('X-Stox-Session-Selector')->withCookie($cookieName, $rotatedRecaller->getValue())
            ->getJson('/api/auth/me')->assertOk()->assertExactJson(['user' => null]);
    }

    public function test_successful_versioned_login_retires_the_presented_legacy_session(): void
    {
        app('session')->forgetDrivers(); app()->forgetInstance('session.store'); Auth::forgetGuards();
        $user = $this->user(false);
        $legacyLogin = $this->json('POST', '/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password',
        ])->assertOk();
        $legacySession = $legacyLogin->getCookie($this->baseCookieName());
        $this->assertNotNull($legacySession);

        $id = bin2hex(random_bytes(32));
        $transition = $this->json('POST', '/api/auth/transition', ['transition_id' => $id])->assertOk()->json();
        $selector = $this->authSelector($id, $transition);
        $login = $this->withHeader('X-Stox-Session-Selector', $selector)->withCookie($this->baseCookieName(), $legacySession->getValue())
            ->json('POST', '/api/auth/login', [
                'email' => $user->email, 'password' => 'secret-password', 'remember' => false,
                'transition_id' => $id, 'transition_generation' => $transition['transition_generation'],
                'transition_lease_expires' => $transition['transition_lease_expires'],
                'transition_lease_signature' => $transition['transition_lease_signature'],
            ])->assertOk();
        $this->assertNotNull($login->getCookie(config('session.cookie')));
        $this->withoutHeader('X-Stox-Session-Selector')->withoutHeader('X-Stox-Auth-Context')
            ->withCookie($this->baseCookieName(), $legacySession->getValue())
            ->getJson('/api/auth/me')->assertOk()->assertExactJson(['user' => null]);
    }

    public function test_invalid_context_header_fails_closed(): void
    {
        $this->withHeader('X-Stox-Auth-Context', 'administrator')
            ->getJson('/api/auth/me')->assertBadRequest();
    }

    public function test_versioned_selector_uses_generation_specific_role_cookie_and_rejects_stale_version(): void
    {
        $investor = $this->user(false);
        $selectorId = bin2hex(random_bytes(32));
        $first = $this->postJson('/api/auth/transition', ['transition_id' => $selectorId])->assertOk()->json();
        $firstSelector = $this->authSelector($selectorId, $first);

        $firstResponse = $this->withHeader('X-Stox-Session-Selector', $firstSelector)->postJson('/api/auth/login', [
            'email' => $investor->email, 'password' => 'secret-password',
            'remember' => true,
            'transition_id' => $selectorId, 'transition_generation' => $first['transition_generation'],
        ])->assertOk();
        $firstCookieName = config('session.cookie');
        $this->assertStringContainsString('-v2-', $firstCookieName);
        $this->assertStringEndsWith('-g'.$first['transition_generation'], $firstCookieName);
        $this->assertNotNull($firstResponse->getCookie($firstCookieName, false), json_encode(array_map(fn ($cookie) => $cookie->getName(), $firstResponse->headers->getCookies())));

        $second = $this->postJson('/api/auth/transition', ['transition_id' => $selectorId])->assertOk()->json();
        $secondSelector = $this->authSelector($selectorId, $second);
        $secondResponse = $this->withHeader('X-Stox-Session-Selector', $secondSelector)->postJson('/api/auth/login', [
            'email' => $investor->email, 'password' => 'secret-password',
            'remember' => true,
            'transition_id' => $selectorId, 'transition_generation' => $second['transition_generation'],
        ])->assertOk();
        $secondCookieName = config('session.cookie');
        $this->assertNotSame($firstCookieName, $secondCookieName);
        $this->assertNotNull($secondResponse->getCookie($secondCookieName, false), json_encode(array_map(fn ($cookie) => $cookie->getName(), $secondResponse->headers->getCookies())));
        $recallerPrefix = 'remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class);
        $namespace = substr(hash('sha256', $selectorId.'|'.$first['transition_lease_expires']), 0, 20);
        $firstRecaller = $firstResponse->getCookie($recallerPrefix.'_v2_'.$namespace.'_g'.$first['transition_generation'], false);
        $secondRecaller = $secondResponse->getCookie($recallerPrefix.'_v2_'.$namespace.'_g'.$second['transition_generation'], false);
        $this->assertNotNull($firstRecaller);
        $this->assertNotNull($secondRecaller);
        $this->withCookies([
            $firstCookieName => $firstResponse->getCookie($firstCookieName, false)->getValue(),
            $secondCookieName => $secondResponse->getCookie($secondCookieName, false)->getValue(),
        ])->withHeader('X-Stox-Session-Selector', $secondSelector)
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $investor->id);

        // The old response may still deliver its cookie, but a request carrying
        // the now-stale selector is rejected before StartSession can load it.
        $this->withHeader('X-Stox-Session-Selector', $firstSelector)
            ->getJson('/api/auth/csrf-token')->assertStatus(409);
    }

    public function test_versioned_remember_cookie_is_generation_scoped_and_old_aliases_are_evicted(): void
    {
        $firstUser = $this->user(false);
        $secondUser = $this->user(false);
        $selectorId = bin2hex(random_bytes(32));
        $first = $this->postJson('/api/auth/transition', ['transition_id' => $selectorId])->assertOk()->json();
        $namespaceHash = substr(hash('sha256', $selectorId.'|'.$first['transition_lease_expires']), 0, 20);
        $firstSelector = $this->authSelector($selectorId, $first);
        $firstResponse = $this->withHeader('X-Stox-Session-Selector', $firstSelector)->postJson('/api/auth/login', [
            'email' => $firstUser->email, 'password' => 'secret-password', 'remember' => true,
            'transition_id' => $selectorId, 'transition_generation' => $first['transition_generation'],
        ])->assertOk();
        $firstName = config('session.cookie');
        $firstSession = $firstResponse->getCookie($firstName, false);
        $this->assertNotNull($firstSession);

        $second = $this->withHeader('X-Stox-Session-Selector', $firstSelector)
            ->postJson('/api/auth/transition', ['transition_id' => $selectorId])->assertOk()->json();
        $secondSelector = $this->authSelector($selectorId, $second);
        $secondResponse = $this->withCookie($firstName, $firstSession->getValue())
            ->withHeader('X-Stox-Session-Selector', $secondSelector)->postJson('/api/auth/login', [
            'email' => $secondUser->email, 'password' => 'secret-password',
            'transition_id' => $selectorId, 'transition_generation' => $second['transition_generation'],
        ])->assertOk();
        $secondName = config('session.cookie');
        $this->assertNotSame($firstName, $secondName);
        $this->withCookies([
            $firstName => $firstSession->getValue(),
            $secondName => $secondResponse->getCookie($secondName, false)->getValue(),
            'remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class).'_v2_'.$namespaceHash.'_g'.$first['transition_generation']
                => $firstResponse->getCookie('remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class).'_v2_'.$namespaceHash.'_g'.$first['transition_generation'], false)->getValue(),
        ])->withHeader('X-Stox-Session-Selector', $secondSelector)
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $secondUser->id);
        $retired = $secondResponse->getCookie($firstName, false);
        $this->assertNotNull($retired, 'The newer response must retire an older same-namespace session alias.');
        $this->assertTrue($retired->isCleared());

        // If the new session cookie is absent, an older generation's recaller
        // must not restore its principal under the current selector.
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Auth::forgetGuards();
        $oldRecallerName = 'remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class)
            .'_v2_'.$namespaceHash.'_g'.$first['transition_generation'];
        $this->withUnencryptedCookies([$oldRecallerName => $firstResponse->getCookie($oldRecallerName, false)->getValue()])
            ->withHeader('X-Stox-Session-Selector', $secondSelector)
            ->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('user', null);
    }

    public function test_expired_pruned_and_recreated_namespace_cannot_replay_old_session_or_recaller(): void
    {
        $user = $this->user(false);
        $id = bin2hex(random_bytes(32));
        $first = $this->postJson('/api/auth/transition', ['transition_id' => $id])->assertOk()->json();
        $firstSelector = $this->authSelector($id, $first);
        $login = $this->withHeader('X-Stox-Session-Selector', $firstSelector)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password', 'remember' => true,
            'transition_id' => $id, 'transition_generation' => $first['transition_generation'],
        ])->assertOk();
        $oldSessionName = config('session.cookie');
        $oldSession = $login->getCookie($oldSessionName, false);
        $oldLeaseNamespace = substr(hash('sha256', $id.'|'.$first['transition_lease_expires']), 0, 20);
        $oldRecallerName = 'remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class).'_v2_'.$oldLeaseNamespace.'_g'.$first['transition_generation'];
        $oldRecaller = $login->getCookie($oldRecallerName, false);
        $this->assertNotNull($oldSession);
        $this->assertNotNull($oldRecaller);

        // Cross the finite lease and cleanup grace, then model cleanup deleting
        // the expired row before the same client-chosen namespace is recreated.
        $this->travel(403)->days();
        $this->withHeader('X-Stox-Session-Selector', $firstSelector)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password', 'remember' => true,
            'transition_id' => $id, 'transition_generation' => $first['transition_generation'],
        ])->assertStatus(409);
        $this->withoutHeader('X-Stox-Session-Selector')->postJson('/api/auth/transition', ['transition_id' => bin2hex(random_bytes(32))])->assertOk();
        $this->assertDatabaseMissing('auth_transition_generations', ['context_hash' => hash('sha256', $id)]);
        $second = $this->postJson('/api/auth/transition', ['transition_id' => $id])->assertOk()->json();
        $secondSelector = $this->authSelector($id, $second);
        $this->assertSame(1, $second['transition_generation']);
        $this->assertNotSame($first['transition_lease_expires'], $second['transition_lease_expires']);

        $this->withUnencryptedCookie($oldSessionName, $oldSession->getValue())
            ->withHeader('X-Stox-Session-Selector', $firstSelector)
            ->getJson('/api/auth/me')->assertStatus(409);
        $this->withUnencryptedCookies([$oldRecallerName => $oldRecaller->getValue()])
            ->withHeader('X-Stox-Session-Selector', $secondSelector)
            ->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('user', null);
        $this->withHeader('X-Stox-Session-Selector', $firstSelector)
            ->getJson('/api/auth/me')->assertStatus(409);
    }

    public function test_versioned_selector_is_bound_to_role_and_invalid_values_fail_closed(): void
    {
        $selectorId = bin2hex(random_bytes(32));
        $transition = $this->postJson('/api/auth/transition', ['transition_id' => $selectorId])->assertOk()->json();
        $selector = $this->authSelector($selectorId, $transition);

        $this->withHeader('X-Stox-Auth-Context', 'admin')
            ->withHeader('X-Stox-Session-Selector', $selector)
            ->getJson('/api/auth/csrf-token')->assertStatus(409);
        $this->withHeader('X-Stox-Auth-Context', 'investor')
            ->withHeader('X-Stox-Session-Selector', 'v2.invalid.1.invalid.1')
            ->getJson('/api/auth/csrf-token')->assertBadRequest();
    }

    public function test_failed_new_generation_login_preserves_the_last_active_session(): void
    {
        $user = $this->user(false);
        $transitionId = bin2hex(random_bytes(32));
        $first = $this->postJson('/api/auth/transition', ['transition_id' => $transitionId])->assertOk()->json();
        $firstSelector = $this->authSelector($transitionId, $first);
        $login = $this->withHeader('X-Stox-Session-Selector', $firstSelector)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'secret-password',
            'transition_id' => $transitionId, 'transition_generation' => $first['transition_generation'],
        ])->assertOk();
        $activeCookieName = config('session.cookie');
        $activeCookie = $login->getCookie($activeCookieName, false);
        $activeSessionId = $login->getCookie($activeCookieName)->getValue();
        $this->assertDatabaseHas(config('session.table'), ['id' => $activeSessionId]);

        $next = $this->withUnencryptedCookie($activeCookieName, $activeCookie->getValue())
            ->withHeader('X-Stox-Session-Selector', $firstSelector)
            ->postJson('/api/auth/transition', ['transition_id' => $transitionId])->assertOk()->json();
        $attemptSelector = $this->authSelector($transitionId, $next);
        $this->withHeader('X-Stox-Session-Selector', $attemptSelector)->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'incorrect-password',
            'transition_id' => $transitionId, 'transition_generation' => $next['transition_generation'],
        ])->assertUnprocessable();

        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Auth::forgetGuards();
        $me = $this->withUnencryptedCookie($activeCookieName, $activeCookie->getValue())
            ->withHeader('X-Stox-Session-Selector', $attemptSelector)->getJson('/api/auth/me');
        $this->assertSame(1, (int) DB::table('auth_transition_generations')->where('context_hash', hash('sha256', $transitionId))->value('active_generation'));
        $this->assertSame($user->id, $me->json('user.id'), json_encode(['body' => $me->json(), 'cookie_name' => $activeCookieName, 'selected' => config('session.cookie')]));
    }

    public function test_csrf_tokens_are_bound_to_each_session_context(): void
    {
        $investorToken = $this->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/auth/csrf-token')->assertOk()->json('token');
        $adminToken = $this->withHeader('X-Stox-Auth-Context', 'admin')
            ->getJson('/api/auth/csrf-token')->assertOk()->json('token');

        $this->assertNotSame($investorToken, $adminToken);
    }

    public function test_admin_cookie_is_not_used_as_fallback_for_investor_context(): void
    {
        $admin = $this->user(true);
        $response = $this->withHeader('X-Stox-Auth-Context', 'admin')->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'secret-password',
        ])->assertOk();
        $adminCookie = $response->getCookie($this->baseCookieName().'-admin');

        $this->withCookies([$this->baseCookieName().'-admin' => $adminCookie->getValue()])
            ->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/portfolios')->assertUnauthorized();
    }

    public function test_expired_investor_session_is_rejected(): void
    {
        $investor = $this->user(false);

        $investorLogin = $this->postJson('/api/auth/login', [
            'email' => $investor->email,
            'password' => 'secret-password',
        ])->assertOk();
        $investorCookie = $investorLogin->getCookie($this->baseCookieName());

        DB::table(config('session.table', 'sessions'))
            ->update(['last_activity' => now()->subMinutes(config('session.lifetime') + 1)->timestamp]);
        // Feature tests normally retain the same in-memory session store across
        // requests; a real HTTP request rebuilds it from the presented cookie.
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Auth::forgetGuards();

        $this->withCookies([
            $this->baseCookieName() => $investorCookie->getValue(),
        ])->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/portfolios')->assertUnauthorized();
    }

    public function test_same_role_cookie_replacement_rejects_a_stale_tabs_identity_before_controller(): void
    {
        $oldPrincipal = $this->user(false);
        $newPrincipal = $this->user(false);

        $oldLogin = $this->postJson('/api/auth/login', [
            'email' => $oldPrincipal->email,
            'password' => 'secret-password',
        ])->assertOk();
        $oldCookie = $oldLogin->getCookie($this->baseCookieName());

        $newLogin = $this->postJson('/api/auth/login', [
            'email' => $newPrincipal->email,
            'password' => 'secret-password',
        ])->assertOk();
        $newCookie = $newLogin->getCookie($this->baseCookieName());

        $this->withCookies([$this->baseCookieName() => $newCookie->getValue()])
            ->withHeader('X-Stox-Auth-User', (string) $oldPrincipal->id)
            ->getJson('/api/notification-settings')
            ->assertUnauthorized();

        $this->withCookies([$this->baseCookieName() => $oldCookie->getValue()])
            ->withHeader('X-Stox-Auth-User', 'guest')
            ->getJson('/api/notification-settings')
            ->assertUnauthorized();
    }

    public function test_authenticated_routes_enforce_role_context_without_portfolio_middleware(): void
    {
        $investor = $this->user(false);
        $this->actingAs($investor, 'web')
            ->withHeader('X-Stox-Auth-Context', 'admin')
            ->withHeader('X-Stox-Auth-User', (string) $investor->id)
            ->getJson('/api/notification-settings')
            ->assertUnauthorized();
    }

    private function user(bool $admin): User
    {
        $user = User::query()->create([
            'name' => $admin ? 'Admin' : 'Investor',
            'email' => ($admin ? 'admin-' : 'investor-').Str::random(10).'@example.test',
            'password' => Hash::make('secret-password'),
        ]);
        $user->forceFill(['is_admin' => $admin])->save();

        return $user->fresh();
    }

    private function baseCookieName(): string
    {
        return (string) (env('SESSION_COOKIE') ?: Str::slug((string) config('app.name', 'laravel')).'-session');
    }
}
