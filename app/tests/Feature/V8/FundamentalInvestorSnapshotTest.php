<?php

namespace Tests\Feature\V8;

use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\User;
use App\Services\Fundamentals\FundamentalDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FundamentalInvestorSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_fundamentals_api_returns_summary_and_resolves_market_price(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $stock = Stock::query()->create(['symbol' => 'TCS', 'exchange' => 'NSE', 'name' => 'TCS']);
        $this->defaultPortfolioFor($user);

        app(FundamentalDataService::class)->storeFacts($stock, [[
            'statement_type' => 'income_statement',
            'cadence' => 'quarterly',
            'fact_key' => 'revenue',
            'period_end' => '2025-03-31',
            'value' => 1000,
            'availability_date' => '2025-06-01',
        ]]);

        StockPrice::query()->create([
            'stock_id' => $stock->id,
            'price_date' => '2025-06-15',
            'close_price' => 400,
            'adjusted_close_price' => 400,
            'data_source' => 'test',
        ]);

        $this->actingAs($user)->withProfileHeader($user)
            ->getJson("/api/v1/stocks/{$stock->id}/fundamentals?as_of=2025-06-20")
            ->assertOk()
            ->assertJsonPath('data.market_price', 400)
            ->assertJsonPath('data.summary.0.id', 'market_cap')
            ->assertJsonPath('data.summary.0.provenance.derived', true)
            ->assertJsonPath('data.summary.0.provenance.latest_period_end', '2025-03-31')
            ->assertJsonFragment(['id' => 'free_cash_flow'])
            ->assertJsonCount(12, 'data.summary');
    }

    public function test_fundamentals_history_groups_periods(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $stock = Stock::query()->create(['symbol' => 'INFY', 'exchange' => 'NSE', 'name' => 'Infosys']);
        $this->defaultPortfolioFor($user);
        $service = app(FundamentalDataService::class);
        $service->storeFacts($stock, [
            [
                'statement_type' => 'income_statement',
                'cadence' => 'quarterly',
                'fact_key' => 'revenue',
                'period_end' => '2025-03-31',
                'value' => 120,
                'availability_date' => '2025-06-01',
            ],
            [
                'statement_type' => 'income_statement',
                'cadence' => 'quarterly',
                'fact_key' => 'revenue',
                'period_end' => '2024-03-31',
                'value' => 100,
                'availability_date' => '2024-06-01',
            ],
        ]);

        $this->actingAs($user)->withProfileHeader($user)
            ->getJson("/api/v1/stocks/{$stock->id}/fundamentals/history?cadence=quarterly")
            ->assertOk()
            ->assertJsonCount(2, 'data.periods')
            ->assertJsonPath('data.rows.0.cells.0.yoy_pct', 20);
    }

    public function test_metric_history_returns_ttm_points_at_quarterly_pit_dates(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $stock = Stock::query()->create(['symbol' => 'HDFC', 'exchange' => 'NSE', 'name' => 'HDFC Bank']);
        $this->defaultPortfolioFor($user);
        $service = app(FundamentalDataService::class);
        foreach (['2024-06-30', '2024-09-30', '2024-12-31', '2025-03-31'] as $period) {
            $service->storeFacts($stock, [[
                'statement_type' => 'income_statement',
                'cadence' => 'quarterly',
                'fact_key' => 'net_income',
                'period_end' => $period,
                'value' => 2.5,
                'availability_date' => '2025-06-01',
            ]]);
        }
        $service->storeFacts($stock, [[
            'statement_type' => 'balance_sheet',
            'cadence' => 'quarterly',
            'fact_key' => 'equity',
            'period_end' => '2025-03-31',
            'value' => 100,
            'availability_date' => '2025-06-01',
        ]]);

        $this->actingAs($user)->withProfileHeader($user)
            ->getJson("/api/v1/stocks/{$stock->id}/fundamentals/metrics/roe/history?as_of=2025-06-20")
            ->assertOk()
            ->assertJsonPath('data.metric', 'roe')
            ->assertJsonPath('data.points.0.value', 10);
    }

    public function test_valuation_metric_history_defaults_to_monthly_adjusted_price_series(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $stock = Stock::query()->create(['symbol' => 'PECO', 'exchange' => 'NSE', 'name' => 'PE Co']);
        $this->defaultPortfolioFor($user);
        $service = app(FundamentalDataService::class);
        foreach (['2024-06-30', '2024-09-30', '2024-12-31', '2025-03-31'] as $period) {
            $service->storeFacts($stock, [[
                'statement_type' => 'income_statement',
                'cadence' => 'quarterly',
                'fact_key' => 'eps',
                'period_end' => $period,
                'value' => 1.0,
                'availability_date' => '2025-06-01',
            ]]);
        }
        foreach (['2025-06-10', '2025-06-20', '2025-07-15'] as $date) {
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => $date,
                'close_price' => 100,
                'adjusted_close_price' => 100,
                'data_source' => 'test',
            ]);
        }

        $this->actingAs($user)->withProfileHeader($user)
            ->getJson("/api/v1/stocks/{$stock->id}/fundamentals/metrics/pe/history?as_of=2025-07-20&range=1y")
            ->assertOk()
            ->assertJsonPath('data.metric', 'pe')
            ->assertJsonPath('data.frequency', 'monthly')
            ->assertJsonPath('data.price_basis', 'adjusted_close')
            ->assertJsonCount(2, 'data.points');
    }

    public function test_daily_valuation_history_uses_one_fact_read_for_multiple_price_days(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $stock = Stock::query()->create(['symbol' => 'QRY', 'exchange' => 'NSE', 'name' => 'Query Co']);
        $this->defaultPortfolioFor($user);
        $service = app(FundamentalDataService::class);
        foreach (['2024-06-30', '2024-09-30', '2024-12-31', '2025-03-31'] as $period) {
            $service->storeFacts($stock, [[
                'statement_type' => 'income_statement',
                'cadence' => 'quarterly',
                'fact_key' => 'eps',
                'period_end' => $period,
                'value' => 1.0,
                'availability_date' => '2025-06-01',
            ]]);
        }
        foreach (['2025-06-10', '2025-06-12', '2025-06-14', '2025-06-16', '2025-06-18', '2025-06-20'] as $date) {
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => $date,
                'close_price' => 100,
                'adjusted_close_price' => 100,
                'data_source' => 'test',
            ]);
        }

        $factSelects = 0;
        DB::listen(function (QueryExecuted $query) use (&$factSelects): void {
            $sql = strtolower($query->sql);
            if (str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'stox_fundamental_facts')) {
                $factSelects++;
            }
        });

        $this->actingAs($user)->withProfileHeader($user)
            ->getJson("/api/v1/stocks/{$stock->id}/fundamentals/metrics/pe/history?as_of=2025-06-30&range=1y&frequency=daily")
            ->assertOk()
            ->assertJsonCount(6, 'data.points')
            ->assertJsonPath('data.points.0.value', 25)
            ->assertJsonPath('data.points.5.value', 25);

        // P/E history needs one EPS revision-chain read for the full date range,
        // independent of the number of valid adjusted-price rows.
        $this->assertSame(1, $factSelects);
    }

    public function test_batched_historical_ttm_eps_matches_metric_at_each_pit_date(): void
    {
        $stock = Stock::query()->create(['symbol' => 'PIT', 'exchange' => 'NSE', 'name' => 'PIT Co']);
        $service = app(FundamentalDataService::class);
        foreach ([
            ['period' => '2024-06-30', 'value' => 1.0, 'availability' => '2024-08-01'],
            ['period' => '2024-09-30', 'value' => 2.0, 'availability' => '2024-11-01'],
            ['period' => '2024-12-31', 'value' => 3.0, 'availability' => '2025-02-01'],
            ['period' => '2025-03-31', 'value' => 4.0, 'availability' => '2025-05-01'],
        ] as $fact) {
            $service->storeFacts($stock, [[
                'statement_type' => 'income_statement',
                'cadence' => 'quarterly',
                'fact_key' => 'eps',
                'period_end' => $fact['period'],
                'value' => $fact['value'],
                'availability_date' => $fact['availability'],
            ]]);
        }
        $service->storeFacts($stock, [[
            'statement_type' => 'income_statement',
            'cadence' => 'quarterly',
            'fact_key' => 'eps',
            'period_end' => '2025-03-31',
            'value' => 5.0,
            'availability_date' => '2025-06-01',
        ]]);
        $service->storeFacts($stock, [[
            'statement_type' => 'income_statement',
            'cadence' => 'quarterly',
            'fact_key' => 'eps',
            'period_end' => '2025-03-31',
            'value' => 0.0,
            'availability_date' => '2025-06-03',
        ]]);
        $service->storeFacts($stock, [[
            'statement_type' => 'income_statement',
            'cadence' => 'quarterly',
            'fact_key' => 'eps',
            'period_end' => '2024-06-30',
            'value' => 9.0,
            'availability_date' => '2025-06-03',
            'source_meta' => ['availability_quality' => 'non_pit'],
        ]]);
        foreach (['2024-06-30', '2024-09-30', '2024-12-31'] as $period) {
            $service->storeFacts($stock, [[
                'statement_type' => 'income_statement',
                'cadence' => 'quarterly',
                'fact_key' => 'eps',
                'period_end' => $period,
                'value' => 0.0,
                'availability_date' => '2025-06-03',
            ]]);
        }
        $service->storeFacts($stock, [[
            'statement_type' => 'income_statement',
            'cadence' => 'quarterly',
            'fact_key' => 'eps',
            'period_end' => '2025-03-31',
            'value' => -1.0,
            'availability_date' => '2025-06-05',
        ]]);

        $dates = array_map(\Illuminate\Support\Carbon::parse(...), [
            '2024-07-31', // no PIT facts yet
            '2025-04-30', // latest quarter is not available
            '2025-05-15', // four consecutive quarters, original revision
            '2025-06-02', // revised latest quarter
            '2025-06-04', // four revisions sum to exactly zero
            '2025-06-06', // negative TTM EPS remains unavailable for P/E
        ]);
        $batched = $service->ttmEpsSumsAtDates($stock, $dates);
        foreach ($dates as $date) {
            $oldMetricValue = $service->metric($stock, 'pe', 'ttm', $date, 100)['value'];
            $eps = $batched[$date->toDateString()];
            $batchedMetricValue = $eps !== null && $eps > 0 ? round(100 / $eps, 6) : null;
            $this->assertSame($oldMetricValue, $batchedMetricValue, $date->toDateString());
        }

        $this->assertSame(10.0, $batched['2025-05-15']);
        $this->assertSame(11.0, $batched['2025-06-02']);
        $this->assertSame(0.0, $batched['2025-06-04']);
        $this->assertSame(-1.0, $batched['2025-06-06']);
        $this->assertNull($service->metric($stock, 'pe', 'ttm', \Carbon\Carbon::parse('2025-06-04'), 100)['value']);
        $this->assertNull($service->metric($stock, 'pe', 'ttm', \Carbon\Carbon::parse('2025-06-06'), 100)['value']);
        $this->assertNull($batched['2024-07-31']);
        $this->assertNull($batched['2025-04-30']);
    }

    public function test_daily_pb_and_ps_histories_batch_fact_reads_and_match_per_date_metrics(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $stock = Stock::query()->create(['symbol' => 'PBPS', 'exchange' => 'NSE', 'name' => 'Book Sales Co']);
        $this->defaultPortfolioFor($user);
        $service = app(FundamentalDataService::class);
        foreach ([
            ['fact_key' => 'revenue', 'period' => '2024-06-30', 'value' => 10.0],
            ['fact_key' => 'revenue', 'period' => '2024-09-30', 'value' => 10.0],
            ['fact_key' => 'revenue', 'period' => '2024-12-31', 'value' => 10.0],
            ['fact_key' => 'revenue', 'period' => '2025-03-31', 'value' => 10.0],
            ['fact_key' => 'equity', 'period' => '2025-03-31', 'value' => 200.0],
            ['fact_key' => 'shares_outstanding', 'period' => '2025-03-31', 'value' => 10.0],
        ] as $fact) {
            $service->storeFacts($stock, [[
                'statement_type' => $fact['fact_key'] === 'revenue' ? 'income_statement' : 'balance_sheet',
                'cadence' => 'quarterly', 'fact_key' => $fact['fact_key'],
                'period_end' => $fact['period'], 'value' => $fact['value'], 'availability_date' => '2025-06-01',
            ]]);
        }
        $service->storeFacts($stock, [[
            'statement_type' => 'balance_sheet', 'cadence' => 'quarterly', 'fact_key' => 'equity',
            'period_end' => '2025-03-31', 'value' => 0.0, 'availability_date' => '2025-06-25',
        ]]);
        $service->storeFacts($stock, [[
            'statement_type' => 'balance_sheet', 'cadence' => 'quarterly', 'fact_key' => 'equity',
            'period_end' => '2025-03-31', 'value' => 999.0, 'availability_date' => '2025-06-26',
            'source_meta' => ['availability_quality' => 'non_pit'],
        ]]);
        foreach (['2024-06-30', '2024-09-30', '2024-12-31', '2025-03-31'] as $period) {
            $service->storeFacts($stock, [[
                'statement_type' => 'income_statement', 'cadence' => 'quarterly', 'fact_key' => 'revenue',
                'period_end' => $period, 'value' => 0.0, 'availability_date' => '2025-06-23',
            ]]);
        }
        $service->storeFacts($stock, [[
            'statement_type' => 'income_statement', 'cadence' => 'quarterly', 'fact_key' => 'revenue',
            'period_end' => '2025-03-31', 'value' => -1.0, 'availability_date' => '2025-06-27',
        ]]);

        $dates = [];
        $date = \Carbon\Carbon::parse('2025-06-01');
        for ($day = 0; $day < 30; $day++) {
            $pitDate = $date->copy()->addDays($day)->toDateString();
            $price = 100.0 + $day;
            $dates[$pitDate] = $price;
            StockPrice::query()->create([
                'stock_id' => $stock->id, 'price_date' => $pitDate, 'close_price' => $price,
                'adjusted_close_price' => $price, 'data_source' => 'test',
            ]);
        }
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => '2025-05-31', 'close_price' => 100,
            'adjusted_close_price' => 0, 'data_source' => 'test',
        ]);
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => '2025-05-30', 'close_price' => 90,
            'adjusted_close_price' => 90, 'data_source' => 'test',
        ]);
        $dates['2025-05-30'] = 90.0;

        $measurementMode = 'baseline';
        $measuredMetric = 'pb';
        $baselineReads = ['pb' => 0, 'ps' => 0];
        $optimizedReads = 0;
        DB::listen(function (QueryExecuted $query) use (&$measurementMode, &$measuredMetric, &$baselineReads, &$optimizedReads): void {
            $sql = strtolower(ltrim($query->sql));
            if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'stox_fundamental_facts')) {
                return;
            }
            if ($measurementMode === 'optimized') {
                $optimizedReads++;
            } elseif ($measurementMode === 'baseline') {
                $baselineReads[$measuredMetric]++;
            }
        });

        $expected = [];
        foreach ($dates as $pitDate => $price) {
            $pit = \Carbon\Carbon::parse($pitDate);
            foreach (['pb', 'ps'] as $metric) {
                $measuredMetric = $metric;
                // Existing metric() eagerly resolves eight TTM flows plus factMap,
                // causing nine fact reads per date for both valuation metrics.
                $expected[$pitDate][$metric] = $service->metric($stock, $metric, 'ttm', $pit, $price)['value'];
            }
        }
        $measurementMode = 'optimized';
        foreach (['pb', 'ps'] as $metric) {
            $response = $this->actingAs($user)->withProfileHeader($user)
                ->getJson("/api/v1/stocks/{$stock->id}/fundamentals/metrics/{$metric}/history?as_of=2025-06-30&range=1y&frequency=daily")
                ->assertOk()
                ->assertJsonCount(31, 'data.points');
            foreach ($response->json('data.points') as $point) {
                $this->assertEquals($expected[$point['as_of']][$metric], $point['value'], $metric.' '.$point['as_of']);
            }
        }
        $measurementMode = 'unmeasured';
        foreach (['pb', 'ps'] as $metric) {
            $monthly = $this->actingAs($user)->withProfileHeader($user)
                ->getJson("/api/v1/stocks/{$stock->id}/fundamentals/metrics/{$metric}/history?as_of=2025-06-30&range=1y&frequency=monthly")
                ->assertOk()
                ->assertJsonCount(2, 'data.points');
            $this->assertSame('2025-06-30', $monthly->json('data.points.1.as_of'));
            $this->assertEquals($expected['2025-06-30'][$metric], $monthly->json('data.points.1.value'));
        }

        $this->assertSame(['pb' => 279, 'ps' => 279], $baselineReads);
        $this->assertSame(2, $optimizedReads, 'Each P/B or P/S history uses one fact read regardless of date count.');
        $this->assertNull($expected['2025-05-30']['pb'], 'No fundamentals available at the earlier PIT date.');
        $this->assertNull($expected['2025-06-23']['ps'], 'Zero TTM revenue makes P/S unavailable.');
        $this->assertNull($expected['2025-06-27']['ps'], 'Negative TTM revenue makes P/S unavailable.');
        $this->assertNull($expected['2025-06-25']['pb']);
        $this->assertNull($expected['2025-06-26']['pb'], 'A non-PIT equity revision must not replace the zero PIT equity fact.');
    }

    public function test_pb_ps_batch_falls_back_to_legacy_for_cross_identity_revision_ties(): void
    {
        $stock = Stock::query()->create(['symbol' => 'TIES', 'exchange' => 'NSE', 'name' => 'Tie Co']);
        $service = app(FundamentalDataService::class);
        foreach ([
            ['type' => 'balance_sheet', 'basis' => 'consolidated', 'key' => 'equity', 'value' => 100.0, 'available' => '2025-01-10'],
            ['type' => 'cash_flow', 'basis' => 'consolidated', 'key' => 'equity', 'value' => 300.0, 'available' => '2025-01-20'],
            ['type' => 'balance_sheet', 'basis' => 'consolidated', 'key' => 'shares_outstanding', 'value' => 10.0, 'available' => '2025-01-10'],
        ] as $fact) {
            $service->storeFacts($stock, [[
                'statement_type' => $fact['type'], 'statement_basis' => $fact['basis'],
                'cadence' => 'quarterly', 'fact_key' => $fact['key'], 'period_end' => '2024-12-31',
                'value' => $fact['value'], 'availability_date' => $fact['available'],
            ]]);
        }
        $dates = ['2025-01-15' => 100.0, '2025-01-25' => 100.0];
        $expected = [];
        foreach ($dates as $date => $price) {
            foreach (['pb', 'ps'] as $metric) {
                $expected[$date][$metric] = $service->metric($stock, $metric, 'ttm', \Carbon\Carbon::parse($date), $price)['value'];
            }
        }

        $actual = $service->pbAndPsAtDates($stock, $dates);
        $this->assertSame($expected, $actual);
        $this->assertNotSame($actual['2025-01-15']['pb'], $actual['2025-01-25']['pb']);
    }
}
