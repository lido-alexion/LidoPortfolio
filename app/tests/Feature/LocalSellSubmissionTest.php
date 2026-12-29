<?php

namespace Tests\Feature;

use App\Models\CashLedgerEntry;
use App\Models\Holding;
use App\Models\Setting;
use App\Models\Stock;
use App\Models\Transaction;
use App\Models\TradingStrategy;
use App\Models\TradingRecommendation;
use App\Models\User;
use App\Services\CashManagementService;
use App\Services\TransactionWriteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LocalSellSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public static function venues(): array
    {
        return [['NSE', 0.50], ['BSE', 1.25]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('venues')]
    public function test_local_form_payload_uses_server_fees_and_replays_without_duplicate_financial_effects(string $venue, float $fee): void
    {
        $user = User::factory()->create();
        $profile = $this->defaultPortfolioFor($user);
        $other = User::factory()->create();
        $foreign = $this->defaultPortfolioFor($other);
        $stock = Stock::query()->create([
            'symbol' => 'LOCALSALE', 'name' => 'Local Sale', 'exchange' => $venue === 'NSE' ? 'BSE' : 'NSE',
            'is_active' => true, 'is_benchmark' => false, 'is_dual_listed' => true,
        ]);
        Setting::setValue('fee_components', json_encode([
            ['id' => 'nse_fee', 'label' => 'NSE', 'value' => '0.10', 'mode' => 'percentage', 'applies_buy' => true, 'applies_sell' => true, 'exchange' => 'NSE', 'gst_percent' => '0'],
            ['id' => 'bse_fee', 'label' => 'BSE', 'value' => '0.25', 'mode' => 'percentage', 'applies_buy' => true, 'applies_sell' => true, 'exchange' => 'BSE', 'gst_percent' => '0'],
        ]));
        Cache::forget('setting.fee_components');
        app(CashManagementService::class)->deposit($profile, 10000, 'test fixture', $user);
        app(TransactionWriteService::class)->create($profile, $stock, [
            'type' => 'buy', 'quantity' => 4, 'price' => 100, 'execution_exchange' => $venue,
            'transaction_date' => now()->toDateString(), 'owner_key' => 'unmanaged',
        ], user: $user, applyCash: true);
        $payload = [
            'stock_id' => $stock->id, 'type' => 'sell', 'quantity' => 4, 'price' => 125,
            'execution_exchange' => $venue, 'owner_key' => 'unmanaged',
            'transaction_date' => now()->toDateString(), 'notes' => 'Contract note preserved',
            // Deliberately no browser fee estimate or settings GET.
        ];
        $headers = ['Idempotency-Key' => 'local-sell-retry-123456789'];
        $this->actingAs($user)->withProfileHeader($user, $profile);
        $first = $this->postJson('/api/transactions', $payload, $headers)->assertCreated();
        $id = $first->json('data.id');
        $this->assertEqualsWithDelta($fee, (float) $first->json('data.fees'), 0.0001);
        $this->assertSame('Contract note preserved', $first->json('data.notes'));
        $this->assertSame($venue, $first->json('data.execution_exchange'));
        $this->assertEqualsWithDelta(0, (float) Holding::query()->where('profile_id', $profile->id)->sum('quantity'), 0.0001);
        $sale = Transaction::query()->findOrFail($id);
        $this->assertEqualsWithDelta(100.0, (float) $sale->realized_pl, 0.0001);
        $this->assertEqualsWithDelta($fee * 1.8, (float) $sale->squared_off_fees, 0.0001);
        $this->assertEqualsWithDelta(10100 - $fee * 1.8, app(CashManagementService::class)->balance($profile), 0.0001);
        $before = $this->financialRows();
        $this->postJson('/api/transactions', $payload, $headers)->assertOk()->assertJsonPath('data.id', $id);
        $this->assertSame($before, $this->financialRows());
        $this->postJson('/api/transactions', [...$payload, 'notes' => 'Changed'], $headers)->assertStatus(409);
        $this->assertSame($before, $this->financialRows());
        $this->postJson('/api/transactions', $payload, ['Idempotency-Key' => 'stale-availability-123456789'])->assertStatus(422);
        $this->assertSame($before, $this->financialRows());
        $this->withProfileHeader($user, $foreign)->postJson('/api/transactions', $payload, $headers)->assertNotFound();
        $this->assertSame($before, $this->financialRows());
        $cash = app(CashManagementService::class)->balance($profile);
        $this->assertEqualsWithDelta((float) CashLedgerEntry::query()->where('profile_id', $profile->id)->sum('amount'), $cash, 0.0001);
        $this->assertSame(0, Transaction::query()->where('profile_id', $foreign->id)->count());
    }

    public function test_partial_strategy_sales_keep_sibling_quantity_and_allocate_dp_once_on_explicit_posts(): void
    {
        $user = User::factory()->create();
        $profile = $this->defaultPortfolioFor($user);
        $stock = Stock::query()->create([
            'symbol' => 'LOCALPART', 'name' => 'Partial Sale', 'exchange' => 'NSE',
            'isin' => 'INE000A01010', 'is_active' => true, 'is_dual_listed' => true,
        ]);
        $strategy = TradingStrategy::query()->create([
            'profile_id' => $profile->id, 'name' => 'Local sale owner', 'slug' => 'local-sale-owner',
            'status' => TradingStrategy::STATUS_ACTIVE, 'allocation_pct' => 0, 'is_factory' => false,
        ]);
        $version = $this->createTestStrategyVersion([
            'strategy_id' => $strategy->id, 'version' => 1, 'version_label' => '1.0',
            'config_json' => [], 'status' => 'active', 'activated_at' => now(),
        ]);
        $strategy->forceFill(['active_version_id' => $version->id])->save();
        $owner = Holding::ownerKeyFor($strategy->id);
        $recommendation = TradingRecommendation::query()->create([
            'profile_id' => $profile->id, 'security_id' => $stock->id,
            'strategy_version_id' => $version->id,
            'recommendation_type' => TradingRecommendation::ACTION_OPEN_POSITION,
            'status' => TradingRecommendation::STATUS_PENDING_EXECUTION,
            'priority' => 1, 'strategy_score' => 80, 'confidence' => 0.8,
            'risk_level' => 'medium', 'generated_at' => now(),
        ]);
        Setting::setValue('fee_components', json_encode([
            ['id' => 'nse_fee', 'label' => 'NSE', 'value' => '0.10', 'mode' => 'percentage', 'applies_buy' => true, 'applies_sell' => true, 'exchange' => 'NSE', 'gst_percent' => '0'],
            ['id' => 'bse_fee', 'label' => 'BSE', 'value' => '0.25', 'mode' => 'percentage', 'applies_buy' => true, 'applies_sell' => true, 'exchange' => 'BSE', 'gst_percent' => '0'],
            ['id' => 'dp_zerodha', 'label' => 'DP', 'value' => '13', 'mode' => 'fixed', 'applies_buy' => false, 'applies_sell' => true, 'exchange' => 'both', 'gst_percent' => '18', 'aggregation' => 'isin_day_sell'],
        ]));
        Cache::forget('setting.fee_components');
        app(CashManagementService::class)->deposit($profile, 10000, 'fixture', $user);
        foreach ([[$owner, 6], ['unmanaged', 2]] as [$lotOwner, $quantity]) {
            app(TransactionWriteService::class)->create($profile, $stock, [
                'type' => 'buy', 'quantity' => $quantity, 'price' => 100, 'execution_exchange' => 'NSE',
                'transaction_date' => now()->toDateString(),
                'recommendation_id' => $lotOwner === $owner ? $recommendation->id : null,
            ], user: $user, applyCash: true);
        }
        $this->actingAs($user)->withProfileHeader($user, $profile);
        $payload = [
            'stock_id' => $stock->id, 'type' => 'sell', 'quantity' => 2, 'price' => 200,
            'execution_exchange' => 'BSE', 'owner_key' => $owner,
            'transaction_date' => now()->toDateString(), 'notes' => 'Confirmed BSE contract',
        ];
        $first = $this->postJson('/api/transactions', $payload, ['Idempotency-Key' => 'partial-first-123456789'])->assertCreated();
        $firstId = $first->json('data.id');
        $this->assertEqualsWithDelta(16.34, (float) $first->json('data.fees'), 0.0001);
        $secondPayload = [...$payload, 'quantity' => 1];
        $secondHeaders = ['Idempotency-Key' => 'partial-second-123456789'];
        $second = $this->postJson('/api/transactions', $secondPayload, $secondHeaders)->assertCreated();
        $this->assertEqualsWithDelta(15.84, (float) $second->json('data.fees'), 0.0001);
        $firstRow = Transaction::query()->findOrFail($firstId);
        $this->assertEqualsWithDelta(1, (float) $firstRow->fees, 0.0001);
        $this->assertEqualsWithDelta(200, (float) $firstRow->realized_pl, 0.0001);
        $this->assertEqualsWithDelta(100, (float) Transaction::query()->findOrFail($second->json('data.id'))->realized_pl, 0.0001);
        $this->assertEqualsWithDelta(15.34, (float) Transaction::query()->where('profile_id', $profile->id)->sum('dp_fee_amount'), 0.0001);
        $this->assertEqualsWithDelta(9782.36, app(CashManagementService::class)->balance($profile), 0.0001);
        $lots = Holding::query()->where('profile_id', $profile->id)->get()->keyBy('owner_key');
        $this->assertEqualsWithDelta(3, (float) $lots[$owner]->quantity, 0.0001);
        $this->assertEqualsWithDelta(300, (float) $lots[$owner]->invested_amount, 0.0001);
        $this->assertEqualsWithDelta(2, (float) $lots['unmanaged']->quantity, 0.0001);
        $this->assertEqualsWithDelta(0, (float) $lots['unmanaged']->realized_profit, 0.0001);
        $before = $this->financialRows();
        $this->postJson('/api/transactions', $secondPayload, $secondHeaders)->assertOk()->assertJsonPath('data.id', $second->json('data.id'));
        $this->assertSame($before, $this->financialRows());
        $this->postJson('/api/transactions', [...$payload, 'quantity' => 4], ['Idempotency-Key' => 'partial-stale-123456789'])->assertStatus(422);
        $this->assertSame($before, $this->financialRows());
    }

    private function financialRows(): array
    {
        $rows = [];
        foreach (['portfolio_transactions', 'portfolio_holdings', 'portfolio_cash_accounts', 'portfolio_cash_ledger_entries', 'portfolio_transaction_request_receipts'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $rows;
    }
}
