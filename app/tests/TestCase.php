<?php

namespace Tests;

use App\Models\PortfolioProfile;
use App\Services\StrategyConfigurationService;
use App\Models\TradingStrategyVersion;
use App\Models\User;
use App\Services\StrategyEligibilityService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Concerns\CreatesPortfolioProfiles;

abstract class TestCase extends BaseTestCase
{
    use CreatesPortfolioProfiles;

    private ?array $testAuthTransition = null;
    private string $testAuthTransitionId = 'a'.'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Keep feature requests representative of the SPA's transition-ticket protocol. */
    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if ($path === '/api/auth/google/challenge' && ! array_key_exists('transition_generation', $data)) {
            $transitionId = $data['transition_id'] ?? $this->testAuthTransitionId;
            $transition = parent::postJson('/api/auth/transition', ['transition_id' => $transitionId], $headers, $options);
            if ($transition->isOk()) $data = array_merge($data, $transition->json());
        }
        if ($path === '/api/auth/transition' && ! array_key_exists('transition_id', $data)) {
            $data['transition_id'] = $this->testAuthTransitionId;
        }
        if (in_array($path, ['/api/auth/login', '/api/auth/logout'], true)
            && ! array_key_exists('transition_generation', $data)) {
            $transition = parent::postJson('/api/auth/transition', ['transition_id' => $this->testAuthTransitionId], $headers, $options);
            if ($transition->isOk()) $data = array_merge($data, $transition->json());
        }
        if ($path === '/api/auth/google/login' && ! array_key_exists('transition_generation', $data)
            && $this->testAuthTransition !== null) {
            $data = array_merge($data, $this->testAuthTransition);
        }
        if (isset($data['transition_id'], $data['transition_generation'])
            && ! isset($data['transition_lease_signature'])
            && ($this->testAuthTransition['transition_id'] ?? null) === $data['transition_id']
            && (int) ($this->testAuthTransition['transition_generation'] ?? 0) === (int) $data['transition_generation']) {
            $data = array_merge($data, $this->testAuthTransition);
        }

        $response = parent::postJson($uri, $data, $headers, $options);
        if ($path === '/api/auth/google/challenge' && $response->isOk() && $response->json('enabled')) {
            $this->testAuthTransition = array_intersect_key($response->json(), array_flip([
                'transition_id', 'transition_generation', 'transition_lease_expires', 'transition_lease_signature',
            ]));
        }
        if ($path === '/api/auth/transition' && $response->isOk()) $this->testAuthTransition = $response->json();

        return $response;
    }

    /**
     * Model an authenticated test request in the matching browser context.
     * Tests for context mismatch must override this header explicitly.
     */
    public function actingAs(Authenticatable $user, $driver = null): static
    {
        $context = (bool) ($user->is_admin ?? false) ? 'admin' : 'investor';
        // SelectAuthSessionContext clears cached guards when a request changes
        // contexts. Mark the test's intended context before actingAs installs
        // its in-memory principal so that setup is not mistaken for a stale
        // cross-context request.
        app()->instance('stox.auth_session_context', $context);
        app()->instance('stox.test_auth_override', $context);
        parent::actingAs($user, $driver);

        return $this->withHeader('X-Stox-Auth-Context', $context);
    }

    /** Login a fixture through the real session endpoint in its stated role context. */
    protected function loginAs(User $user, string $password = 'password123')
    {
        $context = (bool) $user->is_admin ? 'admin' : 'investor';

        return $this->withHeader('X-Stox-Auth-Context', $context)->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => $password,
        ]);
    }

    protected function authSelector(string $id, array $transition): string
    {
        $role = request()->header('X-Stox-Auth-Context', 'investor');
        $expires = (int) $transition['transition_lease_expires'];
        $signature = app(\App\Services\AuthTransitionService::class)->leaseSignature($id, $role, $expires);
        return 'v2.'.$id.'.'.$expires.'.'.$signature.'.'.$transition['transition_generation'];
    }

    /** Return the frozen executable Strategy contract for activation fixtures. */
    protected function executableStrategyConfig(PortfolioProfile $profile): array
    {
        return app(StrategyConfigurationService::class)
            ->seedFactoryStrategy($profile)
            ->activeVersion
            ->config_json;
    }

    /** Create a test version and pin its declared Screener dependencies at creation time. */
    protected function createTestStrategyVersion(array $attributes): TradingStrategyVersion
    {
        $version = TradingStrategyVersion::query()->create($attributes);
        $config = is_array($version->config_json) ? $version->config_json : [];
        $sources = is_array($config['eligibility_sources'] ?? null) ? $config['eligibility_sources'] : [];
        app(StrategyEligibilityService::class)->syncStrategyScreeners($version, $sources);

        return $version;
    }
}
