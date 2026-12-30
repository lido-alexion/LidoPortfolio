<?php

namespace Tests\Feature;

use App\Models\Holding;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\Transaction;
use App\Models\User;
use App\Services\HoldingSellVenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HoldingSellPreparationTest extends TestCase
{
    use RefreshDatabase;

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
        DB::listen(function ($query) use (&$reads) {
            if (preg_match('/^select .*from ["`]portfolio_transactions["`]/i', $query->sql)) {
                $reads++;
            }
        });
        $service = app(HoldingSellVenueService::class);
        $venues = $service->forHoldings($siblings);
        $this->assertSame(2, $reads); // Six holdings, two distinct profile/stock ledgers.
        $this->assertSame('NSE', $venues[0]['execution_exchange']);
        foreach (range(1, 5) as $key) {
            $this->assertSame('BSE', $venues[$key]['execution_exchange']);
        }
        $this->trade($holding, 'buy', 5, 'BSE');
        $holding->quantity = 15;
        $reads = 0;
        $this->assertSame('mixed', $service->forHoldings($siblings)[0]['status']);
        $this->assertSame(2, $reads); // A later request rereads; no persistent cache.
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
