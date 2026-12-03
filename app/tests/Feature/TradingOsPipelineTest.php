<?php

namespace Tests\Feature;

use App\Engines\Pipeline\DailyDecisionPipeline;
use App\Engines\Notification\NotificationEngine;
use App\Models\Holding;
use App\Models\PipelineRun;
use App\Models\PortfolioProfile;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\TradingRecommendation;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\Artifacts\ArtifactBindingService;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\ReusableArtifactLifecycleService;
use App\Services\WatchlistService;
use App\Support\TradingOsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\MarksDailyDatasetPublished;
use Tests\TestCase;

class TradingOsPipelineTest extends TestCase
{
    use MarksDailyDatasetPublished;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            TradingOsConfig::KEY_ENABLED => true,
            TradingOsConfig::KEY_EVALUATION.'.min_bars' => 15,
            TradingOsConfig::KEY_NOTIFICATION.'.notify_on_generate' => false,
            TradingOsConfig::KEY_DISCOVERY.'.include_screener_hits' => false,
            TradingOsConfig::KEY_DISCOVERY.'.include_patterns' => true,
        ]);
        $this->markDailyDatasetPublished();
    }

    public function test_pipeline_produces_ranked_recommendations(): void
    {
        [$user, $profile, $stock] = $this->seedWatchlistWithTrend();

        $result = app(DailyDecisionPipeline::class)->run($profile, [
            'notify' => false,
            'review' => true,
        ]);

        $this->assertSame('completed', $result['pipeline_run']->status);
        $this->assertTrue($result['stages']['publish_gate']['allowed'] ?? false);
        $this->assertGreaterThanOrEqual(1, $result['stages']['discovery']['candidates']);
        $this->assertGreaterThanOrEqual(1, $result['stages']['evaluation']['results']);
        $this->assertGreaterThanOrEqual(1, $result['stages']['recommendation']['count']);
        $this->assertNotEmpty($result['stages']['review']['report_id'] ?? null);

        $this->assertDatabaseHas('portfolio_tos_recommendations', [
            'profile_id' => $profile->id,
            'security_id' => $stock->id,
        ]);

        $rec = TradingRecommendation::query()
            ->where('profile_id', $profile->id)
            ->where('security_id', $stock->id)
            ->first();
        $this->assertNotNull($rec);
        $type = strtoupper((string) $rec->recommendation_type);
        if (in_array($type, ['HOLD_POSITION', 'HOLD', 'WATCH'], true)) {
            $this->assertSame('published', $rec->status);
            $this->assertFalse($rec->canBeReviewed());
            $this->assertFalse($rec->canCreateOrder());
        } else {
            $this->assertSame('pending_review', $rec->status);
            $this->assertTrue($rec->canBeReviewed());
            $this->assertNotEmpty($rec->market_opinion);
        }
    }

    public function test_v1_recommendations_api_and_manual_execution(): void
    {
        [$user, $profile, $stock] = $this->seedWatchlistWithTrend();

        app(DailyDecisionPipeline::class)->run($profile, [
            'notify' => false,
            'review' => false,
        ]);

        $this->actingAs($user);
        $this->withProfileHeader($user, $profile);

        $this->postJson('/api/cash/deposit', [
            'amount' => 100000,
            'reason' => 'Test seed capital',
        ])->assertCreated();

        $list = $this->getJson('/api/v1/recommendations');
        $list->assertOk();
        $list->assertJsonPath('success', true);
        $this->assertNotEmpty($list->json('data'));

        $recId = $list->json('data.0.id');
        TradingRecommendation::query()->whereKey($recId)->update([
            'recommendation_type' => 'OPEN_POSITION',
            'status' => 'pending_review',
            'reference_price' => 120,
            'suggested_allocation_amount' => 240,
            'execution_plan' => [
                'suggested_quantity' => 2,
                'suggested_investment_amount' => 240,
                'side' => 'buy',
            ],
        ]);

        $detail = $this->getJson('/api/v1/recommendations/'.$recId);
        $detail->assertOk();
        $detail->assertJsonPath('data.id', $recId);
        $this->assertArrayHasKey('evidence', $detail->json('data'));

        // Must approve before linking a transaction.
        $blocked = $this->postJson('/api/transactions', [
            'stock_id' => $stock->id,
            'type' => 'buy',
            'quantity' => 2,
            'price' => 120,
            'fees' => 1,
            'transaction_date' => now()->toDateString(),
            'recommendation_id' => $recId,
        ]);
        $blocked->assertStatus(422);

        $approve = $this->postJson('/api/v1/recommendations/'.$recId.'/review', [
            'decision' => 'approved',
            'notes' => 'Looks good',
        ]);
        $approve->assertOk();
        $approve->assertJsonPath('data.status', 'pending_execution');
        $approve->assertJsonPath('data.execution_status', 'pending');
        $this->assertDatabaseHas('portfolio_tos_recommendation_reviews', [
            'recommendation_id' => $recId,
            'decision' => 'approved',
            'user_id' => $user->id,
        ]);

        $cashSummary = $this->getJson('/api/cash?include_reservations=1');
        $cashSummary->assertOk();
        $this->assertGreaterThan(0, (float) $cashSummary->json('data.reserved_cash'));
        $this->assertTrue(collect($cashSummary->json('data.reservations'))->contains(
            fn ($r) => (int) $r['recommendation_id'] === (int) $recId
        ));
        $reservations = $this->getJson('/api/cash/reservations');
        $reservations->assertOk();
        $this->assertTrue(collect($reservations->json('data'))->contains(
            fn ($r) => (int) $r['recommendation_id'] === (int) $recId
        ));

        $pendingList = $this->getJson('/api/v1/recommendations/pending-execution');
        $pendingList->assertOk();
        $this->assertTrue(collect($pendingList->json('data'))->contains(fn ($r) => (int) $r['id'] === (int) $recId));

        $fill = $this->postJson('/api/transactions', [
            'stock_id' => $stock->id,
            'type' => 'buy',
            'quantity' => 2,
            'price' => 118.5,
            'fees' => 1,
            'transaction_date' => now()->toDateString(),
            'notes' => 'Actual broker fill',
            'recommendation_id' => $recId,
        ]);
        $fill->assertCreated();
        $this->assertSame('executed', $fill->json('tos.recommendation_status'));

        $this->assertDatabaseHas('portfolio_tos_recommendations', [
            'id' => $recId,
            'status' => 'executed',
        ]);
        $this->assertDatabaseHas('portfolio_transactions', [
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'type' => 'buy',
            'source' => 'recommendation',
            'recommendation_id' => $recId,
        ]);

        $dashboard = $this->getJson('/api/v1/review/dashboard');
        $dashboard->assertOk();
        $this->assertNotEmpty($dashboard->json('data.outcomes'));

        // Undo executed fill → back to pending_execution.
        $txId = \App\Models\Transaction::query()
            ->where('profile_id', $profile->id)
            ->where('stock_id', $stock->id)
            ->where('recommendation_id', $recId)
            ->orderByDesc('id')
            ->value('id');
        $this->assertNotNull($txId);
        $del = $this->deleteJson('/api/transactions/'.$txId);
        $del->assertOk();
        $this->assertTrue((bool) $del->json('tos.recommendation_reopened'));
        $this->assertDatabaseHas('portfolio_tos_recommendations', [
            'id' => $recId,
            'status' => 'pending_execution',
        ]);

        // Cancel execution.
        $cancel = $this->postJson('/api/v1/recommendations/'.$recId.'/cancel-execution', [
            'reason' => 'price_moved',
        ]);
        $cancel->assertOk();
        $cancel->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('portfolio_tos_recommendations', [
            'id' => $recId,
            'status' => 'cancelled',
            'cancellation_reason' => 'price_moved',
        ]);

        // Reopen cancelled → pending_review, then reject and reopen.
        $this->postJson('/api/v1/recommendations/'.$recId.'/reopen', ['notes' => 'Undo cancel'])->assertOk();
        $this->assertDatabaseHas('portfolio_tos_recommendations', ['id' => $recId, 'status' => 'pending_review']);
        $this->postJson('/api/v1/recommendations/'.$recId.'/review', ['decision' => 'rejected'])->assertOk();
        $reopen = $this->postJson('/api/v1/recommendations/'.$recId.'/reopen', ['notes' => 'Undo reject']);
        $reopen->assertOk();
        $reopen->assertJsonPath('data.status', 'pending_review');
    }

    public function test_order_cancel_lifecycle(): void
    {
        [$user, $profile, $stock] = $this->seedWatchlistWithTrend();
        app(DailyDecisionPipeline::class)->run($profile, ['notify' => false, 'review' => false]);

        $this->actingAs($user);
        $this->withProfileHeader($user, $profile);

        $this->postJson('/api/cash/deposit', [
            'amount' => 50000,
            'reason' => 'Test seed capital',
        ])->assertCreated();

        $recId = $this->getJson('/api/v1/recommendations')->json('data.0.id');
        TradingRecommendation::query()->whereKey($recId)->update([
            'recommendation_type' => 'OPEN_POSITION',
            'status' => 'pending_review',
            'reference_price' => 100,
            'suggested_allocation_amount' => 100,
            'execution_plan' => [
                'suggested_quantity' => 1,
                'suggested_investment_amount' => 100,
                'side' => 'buy',
            ],
        ]);
        $this->postJson('/api/v1/recommendations/'.$recId.'/review', ['decision' => 'accepted'])->assertOk();

        $pending = $this->postJson('/api/v1/orders', [
            'security_id' => $stock->id,
            'side' => 'buy',
            'quantity' => 1,
            'recommendation_id' => $recId,
            'execute_now' => false,
        ]);
        $pending->assertCreated();
        $orderId = $pending->json('data.order.id');

        $this->postJson('/api/v1/orders/'.$orderId.'/cancel')->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('portfolio_tos_orders', [
            'id' => $orderId,
            'status' => 'cancelled',
        ]);
    }

    public function test_evaluation_scores_are_deterministic(): void
    {
        [$user, $profile, $stock] = $this->seedWatchlistWithTrend();

        $pipeline = app(DailyDecisionPipeline::class);
        $a = $pipeline->run($profile, ['notify' => false, 'review' => false]);
        $scoreA = TradingRecommendation::query()
            ->where('profile_id', $profile->id)
            ->where('security_id', $stock->id)
            ->orderByDesc('id')
            ->value('confidence');

        // Cancel and regenerate via second pipeline run.
        $b = $pipeline->run($profile, ['notify' => false, 'review' => false]);
        $scoreB = TradingRecommendation::query()
            ->where('profile_id', $profile->id)
            ->where('security_id', $stock->id)
            ->orderByDesc('id')
            ->value('confidence');

        $this->assertNotNull($scoreA);
        $this->assertSame((string) $scoreA, (string) $scoreB);
        $this->assertSame('completed', $a['pipeline_run']->status);
        $this->assertSame('completed', $b['pipeline_run']->status);
    }

    public function test_pipeline_completed_emits_structured_event_context(): void
    {
        [, $profile] = $this->seedWatchlistWithTrend();

        $records = [];
        Log::listen(function ($event) use (&$records): void {
            $records[] = $event;
        });

        $result = app(DailyDecisionPipeline::class)->run($profile, [
            'notify' => false,
            'review' => false,
        ]);

        $this->assertSame('completed', $result['pipeline_run']->status);

        $match = collect($records)->first(function ($event) {
            $context = is_array($event->context ?? null) ? $event->context : [];

            return ($event->level ?? null) === 'info'
                && ($event->message ?? null) === 'Pipeline completed'
                && ($context['event'] ?? null) === 'pipeline.completed';
        });
        $this->assertNotNull($match, 'Expected pipeline.completed structured log event');
        $context = $match->context;
        $this->assertSame($profile->id, $context['profile_id'] ?? null);
        $this->assertSame($result['pipeline_run']->id, $context['pipeline_run_id'] ?? null);
        $this->assertArrayHasKey('dataset_version', $context);
        $this->assertArrayHasKey('discovery_run_id', $context);
        $this->assertArrayHasKey('recommendation_count', $context);
        $this->assertArrayHasKey('evaluation_run_id', $context);
        $encoded = json_encode($context);
        $this->assertStringNotContainsString('password', strtolower($encoded));
        $this->assertStringNotContainsString('authorization', strtolower($encoded));
    }

    public function test_paused_paper_skips_decision_stages_before_market_data_or_recommendations(): void
    {
        [, $profile] = $this->seedWatchlistWithTrend();
        $profile->forceFill([
            'portfolio_type' => PortfolioProfile::TYPE_PAPER,
            'simulation_state' => PortfolioProfile::SIMULATION_PAUSED,
        ])->save();

        $result = app(DailyDecisionPipeline::class)->run($profile, ['notify' => true, 'review' => true]);

        $this->assertSame('completed', $result['pipeline_run']->status);
        $this->assertSame(['skipped' => true, 'reason' => 'paper_simulation_paused'], $result['stages']['decision']);
        $this->assertSame(['skipped' => true, 'reason' => 'paper_portfolio'], $result['stages']['notification']);
        $this->assertArrayNotHasKey('data_status', $result['stages']);
        $this->assertArrayNotHasKey('discovery', $result['stages']);
        $this->assertArrayNotHasKey('evaluation', $result['stages']);
        $this->assertArrayNotHasKey('recommendation', $result['stages']);
        $this->assertSame(1, PipelineRun::query()->where('profile_id', $profile->id)->count());
        $this->assertSame(0, TradingRecommendation::query()->where('profile_id', $profile->id)->count());
    }

    public function test_paper_recommendation_pipeline_suppresses_external_recommendation_notifications(): void
    {
        [, $profile] = $this->seedWatchlistWithTrend();
        $profile->forceFill([
            'portfolio_type' => PortfolioProfile::TYPE_PAPER,
            'simulation_state' => PortfolioProfile::SIMULATION_ACTIVE,
        ])->save();
        $owner = $profile->user;
        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $strategyVersion = $lifecycle->publish(
            $lifecycle->createDraft($owner, ArtifactType::STRATEGY, 'paper-notification-strategy', 'Paper Notification Strategy', $this->paperStrategyEnvelope()),
            $owner,
        );
        app(ArtifactBindingService::class)->bind($profile, $strategyVersion, $owner, ['allocation_pct' => 35], true);
        $this->mock(NotificationEngine::class)->shouldNotReceive('notifyRecommendations');

        $result = app(DailyDecisionPipeline::class)->run($profile, ['notify' => true, 'review' => false]);

        $this->assertSame('completed', $result['pipeline_run']->status);
        $this->assertTrue($result['stages']['recommendation']['count'] >= 1);
        $this->assertSame(['skipped' => true, 'reason' => 'paper_portfolio'], $result['stages']['notification']);
        $this->assertGreaterThan(0, TradingRecommendation::query()->where('profile_id', $profile->id)->count());
    }

    /**
     * @return array{0: User, 1: \App\Models\PortfolioProfile, 2: Stock}
     */
    protected function seedWatchlistWithTrend(): array
    {
        $user = User::query()->create([
            'name' => 'TOS User',
            'email' => 'tos-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);
        $watchlist = app(WatchlistService::class)->ensureDefaultWatchlist($profile);

        $stock = Stock::query()->create([
            'symbol' => 'T'.strtoupper(Str::random(4)),
            'exchange' => 'NSE',
            'name' => 'TOS Trend Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);

        WatchlistItem::query()->create([
            'profile_id' => $profile->id,
            'watchlist_id' => $watchlist->id,
            'stock_id' => $stock->id,
            'note' => null,
        ]);

        Holding::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'quantity' => 5,
            'avg_buy_price' => 100,
            'invested_amount' => 500,
            'updated_at' => now(),
        ]);

        $this->seedUptrendWithHammer($stock);

        return [$user, $profile, $stock];
    }

    protected function seedUptrendWithHammer(Stock $stock): void
    {
        // Enough history for evaluation indicators, then a known hammer setup.
        $start = 80.0;
        for ($i = 0; $i < 40; $i++) {
            $close = $start + ($i * 0.5);
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => now()->subDays(50 - $i)->toDateString(),
                'open_price' => $close - 0.3,
                'high_price' => $close + 0.6,
                'low_price' => $close - 0.6,
                'close_price' => $close,
                'volume' => 50000 + ($i * 500),
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }

        $base = 120.0;
        for ($i = 0; $i < 8; $i++) {
            $close = $base - ($i * 2);
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => now()->subDays(9 - $i)->toDateString(),
                'open_price' => $close + 1,
                'high_price' => $close + 2,
                'low_price' => $close - 2,
                'close_price' => $close,
                'volume' => 1000,
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }

        StockPrice::query()->create([
            'stock_id' => $stock->id,
            'price_date' => now()->subDay()->toDateString(),
            'open_price' => 102,
            'high_price' => 103,
            'low_price' => 94,
            'close_price' => 103,
            'volume' => 1000,
            'data_source' => 'test',
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function paperStrategyEnvelope(): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'strategy',
            'slug' => 'paper-notification-strategy',
            'name' => 'Paper Notification Strategy',
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'scoring_model' => [[
                    'key' => 'momentum_score',
                    'enabled' => true,
                    'weight' => 100,
                    'parameters' => ['rsi_period' => 14],
                ]],
                'eligibility_sources' => [],
                'thresholds' => ['open_position' => 60],
            ],
        ];
    }
}
