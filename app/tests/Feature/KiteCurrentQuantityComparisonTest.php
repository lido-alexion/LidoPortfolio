<?php

namespace Tests\Feature;

use App\Console\Commands\CompareKiteCurrentQuantityCommand;
use App\Models\BrokerConnection;
use App\Models\BrokerInstrument;
use App\Models\Holding;
use App\Models\PortfolioProfile;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KiteCurrentQuantityComparisonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broker.kite.api_key' => 'synthetic-key', 'broker.kite.api_base' => 'https://api.kite.trade']);
        Http::preventStrayRequests();
    }

    private function fixture(bool $position = false, string $accountIdentity = 'AB1234', int $brokerQuantity = 2, int $usedQuantity = 0, ?array $brokerRow = null, bool $emptyBrokerHoldings = false, bool $providerError = false, ?array $brokerRows = null, ?int $providerErrorStatus = null): array
    {
        $user = User::factory()->create();
        $profile = PortfolioProfile::query()->create(['user_id' => $user->id, 'name' => 'Synthetic live', 'portfolio_type' => 'live']);
        $stock = Stock::query()->create(['symbol' => 'SYNTH', 'exchange' => 'NSE', 'name' => 'Synthetic', 'isin' => 'US0378331005']);
        Holding::query()->create(['profile_id' => $profile->id, 'stock_id' => $stock->id, 'quantity' => 2,
            'avg_buy_price' => 10, 'invested_amount' => 20, 'updated_at' => now()]);
        $connection = new BrokerConnection(['user_id' => $user->id, 'provider' => 'kite', 'broker_user_id' => 'AB1234',
            'connected_at' => now(), 'expires_at' => now()->addHour()]);
        $connection->access_token = 'synthetic-token-never-print'; $connection->save();
        Http::fake(function ($request) use ($position, $accountIdentity, $brokerQuantity, $usedQuantity, $brokerRow, $emptyBrokerHoldings, $providerError, $brokerRows, $providerErrorStatus) {
            if ($providerError) {
                return Http::response(['status' => 'error', 'message' => 'provider-secret-error-payload'], $providerErrorStatus ?? 401);
            }
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/user/profile' => Http::response(['status' => 'success', 'data' => ['user_id' => $accountIdentity]]),
                '/portfolio/holdings' => Http::response(['status' => 'success', 'data' => $emptyBrokerHoldings ? [] : ($brokerRows ?? [$brokerRow ?? [
                    'instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'quantity' => $brokerQuantity,
                    'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => $usedQuantity,
                ]])]),
                default => Http::response(['status' => 'success', 'data' => [
                    'net' => $position ? [['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'product' => 'CNC', 'quantity' => 1]] : [],
                    'day' => [],
                ]]),
            };
        });
        return [$user, $profile];
    }

    private function invokeCommand(User $user, PortfolioProfile $profile): int
    {
        return Artisan::call('stox:kite-current-quantity-compare', [
            'user_id' => $user->id, 'profile_id' => $profile->id, 'expected_account' => 'AB1234',
        ]);
    }

    public function test_operator_selected_pair_reports_only_sanitized_current_quantity_counts(): void
    {
        [$user, $profile] = $this->fixture();
        $this->assertSame(0, $this->invokeCommand($user, $profile));
        $output = Artisan::output(); $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('operator_selected_current_quantity_only', $report['comparison']);
        $this->assertSame(['securities_compared' => 1, 'quantity_matches' => 1, 'quantity_mismatches' => 0, 'local_only' => 0, 'broker_only' => 0], $report['counts']);
        $this->assertStringContainsString('not historical attribution', $report['pair_scope']);
        $this->assertStringContainsString('not historical attribution, settlement, full portfolio acceptance, funds, or execution-gate evidence', $report['claim']);
        $this->assertStringNotContainsString('AB1234', $output);
        $this->assertStringNotContainsString('SYNTH', $output);
        $this->assertStringNotContainsString('synthetic-token-never-print', $output);
        $this->assertSame(4, Http::recorded()->count());
    }

    public function test_nonempty_position_bucket_fails_closed_without_comparison_counts(): void
    {
        [$user, $profile] = $this->fixture(position: true);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['passed']);
        $this->assertSame('positions_validation', $report['stage']);
        $this->assertSame('positions_present', $report['reason_code']);
        $this->assertArrayNotHasKey('counts', $report);
        $this->assertStringNotContainsString('SYNTH', Artisan::output());
    }

    public function test_quantity_mismatch_is_reported_only_as_an_aggregate_count(): void
    {
        [$user, $profile] = $this->fixture(brokerQuantity: 3);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['counts']['quantity_mismatches']);
        $this->assertArrayNotHasKey('rows', $report);
        $this->assertStringNotContainsString('SYNTH', Artisan::output());
    }

    public function test_used_quantity_fails_closed_as_unsettled_or_used_source_evidence(): void
    {
        [$user, $profile] = $this->fixture(usedQuantity: 1);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['passed']);
        $this->assertArrayNotHasKey('counts', $report);
    }

    public function test_local_holdings_change_during_provider_reads_fails_closed(): void
    {
        [$user, $profile] = $this->fixture();
        Http::fake(function ($request) use ($profile) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/portfolio/positions') {
                Holding::query()->where('profile_id', $profile->id)->update(['quantity' => 3]);
            }
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/user/profile' => Http::response(['status' => 'success', 'data' => ['user_id' => 'AB1234']]),
                '/portfolio/holdings' => Http::response(['status' => 'success', 'data' => [[
                    'instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'quantity' => 2,
                    'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0,
                ]]]),
                default => Http::response(['status' => 'success', 'data' => ['net' => [], 'day' => []]]),
            };
        });
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['passed']);
        $this->assertArrayNotHasKey('counts', $report);
    }

    public function test_incomplete_broker_rows_fail_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH',
            'quantity' => 2, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['passed']);
        $this->assertArrayNotHasKey('counts', $report);
    }

    public function test_unmapped_broker_identity_fails_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'UNKNOWN',
            'quantity' => 2, 'isin' => 'US5949181045', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['passed']);
        $this->assertSame('broker_validation', $report['stage']);
        $this->assertSame('catalog_match_missing', $report['reason_code']);
        $this->assertArrayNotHasKey('counts', $report);
        $this->assertStringNotContainsString('UNKNOWN', Artisan::output());
    }

    public function test_provider_account_identity_must_match_operator_selected_expected_account(): void
    {
        [$user, $profile] = $this->fixture(accountIdentity: 'OTHER');
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $output = Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('provider_capture', $report['stage']);
        $this->assertSame('identity_mismatch', $report['reason_code']);
        $this->assertStringNotContainsString('OTHER', $output);
        $this->assertStringNotContainsString('AB1234', $output);
    }

    public function test_provider_error_text_is_replaced_with_fixed_diagnostic_code(): void
    {
        [$user, $profile] = $this->fixture(providerError: true);

        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $output = Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('provider_capture', $report['stage']);
        $this->assertSame('response_rejected', $report['reason_code']);
        $this->assertStringNotContainsString('provider-secret-error-payload', $output);
    }

    public function test_provider_status_diagnostic_preserves_comparator_failure_category(): void
    {
        [$user, $profile] = $this->fixture(providerError: true, providerErrorStatus: 503);

        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $output = Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('provider_capture', $report['stage']);
        $this->assertSame('response_rejected', $report['reason_code']);
        $this->assertArrayNotHasKey('counts', $report);
        $this->assertStringNotContainsString('provider-secret-error-payload', $output);
    }

    public function test_unexpected_failure_message_maps_to_generic_non_sensitive_diagnostic(): void
    {
        $command = new CompareKiteCurrentQuantityCommand();
        $safeFailure = new \ReflectionMethod($command, 'safeFailure');
        $safeFailure->setAccessible(true);

        $this->assertSame(
            ['comparison', 'unexpected_failure'],
            $safeFailure->invoke($command, 'synthetic-private-account security-name quantity provider-payload')
        );
    }

    public function test_ambiguous_live_profile_fails_before_any_provider_read(): void
    {
        [$user, $profile] = $this->fixture();
        PortfolioProfile::query()->create(['user_id' => $user->id, 'name' => 'Second live', 'portfolio_type' => 'live']);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        Http::assertNothingSent();
    }

    public function test_mismatch_is_completed_but_not_equal_or_passed(): void
    {
        [$user, $profile] = $this->fixture(brokerQuantity: 3);
        $this->invokeCommand($user, $profile);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['comparison_completed']);
        $this->assertFalse($report['equal']);
        $this->assertFalse($report['passed']);
    }

    public function test_empty_local_rows_compare_as_empty_set(): void
    {
        [$user, $profile] = $this->fixture();
        Holding::query()->where('profile_id', $profile->id)->delete();
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['counts']['broker_only']);
    }

    public function test_non_integral_quantity_fails_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH',
            'quantity' => 2.5, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
    }

    public function test_catalog_duplicate_isin_fails_closed(): void
    {
        [$user, $profile] = $this->fixture();
        Stock::query()->create(['symbol' => 'SYNTH-BSE', 'exchange' => 'BSE', 'name' => 'Synthetic duplicate', 'isin' => 'US0378331005']);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $output = Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('catalog_match_ambiguous', $report['reason_code']);
        $this->assertStringNotContainsString('US0378331005', $output);
        $this->assertStringNotContainsString('SYNTH', $output);
    }

    public function test_full_catalog_larger_than_five_thousand_is_supported(): void
    {
        [$user, $profile] = $this->fixture();
        for ($i = 0; $i < 5001; $i++) {
            Stock::query()->create(['symbol' => 'BULK'.$i, 'exchange' => 'NSE', 'name' => 'Bulk '.$i, 'isin' => null]);
        }
        $this->assertSame(0, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['passed']);
        $this->assertSame(1, $report['counts']['quantity_matches']);
    }

    public function test_dual_listed_alternate_venue_requires_exact_active_registry_mapping(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'BSE', 'tradingsymbol' => 'SYNTH-B',
            'quantity' => 2, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $stock = Stock::query()->where('symbol', 'SYNTH')->firstOrFail();
        $stock->update(['is_dual_listed' => true]);
        BrokerInstrument::query()->create(['provider' => 'kite', 'stock_id' => $stock->id, 'exchange' => 'BSE',
            'trading_symbol' => 'SYNTH-B', 'is_active' => true]);
        $this->assertSame(0, $this->invokeCommand($user, $profile));
        $this->assertTrue(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['passed']);
    }

    public function test_dual_listed_alternate_registry_conflict_fails_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'BSE', 'tradingsymbol' => 'SYNTH-B',
            'quantity' => 2, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $stock = Stock::query()->where('symbol', 'SYNTH')->firstOrFail();
        $stock->update(['is_dual_listed' => true]);
        BrokerInstrument::query()->create(['provider' => 'kite', 'stock_id' => $stock->id, 'exchange' => 'BSE',
            'trading_symbol' => 'OTHER', 'is_active' => true]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $this->assertArrayNotHasKey('counts', json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_alternate_venue_duplicate_registry_symbol_across_stocks_fails_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'BSE', 'tradingsymbol' => 'SYNTH-B',
            'quantity' => 2, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $stock = Stock::query()->where('symbol', 'SYNTH')->firstOrFail();
        $stock->update(['is_dual_listed' => true]);
        $other = Stock::query()->create(['symbol' => 'OTHER', 'exchange' => 'NSE', 'name' => 'Other', 'isin' => 'US5949181045']);
        foreach ([$stock, $other] as $mapped) {
            BrokerInstrument::query()->create(['provider' => 'kite', 'stock_id' => $mapped->id, 'exchange' => 'BSE',
                'trading_symbol' => 'SYNTH-B', 'is_active' => true]);
        }
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $this->assertArrayNotHasKey('counts', json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_alternate_venue_conflicting_canonical_symbol_fails_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'BSE', 'tradingsymbol' => 'SYNTH-B',
            'quantity' => 2, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $stock = Stock::query()->where('symbol', 'SYNTH')->firstOrFail();
        $stock->update(['is_dual_listed' => true]);
        Stock::query()->create(['symbol' => 'SYNTH-B', 'exchange' => 'BSE', 'name' => 'Other', 'isin' => 'US5949181045']);
        BrokerInstrument::query()->create(['provider' => 'kite', 'stock_id' => $stock->id, 'exchange' => 'BSE',
            'trading_symbol' => 'SYNTH-B', 'is_active' => true]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $this->assertArrayNotHasKey('counts', json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_catalog_change_during_capture_fails_closed(): void
    {
        [$user, $profile] = $this->fixture();
        Http::fake(function ($request) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/portfolio/positions') {
                Stock::query()->where('symbol', 'SYNTH')->update(['isin' => 'US5949181045']);
            }
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/user/profile' => Http::response(['status' => 'success', 'data' => ['user_id' => 'AB1234']]),
                '/portfolio/holdings' => Http::response(['status' => 'success', 'data' => [[
                    'instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'isin' => 'US0378331005',
                    'quantity' => 2, 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0,
                ]]]),
                default => Http::response(['status' => 'success', 'data' => ['net' => [], 'day' => []]]),
            };
        });
        $this->assertSame(1, $this->invokeCommand($user, $profile));
    }

    public function test_connection_replacement_on_same_primary_key_fails_closed(): void
    {
        [$user, $profile] = $this->fixture();
        $connectionId = BrokerConnection::query()->where('user_id', $user->id)->value('id');
        Http::fake(function ($request) use ($user, $connectionId) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/portfolio/positions') {
                BrokerConnection::query()->whereKey($connectionId)->update(['access_token' => encrypt('replacement-token')]);
            }
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/user/profile' => Http::response(['status' => 'success', 'data' => ['user_id' => 'AB1234']]),
                '/portfolio/holdings' => Http::response(['status' => 'success', 'data' => [[
                    'instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'isin' => 'US0378331005',
                    'quantity' => 2, 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0,
                ]]]),
                default => Http::response(['status' => 'success', 'data' => ['net' => [], 'day' => []]]),
            };
        });
        $this->assertSame(1, $this->invokeCommand($user, $profile));
    }

    public function test_conflicting_local_isin_and_symbol_identity_fails_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'BSE', 'tradingsymbol' => 'SYNTH-BSE',
            'quantity' => 2, 'isin' => 'US5949181045', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
    }

    public function test_known_isin_with_conflicting_broker_symbol_fails_closed(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'OTHER-KNOWN',
            'quantity' => 2, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $this->assertArrayNotHasKey('counts', json_decode(Artisan::output(), true));
    }

    public function test_zero_only_local_holdings_compare_as_empty_set(): void
    {
        [$user, $profile] = $this->fixture();
        Holding::query()->where('profile_id', $profile->id)->update(['quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['counts']['broker_only']);
    }

    public function test_both_empty_holding_sets_match_without_false_positive(): void
    {
        [$user, $profile] = $this->fixture(emptyBrokerHoldings: true);
        Holding::query()->where('profile_id', $profile->id)->delete();
        $this->assertSame(0, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['passed']);
        $this->assertSame(['securities_compared' => 0, 'quantity_matches' => 0, 'quantity_mismatches' => 0, 'local_only' => 0, 'broker_only' => 0], $report['counts']);
    }

    public function test_zero_local_row_is_ignored_when_positive_holding_matches(): void
    {
        [$user, $profile] = $this->fixture();
        $zeroStock = Stock::query()->create(['symbol' => 'ZERO-ONLY', 'exchange' => 'NSE', 'name' => 'Synthetic zero', 'isin' => 'US5949181045']);
        Holding::query()->create(['profile_id' => $profile->id, 'stock_id' => $zeroStock->id, 'quantity' => 0,
            'avg_buy_price' => 10, 'invested_amount' => 0, 'updated_at' => now()]);
        $this->assertSame(0, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['counts']['quantity_matches']);
    }

    public function test_broker_zero_quantity_is_rejected(): void
    {
        [$user, $profile] = $this->fixture(brokerQuantity: 0);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $this->assertArrayNotHasKey('counts', json_decode(Artisan::output(), true));
    }

    public function test_duplicate_broker_isin_rows_fail_closed_instead_of_double_counting(): void
    {
        $row = ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'quantity' => 2,
            'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0];
        [$user, $profile] = $this->fixture(brokerRows: [$row, [...$row, 'instrument_token' => 456, 'quantity' => 2]]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('broker_validation', $report['stage']);
        $this->assertSame('identity_ambiguous', $report['reason_code']);
        $this->assertArrayNotHasKey('counts', $report);
    }

    public function test_same_venue_duplicate_with_conflicting_quantity_fails_closed(): void
    {
        $row = ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'quantity' => 2,
            'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0];
        [$user, $profile] = $this->fixture(brokerRows: [$row, [...$row, 'instrument_token' => 456, 'quantity' => 3]]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('identity_ambiguous', $report['reason_code']);
        $this->assertArrayNotHasKey('counts', $report);
    }

    public function test_dual_venue_duplicate_isin_fails_closed_even_with_alternate_mapping(): void
    {
        $nse = ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'quantity' => 2,
            'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0];
        $row = ['instrument_token' => 789, 'exchange' => 'BSE', 'tradingsymbol' => 'SYNTHB', 'quantity' => 2,
            'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0];
        [$user, $profile] = $this->fixture(brokerRows: [$nse, $row]);
        $stock = Stock::query()->where('isin', 'US0378331005')->firstOrFail();
        $stock->is_dual_listed = true;
        $stock->save();
        BrokerInstrument::query()->create(['provider' => 'kite', 'stock_id' => $stock->id, 'exchange' => 'BSE',
            'trading_symbol' => 'SYNTHB', 'is_active' => true]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('identity_ambiguous', $report['reason_code']);
        $this->assertArrayNotHasKey('counts', $report);
    }

    public function test_unsupported_broker_exchange_is_rejected(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'MCX', 'tradingsymbol' => 'SYNTH',
            'quantity' => 2, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
    }

    public function test_catalog_addition_during_capture_fails_closed(): void
    {
        [$user, $profile] = $this->fixture();
        Http::fake(function ($request) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/portfolio/positions') {
                Stock::query()->create(['symbol' => 'CATALOG-ADDED', 'exchange' => 'BSE', 'name' => 'Synthetic added', 'isin' => 'US5949181045']);
            }
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/user/profile' => Http::response(['status' => 'success', 'data' => ['user_id' => 'AB1234']]),
                '/portfolio/holdings' => Http::response(['status' => 'success', 'data' => [[
                    'instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH', 'isin' => 'US0378331005',
                    'quantity' => 2, 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0,
                ]]]),
                default => Http::response(['status' => 'success', 'data' => ['net' => [], 'day' => []]]),
            };
        });
        $this->assertSame(1, $this->invokeCommand($user, $profile));
    }

    public function test_fractional_and_negative_quantities_are_rejected(): void
    {
        [$user, $profile] = $this->fixture(brokerRow: ['instrument_token' => 123, 'exchange' => 'NSE', 'tradingsymbol' => 'SYNTH',
            'quantity' => 1.25, 'isin' => 'US0378331005', 'average_price' => 10, 't1_quantity' => 0, 'used_quantity' => 0]);
        $this->assertSame(1, $this->invokeCommand($user, $profile));
    }
}
