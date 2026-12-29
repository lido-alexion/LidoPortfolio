<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireSessionCsrfToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LocalSellRefreshBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        config(['session.driver' => 'database', 'session.lottery' => [100, 100]]);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        // Exercise actual CSRF verification, including same-origin requests.
        $this->app->bind(RequireSessionCsrfToken::class, fn () => new class(app(), app('encrypter')) extends RequireSessionCsrfToken {
            protected function runningUnitTests() { return false; }
        });
    }

    public function test_refresh_documents_never_enter_session_or_bootstrap_middleware(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config([
            'api_failure_reporting.enabled' => true,
            'api_failure_reporting.environments' => ['testing'],
            'log_error_triage.enabled' => true,
            'log_error_triage.environments' => ['testing'],
        ]);
        $user = User::factory()->create();
        [$cookie, $id] = $this->sessionFor($user);
        $before = DB::table('sessions')->get()->toJson();
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
        foreach (['transactions', 'holdings'] as $page) {
            $response = $this->withCookie($cookie, $id)->get('/'.$page.'?sell=opaque-draft');
            $response->assertOk()->assertSee('Session verification requires an explicit action.');
            $this->assertSame([], $response->headers->getCookies());
        }
        $this->assertSame([], $queries, 'Document refresh must perform no database query, including session GC/renewal.');
        $this->assertSame($before, DB::table('sessions')->get()->toJson());
        \Illuminate\Support\Facades\Bus::assertNothingDispatched();
    }

    public function test_resume_requires_explicit_post_and_valid_csrf_then_returns_owned_existing_bootstrap(): void
    {
        $user = User::factory()->create();
        $own = $this->defaultPortfolioFor($user);
        $other = User::factory()->create();
        $foreign = $this->defaultPortfolioFor($other);
        [$cookie, $id, $token] = $this->sessionFor($user);
        $this->withCookie($cookie, $id)->withHeader('X-Stox-Auth-User', (string) $user->id);
        $this->postJson('/api/auth/sell-resume', [], ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(419);
        app('auth')->forgetGuards();
        app('session')->forgetDrivers(); app()->forgetInstance('session.store');
        $response = $this->postJson('/api/auth/sell-resume', [], ['X-CSRF-TOKEN' => $token])->assertOk();
        $response->assertJsonPath('user.id', $user->id)->assertJsonPath('token', $token);
        $this->assertContains($own->id, array_column($response->json('portfolios'), 'id'));
        $this->assertNotContains($foreign->id, array_column($response->json('portfolios'), 'id'));
        $this->assertSame(0, DB::table('portfolio_transactions')->count());
        $this->assertGreaterThan(now()->timestamp - 60, DB::table('sessions')->where('id', $id)->value('last_activity'));
    }

    public function test_expired_session_requires_sign_in_and_does_not_restore_from_cached_identity(): void
    {
        $user = User::factory()->create();
        [$cookie, $id, $token] = $this->sessionFor($user, true);
        $this->withCookie($cookie, $id)->postJson('/api/auth/sell-resume', [], [
            'X-CSRF-TOKEN' => $token, 'X-Stox-Auth-User' => (string) $user->id,
        ])->assertStatus(419);
        $this->assertSame(0, DB::table('portfolio_transactions')->count());
    }

    public function test_resume_rejects_changed_identity_and_does_not_provision_missing_profiles(): void
    {
        $user = User::factory()->create();
        DB::table('portfolio_profiles')->where('user_id', $user->id)->delete();
        [$cookie, $id, $token] = $this->sessionFor($user);
        $this->withCookie($cookie, $id)->postJson('/api/auth/sell-resume', [], [
            'X-CSRF-TOKEN' => $token, 'X-Stox-Auth-User' => '999999',
        ])->assertUnauthorized();
        app('auth')->forgetGuards();
        app('session')->forgetDrivers(); app()->forgetInstance('session.store');
        $this->postJson('/api/auth/sell-resume', [], [
            'X-CSRF-TOKEN' => $token, 'X-Stox-Auth-User' => (string) $user->id,
        ])->assertOk()->assertJsonPath('portfolios', [])->assertJsonPath('user.default_portfolio_id', null);
        $this->assertSame(0, DB::table('portfolio_profiles')->where('user_id', $user->id)->count());
    }

    public function test_password_revocation_is_enforced_on_explicit_resume(): void
    {
        $user = User::factory()->create();
        [$cookie, $id, $token] = $this->sessionFor($user);
        $payload = json_decode(base64_decode(DB::table('sessions')->where('id', $id)->value('payload')), true);
        $payload['password_hash_web'] = 'revoked-password-hash';
        DB::table('sessions')->where('id', $id)->update(['payload' => base64_encode(json_encode($payload))]);
        $this->withCookie($cookie, $id)->postJson('/api/auth/sell-resume', [], ['X-CSRF-TOKEN' => $token])->assertUnauthorized();
        $this->assertSame(0, DB::table('portfolio_transactions')->count());
    }

    public function test_explicit_resume_is_rate_limited_without_recording_a_transaction(): void
    {
        $user = User::factory()->create();
        [$cookie, $id, $token] = $this->sessionFor($user);
        $this->withCookie($cookie, $id);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->postJson('/api/auth/sell-resume', [], ['X-CSRF-TOKEN' => $token])->assertOk();
        }
        $this->postJson('/api/auth/sell-resume', [], ['X-CSRF-TOKEN' => $token])->assertStatus(429);
        $this->assertSame(0, DB::table('portfolio_transactions')->count());
    }

    public function test_retired_cookie_cannot_resume_even_after_late_payload_restore_and_cached_principal(): void
    {
        $user = User::factory()->create();
        [$cookie, $id, $token] = $this->sessionFor($user);
        $payload = (array) DB::table('sessions')->where('id', $id)->first();
        app(\App\Services\LegacyAuthCredentialMigration::class)->retireSession($id, 'investor');
        DB::table('sessions')->insert($payload); // A request started before logout saved late.
        // Model the exact cached-guard hazard from an earlier middleware. This is
        // additional to the real encrypted cookie and restored DB session.
        app('auth')->guard('web')->setUser($user);
        $this->withCookie($cookie, $id)->postJson('/api/auth/sell-resume', [], [
            'X-CSRF-TOKEN' => $token,
        ])->assertUnauthorized()->assertJsonMissingPath('portfolios');
        app('auth')->forgetGuards();
        app('session')->forgetDrivers(); app()->forgetInstance('session.store');
        $this->postJson('/api/auth/sell-resume', [], ['X-CSRF-TOKEN' => $token])
            ->assertUnauthorized()->assertJsonMissingPath('user.id');
    }

    public function test_invalid_csrf_attempts_are_also_rate_limited(): void
    {
        $user = User::factory()->create();
        [$cookie, $id] = $this->sessionFor($user);
        $this->withCookie($cookie, $id);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->postJson('/api/auth/sell-resume')->assertStatus(419);
        }
        $this->postJson('/api/auth/sell-resume')->assertStatus(429);
    }

    public function test_missing_assets_return_a_read_only_failure_with_a_sealed_diagnostic(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config([
            'api_failure_reporting.enabled' => true,
            'api_failure_reporting.environments' => ['testing'],
            'log_error_triage.enabled' => true,
            'log_error_triage.environments' => ['testing'],
        ]);
        $this->app->instance(\Illuminate\Foundation\Vite::class, new class extends \Illuminate\Foundation\Vite {
            public function reactRefresh(): \Illuminate\Support\HtmlString { throw new \RuntimeException('private asset failure'); }
        });
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
        $response = $this->get('/transactions?sell=opaque')->assertStatus(503)
            ->assertSee('SELL_SHELL_UNAVAILABLE')->assertDontSee('private asset failure');
        $this->assertSame([], $queries);
        $this->assertSame([], $response->headers->getCookies());
        preg_match('/<textarea readonly>([^<]+)<\/textarea>/', $response->getContent(), $matches);
        $ticket = html_entity_decode($matches[1], ENT_QUOTES);
        $diagnostic = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($ticket), true);
        $this->assertSame('private asset failure', $diagnostic['message']);
        $this->assertSame('sell-shell-failure-v1', $diagnostic['purpose']);
        \Illuminate\Support\Facades\Bus::assertNothingDispatched();
    }

    public function test_sealed_shell_report_requires_authenticated_explicit_post(): void
    {
        $user = User::factory()->create();
        [$cookie, $id, $token] = $this->sessionFor($user);
        $ticket = \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
            'purpose' => 'sell-shell-failure-v1', 'expires' => time() + 60,
            'message' => 'missing assets', 'type' => 'RuntimeException', 'file' => 'Vite.php', 'line' => 1,
        ]));
        $logger = $this->mock(\App\Services\PortfolioLoggerService::class);
        $logger->shouldReceive('api')->once()->with('error', 'missing assets', \Mockery::type('array'));
        $this->withCookie($cookie, $id)->postJson('/api/auth/sell-resume', ['shell_diagnostic' => $ticket], [
            'X-CSRF-TOKEN' => $token,
        ])->assertOk();
        $this->postJson('/api/auth/sell-resume', ['shell_diagnostic' => $ticket.'tampered'], [
            'X-CSRF-TOKEN' => $token,
        ])->assertUnprocessable();
    }

    public function test_real_manifest_shell_and_missing_manifest_never_compile_views_or_write_logs(): void
    {
        $root = sys_get_temp_dir().'/sell-shell-'.bin2hex(random_bytes(8));
        mkdir($root.'/build', 0700, true);
        $manifest = [];
        foreach (['resources/css/app.css', 'resources/js/src/styles/lido-app.css', 'resources/js/app.jsx'] as $index => $entry) {
            $manifest[$entry] = ['file' => 'assets/entry'.$index.'.'.($index === 2 ? 'js' : 'css'), 'isEntry' => true, 'src' => $entry];
        }
        file_put_contents($root.'/build/manifest.json', json_encode($manifest));
        $public = public_path();
        $this->app->usePublicPath($root);
        config(['view.compiled' => $root.'/cold-views']);
        $this->app->instance(\Illuminate\Foundation\Vite::class, (new \Illuminate\Foundation\Vite)->useHotFile($root.'/absent-hot'));
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
        $logSnapshot = static fn () => collect(\Illuminate\Support\Facades\File::allFiles(storage_path('logs')))
            ->mapWithKeys(fn ($file) => [$file->getPathname() => hash_file('sha256', $file->getPathname())])->all();
        $logs = $logSnapshot();
        try {
            $this->get('/transactions?sell=cold')->assertOk()->assertSee('assets/entry2.js', false);
            $this->assertDirectoryDoesNotExist($root.'/cold-views');
            unlink($root.'/build/manifest.json');
            // A distinct build directory avoids Vite's process-local manifest cache.
            $this->app->instance(\Illuminate\Foundation\Vite::class, (new \Illuminate\Foundation\Vite)->useBuildDirectory('missing')->useHotFile($root.'/absent-hot'));
            $this->get('/holdings?sell=missing')->assertStatus(503)->assertSee('Sealed diagnostic');
            $this->assertSame([], $queries);
            $this->assertSame($logs, $logSnapshot());
            $this->assertDirectoryDoesNotExist($root.'/cold-views');
            $this->assertSame([], \Illuminate\Support\Facades\File::allFiles($root));
        } finally {
            $this->app->usePublicPath($public);
            \Illuminate\Support\Facades\File::deleteDirectory($root);
        }
    }

    public function test_invalid_selector_attempts_are_throttled_before_session_selection(): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $response = $this->postJson('/api/auth/sell-resume', [], ['X-Stox-Session-Selector' => 'invalid']);
            $this->assertContains($response->status(), [400, 409]);
        }
        $this->postJson('/api/auth/sell-resume', [], ['X-Stox-Session-Selector' => 'invalid'])->assertStatus(429);
    }

    public function test_application_diagnostics_write_on_post_but_scoped_refresh_preserves_incidents_sessions_and_logs(): void
    {
        // Actual cookie/session/controller/service path, with synthetic SQLite
        // data and a temporary log sink. No collector or GitHub dispatch.
        config(['api_failure_reporting.enabled' => false]);
        $path = tempnam(sys_get_temp_dir(), 'sell-diagnostic-');
        config(['logging.channels.frontend' => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
        \Illuminate\Support\Facades\Log::forgetChannel('frontend');
        try {
            $user = User::factory()->create();
            $portfolio = $this->defaultPortfolioFor($user);
            [$cookie, $id, $token] = $this->sessionFor($user);
            $this->withCookie($cookie, $id)->withHeaders([
                'X-CSRF-TOKEN' => $token, 'X-Stox-Auth-User' => (string) $user->id,
                'X-Profile-Id' => (string) $portfolio->id,
                'Origin' => 'http://localhost', 'Referer' => 'http://localhost/holdings',
            ]);
            $this->postJson('/api/ops/browser-errors', ['type' => 'react_render'], ['X-CSRF-TOKEN' => 'invalid'])->assertStatus(419);
            $this->assertSame(0, DB::table('portfolio_api_failure_incidents')->count());
            foreach (['react_render', 'unhandled_rejection', 'uncaught_exception'] as $type) {
                $this->postJson('/api/ops/browser-errors', ['type' => $type])->assertStatus(202);
            }
            $this->assertSame(3, DB::table('portfolio_api_failure_incidents')->where('direction', 'browser_runtime')->count());
            $this->postJson('/api/logs/frontend', ['level' => 'warn', 'message' => 'synthetic deferred Sell diagnostic'])->assertStatus(202);
            $this->assertStringContainsString('synthetic deferred Sell diagnostic', file_get_contents($path));
            $sessions = DB::table('sessions')->get()->toJson();
            $incidents = DB::table('portfolio_api_failure_incidents')->orderBy('id')->get()->toJson();
            $log = file_get_contents($path);
            $queries = [];
            DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
            foreach (['transactions', 'holdings'] as $page) {
                $this->get('/'.$page.'?sell=diagnostic-boundary')->assertOk();
            }
            $this->assertSame([], $queries);
            $this->assertSame($sessions, DB::table('sessions')->get()->toJson());
            $this->assertSame($incidents, DB::table('portfolio_api_failure_incidents')->orderBy('id')->get()->toJson());
            $this->assertSame($log, file_get_contents($path));
            $this->assertSame(0, DB::table('portfolio_transactions')->count());
        } finally {
            \Illuminate\Support\Facades\Log::forgetChannel('frontend');
            @unlink($path);
        }
    }

    // Causal attribution: earlier requests queued these jobs before Sell. Their
    // later writes prove overlap, not a write triggered by the Sell shell.
    // Keep this evidence separate from the zero-query/no-dispatch shell tests.
    public function test_enabled_diagnostic_worker_can_write_after_response_and_sell_shell(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        config([
            'api_failure_reporting.enabled' => true,
            'api_failure_reporting.environments' => ['testing'],
            'api_failure_reporting.queue_connection' => 'database',
        ]);
        $user = User::factory()->create();
        [$cookie, $id, $token] = $this->sessionFor($user);
        $this->withCookie($cookie, $id)->withHeaders([
            'X-CSRF-TOKEN' => $token, 'X-Stox-Auth-User' => (string) $user->id,
            'Origin' => 'http://localhost', 'Referer' => 'http://localhost/holdings',
        ]);
        $this->postJson('/api/ops/api-failures', [
            'method' => 'GET', 'endpoint' => '/api/holdings', 'status' => 500,
            'message' => 'Synthetic earlier GET failure',
        ])->assertStatus(202);
        $job = \Illuminate\Support\Facades\Bus::dispatched(\App\Jobs\CreateOrLinkGitHubIssueJob::class)->sole();
        $incident = \App\Models\ApiFailureIncident::findOrFail($job->incidentId);
        $this->assertSame('pending', $incident->sync_status);
        $sessions = DB::table('sessions')->get()->toJson();
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
        $this->get('/transactions?sell=delayed-worker')->assertOk();
        $this->get('/holdings?sell=delayed-worker')->assertOk();
        $this->assertSame([], $queries);

        // Fake only the external client: exercise the real shared reporter,
        // including binding, circuit and database-cache lock mutations.
        $client = \Mockery::mock(\App\Services\Operations\GitHubIssueClient::class);
        $client->shouldReceive('searchOpen')->once()->andReturn(['number' => 509, 'state' => 'open']);
        $this->app->instance(\App\Services\Operations\GitHubIssueClient::class, $client);
        app()->call([$job, 'handle']);
        $this->assertSame('linked', $incident->fresh()->sync_status);
        $this->assertSame(509, $incident->fresh()->github_issue_number);
        $this->assertSame(1, DB::table('stox_github_issue_bindings')->count());
        $this->assertNotEmpty(array_filter($queries, fn ($sql) => preg_match('/^(insert|update|delete)/i', $sql)));
        $this->assertSame($sessions, DB::table('sessions')->get()->toJson());
        $this->assertSame(0, DB::table('portfolio_transactions')->count());
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_earlier_get_log_triage_remains_async_and_writes_after_sell_shell_even_on_ai_failure(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        config([
            'log_error_triage.enabled' => true,
            'log_error_triage.environments' => ['testing'],
            'log_error_triage.queue_connection' => 'database',
        ]);
        // A controlled earlier GET uses the actual centralized log observer.
        // No production route, external provider, or account is operated.
        \Illuminate\Support\Facades\Route::get('/api/issue509-earlier-read', function () {
            $error = new \RuntimeException('Synthetic earlier read failure');
            (new \ReflectionProperty(\Exception::class, 'file'))->setValue($error, app_path('Services/PortfolioService.php'));
            \Illuminate\Support\Facades\Log::error($error->getMessage(), ['exception' => $error]);
            return response()->json(['message' => 'Earlier read failed'], 500);
        });
        $this->getJson('/api/issue509-earlier-read')->assertStatus(500);
        $job = \Illuminate\Support\Facades\Bus::dispatched(\App\Jobs\TriageLogErrorJob::class)->sole();
        $row = \App\Models\LogErrorTriage::findOrFail($job->triageId);
        $this->assertSame('pending', $row->status);
        $this->assertTrue($job->delay->isFuture());
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
        $this->get('/transactions?sell=delayed-log-worker')->assertOk();
        $this->assertSame([], $queries);
        $this->travel(301)->seconds();
        $ai = \Mockery::mock(\App\Services\AI\AiRuntimeClient::class);
        $ai->shouldReceive('infer')->once()->andReturn(['status' => 'failed', 'error_code' => 'provider_timeout']);
        $github = \Mockery::mock(\App\Services\Operations\GitHubIssueReporter::class);
        $github->shouldNotReceive('report');
        $job->handle($ai, app(\App\Services\Operations\LogErrorTriageService::class), $github);
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertSame('ai_provider_timeout', $row->fresh()->failure_reason);
        $this->assertNotNull($row->fresh()->inference_request_id);
        $this->assertNotEmpty(array_filter($queries, fn ($sql) => preg_match('/^(insert|update|delete)/i', $sql)));
        $this->assertSame(0, DB::table('portfolio_transactions')->count());
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    private function sessionFor(User $user, bool $expired = false): array
    {
        $id = str_repeat('s', 40);
        $token = str_repeat('t', 40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id,
            'payload' => base64_encode(json_encode([
                'login_web_'.sha1(\Illuminate\Auth\SessionGuard::class) => $user->id,
                '_token' => $token,
            ])),
            'last_activity' => now()->timestamp - ($expired ? (config('session.lifetime') * 60 + 60) : 120),
        ]);
        return [config('session.cookie'), $id, $token];
    }
}
