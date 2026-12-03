<?php

namespace Tests\Feature;

use App\Engines\Notification\NotificationEngine;
use App\Engines\Pipeline\DailyDecisionPipeline;
use App\Models\ArtifactBinding;
use App\Models\PaperSimulationEvent;
use App\Models\PortfolioProfile;
use App\Models\Screener;
use App\Models\ScreenerRun;
use App\Models\ScreenerRunHit;
use App\Models\ScreenerVersion;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\StrategyScreener;
use App\Models\TradingRecommendation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\Artifacts\ArtifactBindingService;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\ReusableArtifactLifecycleService;
use App\Services\WatchlistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\MarksDailyDatasetPublished;
use Tests\TestCase;

/**
 * Integrated offline acceptance for the published Strategy -> Paper workflow.
 * Synthetic hits and Momentum-like bars prove orchestration/provenance only;
 * they do not qualify production Strategy rules or market-data behavior.
 */
class V5PaperPortfolioIntegratedAcceptanceTest extends TestCase
{
    use MarksDailyDatasetPublished;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

    }

    public function test_paper_clone_keeps_exact_screener_pin_through_strategy_rollback_and_pause(): void
    {
        Http::preventStrayRequests();
        $this->markDailyDatasetPublished();

        $user = User::factory()->create();
        $source = $this->defaultPortfolioFor($user);
        $watchlist = app(WatchlistService::class)->ensureDefaultWatchlist($source);
        $stock = Stock::query()->create([
            'symbol' => 'SYN'.strtoupper(Str::random(4)),
            'exchange' => 'NSE',
            'name' => 'Synthetic Momentum Co',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        WatchlistItem::query()->create([
            'profile_id' => $source->id,
            'watchlist_id' => $watchlist->id,
            'stock_id' => $stock->id,
            'note' => null,
        ]);
        $this->seedMomentumLikeBars($stock);

        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $bindings = app(ArtifactBindingService::class);
        $screenerV1 = $lifecycle->publish(
            $lifecycle->createDraft($user, ArtifactType::SCREENER, 'synthetic-momentum-gate', 'Synthetic Momentum Gate', $this->screenerEnvelope(40)),
            $user,
        );
        $sourceScreenerBinding = $bindings->bind($source, $screenerV1, $user, ['scope' => 'all_equities'], true);
        $strategyV1 = $lifecycle->publish(
            $lifecycle->createDraft($user, ArtifactType::STRATEGY, 'synthetic-momentum', 'Synthetic Momentum', $this->strategyEnvelope(14)),
            $user,
            [['kind' => 'uses_screener', 'artifact_version_id' => $screenerV1->id]],
        );
        $dependency = $strategyV1->fresh('dependencies.targetVersion.artifact')->dependencies->firstOrFail();
        $this->assertSame('uses_screener', $dependency->kind);
        $this->assertSame($screenerV1->id, (int) $dependency->target_artifact_version_id);
        $this->assertSame(ArtifactType::SCREENER, $dependency->targetVersion->artifact->artifact_type);
        $this->assertSame($screenerV1->artifact->slug, (string) $dependency->targetVersion->artifact->slug);
        $sourceStrategyBinding = $bindings->bind($source, $strategyV1, $user, ['allocation_pct' => 35], true);

        $sourceIdentity = [
            'type' => $source->fresh()->portfolio_type,
            'cash_transactions' => $source->transactions()->count(),
            'holdings' => $source->holdings()->count(),
            'recommendations' => TradingRecommendation::query()->where('profile_id', $source->id)->count(),
        ];
        $cloneResponse = $this->actingAs($user)->withProfileHeader($user, $source)
            ->postJson('/api/portfolios/'.$source->id.'/clone-as-paper', [
                'name' => 'Synthetic Paper Lab',
                'copy_holdings' => false,
                'starting_cash' => 250000,
                'simulation_price_method' => 'next_open',
            ])->assertCreated();
        $paper = PortfolioProfile::query()->findOrFail((int) $cloneResponse->json('data.id'));
        $paperScreenerBinding = ArtifactBinding::query()->where('profile_id', $paper->id)
            ->where('artifact_id', $screenerV1->artifact_id)->firstOrFail();
        $paperStrategyBinding = ArtifactBinding::query()->where('profile_id', $paper->id)
            ->where('artifact_id', $strategyV1->artifact_id)->firstOrFail();

        $this->assertSame(PortfolioProfile::TYPE_LIVE, $source->fresh()->portfolio_type);
        $this->assertSame($sourceIdentity, [
            'type' => $source->fresh()->portfolio_type,
            'cash_transactions' => $source->transactions()->count(),
            'holdings' => $source->holdings()->count(),
            'recommendations' => TradingRecommendation::query()->where('profile_id', $source->id)->count(),
        ]);
        $this->assertSame(PortfolioProfile::TYPE_PAPER, $paper->portfolio_type);
        $this->assertSame(PortfolioProfile::EXECUTION_MODE_MANUAL, $paper->executionMode());
        $this->assertSame($strategyV1->id, (int) $paperStrategyBinding->activeRevision->artifact_version_id);
        $this->assertSame(ArtifactBinding::STATUS_ENABLED, $paperStrategyBinding->status);
        $this->assertSame(TradingStrategy::STATUS_ACTIVE, TradingStrategy::query()
            ->where('profile_id', $paper->id)->where('reusable_artifact_id', $strategyV1->artifact_id)->value('status'));

        $paperScreener = Screener::query()->where('profile_id', $paper->id)
            ->where('reusable_artifact_id', $screenerV1->artifact_id)->firstOrFail();
        $runtimeScreenerV1 = ScreenerVersion::query()->where('screener_id', $paperScreener->id)
            ->where('metadata_json->reusable_artifact_version_id', $screenerV1->id)->firstOrFail();
        $strategyRuntimeV1 = TradingStrategy::query()->where('profile_id', $paper->id)
            ->where('reusable_artifact_id', $strategyV1->artifact_id)->with('activeVersion')->firstOrFail();
        $linkV1 = StrategyScreener::query()->where('strategy_version_id', $strategyRuntimeV1->active_version_id)->firstOrFail();
        $this->assertSame((int) $runtimeScreenerV1->id, (int) $linkV1->screener_version_id);
        $this->assertSame((int) $screenerV1->id, (int) $strategyV1->dependencies->first()->target_artifact_version_id);
        $this->assertFalse((bool) $paperScreenerBinding->activeRevision->settings_json['schedule_enabled']);
        $this->assertFalse((bool) $paperScreenerBinding->activeRevision->settings_json['telegram_enabled']);

        // Explicitly move the Paper binding to a new immutable Strategy/Screener pair, then roll it back.
        $screenerV2 = $lifecycle->publish(
            $lifecycle->createNextDraft($screenerV1, $user, '1.1.0', $this->screenerEnvelope(50)),
            $user,
        );
        $paperScreenerBinding = $bindings->upgrade($paperScreenerBinding, $screenerV2, $user, $paperScreenerBinding->lock_version);
        $strategyV2 = $lifecycle->publish(
            $lifecycle->createNextDraft($strategyV1, $user, '1.1.0', $this->strategyEnvelope(15)),
            $user,
            [['kind' => 'uses_screener', 'artifact_version_id' => $screenerV2->id]],
        );
        $paperStrategyBinding = $bindings->upgrade($paperStrategyBinding, $strategyV2, $user, $paperStrategyBinding->lock_version);
        $this->assertSame($strategyV2->id, (int) $paperStrategyBinding->activeRevision->artifact_version_id);

        $paperStrategyBinding = $bindings->upgrade(
            $paperStrategyBinding,
            $strategyV1,
            $user,
            $paperStrategyBinding->lock_version,
            null,
            'Synthetic acceptance rollback to the retained Strategy V1',
        );
        $strategyRuntimeV1->refresh();
        $linkV1->refresh();
        $this->assertSame($strategyV1->id, (int) $paperStrategyBinding->activeRevision->artifact_version_id);
        $this->assertSame((int) $runtimeScreenerV1->id, (int) $linkV1->screener_version_id);
        $this->assertSame(14, collect($strategyRuntimeV1->activeVersion->config_json['scoring_model'])->firstWhere('key', 'momentum_score')['parameters']['rsi_period']);

        // A synthetic, completed hit for the retained exact Screener pin lets the real pipeline execute locally.
        $run = ScreenerRun::query()->create([
            'screener_id' => $paperScreener->id,
            'screener_version_id' => $runtimeScreenerV1->id,
            'triggered_by' => 'synthetic_acceptance',
            'status' => 'completed',
            'started_at' => now(),
            'finished_at' => now(),
            'stats_json' => ['synthetic' => true, 'hit_count' => 1],
            'reusable_artifact_version_id' => $screenerV1->id,
            'artifact_binding_revision_id' => $paperScreenerBinding->revisions()->where('artifact_version_id', $screenerV1->id)->value('id'),
        ]);
        ScreenerRunHit::query()->create([
            'run_id' => $run->id,
            'stock_id' => $stock->id,
            'symbol' => $stock->symbol,
            'exchange' => $stock->exchange,
            'name' => $stock->name,
            'metrics_json' => ['synthetic_momentum_fixture' => true],
        ]);
        $this->mock(NotificationEngine::class)->shouldNotReceive('notifyRecommendations');

        $pipeline = app(DailyDecisionPipeline::class)->run($paper, ['notify' => true, 'review' => false]);
        $this->assertSame('completed', $pipeline['pipeline_run']->status);
        $this->assertGreaterThanOrEqual(1, $pipeline['stages']['recommendation']['count']);
        $this->assertSame(['skipped' => true, 'reason' => 'mode_manual'], $pipeline['stages']['broker_automatic']);
        $this->assertSame(['skipped' => true, 'reason' => 'paper_portfolio'], $pipeline['stages']['notification']);
        $recommendation = TradingRecommendation::query()->where('profile_id', $paper->id)->firstOrFail();
        $this->assertSame($strategyRuntimeV1->active_version_id, (int) $recommendation->strategy_version_id);
        $this->assertSame(0, $paper->transactions()->count());

        $this->withProfileHeader($user, $paper)
            ->postJson('/api/portfolios/'.$paper->id.'/simulation/pause')
            ->assertOk()
            ->assertJsonPath('data.state', PortfolioProfile::SIMULATION_PAUSED);
        $paused = app(DailyDecisionPipeline::class)->run($paper->fresh(), ['notify' => true, 'review' => true]);
        $this->assertSame(['skipped' => true, 'reason' => 'paper_simulation_paused'], $paused['stages']['decision']);
        $this->assertSame(['skipped' => true, 'reason' => 'paper_portfolio'], $paused['stages']['notification']);
        $this->assertSame(1, TradingRecommendation::query()->where('profile_id', $paper->id)->count());
        $this->assertSame(1, PaperSimulationEvent::query()->where('profile_id', $paper->id)->count());
        $this->assertSame(ArtifactBinding::STATUS_ENABLED, $sourceStrategyBinding->fresh()->status);
        $this->assertSame((int) $strategyV1->id, (int) $sourceStrategyBinding->fresh()->activeRevision->artifact_version_id);
        $this->assertSame((int) $screenerV1->id, (int) $sourceScreenerBinding->fresh()->activeRevision->artifact_version_id);

        Http::assertNothingSent();
    }

    /** @return array<string, mixed> */
    private function screenerEnvelope(float $minimumRsi): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'screener',
            'slug' => 'synthetic-momentum-gate',
            'name' => 'Synthetic Momentum Gate',
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => ['root' => [
                'type' => 'condition',
                'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
                'operator' => 'gte',
                'right' => ['type' => 'constant', 'value' => $minimumRsi],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function strategyEnvelope(int $rsiPeriod): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'strategy',
            'slug' => 'synthetic-momentum',
            'name' => 'Synthetic Momentum',
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'scoring_model' => [[
                    'key' => 'momentum_score',
                    'enabled' => true,
                    'weight' => 100,
                    'parameters' => ['rsi_period' => $rsiPeriod],
                ]],
                'eligibility_sources' => [['screener_slug' => 'synthetic-momentum-gate', 'enabled' => true]],
                'thresholds' => ['open_position' => 60],
            ],
        ];
    }

    private function seedMomentumLikeBars(Stock $stock): void
    {
        for ($index = 0; $index < 40; $index++) {
            $close = 80 + ($index * 0.6);
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => now()->subDays(50 - $index)->toDateString(),
                'open_price' => $close - 0.3,
                'high_price' => $close + 0.6,
                'low_price' => $close - 0.6,
                'close_price' => $close,
                'volume' => 50000 + ($index * 500),
                'data_source' => 'synthetic_test_fixture',
                'created_at' => now(),
            ]);
        }
        StockPrice::query()->create([
            'stock_id' => $stock->id,
            'price_date' => now()->subDay()->toDateString(),
            'open_price' => 102,
            'high_price' => 105,
            'low_price' => 100,
            'close_price' => 104,
            'volume' => 75000,
            'data_source' => 'synthetic_test_fixture',
            'created_at' => now(),
        ]);
    }
}
