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
use App\Services\Artifacts\DefinitionHasher;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\ReusableArtifactLifecycleService;
use App\Services\StrategyConfigurationService;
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

    public function test_paused_clone_projects_exact_prospective_screener_pin_and_preserves_full_strategy_config(): void
    {
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $source = $this->defaultPortfolioFor($user);
        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $bindings = app(ArtifactBindingService::class);

        $screenerV1 = $lifecycle->publish(
            $lifecycle->createDraft($user, ArtifactType::SCREENER, 'prospective-pin', 'Prospective Pin', $this->screenerEnvelope(40, 'all_equities')),
            $user,
        );
        $sourceScreenerBinding = $bindings->bind($source, $screenerV1, $user, ['scope' => 'all_equities'], true);
        $sourceScreener = Screener::query()->where('profile_id', $source->id)
            ->where('reusable_artifact_id', $screenerV1->artifact_id)->sole();
        $screenerV2 = $lifecycle->publish(
            $lifecycle->createNextDraft($screenerV1, $user, '1.1.0', $this->screenerEnvelope(55, 'index', 'NIFTY50')),
            $user,
        );
        $sourceScreenerBinding = $bindings->upgrade(
            $sourceScreenerBinding,
            $screenerV2,
            $user,
            $sourceScreenerBinding->lock_version,
            ['scope' => 'index', 'index_symbol' => 'NIFTY50'],
        );
        $sourceCurrentSnapshotId = (int) ScreenerVersion::query()->where('screener_id', $sourceScreener->id)
            ->where('metadata_json->reusable_artifact_version_id', $screenerV2->id)->firstOrFail()->id;

        $strategyEnvelope = $this->strategyEnvelope(14);
        $strategyEnvelope['definition']['eligibility_sources'][0]['screener_slug'] = 'prospective-pin';
        $strategyEnvelope['definition']['scoring_model'][0]['weight'] = 96;
        $strategyEnvelope['definition']['scoring_model'][] = [
            'key' => 'sector_strength',
            'enabled' => true,
            'weight' => 4,
            'minimum' => 60,
            'maximum' => null,
            'parameters' => [],
        ];
        $strategyV1 = $lifecycle->publish(
            $lifecycle->createDraft($user, ArtifactType::STRATEGY, 'prospective-strategy', 'Prospective Strategy', $strategyEnvelope),
            $user,
            [['kind' => 'uses_screener', 'artifact_version_id' => $screenerV1->id]],
        );
        $sourceStrategyBinding = $bindings->bind($source, $strategyV1, $user, ['allocation_pct' => 35], true);
        $sourceStrategy = TradingStrategy::query()->where('profile_id', $source->id)
            ->where('reusable_artifact_id', $strategyV1->artifact_id)->with('activeVersion')->sole();
        $sourceStrategyVersion = $sourceStrategy->activeVersion;
        $sourceLink = StrategyScreener::query()->where('strategy_version_id', $sourceStrategyVersion->id)->sole();
        $sourcePinnedSnapshot = ScreenerVersion::query()->findOrFail($sourceLink->screener_version_id);

        // The current local Screener is V2, but supported Strategy projection
        // creates and pins the exact older immutable V1 dependency snapshot.
        $this->assertNotSame($sourceCurrentSnapshotId, (int) $sourcePinnedSnapshot->id);
        $this->assertSame($screenerV1->id, (int) $sourcePinnedSnapshot->metadata_json['reusable_artifact_version_id']);
        $this->assertSame($screenerV1->id, (int) $strategyV1->dependencies()->sole()->target_artifact_version_id);

        $sourceState = [
            'screener_binding' => [
                'id' => $sourceScreenerBinding->id,
                'active_revision_id' => $sourceScreenerBinding->active_revision_id,
                'artifact_version_id' => $sourceScreenerBinding->activeRevision->artifact_version_id,
            ],
            'strategy_binding' => [
                'id' => $sourceStrategyBinding->id,
                'active_revision_id' => $sourceStrategyBinding->active_revision_id,
                'artifact_version_id' => $sourceStrategyBinding->activeRevision->artifact_version_id,
            ],
            'strategy' => [
                'id' => $sourceStrategy->id,
                'active_version_id' => $sourceStrategy->active_version_id,
                'config' => $sourceStrategyVersion->config_json,
                'hash' => $sourceStrategyVersion->definition_hash,
                'status' => $sourceStrategyVersion->status,
            ],
            'screener' => [
                'id' => $sourceScreener->fresh()->id,
                'artifact_version' => $sourceScreener->fresh()->artifact_version,
                'definition_hash' => $sourceScreener->fresh()->definition_hash,
            ],
            'screener_versions' => ScreenerVersion::query()->where('screener_id', $sourceScreener->id)
                ->orderBy('id')->get(['id', 'version', 'definition_hash', 'metadata_json', 'definition_json'])->toArray(),
            'immutable_artifact_versions' => [
                $screenerV1->id => $screenerV1->fresh()->content_json,
                $screenerV2->id => $screenerV2->fresh()->content_json,
                $strategyV1->id => $strategyV1->fresh()->content_json,
            ],
        ];

        $response = $this->actingAs($user)->withProfileHeader($user, $source)
            ->postJson('/api/portfolios/'.$source->id.'/clone-as-paper', [
                'name' => 'Prospective Paused Clone',
                'copy_holdings' => false,
                'starting_cash' => 25000,
                'simulation_price_method' => 'next_open',
                'initially_paused' => true,
            ])->assertCreated()
            ->assertJsonPath('data.simulation_state', PortfolioProfile::SIMULATION_PAUSED)
            ->assertJsonPath('data.simulation_evidence.initial_simulation_state', PortfolioProfile::SIMULATION_PAUSED);
        $paper = PortfolioProfile::query()->findOrFail((int) $response->json('data.id'));
        $paperTransactionCount = $paper->transactions()->count();
        $immediateAttempt = app(\App\Services\Simulation\PaperSimulationProcessor::class)
            ->process($paper->fresh(), now()->toDateString());
        $this->assertSame('paused', $immediateAttempt['status']);
        $this->assertSame(0, $immediateAttempt['processed_sessions']);
        $this->assertNull($paper->fresh()->simulation_checkpoint_date);
        $this->assertSame($paperTransactionCount, $paper->transactions()->count());

        $paperScreenerBinding = ArtifactBinding::query()->where('profile_id', $paper->id)
            ->where('artifact_id', $screenerV1->artifact_id)->sole();
        $paperStrategyBinding = ArtifactBinding::query()->where('profile_id', $paper->id)
            ->where('artifact_id', $strategyV1->artifact_id)->sole();
        $paperScreener = Screener::query()->where('profile_id', $paper->id)
            ->where('reusable_artifact_id', $screenerV1->artifact_id)->sole();
        $paperCurrentSnapshot = ScreenerVersion::query()->where('screener_id', $paperScreener->id)
            ->where('metadata_json->reusable_artifact_version_id', $screenerV2->id)->firstOrFail();
        $paperCurrentSnapshotId = (int) $paperCurrentSnapshot->id;
        $paperStrategy = TradingStrategy::query()->where('profile_id', $paper->id)
            ->where('reusable_artifact_id', $strategyV1->artifact_id)->with('activeVersion')->sole();
        $paperStrategyVersion = $paperStrategy->activeVersion;
        $paperLink = StrategyScreener::query()->where('strategy_version_id', $paperStrategyVersion->id)->sole();
        $paperPinnedSnapshot = ScreenerVersion::query()->findOrFail($paperLink->screener_version_id);

        $this->assertSame($screenerV2->id, (int) $paperScreenerBinding->activeRevision->artifact_version_id);
        $this->assertSame($strategyV1->id, (int) $paperStrategyBinding->activeRevision->artifact_version_id);
        $this->assertSame((int) $paperCurrentSnapshot->version, (int) $paperScreener->artifact_version);
        $this->assertSame($sourceScreener->fresh()->definition_hash, $paperScreener->definition_hash);
        $this->assertNotSame($paperCurrentSnapshotId, (int) $paperPinnedSnapshot->id);
        $this->assertNotSame($sourcePinnedSnapshot->id, $paperPinnedSnapshot->id);
        $this->assertSame($screenerV1->id, (int) $paperPinnedSnapshot->metadata_json['reusable_artifact_version_id']);
        $this->assertSame($sourcePinnedSnapshot->definition_hash, $paperPinnedSnapshot->definition_hash);
        $this->assertSame('all_equities', $paperPinnedSnapshot->scope);
        $this->assertNull($paperPinnedSnapshot->index_symbol);
        $this->assertNull($paperPinnedSnapshot->watchlist_id);
        $this->assertSame(DefinitionHasher::hash([
            'definition' => $paperPinnedSnapshot->definition_json,
            'scope' => 'all_equities',
            'watchlist_id' => null,
            'index_symbol' => null,
        ]), $paperPinnedSnapshot->definition_hash);
        $this->assertSame($strategyV1->definition_hash, $paperStrategyVersion->definition_hash);

        // The whole persisted normalized config must match. Only the two
        // expected Portfolio-local Screener identities differ on a clone.
        $expectedCloneConfig = $sourceStrategyVersion->config_json;
        $expectedCloneConfig['eligibility_sources'][0]['screener_id'] = (int) $paperScreener->id;
        $expectedCloneConfig['eligibility_sources'][0]['screener_version_id'] = (int) $paperPinnedSnapshot->id;
        $this->assertSame($expectedCloneConfig, $paperStrategyVersion->config_json);

        $scoringRows = collect($paperStrategyVersion->config_json['scoring_model']);
        $sector = $scoringRows->firstWhere('key', 'sector_strength');
        $sourceSector = collect($sourceStrategyVersion->config_json['scoring_model'])->firstWhere('key', 'sector_strength');
        $this->assertSame(true, $sector['enabled']);
        $this->assertSame($sourceSector['weight'], $sector['weight']);
        $this->assertSame($sourceSector['minimum'], $sector['minimum']);
        $score = app(StrategyConfigurationService::class)->score([
            'momentum_score' => 100,
            'sector_strength' => 50,
        ], $paperStrategyVersion->config_json);
        $sectorBreakdown = collect($score['breakdown'])->firstWhere('key', 'sector_strength');
        $this->assertSame(50.0, $sectorBreakdown['value']);
        $this->assertSame((float) $sourceSector['weight'], $sectorBreakdown['weight']);
        $this->assertSame(0.0, $sectorBreakdown['contribution']);
        $this->assertTrue($sectorBreakdown['gated']);

        $this->assertSame($sourceState['screener_binding'], [
            'id' => $sourceScreenerBinding->fresh()->id,
            'active_revision_id' => $sourceScreenerBinding->fresh()->active_revision_id,
            'artifact_version_id' => $sourceScreenerBinding->fresh('activeRevision')->activeRevision->artifact_version_id,
        ]);
        $this->assertSame($sourceState['strategy_binding'], [
            'id' => $sourceStrategyBinding->fresh()->id,
            'active_revision_id' => $sourceStrategyBinding->fresh()->active_revision_id,
            'artifact_version_id' => $sourceStrategyBinding->fresh('activeRevision')->activeRevision->artifact_version_id,
        ]);
        $this->assertSame($sourceState['strategy'], [
            'id' => $sourceStrategy->fresh()->id,
            'active_version_id' => $sourceStrategy->fresh()->active_version_id,
            'config' => $sourceStrategyVersion->fresh()->config_json,
            'hash' => $sourceStrategyVersion->fresh()->definition_hash,
            'status' => $sourceStrategyVersion->fresh()->status,
        ]);
        $this->assertSame($sourceState['screener'], [
            'id' => $sourceScreener->fresh()->id,
            'artifact_version' => $sourceScreener->fresh()->artifact_version,
            'definition_hash' => $sourceScreener->fresh()->definition_hash,
        ]);
        $this->assertSame($sourceState['screener_versions'], ScreenerVersion::query()->where('screener_id', $sourceScreener->id)
            ->orderBy('id')->get(['id', 'version', 'definition_hash', 'metadata_json', 'definition_json'])->toArray());
        $this->assertSame($sourceState['immutable_artifact_versions'], [
            $screenerV1->id => $screenerV1->fresh()->content_json,
            $screenerV2->id => $screenerV2->fresh()->content_json,
            $strategyV1->id => $strategyV1->fresh()->content_json,
        ]);

        // A projected historical dependency may have a larger row number than
        // the current semantic version. A later ordinary update must allocate
        // above every immutable snapshot and preserve the exact dependency row.
        $dependencySnapshot = $paperPinnedSnapshot->fresh()->toArray();
        $editedDefinition = $paperScreener->definition_json;
        $editedDefinition['root']['right']['value'] = 56;
        $versioning = app(\App\Services\Screener\ScreenerVersioningService::class);
        $ordinaryProjection = $paperScreener->fresh();
        $priorHash = $ordinaryProjection->definition_hash;
        $ordinaryProjection->forceFill(['definition_json' => $editedDefinition])->save();
        $versioning->afterUpdate($ordinaryProjection->fresh(), $priorHash, 'Synthetic ordinary semantic update');
        $paperScreener->refresh();
        $ordinaryVersion = ScreenerVersion::query()->where('screener_id', $paperScreener->id)
            ->where('version', $paperScreener->artifact_version)->sole();
        $this->assertGreaterThan((int) $paperPinnedSnapshot->version, (int) $ordinaryVersion->version);
        $this->assertSame($dependencySnapshot, $paperPinnedSnapshot->fresh()->toArray());
        $this->assertSame('all_equities', $paperPinnedSnapshot->fresh()->scope);
        $this->assertNull($paperPinnedSnapshot->fresh()->index_symbol);
    }

    public function test_strategy_projection_rejects_missing_or_conflicting_immutable_screener_scope_evidence(): void
    {
        Http::preventStrayRequests();

        foreach (['missing', 'conflicting'] as $case) {
            $user = User::factory()->create();
            $profile = $this->defaultPortfolioFor($user);
            $screenerEnvelope = $this->screenerEnvelope(40);
            if ($case === 'missing') {
                unset(
                    $screenerEnvelope['metadata']['universe'],
                    $screenerEnvelope['metadata']['suggested_binding_settings'],
                );
            } else {
                $screenerEnvelope['metadata']['universe'] = 'index';
                $screenerEnvelope['metadata']['suggested_binding_settings']['scope'] = 'all_equities';
            }

            $lifecycle = app(ReusableArtifactLifecycleService::class);
            $screenerVersion = $lifecycle->publish(
                $lifecycle->createDraft(
                    $user,
                    ArtifactType::SCREENER,
                    'scope-evidence-'.$case,
                    'Scope Evidence '.ucfirst($case),
                    $screenerEnvelope,
                ),
                $user,
            );
            app(ArtifactBindingService::class)->bind($profile, $screenerVersion, $user, ['scope' => 'all_equities'], true);
            // Model the cloned Portfolio case: the local projection has its
            // current binding, while no runtime snapshot exists for this older
            // exact dependency.
            ScreenerVersion::query()->where('screener_id', Screener::query()
                ->where('profile_id', $profile->id)->where('reusable_artifact_id', $screenerVersion->artifact_id)->value('id'))
                ->where('metadata_json->reusable_artifact_version_id', $screenerVersion->id)->delete();

            $strategyEnvelope = $this->strategyEnvelope(14);
            $strategyEnvelope['slug'] = 'scope-evidence-strategy-'.$case;
            $strategyEnvelope['definition']['eligibility_sources'][0]['screener_slug'] = 'scope-evidence-'.$case;
            $strategyVersion = $lifecycle->publish(
                $lifecycle->createDraft(
                    $user,
                    ArtifactType::STRATEGY,
                    'scope-evidence-strategy-'.$case,
                    'Scope Evidence Strategy '.ucfirst($case),
                    $strategyEnvelope,
                ),
                $user,
                [['kind' => 'uses_screener', 'artifact_version_id' => $screenerVersion->id]],
            );
            $runtimeSnapshotCount = ScreenerVersion::query()->where('screener_id', Screener::query()
                ->where('profile_id', $profile->id)->where('reusable_artifact_id', $screenerVersion->artifact_id)->value('id'))->count();

            try {
                app(ArtifactBindingService::class)->bind($profile, $strategyVersion, $user, [], true);
                $this->fail("Expected {$case} immutable Screener scope evidence to fail closed.");
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('immutable', strtolower($exception->getMessage()));
                $this->assertFalse(ArtifactBinding::query()->where('profile_id', $profile->id)
                    ->where('artifact_id', $strategyVersion->artifact_id)->exists());
                $this->assertSame($runtimeSnapshotCount, ScreenerVersion::query()->where('screener_id', Screener::query()
                    ->where('profile_id', $profile->id)->where('reusable_artifact_id', $screenerVersion->artifact_id)->value('id'))->count());
            }
        }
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
            'triggered_by' => 'manual',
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
    private function screenerEnvelope(float $minimumRsi, string $universe = 'all_equities', ?string $indexSymbol = null): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'screener',
            'slug' => 'synthetic-momentum-gate',
            'name' => 'Synthetic Momentum Gate',
            'metadata' => [
                'scope' => 'account',
                'status' => 'draft',
                'origin' => 'user',
                'universe' => $universe,
                'suggested_binding_settings' => [
                    'scope' => $universe,
                    'watchlist_id' => null,
                    'index_symbol' => $indexSymbol,
                ],
            ],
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
