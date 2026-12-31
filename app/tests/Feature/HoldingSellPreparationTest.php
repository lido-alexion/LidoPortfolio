<?php

namespace Tests\Feature;

use App\Models\CorporateAction;
use App\Models\Holding;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashManagementService;
use App\Services\CorporateActionService;
use App\Services\HoldingsCalculationService;
use App\Services\HoldingSellVenueService;
use App\Services\PortfolioSnapshotRebuildService;
use App\Services\TransactionWriteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HoldingSellPreparationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_split_adjusted_original_buys_and_manual_buys_retain_venue_on_read_only_gets(): void
    {
        [$user, $profile, $stock, $holding] = $this->fixture();
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/mbapl-like-split-venue.json'), true, 512, JSON_THROW_ON_ERROR);
        $stock->update($fixture['stock']);
        $expectedMetadata = $fixture['metadata'];
        $originals = collect();
        foreach ($expectedMetadata['adjustments'] as $index => &$adjustment) {
            $row = $fixture['transactions'][$index];
            unset($row['id']);
            $purchase = $this->trade($holding, 'buy', $adjustment['old_quantity'], 'NSE');
            $purchase->update(array_merge($row, [
                'quantity' => $adjustment['old_quantity'], 'price' => $adjustment['old_price'],
            ]));
            $adjustment['transaction_id'] = $purchase->id;
            $originals->push($purchase);
        }
        unset($adjustment);
        app(CorporateActionService::class)->apply($profile, $stock, $fixture['action']);
        $action = CorporateAction::query()->findOrFail($originals->first()->fresh()->corporate_action_id);
        // Verify the sanitized fixture against the actual split metadata writer.
        $this->assertEquals($expectedMetadata, array_intersect_key($action->metadata, $expectedMetadata));
        foreach ($originals as $index => $purchase) {
            $purchase->refresh();
            $this->assertSame($action->id, $purchase->corporate_action_id);
            $this->assertSame(Transaction::SOURCE_OTHER, $purchase->source);
            $this->assertSame('NSE', $purchase->execution_exchange);
            $this->assertEquals($fixture['transactions'][$index]['quantity'], $purchase->quantity);
            $this->assertEquals($fixture['transactions'][$index]['price'], $purchase->price);
        }
        $this->assertEquals([285, 355, 440], $originals->pluck('quantity')->all());
        foreach (array_slice($fixture['transactions'], 3) as $row) {
            unset($row['id']);
            $this->trade($holding, 'buy', $row['quantity'], 'NSE')->update($row);
        }
        app(HoldingsCalculationService::class)->recalculateForProfileStock($profile, $stock);
        $before = Transaction::query()->orderBy('id')->get()->toArray();
        $this->assertCount(5, $before);
        $this->actingAs($user)->withHeader('X-Portfolio-Id', (string) $profile->id);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        for ($i = 0; $i < 2; $i++) {
            $this->getJson('/api/holdings')->assertOk()
                ->assertJsonPath('data.0.sell_venue', ['status' => 'known', 'execution_exchange' => 'NSE']);
            $this->getJson('/api/transactions?scope=open')->assertOk();
        }
        $this->assertSame([], $writes, implode("\n", $writes));
        $this->assertSame($before, Transaction::query()->orderBy('id')->get()->toArray());
        $this->assertEquals(1130, $holding->fresh()->quantity);
    }

    #[DataProvider('adjustedPurchaseVenues')]
    public function test_adjusted_purchase_evidence_preserves_known_mixed_and_unknown_results(
        string $source, ?string $venue, string $status, ?string $expectedVenue,
    ): void {
        [, $profile, $stock, $holding] = $this->fixture();
        $this->trade($holding, 'buy', 2.5, 'NSE');
        $this->trade($holding, 'buy', 2.5, $venue)->update(['source' => $source]);
        app(CorporateActionService::class)->apply($profile, $stock, [
            'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-02-01',
        ]);
        $service = app(HoldingSellVenueService::class);
        $this->assertSame(['status' => $status, 'execution_exchange' => $expectedVenue], $service->forHolding($holding));
        $sale = $this->trade($holding, 'sell', 3, 'NSE');
        $holding->quantity = 7;
        $this->assertSame(['status' => $status, 'execution_exchange' => $expectedVenue], $service->forHolding($holding));
        // FIFO removes the first NSE lot; only the second adjusted purchase remains.
        $sale->update(['quantity' => 5]);
        $holding->quantity = 5;
        $known = ! in_array($source, [Transaction::SOURCE_SPLIT, Transaction::SOURCE_BONUS], true)
            && in_array($venue, ['NSE', 'BSE'], true);
        $this->assertSame([
            'status' => $known ? 'known' : 'unknown', 'execution_exchange' => $known ? $venue : null,
        ], $service->forHolding($holding));
        $holding->quantity = 6;
        $this->assertSame(['status' => 'unknown', 'execution_exchange' => null], $service->forHolding($holding));
    }

    public static function adjustedPurchaseVenues(): array
    {
        return [
            'other NSE' => [Transaction::SOURCE_OTHER, 'NSE', 'known', 'NSE'],
            'other BSE' => [Transaction::SOURCE_OTHER, 'BSE', 'mixed', null],
            'manual NSE' => [Transaction::SOURCE_MANUAL, 'NSE', 'known', 'NSE'],
            'manual BSE' => [Transaction::SOURCE_MANUAL, 'BSE', 'mixed', null],
            'recommendation BSE' => [Transaction::SOURCE_RECOMMENDATION, 'BSE', 'mixed', null],
            'empty venue' => [Transaction::SOURCE_OTHER, '', 'unknown', null],
            // Unknown historical venue within the persisted VARCHAR(3) contract.
            'invalid venue' => [Transaction::SOURCE_OTHER, 'XXX', 'unknown', null],
            'synthetic split NSE' => [Transaction::SOURCE_SPLIT, 'NSE', 'unknown', null],
            'synthetic split BSE' => [Transaction::SOURCE_SPLIT, 'BSE', 'unknown', null],
            'synthetic bonus NSE' => [Transaction::SOURCE_BONUS, 'NSE', 'unknown', null],
            'synthetic bonus BSE' => [Transaction::SOURCE_BONUS, 'BSE', 'unknown', null],
        ];
    }

    public function test_generated_bonus_shares_remain_unknown_even_with_a_recorded_venue(): void
    {
        [, $profile, $stock, $holding] = $this->fixture();
        $this->trade($holding, 'buy', 10, 'NSE');
        $result = app(CorporateActionService::class)->apply($profile, $stock, [
            'action_type' => 'bonus', 'ratio_from' => 1, 'ratio_to' => 1, 'ex_date' => '2026-02-01',
        ]);
        $bonus = Transaction::query()->where('source', Transaction::SOURCE_BONUS)->sole();
        $this->assertNotNull($bonus->corporate_action_id);
        $bonus->update(['execution_exchange' => 'NSE']);
        $this->assertSame(['status' => 'unknown', 'execution_exchange' => null],
            app(HoldingSellVenueService::class)->forHolding($result['holding']));
    }

    #[DataProvider('editedBonusHistories')]
    public function test_edited_generated_bonus_cannot_become_purchase_evidence(string $history): void
    {
        [$user, $profile, $stock, $holding] = $this->fixture();
        app(CashManagementService::class)->deposit($profile, 10000, 'test', $user);
        // Snapshot rebuilding is independent of venue provenance; repeated SQLite
        // rebuilds hit an existing date-key uniqueness issue. Keep ledger writes real.
        $this->mock(PortfolioSnapshotRebuildService::class)
            ->shouldReceive('rebuildAfterTransactionChange')->andReturn([]);
        $this->trade($holding, 'buy', 10, 'NSE');
        $actions = app(CorporateActionService::class);
        $actions->apply($profile, $stock, [
            'action_type' => 'bonus', 'ratio_from' => 1, 'ratio_to' => 1, 'ex_date' => '2026-02-01',
        ]);
        $bonus = Transaction::query()->where('source', Transaction::SOURCE_BONUS)->sole();
        $bonusActionId = $bonus->corporate_action_id;
        $split = fn () => $actions->apply($profile, $stock, [
            'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-03-01',
        ]);
        if ($history === 'edit after split') {
            $split();
            $bonus->refresh();
        }
        if ($history !== 'unedited bonus then split') {
            app(TransactionWriteService::class)->update($profile, $bonus, $stock, [
                'type' => 'buy', 'quantity' => (float) $bonus->quantity, 'price' => 100,
                'transaction_date' => '2026-01-01', 'source' => Transaction::SOURCE_MANUAL,
                'execution_exchange' => 'NSE', 'notes' => 'Edited through supported write path',
            ]);
            $bonus->refresh();
            $this->assertSame(Transaction::SOURCE_MANUAL, $bonus->source);
            $this->assertSame('NSE', $bonus->execution_exchange);
            $this->assertEquals(100, $bonus->price);
        }
        if ($history !== 'edit after split') {
            $this->assertSame($bonusActionId, $bonus->corporate_action_id);
        }
        if (in_array($history, ['edit before split', 'unedited bonus then split'], true)) {
            $split();
        }
        if ($history !== 'no split') {
            $actions->apply($profile, $stock, [
                'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-04-01',
            ]);
            $this->assertNotEquals($bonusActionId, $bonus->fresh()->corporate_action_id);
        }
        $this->assertSame(['status' => 'unknown', 'execution_exchange' => null],
            app(HoldingSellVenueService::class)->forHolding($holding->fresh()));
    }

    public function test_stock_moved_edited_bonus_stays_unknown_after_destination_splits(): void
    {
        [$user, $profile, $stock, $holding] = $this->fixture();
        app(CashManagementService::class)->deposit($profile, 10000, 'test', $user);
        $this->mock(PortfolioSnapshotRebuildService::class)
            ->shouldReceive('rebuildAfterTransactionChange')->andReturn([]);
        $this->trade($holding, 'buy', 10, 'NSE');
        $actions = app(CorporateActionService::class);
        $actions->apply($profile, $stock, [
            'action_type' => 'bonus', 'ratio_from' => 1, 'ratio_to' => 1, 'ex_date' => '2026-02-01',
        ]);
        $bonus = Transaction::query()->where('source', Transaction::SOURCE_BONUS)->sole();
        $bonusActionId = $bonus->corporate_action_id;
        $destination = Stock::create(['symbol' => 'MOVED', 'name' => 'Synthetic destination', 'exchange' => 'NSE']);
        app(TransactionWriteService::class)->update($profile, $bonus, $destination, [
            'type' => 'buy', 'quantity' => 10, 'price' => 100,
            'transaction_date' => '2026-01-01', 'source' => Transaction::SOURCE_MANUAL,
            'execution_exchange' => 'NSE',
        ]);
        $bonus->refresh();
        $this->assertSame($destination->id, $bonus->stock_id);
        $this->assertSame(Transaction::SOURCE_MANUAL, $bonus->source);
        $this->assertSame($bonusActionId, $bonus->corporate_action_id);
        foreach (['2026-03-01', '2026-04-01'] as $exDate) {
            $result = $actions->apply($profile, $destination, [
                'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => $exDate,
            ]);
            $bonus->refresh();
            $this->assertNotEquals($bonusActionId, $bonus->corporate_action_id);
            $this->assertGreaterThan(0, $bonus->price);
            $this->assertSame('NSE', $bonus->execution_exchange);
            $this->assertSame(['status' => 'unknown', 'execution_exchange' => null],
                app(HoldingSellVenueService::class)->forHolding($result['holding']));
        }
    }

    public static function editedBonusHistories(): array
    {
        return [
            'bonus only' => ['no split'],
            'unedited bonus then repeated splits' => ['unedited bonus then split'],
            'bonus edited then repeated splits' => ['edit before split'],
            'bonus split then edited and split again' => ['edit after split'],
        ];
    }

    public function test_repeated_splits_preserve_paid_purchase_evidence_and_fifo(): void
    {
        [, $profile, $stock, $holding] = $this->fixture();
        $this->mock(PortfolioSnapshotRebuildService::class)
            ->shouldReceive('rebuildAfterTransactionChange')->andReturn([]);
        $nse = $this->trade($holding, 'buy', 2, 'NSE');
        $bse = $this->trade($holding, 'buy', 3, 'BSE');
        foreach (['2026-02-01', '2026-03-01'] as $exDate) {
            app(CorporateActionService::class)->apply($profile, $stock, [
                'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => $exDate,
            ]);
            $this->assertSame(['status' => 'mixed', 'execution_exchange' => null],
                app(HoldingSellVenueService::class)->forHolding($holding->fresh()));
        }
        $this->assertEquals(8, $nse->fresh()->quantity);
        $this->assertEquals(12, $bse->fresh()->quantity);
        $this->assertEquals(25, $bse->fresh()->price);
        $this->trade($holding, 'sell', 8, 'NSE')->update(['transaction_date' => '2026-04-01']);
        app(HoldingsCalculationService::class)->recalculateForProfileStock($profile, $stock);
        $this->assertSame(['status' => 'known', 'execution_exchange' => 'BSE'],
            app(HoldingSellVenueService::class)->forHolding($holding->fresh()));
    }

    #[DataProvider('ambiguousSplitEvidence')]
    public function test_incomplete_or_foreign_split_provenance_remains_unknown(string $defect): void
    {
        [, $profile, $stock, $holding] = $this->fixture();
        $purchase = $this->trade($holding, 'buy', 5, 'NSE');
        app(CorporateActionService::class)->apply($profile, $stock, [
            'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-02-01',
        ]);
        $action = CorporateAction::query()->findOrFail($purchase->fresh()->corporate_action_id);
        $metadata = $action->metadata;
        switch ($defect) {
            case 'missing snapshot': $metadata = [];
                break;
            case 'wrong transaction': $metadata['adjustments'][0]['transaction_id'] = $purchase->id + 100;
                break;
            case 'zero cost': $metadata['adjustments'][0]['old_price'] = 0;
                break;
            case 'unapplied': $action->applied_at = null;
                break;
            case 'foreign portfolio':
                $action->profile_id = $this->defaultPortfolioFor(User::factory()->create())->id;
                break;
            case 'foreign stock':
                $action->stock_id = Stock::query()->create(['symbol' => 'FOREIGN', 'exchange' => 'NSE', 'name' => 'Foreign'])->id;
                break;
        }
        $action->metadata = $metadata;
        $action->save();
        $this->assertSame(['status' => 'unknown', 'execution_exchange' => null],
            app(HoldingSellVenueService::class)->forHolding($holding->fresh()));
    }

    public static function ambiguousSplitEvidence(): array
    {
        return array_map(fn ($defect) => [$defect], [
            'missing snapshot', 'wrong transaction', 'zero cost', 'unapplied', 'foreign portfolio', 'foreign stock',
        ]);
    }

    private function fixture(): array
    {
        $user = User::factory()->create();
        $profile = $this->defaultPortfolioFor($user);
        $stock = Stock::query()->create(['symbol' => 'SELLTEST', 'exchange' => 'NSE', 'name' => 'Sell Test']);
        $holding = Holding::query()->create([
            'profile_id' => $profile->id, 'stock_id' => $stock->id, 'owner_key' => 'unmanaged',
            'quantity' => 10, 'avg_buy_price' => 100, 'invested_amount' => 1000,
            'total_fees' => 0, 'realized_profit' => 0,
        ]);

        return [$user, $profile, $stock, $holding];
    }

    private function trade(Holding $holding, string $type, float $quantity, ?string $venue, ?string $owner = 'unmanaged'): Transaction
    {
        return Transaction::query()->create([
            'profile_id' => $holding->profile_id, 'stock_id' => $holding->stock_id,
            'type' => $type, 'quantity' => $quantity, 'price' => 100, 'fees' => 0,
            'transaction_date' => '2026-01-01', 'execution_exchange' => $venue, 'owner_key' => $owner,
        ]);
    }

    public function test_navigation_gets_are_reads_and_return_latest_price_without_replaying_holdings(): void
    {
        [$user, $profile, $stock, $holding] = $this->fixture();
        $this->trade($holding, 'buy', 10, 'BSE');
        StockPrice::query()->create(['stock_id' => $stock->id, 'price_date' => '2025-12-31', 'close_price' => 230, 'data_source' => 'test']);
        $this->actingAs($user)->withHeader('X-Portfolio-Id', (string) $profile->id);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        foreach (['/api/holdings', '/api/transactions?scope=open', '/api/settings',
            '/api/v1/execution/mode', '/api/v1/protections', '/api/v1/execution/state',
            '/api/v1/broker/status', '/api/notification-center?per_page=5', '/api/holdings'] as $url) {
            $response = $this->getJson($url)->assertOk();
            if ($url === '/api/holdings') {
                $response->assertJsonPath('data.0.sell_venue.status', 'known')
                    ->assertJsonPath('data.0.sell_venue.execution_exchange', 'BSE')
                    ->assertJsonPath('data.0.sell_price', 230);
            }
        }
        $this->assertSame([], $writes, implode("\n", $writes));
        $this->assertSame(1, Transaction::query()->count());
        $this->assertEquals(10, $holding->fresh()->quantity);
    }

    public function test_only_remaining_purchases_determine_venue_including_partial_sales(): void
    {
        [, , , $holding] = $this->fixture();
        $this->trade($holding, 'buy', 5, 'NSE');
        $this->trade($holding, 'buy', 10, 'BSE');
        $sale = $this->trade($holding, 'sell', 5, 'NSE');
        $service = app(HoldingSellVenueService::class);
        $this->assertSame(['status' => 'known', 'execution_exchange' => 'BSE'], $service->forHolding($holding));
        $sale->update(['quantity' => 3]);
        $holding->quantity = 12;
        $this->assertSame('mixed', $service->forHolding($holding)['status']);
        $sale->update(['quantity' => 8]);
        $holding->quantity = 7;
        $this->assertSame('BSE', $service->forHolding($holding)['execution_exchange']);
    }

    public function test_missing_evidence_and_quantity_mismatch_never_infer_a_known_venue(): void
    {
        [, , , $holding] = $this->fixture();
        $service = app(HoldingSellVenueService::class);
        $this->assertSame('unknown', $service->forHolding($holding)['status']);
        $this->trade($holding, 'buy', 5, 'BSE');
        $this->assertSame('unknown', $service->forHolding($holding)['status']);
        // An unrecognized historical value cannot be replaced with the stock exchange.
        $this->trade($holding, 'buy', 5, '');
        $this->assertSame('unknown', $service->forHolding($holding)['status']);
    }

    public function test_closed_ambiguous_history_does_not_taint_a_new_purchase_episode(): void
    {
        [, , , $holding] = $this->fixture();
        $this->trade($holding, 'buy', 5, 'NSE');
        $this->trade($holding, 'buy', 5, 'BSE', 'strategy:999');
        $this->trade($holding, 'sell', 10, 'NSE', null);
        $this->trade($holding, 'buy', 10, 'BSE');
        $this->assertSame('BSE', app(HoldingSellVenueService::class)->forHolding($holding)['execution_exchange']);
    }

    public function test_recorded_venues_are_used_regardless_of_fee_enrollment_or_date(): void
    {
        [, , , $holding] = $this->fixture();
        $purchase = $this->trade($holding, 'buy', 10, 'NSE');
        $service = app(HoldingSellVenueService::class);
        foreach (['NSE', 'BSE'] as $venue) {
            foreach ([false, true] as $enrolled) {
                foreach (['2020-01-01', '2026-12-01'] as $date) {
                    $purchase->update(['execution_exchange' => $venue, 'dp_policy_enrolled' => $enrolled, 'transaction_date' => $date]);
                    $this->assertSame(['status' => 'known', 'execution_exchange' => $venue], $service->forHolding($holding));
                }
            }
        }
    }

    public function test_synthetic_non_purchase_shares_are_not_venue_evidence(): void
    {
        [, , , $holding] = $this->fixture();
        $purchase = $this->trade($holding, 'buy', 10, 'NSE');
        foreach ([Transaction::SOURCE_BONUS, Transaction::SOURCE_SPLIT] as $source) {
            $purchase->update(['source' => $source]);
            $this->assertSame('unknown', app(HoldingSellVenueService::class)->forHolding($holding)['status']);
        }
    }

    public function test_sibling_holdings_share_one_ledger_read_without_cross_portfolio_or_stale_evidence(): void
    {
        [, , , $holding] = $this->fixture();
        $this->trade($holding, 'buy', 10, 'NSE')->update(['dp_policy_enrolled' => false]);
        $siblings = collect([$holding]);
        for ($i = 1; $i <= 4; $i++) {
            $sibling = clone $holding;
            $sibling->owner_key = 'strategy:'.$i;
            $this->trade($sibling, 'buy', 10, 'BSE', $sibling->owner_key);
            $siblings->push($sibling);
        }
        $foreign = clone $holding;
        $foreign->profile_id = $this->defaultPortfolioFor(User::factory()->create())->id;
        $this->trade($foreign, 'buy', 10, 'BSE');
        $siblings->push($foreign);
        $reads = 0;
        $actionReads = 0;
        DB::listen(function ($query) use (&$reads, &$actionReads) {
            if (preg_match('/^select .*from ["`]portfolio_transactions["`]/i', $query->sql)) {
                $reads++;
            }
            if (preg_match('/^select .*from ["`]portfolio_corporate_actions["`]/i', $query->sql)) {
                $actionReads++;
            }
        });
        $service = app(HoldingSellVenueService::class);
        $venues = $service->forHoldings($siblings);
        $this->assertSame(2, $reads); // Six holdings, two distinct profile/stock ledgers.
        $this->assertSame(0, $actionReads); // Unlinked purchases need no action-history query.
        $this->assertSame('NSE', $venues[0]['execution_exchange']);
        foreach (range(1, 5) as $key) {
            $this->assertSame('BSE', $venues[$key]['execution_exchange']);
        }
        $this->trade($holding, 'buy', 5, 'BSE');
        $holding->quantity = 15;
        $reads = 0;
        $this->assertSame('mixed', $service->forHoldings($siblings)[0]['status']);
        $this->assertSame(2, $reads); // A later request rereads; no persistent cache.
        $this->assertSame(0, $actionReads);
    }

    public function test_split_history_reads_are_shared_across_stocks_and_owners_and_profile_isolated(): void
    {
        [, $profile, $stock, $holding] = $this->fixture();
        $foreignProfile = $this->defaultPortfolioFor(User::factory()->create());
        $outsider = $this->defaultPortfolioFor(User::factory()->create());
        // An earlier bonus in an unrelated portfolio cannot taint paid splits.
        CorporateAction::create([
            'profile_id' => $outsider->id, 'stock_id' => $stock->id, 'action_type' => 'bonus',
            'ratio_from' => 1, 'ratio_to' => 1, 'ex_date' => '2025-12-01', 'applied_at' => now(),
        ]);
        $otherStock = Stock::create(['symbol' => 'SECOND', 'name' => 'Second synthetic stock', 'exchange' => 'NSE']);
        $holdings = collect();
        $actions = collect();
        foreach ([[$profile, $stock], [$profile, $otherStock], [$foreignProfile, $stock]] as [$portfolio, $security]) {
            $adjustments = [];
            $purchases = collect();
            foreach (['unmanaged' => 'NSE', 'strategy:999' => 'BSE'] as $owner => $venue) {
                $sibling = clone $holding;
                $sibling->profile_id = $portfolio->id;
                $sibling->stock_id = $security->id;
                $sibling->owner_key = $owner;
                $purchase = $this->trade($sibling, 'buy', 10, $venue, $owner);
                $purchases->push($purchase);
                $adjustments[] = ['transaction_id' => $purchase->id, 'type' => 'buy', 'old_quantity' => 5, 'old_price' => 200];
                $holdings->push($sibling);
            }
            $action = CorporateAction::create([
                'profile_id' => $portfolio->id, 'stock_id' => $security->id, 'action_type' => 'split',
                'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-02-01', 'applied_at' => now(),
                'metadata' => ['factor' => 2, 'split_scope' => 'all', 'adjustments' => $adjustments],
            ]);
            foreach ($purchases as $purchase) {
                $purchase->update(['corporate_action_id' => $action->id]);
            }
            $actions->push($action);
        }
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $service = app(HoldingSellVenueService::class);
        $results = $service->forHoldings($holdings);
        $this->assertSame(['NSE', 'BSE', 'NSE', 'BSE', 'NSE', 'BSE'], $results->pluck('execution_exchange')->all());
        $countReads = function ($table) use (&$queries) {
            return count(array_filter($queries,
                fn ($sql) => preg_match('/^select .*from ["`]'.$table.'["`]/i', $sql)));
        };
        $this->assertSame(3, $countReads('portfolio_transactions'));
        $this->assertSame(2, $countReads('portfolio_corporate_actions'));
        $this->assertSame([], array_values(array_filter($queries,
            fn ($sql) => ! preg_match('/^select\b/i', $sql))));

        // No cross-request cache, and a sibling stock/profile cannot supply a missing snapshot.
        $actions[0]->update(['metadata' => null]);
        $queries = [];
        $results = $service->forHoldings($holdings);
        $this->assertSame(['unknown', 'unknown', 'known', 'known', 'known', 'known'], $results->pluck('status')->all());
        $this->assertSame(3, $countReads('portfolio_transactions'));
        $this->assertSame(2, $countReads('portfolio_corporate_actions'));
    }

    public function test_new_paid_episode_after_other_stock_bonus_is_conservatively_unknown_on_split(): void
    {
        [, $profile, $stock, $holding] = $this->fixture();
        $this->mock(PortfolioSnapshotRebuildService::class)
            ->shouldReceive('rebuildAfterTransactionChange')->andReturn([]);
        $this->trade($holding, 'buy', 5, 'NSE');
        $actions = app(CorporateActionService::class);
        $actions->apply($profile, $stock, [
            'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-02-01',
        ]);
        $otherStock = Stock::create(['symbol' => 'EARLIER', 'name' => 'Synthetic bonus history', 'exchange' => 'NSE']);
        CorporateAction::create([
            'profile_id' => $profile->id, 'stock_id' => $otherStock->id, 'action_type' => 'bonus',
            'ratio_from' => 1, 'ratio_to' => 1, 'ex_date' => '2026-03-01', 'applied_at' => now(),
        ]);
        $actions->apply($profile, $stock, [
            'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-04-01',
        ]);
        // Earlier paid evidence survives an unrelated later bonus and repeated split.
        $this->assertSame('known', app(HoldingSellVenueService::class)->forHolding($holding->fresh())['status']);
        $this->trade($holding, 'sell', 20, 'NSE')->update(['transaction_date' => '2026-05-01']);
        $this->trade($holding, 'buy', 10, 'NSE')->update(['transaction_date' => '2026-06-01']);
        $actions->apply($profile, $stock, [
            'action_type' => 'split', 'ratio_from' => 1, 'ratio_to' => 2, 'ex_date' => '2026-07-01',
        ]);
        // A new row first seen after bonus history has no immutable purchase origin.
        $this->assertSame(['status' => 'unknown', 'execution_exchange' => null],
            app(HoldingSellVenueService::class)->forHolding($holding->fresh()));
    }

    public function test_owner_and_portfolio_boundaries_and_ambiguous_allocation(): void
    {
        [, , $stock, $holding] = $this->fixture();
        $this->trade($holding, 'buy', 10, 'BSE');
        $other = clone $holding;
        $other->profile_id = $this->defaultPortfolioFor(User::factory()->create())->id;
        $this->trade($other, 'buy', 30, 'NSE');
        $service = app(HoldingSellVenueService::class);
        $this->trade($holding, 'buy', 4, 'NSE', 'strategy:999');
        $this->assertSame('BSE', $service->forHolding($holding)['execution_exchange']);
        // A sale with no owner and two open owners cannot be assigned speculatively.
        $sale = $this->trade($holding, 'sell', 2, 'NSE', null);
        $this->assertSame('unknown', $service->forHolding($holding)['status']);
        // Even explicit ownership cannot prove venue when existing stock-wide FIFO
        // allocation would consume another owner's purchase.
        $sale->update(['owner_key' => 'strategy:999']);
        $this->assertSame('unknown', $service->forHolding($holding)['status']);
    }
}
