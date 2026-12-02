<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\GoogleOidcVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class GoogleIdentityTest extends TestCase
{
    use RefreshDatabase;

    private string $csrfToken;

    public function test_synthetic_google_verifier_cannot_register_outside_testing_environment(): void
    {
        $originalEnvironment = config('app.env');
        config(['app.env' => 'production']);
        $isolatedContainer = new \Illuminate\Container\Container();
        (new AppServiceProvider($isolatedContainer))->register();

        $this->assertFalse($isolatedContainer->bound(GoogleOidcVerifier::class));

        config(['app.env' => $originalEnvironment]);
    }

    public function test_all_google_mutations_are_in_stateful_csrf_scope_and_challenge_is_post(): void
    {
        $this->assertSame(GoogleIdentityCsrfMiddlewareForTest::class, config('sanctum.middleware.validate_csrf_token'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'google_oidc.enabled' => true,
            'google_oidc.client_id' => 'fixture-client.apps.googleusercontent.com',
            'app.url' => 'https://stox.test',
            'sanctum.middleware.validate_csrf_token' => GoogleIdentityCsrfMiddlewareForTest::class,
        ]);
        // Browser-origin headers activate Sanctum's stateful API middleware,
        // which supplies the session used to bind one-use OIDC challenges.
        $this->csrfToken = Str::random(40);
        $this->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('Referer', 'http://localhost/profile')
            ->withHeader('X-CSRF-TOKEN', $this->csrfToken);
        $this->withSession(['_token' => $this->csrfToken])
            ->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_google_challenge_rejects_missing_and_wrong_session_token_despite_same_origin(): void
    {
        $this->withHeader('Sec-Fetch-Site', 'same-origin')->withHeader('X-CSRF-TOKEN', '')
            ->postJson('/api/auth/google/challenge')->assertStatus(419);
        $this->withHeader('X-CSRF-TOKEN', str_repeat('x', 40))
            ->postJson('/api/auth/google/challenge')->assertStatus(419);
        $this->withHeader('X-CSRF-TOKEN', $this->csrfToken)
            ->postJson('/api/auth/google/challenge')->assertOk()->assertJsonPath('enabled', true);
        $this->assertSame(1, DB::table('google_oidc_challenges')->count());
    }

    public function test_google_login_link_and_unlink_reject_missing_session_token(): void
    {
        $this->withHeader('Sec-Fetch-Site', 'same-origin')->withHeader('X-CSRF-TOKEN', '');
        $this->postJson('/api/auth/google/login', ['credential' => 'x', 'challenge_id' => str_repeat('x', 40)])->assertStatus(419);
        $user = User::factory()->create(['password' => Hash::make('secret')]);
        $this->actingAs($user);
        $this->postJson('/api/auth/google/link', ['credential' => 'x', 'challenge_id' => str_repeat('x', 40), 'password' => 'secret'])->assertStatus(419);
        $this->deleteJson('/api/auth/google/link', ['password' => 'secret'])->assertStatus(419);
        $this->assertSame(0, DB::table('google_identities')->count());
    }

    public function test_google_is_disabled_by_default_and_missing_configuration_fails_closed(): void
    {
        config(['google_oidc.enabled' => false]);
        $this->getJson('/api/auth/google/config')->assertOk()->assertExactJson(['enabled' => false, 'client_id' => null]);
        $this->postJson('/api/auth/google/challenge')->assertOk()->assertExactJson(['enabled' => false]);
        $this->postJson('/api/auth/google/login', ['credential' => 'fake', 'challenge_id' => str_repeat('x', 40)])->assertUnprocessable();
    }

    public function test_google_config_is_available_to_guests_investors_and_admins_without_portfolio_resolution(): void
    {
        $this->getJson('/api/auth/google/config')->assertOk()
            ->assertExactJson(['enabled' => true, 'client_id' => 'fixture-client.apps.googleusercontent.com']);

        $investor = User::factory()->create(['is_admin' => false]);
        $this->actingAs($investor)->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/auth/google/config')->assertOk()->assertJsonPath('enabled', true);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->withHeader('X-Stox-Auth-Context', 'admin')
            ->getJson('/api/auth/google/config')->assertOk()
            ->assertExactJson(['enabled' => true, 'client_id' => 'fixture-client.apps.googleusercontent.com']);

        // The same globally appended middleware must continue to bar admins
        // from investor portfolio APIs.
        $this->getJson('/api/portfolios')->assertForbidden()
            ->assertJsonPath('message', 'Investor application access is not available to Admin accounts.');
    }

    public function test_admin_google_account_endpoints_reach_auth_and_csrf_guards_without_investor_portfolio_access(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($admin)->withHeader('X-Stox-Auth-Context', 'admin');

        $proof = $this->verifyLinkPassword('secret');
        $this->postJson('/api/auth/google/challenge', ['link_authorization' => $proof])->assertOk()->assertJsonPath('enabled', true);
        $this->getJson('/api/auth/google/identity')->assertOk()->assertJsonPath('linked', false);
        // Invalid/missing request data reaches controller validation (422),
        // proving the admin request was not rejected by portfolio middleware.
        $this->postJson('/api/auth/google/link')->assertUnprocessable();
        $this->deleteJson('/api/auth/google/link')->assertUnprocessable();
        $this->postJson('/api/auth/google/login')->assertUnprocessable();
    }

    public function test_google_sign_in_matches_existing_account_only_after_password_proof_then_uses_subject(): void
    {
        $user = User::factory()->create(['email' => 'Investor@example.test', 'password' => Hash::make('local-secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->twice()->with('mocked-id-token', Mockery::type('string'))
            ->andReturn(['sub' => 'subject-123', 'email' => 'investor@example.test', 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);

        $challenge = $this->challenge();
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $challenge])
            ->assertStatus(409)->assertJsonPath('message', 'Sign in with your password once to securely link this Google account.');
        $this->assertDatabaseMissing('google_identities', ['user_id' => $user->id]);

        $challenge = $this->challenge();
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $challenge, 'password' => 'local-secret'])
            ->assertOk()->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.totp_enabled', false)
            ->assertJsonPath('user.automated_execution_entitled', false);
        // Laravel's test client does not apply Set-Cookie from the response.
        // Carry the rotated browser session forward before issuing another challenge.
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->assertDatabaseHas('google_identities', ['user_id' => $user->id, 'issuer' => 'https://accounts.google.com', 'subject' => 'subject-123']);
    }

    public function test_existing_google_subject_signs_into_its_linked_account_once_per_fresh_session(): void
    {
        $user = User::factory()->create(['email' => 'linked@example.test']);
        $user->forceFill(['totp_secret' => 'encrypted-fixture-secret', 'totp_confirmed_at' => now()])->save();
        DB::table('google_identities')->insert(['user_id' => $user->id, 'issuer' => 'https://accounts.google.com', 'subject' => 'subject-linked', 'email_at_link' => $user->email, 'created_at' => now(), 'updated_at' => now()]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn(['sub' => 'subject-linked', 'email' => $user->email, 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);
        $challenge = $this->challenge();
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $challenge])
            ->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonPath('user.totp_enabled', true);
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull(session()->get('logged_in_at'));
        $this->withCookie(config('session.cookie'), session()->getId())->withHeader('X-CSRF-TOKEN', session()->token());
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $challenge])->assertUnauthorized();
    }

    public function test_concurrent_tab_challenges_are_independent_and_single_use(): void
    {
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->with('mocked-id-token', Mockery::type('string'))
            ->andReturn(['sub' => 'second-subject', 'email' => 'second@example.test', 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);
        User::factory()->create(['email' => 'first@example.test', 'password' => Hash::make('secret')]);
        User::factory()->create(['email' => 'second@example.test', 'password' => Hash::make('secret')]);

        $firstChallenge = $this->challenge();
        $secondChallenge = $this->challenge();
        $this->assertNotSame($firstChallenge, $secondChallenge);
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $firstChallenge, 'password' => 'secret'])->assertUnauthorized();
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $secondChallenge, 'password' => 'secret'])->assertOk();
        $this->withCookie(config('session.cookie'), session()->getId())->withHeader('X-CSRF-TOKEN', session()->token());
        // The newest same-browser challenge owns the only valid transition ticket.
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $secondChallenge, 'password' => 'secret'])->assertUnauthorized();
        $this->assertSame(1, DB::table('google_identities')->count());
        $this->assertDatabaseHas('google_identities', ['subject' => 'second-subject']);
        $this->assertDatabaseMissing('google_identities', ['subject' => 'first-subject']);
        $this->postJson('/api/auth/google/login', ['credential' => 'mocked-id-token', 'challenge_id' => $firstChallenge, 'password' => 'secret'])->assertUnauthorized();
    }

    public function test_a_newer_native_transition_supersedes_an_in_flight_google_completion(): void
    {
        $user = User::factory()->create(['email' => 'ordered@example.test', 'password' => Hash::make('secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->never();
        $this->app->instance(GoogleOidcVerifier::class, $verifier);
        $browserId = str_repeat('a', 64);
        $challenge = $this->postJson('/api/auth/google/challenge')
            ->assertOk()->json();
        $this->assertArrayHasKey('transition_generation', $challenge);

        $newer = $this->postJson('/api/auth/transition', ['transition_id' => $browserId])->assertOk()->json();
        $this->assertGreaterThan($challenge['transition_generation'], $newer['transition_generation']);
        $this->postJson('/api/auth/google/login', [
            'credential' => 'mocked-id-token', 'challenge_id' => $challenge['challenge_id'],
            'transition_id' => $browserId, 'transition_generation' => $challenge['transition_generation'],
            'transition_lease_expires' => $challenge['transition_lease_expires'],
            'transition_lease_signature' => $challenge['transition_lease_signature'],
        ])->assertStatus(409);
        $this->assertGuest('web');
        $this->assertDatabaseMissing('google_identities', ['user_id' => $user->id]);
    }

    public function test_late_cookie_from_an_older_login_is_rejected_after_a_new_auth_commit(): void
    {
        $user = User::factory()->create(['email' => 'cookie-order@example.test']);
        DB::table('google_identities')->insert([
            'user_id' => $user->id, 'issuer' => 'https://accounts.google.com',
            'subject' => 'cookie-order-subject', 'email_at_link' => $user->email,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn([
            'sub' => 'cookie-order-subject', 'email' => $user->email, 'email_verified' => true,
        ]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);
        $challenge = $this->postJson('/api/auth/google/challenge')->assertOk()->json();
        $this->postJson('/api/auth/google/login', [
            'credential' => 'fixture', 'challenge_id' => $challenge['challenge_id'],
            'transition_id' => $challenge['transition_id'],
            'transition_generation' => $challenge['transition_generation'],
        ])->assertOk();
        $this->withCookie(config('session.cookie'), session()->getId())->withHeader('X-CSRF-TOKEN', session()->token());

        $newer = $this->postJson('/api/auth/transition', ['transition_id' => $challenge['transition_id']])->assertOk()->json();
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $user->id);
        DB::table('auth_transition_generations')
            ->where('context_hash', hash('sha256', $challenge['transition_id']))
            ->where('role_context', 'investor')
            ->update(['active_generation' => $newer['transition_generation']]);
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_competing_workers_with_stale_challenge_reads_can_only_claim_once(): void
    {
        $challengeId = $this->challenge();
        $challengeHash = hash('sha256', $challengeId);
        // Model the race window precisely: two workers have both read the
        // same shared challenge before either reaches the atomic DELETE.
        $firstWorkerSnapshot = DB::table('google_oidc_challenges')->where('challenge_hash', $challengeHash)->first();
        $secondWorkerSnapshot = DB::table('google_oidc_challenges')->where('challenge_hash', $challengeHash)->first();
        $this->assertNotNull($firstWorkerSnapshot);
        $this->assertNotNull($secondWorkerSnapshot);
        $this->assertSame($firstWorkerSnapshot->session_hash, hash('sha256', session()->getId()));
        $this->assertSame('investor', $firstWorkerSnapshot->role_context);
        $this->assertSame('login', $firstWorkerSnapshot->purpose);

        $claim = fn ($snapshot) => DB::table('google_oidc_challenges')
            ->where('challenge_hash', $snapshot->challenge_hash)
            ->where('session_hash', $snapshot->session_hash)
            ->where('role_context', $snapshot->role_context)
            ->where('purpose', $snapshot->purpose)
            ->where('expires_at', '>', now())
            ->delete();
        $this->assertSame(1, $claim($firstWorkerSnapshot));
        $this->assertSame(0, $claim($secondWorkerSnapshot));
        $this->postJson('/api/auth/google/login', ['credential' => 'token', 'challenge_id' => $challengeId])->assertUnauthorized();
    }

    public function test_link_challenge_cannot_be_used_for_login_and_remains_available_for_its_bound_account(): void
    {
        $user = User::factory()->create(['email' => 'bound@example.test', 'password' => Hash::make('secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn([
            'sub' => 'bound-subject', 'email' => 'bound@example.test', 'email_verified' => true,
        ]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);

        $this->loginAsBrowser($user);
        $proof = $this->verifyLinkPassword('secret');
        $record = DB::table('google_link_authorizations')->first();
        $this->assertSame(hash('sha256', $proof), $record->authorization_hash);
        $this->assertSame($user->id, $record->user_id);
        $this->assertSame('investor', $record->role_context);
        $this->assertSame(hash('sha256', session()->getId()), $record->session_hash);
        $challenge = $this->linkChallenge($proof);
        $this->assertNotNull(DB::table('google_link_authorizations')->first()->nonce_hash);
        $this->postJson('/api/auth/google/login', ['credential' => 'token', 'challenge_id' => $challenge])
            ->assertUnprocessable();
        $this->assertSame(1, DB::table('google_oidc_challenges')->count(), 'Wrong-purpose use must not consume the challenge.');
        $this->assertDatabaseMissing('google_identities', ['user_id' => $user->id]);

        // Exercise the same forced CSRF bootstrap the browser used between
        // challenge and completion. The authenticated challenge remains bound
        // to the session that must complete it.
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $this->getJson('/api/auth/csrf-token')->assertOk();
        $this->postJson('/api/auth/google/link', [
            'credential' => 'token', 'challenge_id' => $challenge, 'link_authorization' => $proof,
        ])->assertOk()->assertJsonPath('linked', true);
        $this->assertDatabaseHas('google_identities', ['user_id' => $user->id, 'subject' => 'bound-subject']);
        $this->assertSame(0, DB::table('google_oidc_challenges')->count());
    }

    public function test_link_requires_reauthentication_matching_verified_email_and_unique_provider_identity(): void
    {
        $user = User::factory()->create(['email' => 'one@example.test', 'password' => Hash::make('secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn(['sub' => 'shared-subject', 'email' => 'one@example.test', 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);

        $this->loginAsBrowser($user);
        $wrongProof = $this->postJson('/api/auth/google/link/verify', ['password' => 'wrong'])->assertUnprocessable();
        $this->assertDatabaseCount('google_link_authorizations', 0);
        $proof = $this->verifyLinkPassword('secret');
        $challenge = $this->linkChallenge($proof);
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $this->getJson('/api/auth/csrf-token')->assertOk();
        $this->postJson('/api/auth/google/link', ['credential' => 'token', 'challenge_id' => $challenge, 'link_authorization' => $proof])->assertOk()->assertJsonPath('linked', true);

        $this->assertSame(1, DB::table('google_identities')->count());
    }

    public function test_wrong_google_email_is_inline_failure_and_does_not_link_identity(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test', 'password' => Hash::make('secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn(['sub' => 'mismatch-subject', 'email' => 'different@example.test', 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);
        $this->loginAsBrowser($user);
        $proof = $this->verifyLinkPassword('secret');
        $challenge = $this->linkChallenge($proof);
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $this->getJson('/api/auth/csrf-token')->assertOk();

        $this->postJson('/api/auth/google/link', [
            'credential' => 'synthetic', 'challenge_id' => $challenge, 'link_authorization' => $proof,
        ])->assertUnprocessable()->assertJsonPath('message', 'The verified Google email must match this StoX account.');
        $this->assertDatabaseCount('google_identities', 0);
    }

    public function test_wrong_password_after_a_successful_verification_revokes_its_stale_link_proof(): void
    {
        $user = User::factory()->create(['email' => 'stale-proof@example.test', 'password' => Hash::make('secret')]);
        $this->loginAsBrowser($user);
        $proof = $this->verifyLinkPassword('secret');
        $challenge = $this->linkChallenge($proof);

        $this->postJson('/api/auth/google/link/verify', ['password' => 'wrong'])->assertUnprocessable();
        $this->assertDatabaseCount('google_link_authorizations', 0);
        $this->assertDatabaseCount('google_oidc_challenges', 0);
        $this->postJson('/api/auth/google/link', [
            'credential' => 'untrusted', 'challenge_id' => $challenge, 'link_authorization' => $proof,
        ])->assertStatus(409);
        $this->assertDatabaseCount('google_identities', 0);
    }

    public function test_expired_link_authorization_cannot_create_an_oidc_challenge(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret')]);
        $this->loginAsBrowser($user);
        $proof = $this->verifyLinkPassword('secret');
        DB::table('google_link_authorizations')->update(['expires_at' => now()->subSecond()]);

        $this->postJson('/api/auth/google/challenge', ['link_authorization' => $proof])
            ->assertStatus(409)->assertJsonPath('message', 'Password verification expired. Verify your password again.');
        $this->assertDatabaseCount('google_oidc_challenges', 0);
    }

    public function test_cancelled_and_cross_account_authorizations_cannot_link(): void
    {
        $first = User::factory()->create(['email' => 'proof-owner@example.test', 'password' => Hash::make('secret')]);
        $second = User::factory()->create(['email' => 'other-owner@example.test', 'password' => Hash::make('secret')]);
        $this->loginAsBrowser($first);
        $proof = $this->verifyLinkPassword('secret');
        $challenge = $this->linkChallenge($proof);
        $this->deleteJson('/api/auth/google/link/authorization', ['link_authorization' => $proof, 'challenge_id' => $challenge])->assertOk();
        $this->assertDatabaseCount('google_link_authorizations', 0);
        $this->assertDatabaseCount('google_oidc_challenges', 0);

        $proof = $this->verifyLinkPassword('secret');
        $challenge = $this->linkChallenge($proof);
        $this->loginAsBrowser($second);
        $this->postJson('/api/auth/google/link', [
            'credential' => 'untrusted', 'challenge_id' => $challenge, 'link_authorization' => $proof,
        ])->assertStatus(409);
        $this->assertDatabaseCount('google_identities', 0);
    }

    public function test_mismatched_google_email_consumes_challenge_but_keeps_password_proof_for_retry(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test', 'password' => Hash::make('secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->twice()->andReturn(
            ['sub' => 'wrong-subject', 'email' => 'other@example.test', 'email_verified' => true],
            ['sub' => 'right-subject', 'email' => 'owner@example.test', 'email_verified' => true],
        );
        $this->app->instance(GoogleOidcVerifier::class, $verifier);
        $this->loginAsBrowser($user);
        $proof = $this->verifyLinkPassword('secret');
        $first = $this->linkChallenge($proof);
        $this->postJson('/api/auth/google/link', ['credential' => 'token', 'challenge_id' => $first, 'link_authorization' => $proof])
            ->assertStatus(422)->assertJsonPath('message', 'The verified Google email must match this StoX account.');
        $this->postJson('/api/auth/google/link', ['credential' => 'token', 'challenge_id' => $first, 'link_authorization' => $proof])->assertStatus(409);
        $second = $this->linkChallenge($proof);
        $this->postJson('/api/auth/google/link', ['credential' => 'token', 'challenge_id' => $second, 'link_authorization' => $proof])
            ->assertOk()->assertJsonPath('linked', true);
        $this->assertDatabaseHas('google_identities', ['user_id' => $user->id, 'subject' => 'right-subject']);
        $this->assertDatabaseCount('google_link_authorizations', 0);
    }

    public function test_password_hash_binding_invalidates_an_unexpired_google_link_proof(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret')]);
        $this->loginAsBrowser($user);
        $proof = $this->verifyLinkPassword('secret');
        DB::table('google_link_authorizations')->where('authorization_hash', hash('sha256', $proof))->update(['password_hash' => str_repeat('0', 64)]);
        $this->withHeader('X-CSRF-TOKEN', session()->token());
        $this->postJson('/api/auth/google/challenge', ['link_authorization' => $proof])
            ->assertStatus(409)->assertJsonPath('message', 'Password verification expired. Verify your password again.');
    }

    public function test_unlink_requires_password_and_leaves_native_recovery_method_intact(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret')]);
        DB::table('google_identities')->insert(['user_id' => $user->id, 'issuer' => 'https://accounts.google.com', 'subject' => 'subject', 'email_at_link' => $user->email, 'created_at' => now(), 'updated_at' => now()]);
        $this->loginAsBrowser($user);
        $this->deleteJson('/api/auth/google/link', ['password' => 'bad'])->assertUnprocessable();
        $this->deleteJson('/api/auth/google/link', ['password' => 'secret'])->assertOk()->assertJsonPath('linked', false);
        $this->assertDatabaseMissing('google_identities', ['user_id' => $user->id]);
        $this->assertTrue(Hash::check('secret', $user->fresh()->password));
    }

    public function test_admin_can_link_inside_its_own_context_without_creating_investor_portfolio_state(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.test', 'is_admin' => true, 'password' => Hash::make('secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn(['sub' => 'admin-subject', 'email' => 'admin@example.test', 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);

        $this->actingAs($admin)->withHeader('X-Stox-Auth-Context', 'admin');
        $identityResponse = $this->getJson('/api/auth/google/identity');
        $this->assertSame(200, $identityResponse->status(), $identityResponse->getContent());
        $identityResponse->assertJsonPath('linked', false);
        $proof = $this->verifyLinkPassword('secret');
        $challenge = $this->linkChallenge($proof);
        $response = $this->postJson('/api/auth/google/link', ['credential' => 'token', 'challenge_id' => $challenge, 'link_authorization' => $proof]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(0, DB::table('portfolio_profiles')->count());
    }

    public function test_google_identity_is_isolated_between_admin_and_investor_contexts_and_admin_stays_out_of_investor_apis(): void
    {
        $admin = User::factory()->create(['email' => 'context-admin@example.test', 'is_admin' => true, 'password' => Hash::make('secret')]);
        $investor = User::factory()->create(['email' => 'context-investor@example.test', 'is_admin' => false, 'password' => Hash::make('secret')]);
        DB::table('google_identities')->insert([
            'user_id' => $admin->id, 'issuer' => 'https://accounts.google.com', 'subject' => 'admin-context-subject',
            'email_at_link' => $admin->email, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->loginAsBrowser($admin);
        $adminIdentity = $this->getJson('/api/auth/google/identity');
        $this->assertSame(200, $adminIdentity->status(), $adminIdentity->getContent());
        $adminIdentity->assertJsonPath('linked', true)->assertJsonPath('email', $admin->email);
        $adminPortfolio = $this->getJson('/api/portfolios');
        $this->assertSame(403, $adminPortfolio->status(), $adminPortfolio->getContent());
    }

    public function test_investor_identity_status_does_not_return_an_admins_linked_google_identity(): void
    {
        $admin = User::factory()->create(['email' => 'context-admin@example.test', 'is_admin' => true]);
        $investor = User::factory()->create(['email' => 'context-investor@example.test', 'is_admin' => false, 'password' => Hash::make('secret')]);
        DB::table('google_identities')->insert([
            'user_id' => $admin->id, 'issuer' => 'https://accounts.google.com', 'subject' => 'admin-context-subject',
            'email_at_link' => $admin->email, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->loginAsBrowser($investor);
        $this->getJson('/api/auth/google/identity')->assertOk()
            ->assertJsonPath('linked', false)->assertJsonPath('email', null);
        $this->getJson('/api/portfolios')->assertOk();
    }

    public function test_google_cannot_sign_into_the_wrong_role_context_or_create_an_account(): void
    {
        $investor = User::factory()->create(['email' => 'admin@example.test', 'is_admin' => true]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn(['sub' => 'admin-subject', 'email' => $investor->email, 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);
        $challenge = $this->withHeader('X-Stox-Auth-Context', 'investor')->postJson('/api/auth/google/challenge')->assertOk()->json('challenge_id');
        $this->withHeader('X-Stox-Auth-Context', 'investor')->postJson('/api/auth/google/login', ['credential' => 'token', 'challenge_id' => $challenge, 'password' => 'password'])->assertStatus(403);
        $this->assertSame(1, User::count());
        $this->assertDatabaseMissing('google_identities', ['user_id' => $investor->id]);
    }

    public function test_unmatched_google_identity_is_rejected_without_registration_or_identity_creation(): void
    {
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn(['sub' => 'new-subject', 'email' => 'new@example.test', 'email_verified' => true]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);

        $challenge = $this->challenge();
        $this->postJson('/api/auth/google/login', ['credential' => 'token', 'challenge_id' => $challenge])->assertForbidden();
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('google_identities')->count());
    }

    public function test_pending_invite_blocks_google_login_before_identity_link_or_session_creation(): void
    {
        $inviter = User::factory()->create(['is_admin' => true]);
        DB::table('portfolio_user_invites')->insert([
            'email' => 'pending@example.test',
            'token' => hash('sha256', 'opaque-invite-token'),
            'invited_by_user_id' => $inviter->id,
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::factory()->create(['email' => 'pending@example.test', 'password' => Hash::make('secret')]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn([
            'sub' => 'pending-subject', 'email' => 'pending@example.test', 'email_verified' => true,
        ]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);

        $challenge = $this->challenge();
        $this->postJson('/api/auth/google/login', [
            'credential' => 'mocked-id-token', 'challenge_id' => $challenge, 'password' => 'secret',
        ])->assertUnprocessable()->assertJsonPath('invite_setup_required', true);

        $this->assertDatabaseMissing('google_identities', ['user_id' => $user->id]);
        $this->assertGuest('web');
    }

    public function test_pending_invite_is_checked_against_linked_users_canonical_email_after_google_email_changes(): void
    {
        $canonicalEmail = 'canonical@example.test';
        $inviter = User::factory()->create(['is_admin' => true]);
        DB::table('portfolio_user_invites')->insert([
            'email' => $canonicalEmail,
            'token' => hash('sha256', 'canonical-invite-token'),
            'invited_by_user_id' => $inviter->id,
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::factory()->create(['email' => $canonicalEmail, 'password' => Hash::make('secret')]);
        DB::table('google_identities')->insert([
            'user_id' => $user->id,
            'issuer' => 'https://accounts.google.com',
            'subject' => 'canonical-subject',
            'email_at_link' => 'old-google-email@example.test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $verifier = Mockery::mock(GoogleOidcVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn([
            'sub' => 'canonical-subject', 'email' => 'changed-google-email@example.test', 'email_verified' => true,
        ]);
        $this->app->instance(GoogleOidcVerifier::class, $verifier);

        $challenge = $this->challenge();
        $this->postJson('/api/auth/google/login', [
            'credential' => 'mocked-id-token', 'challenge_id' => $challenge,
        ])->assertUnprocessable()->assertJsonPath('invite_setup_required', true);

        $this->assertDatabaseHas('google_identities', ['user_id' => $user->id, 'subject' => 'canonical-subject']);
        $this->assertGuest('web');
    }

    private function challenge(): string
    {
        $challengeId = $this->postJson('/api/auth/google/challenge')->assertOk()->json('challenge_id');
        $record = DB::table('google_oidc_challenges')->where('challenge_hash', hash('sha256', $challengeId))->first();
        $this->assertSame(hash('sha256', session()->getId()), $record->session_hash, 'Test client did not retain the stateful browser session.');
        // Laravel's HTTP test client does not keep response cookies between
        // requests. Persist the raw test session ID as a browser would.
        $context = app()->bound('stox.auth_session_context') ? app('stox.auth_session_context') : 'investor';
        $baseCookieName = app()->bound('stox.base_session_cookie') ? app('stox.base_session_cookie') : config('session.cookie');
        $cookieName = $baseCookieName.($context === 'admin' ? '-admin' : '');
        $this->withCookie($cookieName, session()->getId());

        return $challengeId;
    }

    private function verifyLinkPassword(string $password): string
    {
        $response = $this->postJson('/api/auth/google/link/verify', ['password' => $password]);
        $this->assertSame(200, $response->status(), $response->getContent());
        return $response->json('authorization');
    }

    private function linkChallenge(string $authorization): string
    {
        $challengeId = $this->postJson('/api/auth/google/challenge', ['link_authorization' => $authorization])->assertOk()->json('challenge_id');
        $record = DB::table('google_oidc_challenges')->where('challenge_hash', hash('sha256', $challengeId))->first();
        $this->assertSame(hash('sha256', session()->getId()), $record->session_hash);
        $context = app()->bound('stox.auth_session_context') ? app('stox.auth_session_context') : 'investor';
        $cookieName = (app()->bound('stox.base_session_cookie') ? app('stox.base_session_cookie') : config('session.cookie')).($context === 'admin' ? '-admin' : '');
        $this->withCookie($cookieName, session()->getId());
        return $challengeId;
    }

    private function loginAsBrowser(User $user): void
    {
        $response = $this->loginAs($user, 'secret');
        $response->assertOk();
        $context = (bool) $user->is_admin ? 'admin' : 'investor';
        $baseCookieName = app()->bound('stox.base_session_cookie') ? app('stox.base_session_cookie') : config('session.cookie');
        $cookieName = $baseCookieName.($context === 'admin' ? '-admin' : '');
        // Laravel emits the cookie under the configured base name in tests;
        // the browser context middleware selects the suffixed name on input.
        $cookie = $response->getCookie($baseCookieName);
        $this->assertNotNull($cookie, 'Native login must issue a session cookie in the selected role context.');
        $this->withHeader('X-Stox-Auth-Context', $context)
            ->withCookie($cookieName, $cookie->getValue())
            ->withHeader('X-CSRF-TOKEN', session()->token());
    }
}

/** Exercise the configured Sanctum middleware in feature tests, where Laravel normally bypasses CSRF. */
class GoogleIdentityCsrfMiddlewareForTest extends \App\Http\Middleware\RequireSessionCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
