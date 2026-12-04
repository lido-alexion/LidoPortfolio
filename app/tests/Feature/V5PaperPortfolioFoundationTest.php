<?php

namespace Tests\Feature;

use App\Models\ArtifactBinding;
use App\Engines\Evaluation\EvaluationEngine;
use App\Engines\Notification\NotificationEngine;
use App\Engines\Recommendation\RecommendationEngine;
use App\Models\Holding;
use App\Models\PaperSimulationEvent;
use App\Models\PortfolioProfile;
use App\Models\Screener;
use App\Models\ScreenerVersion;
use App\Models\Stock;
use App\Models\StrategyScreener;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Artifacts\ArtifactBindingService;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\ReusableArtifactLifecycleService;
use App\Services\CashManagementService;
use App\Services\Simulation\PaperSimulationProcessor;
use App\Support\TradingOsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class V5PaperPortfolioFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_paper_type_is_chosen_only_at_creation_and_starting_cash_is_simulated(): void
    {
        $user = User::factory()->create();
        $live = $this->defaultPortfolioFor($user);

        $response = $this->actingAs($user)->withProfileHeader($user, $live)
            ->postJson('/api/portfolios', [
                'name' => 'Paper Lab',
                'portfolio_type' => 'paper',
                'starting_cash' => 250000,
                'simulation_price_method' => 'next_open',
            ])->assertCreated()
            ->assertJsonPath('data.portfolio_type', 'paper')
            ->assertJsonPath('data.execution_mode', 'manual')
            ->assertJsonPath('data.simulation_state', 'active');

        $paper = PortfolioProfile::query()->findOrFail($response->json('data.id'));
        $this->assertSame(250000.0, app(CashManagementService::class)->balance($paper));
        $this->assertSame('paper_simulation', $paper->simulation_evidence['provenance']);

        $this->withProfileHeader($user, $paper)->putJson('/api/portfolios/'.$paper->id, [
            'name' => 'Still Paper', 'portfolio_type' => 'live',
        ])->assertUnprocessable();
        $this->assertTrue($paper->fresh()->isPaper());
    }

    public function test_v6_clone_as_paper_is_independent_and_optionally_copies_holdings_and_pinned_bindings(): void
    {
        $user = User::factory()->create();
        $live = $this->defaultPortfolioFor($user);
        $stock = Stock::query()->create([
            'symbol' => 'CLONE',
            'exchange' => 'NSE',
            'name' => 'Clone Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        Holding::query()->create([
            'profile_id' => $live->id,
            'stock_id' => $stock->id,
            'quantity' => 7,
            'avg_buy_price' => 100,
            'invested_amount' => 700,
            'realized_profit' => 50,
            'updated_at' => now(),
        ]);

        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $v1 = $lifecycle->publish(
            $lifecycle->createDraft($user, ArtifactType::SCREENER, 'clone-quality', 'Clone Quality', $this->cloneEnvelope()),
            $user,
        );
        $binding = app(ArtifactBindingService::class)->bind($live, $v1, $user, [
            'schedule_enabled' => true,
            'schedule_time' => '08:30',
            'schedule_days' => ['mon', 'tue'],
            'telegram_enabled' => true,
        ], true);
        $strategyContent = $this->cloneStrategyEnvelope();
        $strategyVersion = $lifecycle->publish(
            $lifecycle->createDraft($user, ArtifactType::STRATEGY, 'clone-strategy', 'Clone Strategy', $strategyContent),
            $user,
            [['kind' => 'uses_screener', 'artifact_version_id' => $v1->id]],
        );
        $strategyBinding = app(ArtifactBindingService::class)->bind($live, $strategyVersion, $user, ['allocation_pct' => 35], true);
        $v2 = $lifecycle->publish($lifecycle->createNextDraft($v1, $user, '1.1.0'), $user);
        $this->assertNotSame($v2->id, $binding->fresh('activeRevision')->activeRevision->artifact_version_id);

        $response = $this->actingAs($user)->withProfileHeader($user, $live)
            ->postJson('/api/portfolios/'.$live->id.'/clone-as-paper', [
                'name' => 'Paper Clone',
                'copy_holdings' => true,
                'starting_cash' => 50000,
                'simulation_price_method' => 'next_open',
            ])->assertCreated()
            ->assertJsonPath('data.portfolio_type', 'paper')
            ->assertJsonPath('data.simulation_state', 'active')
            ->assertJsonPath('data.simulation_evidence.provenance', 'clone_as_paper')
            ->assertJsonPath('data.simulation_evidence.initial_simulation_state', 'active')
            ->assertJsonPath('data.simulation_evidence.source_profile_id', $live->id);

        $paper = PortfolioProfile::query()->findOrFail($response->json('data.id'));
        $this->assertSame(50000.0, app(CashManagementService::class)->balance($paper));
        $this->assertSame(1, Holding::query()->where('profile_id', $paper->id)->count());
        $this->assertSame(0, $paper->transactions()->count());

        $cloneScreenerBinding = ArtifactBinding::query()->where('profile_id', $paper->id)->where('artifact_id', $v1->artifact_id)->sole();
        $cloneStrategyBinding = ArtifactBinding::query()->where('profile_id', $paper->id)->where('artifact_id', $strategyVersion->artifact_id)->sole();
        $this->assertSame($v1->id, $cloneScreenerBinding->activeRevision->artifact_version_id);
        $this->assertSame(false, $cloneScreenerBinding->activeRevision->settings_json['schedule_enabled']);
        $this->assertNull($cloneScreenerBinding->activeRevision->settings_json['schedule_time']);
        $this->assertSame([], $cloneScreenerBinding->activeRevision->settings_json['schedule_days']);
        $this->assertSame(false, $cloneScreenerBinding->activeRevision->settings_json['telegram_enabled']);
        $paperScreener = Screener::query()->where('profile_id', $paper->id)
            ->where('reusable_artifact_id', $v1->artifact_id)->sole();
        $this->assertFalse((bool) $paperScreener->schedule_enabled);
        $this->assertFalse((bool) $paperScreener->telegram_enabled);
        $this->assertSame($strategyVersion->id, $cloneStrategyBinding->activeRevision->artifact_version_id);
        $this->assertSame('clone_as_paper', $cloneStrategyBinding->activeRevision->action);
        $paperStrategy = TradingStrategy::query()->where('profile_id', $paper->id)
            ->where('reusable_artifact_id', $strategyVersion->artifact_id)->with('activeVersion')->sole();
        $this->assertSame(TradingStrategy::STATUS_ACTIVE, $paperStrategy->status);
        $this->assertSame(35.0, (float) $paperStrategy->allocation_pct);
        $this->assertSame($strategyVersion->definition_hash, $paperStrategy->definition_hash);
        $projectedMomentum = collect($paperStrategy->activeVersion->config_json['scoring_model'])->firstWhere('key', 'momentum_score');
        $this->assertNotNull($projectedMomentum);
        $this->assertSame(14, $projectedMomentum['parameters']['rsi_period']);
        $this->assertSame(60, $paperStrategy->activeVersion->config_json['thresholds']['open_position']);
        $screenerLink = StrategyScreener::query()->where('strategy_version_id', $paperStrategy->active_version_id)->sole();
        $this->assertSame($paper->id, (int) Screener::query()->findOrFail($screenerLink->screener_id)->profile_id);
        $projectedScreenerVersion = ScreenerVersion::query()->findOrFail($screenerLink->screener_version_id);
        $this->assertSame($v1->id, (int) $projectedScreenerVersion->metadata_json['reusable_artifact_version_id']);
        $this->assertSame($v1->id, (int) $strategyVersion->dependencies->first()->target_artifact_version_id);
        $this->assertSame($strategyBinding->activeRevision->artifact_version_id, $cloneStrategyBinding->activeRevision->artifact_version_id);

        $live->holdings()->firstOrFail()->forceFill(['quantity' => 2])->save();
        $this->assertSame(7.0, (float) Holding::query()->where('profile_id', $paper->id)->value('quantity'));

        // Legacy requests omit initially_paused; the committed clone remains eligible for the first processor attempt.
        $immediateResult = app(PaperSimulationProcessor::class)->process($paper->fresh(), now()->toDateString());
        $this->assertNotSame('paused', $immediateResult['status']);
        $this->assertNotSame(PortfolioProfile::SIMULATION_PAUSED, $paper->fresh()->simulation_state);
    }

    public function test_clone_can_commit_initially_paused_and_immediate_post_commit_processor_attempt_is_a_noop(): void
    {
        $user = User::factory()->create();
        $source = $this->defaultPortfolioFor($user);

        $response = $this->actingAs($user)->withProfileHeader($user, $source)
            ->postJson('/api/portfolios/'.$source->id.'/clone-as-paper', [
                'name' => 'Paused Paper Clone',
                'copy_holdings' => false,
                'starting_cash' => 25000,
                'simulation_price_method' => 'next_open',
                'initially_paused' => true,
            ])->assertCreated()
            ->assertJsonPath('data.portfolio_type', 'paper')
            ->assertJsonPath('data.simulation_state', 'paused')
            ->assertJsonPath('data.simulation_evidence.initial_simulation_state', 'paused');

        $paper = PortfolioProfile::query()->findOrFail($response->json('data.id'));
        $this->assertNull($paper->simulation_checkpoint_date);
        $this->assertSame(0, $paper->transactions()->count());

        // This immediate attempt is deliberately made only after the create request has committed.
        $result = app(PaperSimulationProcessor::class)->process($paper->fresh(), now()->toDateString());

        $this->assertSame('paused', $result['status']);
        $this->assertSame(0, $result['processed_sessions']);
        $this->assertSame('paused', $paper->fresh()->simulation_state);
        $this->assertNull($paper->fresh()->simulation_checkpoint_date);
        $this->assertSame(0, $paper->transactions()->count());

        Artisan::call('portfolio:process-paper-simulations', ['--through' => now()->toDateString()]);
        $this->assertStringContainsString('0 portfolios', Artisan::output());
    }

    public function test_clone_source_permission_isolation_and_initial_pause_validation(): void
    {
        $owner = User::factory()->create();
        $source = $this->defaultPortfolioFor($owner);
        $other = User::factory()->create();
        $otherPortfolio = $this->defaultPortfolioFor($other);

        $this->actingAs($other)->withProfileHeader($other, $otherPortfolio)
            ->postJson('/api/portfolios/'.$source->id.'/clone-as-paper', [
                'name' => 'Unauthorized Clone',
                'copy_holdings' => false,
                'starting_cash' => 1000,
                'simulation_price_method' => 'next_open',
            ])->assertNotFound();
        $this->assertSame(0, PortfolioProfile::query()->where('user_id', $other->id)
            ->where('portfolio_type', PortfolioProfile::TYPE_PAPER)->count());

        $this->actingAs($owner)->withProfileHeader($owner, $source)
            ->postJson('/api/portfolios/'.$source->id.'/clone-as-paper', [
                'name' => 'Invalid Pause Clone',
                'copy_holdings' => false,
                'starting_cash' => 1000,
                'simulation_price_method' => 'next_open',
                'initially_paused' => 'later',
            ])->assertUnprocessable()->assertJsonValidationErrors(['initially_paused']);
        $this->assertSame(0, PortfolioProfile::query()->where('user_id', $owner->id)
            ->where('portfolio_type', PortfolioProfile::TYPE_PAPER)->count());
    }

    public function test_paper_is_structurally_excluded_from_real_account_performance_and_tax(): void
    {
        $user = User::factory()->create();
        $live = $this->defaultPortfolioFor($user);
        $paper = PortfolioProfile::query()->create([
            'user_id' => $user->id, 'name' => 'Paper', 'portfolio_type' => 'paper',
            'simulation_state' => 'active', 'simulation_price_method' => 'next_open',
        ]);
        app(CashManagementService::class)->deposit($paper, 100000, 'Paper starting simulated cash', $user, '2025-12-31');

        $this->actingAs($user)->withProfileHeader($user, $live)
            ->getJson('/api/analysis/account-performance?from=2026-01-01&to=2026-01-03')
            ->assertOk()->assertJsonPath('data.portfolio_ids', [$live->id]);
        $this->getJson('/api/tax/report?financial_year=2025-26')
            ->assertOk()->assertJsonPath('data.portfolio_ids', [$live->id]);
        $this->getJson('/api/analysis/account-performance?from=2026-01-01&to=2026-01-03&portfolio_ids[]='.$paper->id)
            ->assertUnprocessable();
        $this->getJson('/api/tax/report?financial_year=2025-26&portfolio_ids[]='.$paper->id)
            ->assertUnprocessable();
    }

    /** @return array<string, mixed> */
    private function cloneEnvelope(): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'screener',
            'slug' => 'clone-quality',
            'name' => 'Clone Quality',
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
                    'operator' => 'gte',
                    'right' => ['type' => 'constant', 'value' => 50],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function cloneStrategyEnvelope(): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'strategy',
            'slug' => 'clone-strategy',
            'name' => 'Clone Strategy',
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'scoring_model' => [[
                    'key' => 'momentum_score',
                    'enabled' => true,
                    'weight' => 100,
                    'parameters' => ['rsi_period' => 14],
                ]],
                'eligibility_sources' => [[
                    'screener_slug' => 'clone-quality',
                    'enabled' => true,
                ]],
                'thresholds' => ['open_position' => 60],
            ],
        ];
    }

    public function test_paper_cannot_enable_real_broker_authority(): void
    {
        $user = User::factory()->create();
        $paper = $this->defaultPortfolioFor($user);
        $paper->forceFill([
            'portfolio_type' => 'paper', 'simulation_state' => 'active',
            'simulation_price_method' => 'next_open',
        ])->save();

        $this->actingAs($user)->withProfileHeader($user, $paper)
            ->putJson('/api/v1/execution/mode', ['execution_mode' => 'semi_automatic'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'PAPER_EXECUTION_MODE_IMMUTABLE');
        $this->getJson('/api/v1/execution/mode')->assertOk()
            ->assertJsonPath('data.execution_mode', 'manual')
            ->assertJsonPath('data.blockers.0', 'paper_portfolio');
    }

    public function test_paper_clone_defers_watchlist_screener_projection_without_an_explicit_mapping(): void
    {
        $user = User::factory()->create();
        $live = $this->defaultPortfolioFor($user);
        $watchlist = app(\App\Services\WatchlistService::class)->ensureDefaultWatchlist($live);
        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $version = $lifecycle->publish(
            $lifecycle->createDraft($user, ArtifactType::SCREENER, 'paper-watchlist', 'Paper Watchlist', $this->cloneEnvelope()),
            $user,
        );
        app(ArtifactBindingService::class)->bind($live, $version, $user, [
            'scope' => 'watchlist',
            'watchlist_id' => $watchlist->id,
        ], true);

        try {
            app(\App\Services\PortfolioCloneService::class)->cloneAsPaper(
                $user,
                $live,
                'Deferred Paper Clone',
                false,
                1000,
                'next_open',
                true,
            );
            $this->fail('A Watchlist Screener clone must wait for an explicit target Watchlist mapping.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('explicit Paper Portfolio mapping', $exception->getMessage());
        }

        $this->assertSame(0, PortfolioProfile::query()->where('user_id', $user->id)
            ->where('portfolio_type', PortfolioProfile::TYPE_PAPER)->count());
    }

    public function test_investor_pause_is_audited_and_resume_skips_the_deliberately_paused_period(): void
    {
        $user = User::factory()->create();
        $paper = $this->defaultPortfolioFor($user);
        $paper->forceFill([
            'portfolio_type' => 'paper', 'simulation_state' => 'active',
            'simulation_price_method' => 'next_open',
        ])->save();

        $this->actingAs($user)->withProfileHeader($user, $paper)
            ->postJson('/api/portfolios/'.$paper->id.'/simulation/pause')
            ->assertOk()
            ->assertJsonPath('data.state', 'paused')
            ->assertJsonPath('data.manual_interventions_allowed', false)
            ->assertJsonPath('data.events.0.event_type', 'investor_paused');
        $this->postJson('/api/transactions', [])->assertUnprocessable()
            ->assertJsonPath('errors.portfolio.0', 'Paper interventions are blocked while simulation is paused or catching up.');

        $this->postJson('/api/portfolios/'.$paper->id.'/simulation/resume')
            ->assertOk()
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.manual_interventions_allowed', true)
            ->assertJsonPath('data.checkpoint_date', now()->toDateString())
            ->assertJsonPath('data.events.0.event_type', 'investor_resumed')
            ->assertJsonPath('data.events.0.evidence.paused_sessions_skipped', true);

        $this->assertSame(2, PaperSimulationEvent::query()->where('profile_id', $paper->id)->count());
        $this->postJson('/api/portfolios/'.$paper->id.'/simulation/resume')->assertOk();
        $this->assertSame(2, PaperSimulationEvent::query()->where('profile_id', $paper->id)->count());
    }

    public function test_paused_paper_blocks_direct_evaluation_and_recommendation_generation_routes(): void
    {
        $user = User::factory()->create();
        $paper = $this->defaultPortfolioFor($user);
        $paper->forceFill([
            'portfolio_type' => PortfolioProfile::TYPE_PAPER,
            'simulation_state' => PortfolioProfile::SIMULATION_PAUSED,
            'simulation_price_method' => 'next_open',
        ])->save();
        $this->mock(EvaluationEngine::class)->shouldNotReceive('run');
        $this->mock(RecommendationEngine::class)->shouldNotReceive('generate');

        $this->actingAs($user)->withProfileHeader($user, $paper)
            ->postJson('/api/v1/evaluation/runs')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'PAPER_SIMULATION_PAUSED');
        $this->postJson('/api/v1/recommendations/generate')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'PAPER_SIMULATION_PAUSED');
    }

    public function test_direct_paper_recommendation_generation_does_not_send_external_notifications(): void
    {
        $user = User::factory()->create();
        $paper = $this->defaultPortfolioFor($user);
        $paper->forceFill([
            'portfolio_type' => PortfolioProfile::TYPE_PAPER,
            'simulation_state' => PortfolioProfile::SIMULATION_ACTIVE,
            'simulation_price_method' => 'next_open',
        ])->save();
        config([TradingOsConfig::KEY_NOTIFICATION.'.notify_on_generate' => true]);
        $this->mock(RecommendationEngine::class, function ($mock): void {
            $mock->shouldReceive('generate')->once()->andReturn(['batch_id' => 'synthetic-paper-batch', 'recommendations' => []]);
        });
        $this->mock(NotificationEngine::class)->shouldNotReceive('notifyRecommendations');

        $this->actingAs($user)->withProfileHeader($user, $paper)
            ->postJson('/api/v1/recommendations/generate')
            ->assertCreated()
            ->assertJsonPath('data.batch_id', 'synthetic-paper-batch');
    }

    public function test_live_portfolio_cannot_use_paper_simulation_controls(): void
    {
        $user = User::factory()->create();
        $live = $this->defaultPortfolioFor($user);

        $this->actingAs($user)->withProfileHeader($user, $live)
            ->postJson('/api/portfolios/'.$live->id.'/simulation/pause')
            ->assertUnprocessable();
    }

    public function test_manual_paper_trade_carries_intervention_evidence(): void
    {
        $user = User::factory()->create();
        $paper = $this->defaultPortfolioFor($user);
        $paper->forceFill([
            'portfolio_type' => 'paper', 'simulation_state' => 'active',
            'simulation_price_method' => 'next_open',
        ])->save();
        app(CashManagementService::class)->deposit($paper, 1000, 'Paper starting cash', $user, '2026-01-01');
        $stock = Stock::query()->create(['symbol' => 'MANUALP', 'exchange' => 'NSE', 'name' => 'Manual Paper']);

        $this->actingAs($user)->withProfileHeader($user, $paper)
            ->postJson('/api/transactions', [
                'stock_id' => $stock->id, 'type' => 'buy', 'quantity' => 1,
                'price' => 100, 'fees' => 1, 'transaction_date' => '2026-01-02',
            ])->assertCreated()
            ->assertJsonPath('data.simulation_origin', 'investor_intervention')
            ->assertJsonPath('data.simulation_effective_session_date', '2026-01-02T00:00:00.000000Z')
            ->assertJsonPath('data.simulation_evidence.intervention', true)
            ->assertJsonPath('data.simulation_evidence.actor_user_id', $user->id);
    }
}
