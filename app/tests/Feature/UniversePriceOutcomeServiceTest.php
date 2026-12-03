<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\UniversePrice\UniversePriceOutcomeService;
use App\Support\TradingCalendar;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UniversePriceOutcomeServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-22 12:00:00');
        TradingCalendar::clearHolidayCache();
        config([
            'portfolio.universe_price_sync.no_data_skip_after_sessions' => 5,
            'portfolio.universe_price_sync.no_data_reprobe_after_sessions' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TradingCalendar::clearHolidayCache();
        parent::tearDown();
    }

    private function stock(string $symbol = 'NODATA'): Stock
    {
        $stock = Stock::query()->create([
            'symbol' => $symbol, 'name' => $symbol, 'exchange' => 'NSE', 'series' => 'EQ',
            'isin' => 'INE001A01010', 'is_active' => true, 'is_benchmark' => false,
        ]);
        $stock->forceFill(['created_at' => '2026-01-01 00:00:00'])->save();
        return $stock;
    }

    private function validFiles(array $dates): array
    {
        $files = $expected = [];
        foreach ($dates as $date) {
            $expected[] = ['exchange' => 'NSE', 'date' => $date];
            $files[] = [
                'exchange' => 'NSE', 'date' => $date, 'status' => 'applied',
                'coverage_hash' => hash('sha256', ''),
                'source_revision_sha256' => hash('sha256', 'bhavcopy-'.$date),
            ];
        }
        return [['expected_files' => $expected, 'files' => $files], $dates];
    }

    private function priceRowFingerprint(StockPrice $price, string $sessionDate): string
    {
        $price = StockPrice::query()->findOrFail($price->id);
        $attributes = $price->getAttributes();
        return hash('sha256', json_encode([
            'id' => (int) $price->id,
            'stock_id' => (int) $price->stock_id,
            'price_date' => $sessionDate,
            'open_price' => $attributes['open_price'] ?? null,
            'high_price' => $attributes['high_price'] ?? null,
            'low_price' => $attributes['low_price'] ?? null,
            'close_price' => $attributes['close_price'] ?? null,
            'adjusted_close_price' => $attributes['adjusted_close_price'] ?? null,
            'volume' => $attributes['volume'] ?? null,
            'provider_source' => $attributes['provider_source'] ?? null,
            'data_source' => $attributes['data_source'] ?? null,
            'created_at' => $attributes['created_at'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function coverageHash(array $stockIds): string
    {
        $stockIds = array_values(array_unique(array_map('intval', $stockIds)));
        sort($stockIds, SORT_NUMERIC);
        return hash('sha256', implode(',', $stockIds));
    }

    public function test_valid_file_absence_is_deduplicated_no_data_and_temporary_skip_reprobes(): void
    {
        $stock = $this->stock();
        $dates = ['2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23'];
        [$bulk] = $this->validFiles($dates);
        $stats = ['bulk' => $bulk];
        $service = app(UniversePriceOutcomeService::class);

        $service->recordRun($stats, collect([$stock]), 'daily-run-1');
        $service->recordRun($stats, collect([$stock]), 'daily-run-replay');

        $this->assertDatabaseCount('portfolio_universe_price_session_outcomes', 5);
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => '2026-10-23', 'outcome' => 'no_data',
            'reason' => 'absent_from_validated_exchange_file',
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_symbol_states', [
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 5,
            'last_session_date' => '2026-10-23', 'skipped_until_session' => '2026-11-02',
        ]);
        $this->assertSame(5, $service->summary()['outcomes']['no_data']);
        $this->assertDatabaseMissing('portfolio_stock_prices', ['stock_id' => $stock->id]);

        [$cooldown] = $this->validFiles(['2026-10-26']);
        $service->recordRun(['bulk' => $cooldown], collect([$stock]), 'cooldown-session');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => '2026-10-26', 'outcome' => 'skipped',
            'reason' => 'temporary_no_data_reprobe_cooldown',
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_symbol_states', [
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 5,
        ]);

        foreach (['2026-10-27', '2026-10-28', '2026-10-29', '2026-10-30'] as $date) {
            [$cooldown] = $this->validFiles([$date]);
            $service->recordRun(['bulk' => $cooldown], collect([$stock]), 'cooldown-'.$date);
            $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
                'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'skipped',
            ]);
        }

        [$reprobe] = $this->validFiles(['2026-11-02']);
        $service->recordRun(['bulk' => $reprobe], collect([$stock]), 'automatic-reprobe');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => '2026-11-02', 'outcome' => 'no_data',
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_symbol_states', [
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 1,
            'skipped_until_session' => null,
        ]);
    }

    public function test_exchange_failure_and_identity_failure_are_not_downgraded_to_no_data(): void
    {
        $stock = $this->stock();
        $date = '2026-10-26';
        $stats = ['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'retry_deferred',
                'failure_stage' => 'exchange_fetch', 'retry_attempt' => 3,
                'retry_after' => '2026-10-26T21:00:00+05:30',
            ]],
        ]];

        app(UniversePriceOutcomeService::class)->recordRun($stats, collect([$stock]), 'failed-run');

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'provider_error',
            'failure_stage' => 'exchange_fetch', 'attempt_count' => 3,
        ]);

        $stats['bulk']['files'][0]['status'] = 'identity_conflict';
        $stats['bulk']['files'][0]['failure_stage'] = 'identity_validation';
        app(UniversePriceOutcomeService::class)->recordRun($stats, collect([$stock]), 'identity-run');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'failure_stage' => 'identity_validation',
        ]);

        $stats['bulk']['files'][0]['status'] = 'failed';
        $stats['bulk']['files'][0]['failure_stage'] = 'source_validation';
        app(UniversePriceOutcomeService::class)->recordRun($stats, collect([$stock]), 'malformed-run');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'failure_stage' => 'source_validation',
        ]);
    }

    public function test_immediate_identity_conflict_is_systemic_even_when_cached_price_exists(): void
    {
        $stock = $this->stock();
        $date = '2026-10-26';
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse', 'data_source' => 'nse',
        ]);

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'identity_conflict',
                'failure_stage' => 'identity_validation', 'retry_attempt' => 1,
                'retry_after' => '2026-10-26T20:00:00+05:30',
                'source_revision_sha256' => hash('sha256', 'conflicted-source'),
            ]],
        ]], collect([$stock]), 'immediate-identity-conflict-with-cached-price');

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'price_present' => true, 'failure_stage' => 'identity_validation',
            'source_revision_sha256' => hash('sha256', 'conflicted-source'),
        ]);
    }

    public function test_identity_conflict_only_blocks_exact_stock_and_never_turns_unknown_absence_into_no_data(): void
    {
        $conflicted = $this->stock('CONFLICTED');
        $covered = $this->stock('COVERED');
        $unknown = $this->stock('UNKNOWN');
        $date = '2026-10-26';
        $coveredPrice = null;
        foreach ([$conflicted, $covered] as $stock) {
            $price = StockPrice::query()->create([
                'stock_id' => $stock->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
                'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
                'volume' => 100, 'provider_source' => 'nse_bhavcopy', 'data_source' => 'nse_bhavcopy',
            ]);
            if ($stock->is($covered)) $coveredPrice = $price;
        }
        $priorSourceDigest = hash('sha256', 'prior-validated-bhavcopy');
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'applied',
                'source_revision_sha256' => $priorSourceDigest,
            ]],
        ]], collect([$conflicted, $covered]), 'prior-valid-receipt');
        $sourceDigest = hash('sha256', 'synthetic-conflicted-bhavcopy');

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'identity_conflict',
                'failure_stage' => 'identity_validation', 'retry_attempt' => 2,
                'retry_after' => '2026-10-26T20:00:00+05:30', 'source_revision_sha256' => $sourceDigest,
                'coverage_hash' => $this->coverageHash([$conflicted->id, $covered->id]),
                'identity_conflicts' => 1,
                'identity_conflict_samples' => [['stock_id' => $conflicted->id, 'reason' => 'ambiguous_identity']],
                'identity_conflict_samples_truncated' => false,
            ]],
        ]], collect([$conflicted, $covered, $unknown]), 'synthetic-partial-identity-conflict');

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $conflicted->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'price_present' => true, 'failure_stage' => 'identity_validation', 'reason' => 'identity_conflict',
            'source_revision_sha256' => $sourceDigest,
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $covered->id, 'session_date' => $date, 'outcome' => 'covered',
            'price_present' => true, 'failure_stage' => null,
            'reason' => 'price_present_with_prior_valid_receipt',
            'source_revision_sha256' => $sourceDigest,
            'price_source_revision_sha256' => $priorSourceDigest,
            'price_row_sha256' => $this->priceRowFingerprint($coveredPrice, $date),
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $unknown->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'price_present' => false, 'failure_stage' => 'identity_validation',
            'reason' => 'source_file_identity_conflict', 'source_revision_sha256' => $sourceDigest,
        ]);
        $this->assertDatabaseMissing('portfolio_universe_price_session_outcomes', [
            'stock_id' => $unknown->id, 'session_date' => $date, 'outcome' => 'no_data',
        ]);

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'retry_deferred',
                'failure_stage' => 'identity_validation', 'retry_attempt' => 3,
                'retry_after' => '2026-10-30T20:00:00+05:30', 'source_revision_sha256' => $sourceDigest,
                'coverage_hash' => $this->coverageHash([$conflicted->id, $covered->id]),
                'identity_conflicts' => 1,
                'identity_conflict_samples' => [['stock_id' => $conflicted->id, 'reason' => 'ambiguous_identity']],
                'identity_conflict_samples_truncated' => false,
            ]],
        ]], collect([$conflicted, $covered, $unknown]), 'same-identity-conflict-deferred-again');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $covered->id, 'session_date' => $date, 'outcome' => 'covered',
            'reason' => 'price_present_with_prior_valid_receipt',
            'price_source_revision_sha256' => $priorSourceDigest,
            'price_row_sha256' => $this->priceRowFingerprint($coveredPrice, $date),
        ]);

        $unreceipted = $this->stock('UNRECEIPTED');
        StockPrice::query()->create([
            'stock_id' => $unreceipted->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse_bhavcopy', 'data_source' => 'nse_bhavcopy',
        ]);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'applied',
                'source_revision_sha256' => $priorSourceDigest,
            ]],
        ]], collect([$unreceipted]), 'prior-receipt-before-source-mismatch');
        StockPrice::query()->where('stock_id', $unreceipted->id)->whereDate('price_date', $date)
            ->update(['provider_source' => 'yahoo', 'data_source' => 'yahoo']);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'identity_conflict',
                'failure_stage' => 'identity_validation', 'retry_attempt' => 2,
                'retry_after' => '2026-10-26T20:00:00+05:30', 'source_revision_sha256' => $sourceDigest,
                'coverage_hash' => $this->coverageHash([$unreceipted->id, $conflicted->id, $covered->id]),
                'identity_conflicts' => 1,
                'identity_conflict_samples' => [['stock_id' => $conflicted->id, 'reason' => 'ambiguous_identity']],
                'identity_conflict_samples_truncated' => false,
            ]],
        ]], collect([$unreceipted, $conflicted, $covered]), 'unreceipted-price-conflict');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $unreceipted->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'price_present' => true, 'failure_stage' => 'identity_validation',
            'reason' => 'source_file_identity_conflict',
        ]);

        $truncated = $this->stock('TRUNCATED');
        StockPrice::query()->create([
            'stock_id' => $truncated->id, 'price_date' => '2026-10-27', 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse', 'data_source' => 'nse',
        ]);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => '2026-10-27']],
            'files' => [[
                'exchange' => 'NSE', 'date' => '2026-10-27', 'status' => 'identity_conflict',
                'failure_stage' => 'identity_validation', 'source_revision_sha256' => $sourceDigest,
                'coverage_hash' => $this->coverageHash([$truncated->id]), 'identity_conflicts' => 1,
                'identity_conflict_samples' => [['stock_id' => $conflicted->id, 'reason' => 'ambiguous_identity']],
                'identity_conflict_samples_truncated' => true,
            ]],
        ]], collect([$truncated]), 'synthetic-truncated-identity-evidence');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $truncated->id, 'session_date' => '2026-10-27', 'outcome' => 'systemic_error',
            'price_present' => true, 'failure_stage' => 'identity_validation',
            'reason' => 'source_file_identity_conflict', 'source_revision_sha256' => $sourceDigest,
        ]);
    }

    public function test_legacy_covered_outcome_without_digest_and_row_fingerprint_stays_fail_closed(): void
    {
        $stock = $this->stock('LEGACY_COVERED');
        $other = $this->stock('CONFLICTED');
        $date = '2026-11-12';
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse_bhavcopy', 'data_source' => 'nse_bhavcopy',
        ]);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'applied',
                'source_revision_sha256' => hash('sha256', 'legacy-source'),
            ]],
        ]], collect([$stock]), 'legacy-covered-receipt');
        DB::table('portfolio_universe_price_session_outcomes')->where('stock_id', $stock->id)
            ->where('session_date', $date)->update([
                'price_source_revision_sha256' => null, 'price_row_sha256' => null,
            ]);

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'retry_deferred',
                'failure_stage' => 'identity_validation', 'identity_conflicts' => 1,
                'identity_conflict_samples' => [['stock_id' => $other->id, 'reason' => 'ambiguous_identity']],
                'identity_conflict_samples_truncated' => false,
                'source_revision_sha256' => hash('sha256', 'conflicted-source'),
                'coverage_hash' => $this->coverageHash([$stock->id]), 'retry_attempt' => 2,
                'retry_after' => '2026-11-12T20:00:00+05:30',
            ]],
        ]], collect([$stock, $other]), 'legacy-receipt-conflict-retry');

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'price_present' => true, 'failure_stage' => 'identity_validation',
            'reason' => 'source_file_identity_conflict',
        ]);
    }

    public function test_cached_price_does_not_override_incomplete_conflict_evidence_and_bad_retry(): void
    {
        $date = '2026-10-28';
        $target = $this->stock('CACHED');
        $other = $this->stock('OTHER_CONFLICT');
        $otherId = $other->id;
        $valid = [
            'exchange' => 'NSE', 'date' => $date, 'status' => 'identity_conflict',
            'failure_stage' => 'identity_validation', 'identity_conflicts' => 1,
            'identity_conflict_samples' => [['stock_id' => $otherId, 'reason' => 'ambiguous_identity']],
            'identity_conflict_samples_truncated' => false,
            'source_revision_sha256' => hash('sha256', 'source'), 'coverage_hash' => $this->coverageHash([$target->id]),
            'retry_attempt' => 2, 'retry_after' => '2026-10-28T20:00:00+05:30',
        ];
        $invalidInventories = [
            'missing samples' => array_replace($valid, ['identity_conflict_samples' => null]),
            'missing conflict count' => array_replace($valid, ['identity_conflicts' => null]),
            'count mismatch' => array_replace($valid, ['identity_conflicts' => 2]),
            'duplicate ids' => array_replace($valid, ['identity_conflict_samples' => [
                ['stock_id' => $otherId, 'reason' => 'ambiguous_identity'],
                ['stock_id' => $otherId, 'reason' => 'ambiguous_identity'],
            ], 'identity_conflicts' => 2]),
            'malformed exact id' => array_replace($valid, ['identity_conflict_samples' => [
                ['stock_id' => (string) $target->id, 'reason' => 'ambiguous_identity'],
            ]]),
            'sample outside expected exchange' => array_replace($valid, ['identity_conflict_samples' => [
                ['stock_id' => 999999999, 'reason' => 'ambiguous_identity'],
            ]]),
            'missing revision proof' => array_replace($valid, ['source_revision_sha256' => null]),
            'missing coverage proof' => array_replace($valid, ['coverage_hash' => null]),
            'malformed coverage proof' => array_replace($valid, ['coverage_hash' => 'legacy']),
            'legacy truncation flag' => array_replace($valid, ['identity_conflict_samples_truncated' => null]),
        ];

        foreach ($invalidInventories as $case => $file) {
            $offset = array_search($case, array_keys($invalidInventories), true);
            $session = Carbon::parse($date)->addDays($offset)->toDateString();
            StockPrice::query()->create([
                'stock_id' => $target->id, 'price_date' => $session, 'open_price' => 10, 'high_price' => 11,
                'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
                'volume' => 100, 'provider_source' => 'nse', 'data_source' => 'nse',
            ]);
            $file['date'] = $session;
            app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
                'expected_files' => [['exchange' => 'NSE', 'date' => $session]], 'files' => [$file],
            ]], collect([$target, $other]), 'incomplete-evidence-'.$case);
            $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
                'stock_id' => $target->id, 'session_date' => $session, 'outcome' => 'systemic_error',
                'price_present' => true, 'failure_stage' => 'identity_validation',
                'reason' => 'source_file_identity_conflict',
            ]);
        }

        $badRetry = $valid;
        $badRetry['date'] = '2026-11-09';
        $badRetry['identity_conflict_samples'] = [['stock_id' => $target->id, 'reason' => 'ambiguous_identity']];
        $badRetry['retry_after'] = 'not-a-timestamp';
        StockPrice::query()->create([
            'stock_id' => $target->id, 'price_date' => $badRetry['date'], 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse', 'data_source' => 'nse',
        ]);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $badRetry['date']]], 'files' => [$badRetry],
        ]], collect([$target, $other]), 'bad-retry-with-exact-conflict');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $target->id, 'session_date' => '2026-11-09', 'outcome' => 'systemic_error',
            'price_present' => true, 'failure_stage' => 'receipt_validation', 'reason' => 'invalid_retry_after',
        ]);
    }

    public function test_same_source_price_overwrite_invalidates_the_prior_receipt_trust_fingerprint(): void
    {
        $stock = $this->stock('OVERWRITTEN');
        $other = $this->stock('OTHER');
        $date = '2026-11-10';
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse_bhavcopy', 'data_source' => 'nse_bhavcopy',
        ]);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'applied',
                'source_revision_sha256' => hash('sha256', 'prior-source'),
            ]],
        ]], collect([$stock]), 'prior-exact-row-receipt');
        StockPrice::query()->where('stock_id', $stock->id)->whereDate('price_date', $date)
            ->update(['close_price' => 10.5]);

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'identity_conflict',
                'failure_stage' => 'identity_validation', 'retry_attempt' => 2,
                'retry_after' => '2026-11-10T20:00:00+05:30',
                'source_revision_sha256' => hash('sha256', 'conflict-source'),
                'coverage_hash' => $this->coverageHash([$stock->id]),
                'identity_conflicts' => 1,
                'identity_conflict_samples' => [['stock_id' => $other->id, 'reason' => 'ambiguous_identity']],
                'identity_conflict_samples_truncated' => false,
            ]],
        ]], collect([$stock, $other]), 'same-source-overwrite-after-receipt');

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'systemic_error',
            'price_present' => true, 'failure_stage' => 'identity_validation',
            'reason' => 'source_file_identity_conflict',
        ]);
    }

    public function test_manual_price_is_not_attributed_to_a_valid_exchange_receipt(): void
    {
        $stock = $this->stock('MANUAL_PRICE');
        $date = '2026-11-11';
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'manual', 'data_source' => 'manual',
        ]);

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'applied',
                'source_revision_sha256' => hash('sha256', 'validated-exchange-source'),
            ]],
        ]], collect([$stock]), 'manual-price-with-valid-source-file');

        $outcome = DB::table('portfolio_universe_price_session_outcomes')
            ->where('stock_id', $stock->id)->where('session_date', $date)->first();
        $this->assertSame('covered', $outcome->outcome);
        $this->assertSame('manual', $outcome->resolved_by_source);
        $this->assertNull($outcome->price_source_revision_sha256);
    }

    public function test_provenance_migration_upgrade_and_rollback_are_repeatable(): void
    {
        $table = 'portfolio_universe_price_session_outcomes';
        $rowFingerprint = 'price_row_sha256';
        $receiptFingerprint = 'price_source_revision_sha256';
        $this->assertTrue(Schema::hasTable($table));
        $this->assertTrue(Schema::hasColumn($table, $rowFingerprint));
        $this->assertTrue(Schema::hasColumn($table, $receiptFingerprint));

        Schema::table($table, function ($blueprint) use ($rowFingerprint, $receiptFingerprint): void {
            $blueprint->dropColumn([$rowFingerprint, $receiptFingerprint]);
        });
        $migration = require database_path('migrations/2026_12_02_150000_add_price_provenance_to_universe_price_outcomes.php');

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn($table, $rowFingerprint));
        $this->assertTrue(Schema::hasColumn($table, $receiptFingerprint));

        $migration->down();
        $this->assertFalse(Schema::hasColumn($table, $rowFingerprint));
        $this->assertFalse(Schema::hasColumn($table, $receiptFingerprint));
        $migration->down();

        // Leave the RefreshDatabase schema intact for following feature tests.
        $migration->up();
        $this->assertTrue(Schema::hasColumn($table, $rowFingerprint));
        $this->assertTrue(Schema::hasColumn($table, $receiptFingerprint));
    }

    public function test_legacy_iso_retry_instant_is_persisted_as_utc_and_malformed_value_fails_closed(): void
    {
        $stock = $this->stock();
        $date = '2026-10-26';
        $base = ['expected_files' => [['exchange' => 'NSE', 'date' => $date]]];
        $file = ['exchange' => 'NSE', 'date' => $date, 'status' => 'retry_deferred',
            'failure_stage' => 'exchange_fetch', 'retry_attempt' => 2,
            'retry_after' => '2026-10-26T20:00:00+05:30'];

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => $base + ['files' => [$file]]], collect([$stock]), 'legacy-retry');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date,
            'outcome' => 'provider_error', 'retry_after' => '2026-10-26 14:30:00',
        ]);

        $file['retry_after'] = 'not-a-time';
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => $base + ['files' => [$file]]], collect([$stock]), 'malformed-retry');
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date,
            'outcome' => 'systemic_error', 'failure_stage' => 'receipt_validation',
            'reason' => 'invalid_retry_after', 'retry_after' => null,
        ]);
    }

    public function test_sessions_before_security_entered_stock_master_are_not_counted_as_no_data(): void
    {
        $stock = Stock::query()->create([
            'symbol' => 'RECENT', 'name' => 'RECENT', 'exchange' => 'NSE', 'series' => 'EQ',
            'isin' => 'INE001A01010', 'is_active' => true, 'is_benchmark' => false,
        ]);
        [$bulk] = $this->validFiles(['2026-10-23']);

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => $bulk], collect([$stock]), 'before-master');

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => '2026-10-23',
            'outcome' => 'not_expected', 'reason' => 'before_stock_master_record',
        ]);
        $this->assertDatabaseMissing('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => '2026-10-23', 'outcome' => 'no_data',
        ]);
    }

    public function test_stock_master_creation_instant_is_compared_using_exchange_calendar_date(): void
    {
        $stock = $this->stock();
        $stock->forceFill(['created_at' => Carbon::parse('2026-10-26 20:00:00', 'UTC')])->save();
        [$bulk] = $this->validFiles(['2026-10-26', '2026-10-27']);

        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => $bulk], collect([$stock]), 'market-date-master');

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => '2026-10-26',
            'outcome' => 'not_expected', 'reason' => 'before_stock_master_record',
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => '2026-10-27', 'outcome' => 'no_data',
        ]);
    }

    public function test_historical_backfill_recovery_marks_bar_covered_and_clears_latest_skip_state(): void
    {
        $stock = $this->stock();
        $date = '2026-10-23';
        [$bulk] = $this->validFiles([$date]);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => $bulk], collect([$stock]), 'daily-run');
        DB::table('portfolio_universe_price_symbol_states')->where('stock_id', $stock->id)->update([
            'consecutive_no_data_sessions' => 5, 'skipped_until_session' => '2026-10-30',
        ]);
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'manual', 'data_source' => 'manual',
        ]);

        app(UniversePriceOutcomeService::class)->markRecoveredByHistory($stock, [$date]);

        $this->assertDatabaseHas('portfolio_universe_price_session_outcomes', [
            'stock_id' => $stock->id, 'session_date' => $date, 'outcome' => 'covered',
            'reason' => 'recovered_by_historical_backfill', 'resolved_by_source' => 'manual',
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_symbol_states', [
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 0,
            'last_outcome' => 'covered', 'skipped_until_session' => null,
        ]);
    }

    public function test_older_replay_does_not_mutate_forward_state_but_latest_recovery_does(): void
    {
        $stock = $this->stock();
        DB::table('portfolio_universe_price_symbol_states')->insert([
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 4,
            'last_session_date' => '2026-10-23', 'last_outcome' => 'no_data',
            'skipped_until_session' => '2026-10-30', 'updated_at' => now(),
        ]);

        [$older] = $this->validFiles(['2026-10-20']);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => $older], collect([$stock]), 'historical-replay');
        $this->assertDatabaseHas('portfolio_universe_price_symbol_states', [
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 4,
            'last_session_date' => '2026-10-23', 'last_outcome' => 'no_data',
            'skipped_until_session' => '2026-10-30',
        ]);

        $stockPrice = StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => '2026-10-23', 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse', 'data_source' => 'nse',
        ]);
        [$latest] = $this->validFiles(['2026-10-23']);
        app(UniversePriceOutcomeService::class)->recordRun(['bulk' => $latest], collect([$stock]), 'latest-recovery');
        $this->assertDatabaseHas('portfolio_universe_price_symbol_states', [
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 0,
            'last_session_date' => '2026-10-23', 'last_outcome' => 'covered', 'skipped_until_session' => null,
        ]);
    }

    public function test_manual_reprobe_is_admin_audited_and_resets_only_no_data_state(): void
    {
        $stock = $this->stock();
        DB::table('portfolio_universe_price_symbol_states')->insert([
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 8,
            'last_session_date' => '2026-10-23', 'last_outcome' => 'no_data',
            'skipped_until_session' => '2026-10-30', 'updated_at' => now(),
        ]);

        $service = app(UniversePriceOutcomeService::class);
        $lock = Cache::store('database')->lock('portfolio-universe-price-sync', 60);
        $this->assertTrue($lock->get());
        $this->assertFalse($service->resetForReprobe($stock, null));
        $lock->release();
        $this->assertTrue($service->resetForReprobe($stock, null));

        $this->assertDatabaseHas('portfolio_universe_price_symbol_states', [
            'stock_id' => $stock->id, 'consecutive_no_data_sessions' => 0,
            'skipped_until_session' => null,
        ]);
        $this->assertDatabaseHas('portfolio_universe_price_admin_events', [
            'stock_id' => $stock->id, 'action' => 'manual_reprobe',
        ]);
    }

    public function test_coverage_collapse_needs_two_sessions_against_stable_baseline_and_two_clean_sessions_recover(): void
    {
        $stocks = collect(range(1, 10))->map(fn ($n) => $this->stock('BREADTH'.$n));
        $rows = [];
        $sessions = [
            '2026-10-12' => 1, '2026-10-13' => 1, '2026-10-14' => 1,
            '2026-10-15' => 1, '2026-10-16' => 1, '2026-10-19' => 8, '2026-10-20' => 8,
        ];
        foreach ($sessions as $date => $noDataCount) {
            foreach ($stocks as $index => $stock) {
                $rows[] = [
                    'stock_id' => $stock->id, 'session_date' => $date, 'exchange' => 'NSE',
                    'outcome' => $index < $noDataCount ? 'no_data' : 'covered',
                    'attempt_count' => 0, 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        DB::table('portfolio_universe_price_session_outcomes')->insert($rows);
        $service = app(UniversePriceOutcomeService::class);
        $this->assertSame('NSE', $service->systemicCoverageCollapse()['exchange']);
        $this->assertSame(80, $service->systemicCoverageCollapse()['no_data_share_percent']);

        foreach (['2026-10-21', '2026-10-22'] as $date) {
            foreach ($stocks as $stock) {
                DB::table('portfolio_universe_price_session_outcomes')->insert([
                    'stock_id' => $stock->id, 'session_date' => $date, 'exchange' => 'NSE',
                    'outcome' => 'covered', 'attempt_count' => 0, 'observed_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $this->assertNull($service->systemicCoverageCollapse());
    }

    public function test_coverage_collapse_does_not_treat_separated_observations_as_consecutive_sessions(): void
    {
        $stocks = collect(range(1, 10))->map(fn ($n) => $this->stock('GAP'.$n));
        $rows = [];
        $sessions = [
            '2026-10-12' => 1, '2026-10-13' => 1, '2026-10-14' => 1,
            '2026-10-15' => 1, '2026-10-16' => 1, '2026-10-20' => 8, '2026-10-22' => 8,
        ];
        foreach ($sessions as $date => $noDataCount) {
            foreach ($stocks as $index => $stock) {
                $rows[] = [
                    'stock_id' => $stock->id, 'session_date' => $date, 'exchange' => 'NSE',
                    'outcome' => $index < $noDataCount ? 'no_data' : 'covered',
                    'attempt_count' => 0, 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        DB::table('portfolio_universe_price_session_outcomes')->insert($rows);

        $this->assertNull(app(UniversePriceOutcomeService::class)->systemicCoverageCollapse());
    }
}
