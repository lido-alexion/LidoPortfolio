<?php

namespace Tests\Feature;

use App\Models\Holding;
use App\Models\PortfolioProfile;
use App\Models\Stock;
use App\Models\StockMetric;
use App\Models\Transaction;
use App\Models\User;
use App\Services\HoldingsCalculationService;
use App\Services\ProfileSettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Fixtures\HoldingsRollbackDiagnostics;

require_once __DIR__.'/../Fixtures/holdings-get-ci-guard.php';
require_once __DIR__.'/../Fixtures/HoldingsRollbackDiagnostics.php';

/**
 * Test-only repair acceptance candidate, expected RED before atomic admission.
 * No wrapper transaction: that would conceal a missing application boundary.
 * Uses the existing disposable hosted backend only, never production data.
 */
final class HoldingsRecalculationAtomicityTest extends TestCase
{
    private ?HoldingsRollbackDiagnostics $diagnostics = null;
    private ?User $fixtureUser = null;
    private array $fixtureStocks = [];
    private bool $connectionVerified = false;

    protected function setUp(): void
    {
        $this->diagnostics = new HoldingsRollbackDiagnostics($this->providedData()[0] ?? null);
        $this->diagnostics->stage('guards');
        try {
            if (getenv('GITHUB_ACTIONS') !== 'true') {
                $this->markTestSkipped('Requires canonical disposable hosted MySQL.');
            }
            assertHoldingsGetHostedEnvironment();
            $this->diagnostics->stage('bootstrap');
            parent::setUp();
            $this->diagnostics->stage('preflight');
            assertHoldingsGetConnectionConfiguration(config('database.connections.'.config('database.default')));
            $this->connectionVerified = true;
            Http::preventStrayRequests();
            config(['api_failure_reporting.enabled' => false]);
            self::assertSame(0, DB::transactionLevel());
            self::assertStringStartsWith('8.4.', (string) DB::selectOne('SELECT VERSION() AS version')->version);
            self::assertSame(1, (int) DB::selectOne('SELECT @@foreign_key_checks AS enabled')->enabled);
            $this->diagnostics->passed();
        } catch (\Throwable $error) {
            $this->diagnostics->failure($error);
            throw $error;
        }
    }

    protected function tearDown(): void
    {
        $this->diagnostics?->stage('cleanup');
        try {
            try {
                if ($this->connectionVerified) {
                    // Recover a leaked candidate transaction only after the test has
                    // asserted transactionLevel; cleanup never makes the test pass.
                    while (DB::transactionLevel() > 0) {
                        DB::rollBack();
                    }
                    $this->fixtureUser?->delete();
                    foreach ($this->fixtureStocks as $stock) {
                        $stock->delete();
                    }
                }
            } finally {
                parent::tearDown();
            }
            $this->diagnostics?->passed();
        } catch (\Throwable $error) {
            $this->diagnostics?->failure($error);
            throw $error;
        }
    }

    public static function entryPoints(): array
    {
        return [
            'whole profile including earlier stock' => ['recalculateForProfile', 2],
            'representative stock holding' => ['recalculateForProfileStock', 1],
            'all stock owner lots' => ['recalculateOwnerLotsForProfileStock', 1],
        ];
    }

    #[DataProvider('entryPoints')]
    public function test_failure_after_persistence_rolls_back_the_entire_recalculation(string $method, int $stockCount): void
    {
        $this->diagnostics->stage('fixtures');
        try {
            $tag = bin2hex(random_bytes(6));
            $this->fixtureUser = User::query()->create(['name' => 'Synthetic atomicity',
                'email' => 'atomicity-'.$tag.'@example.test', 'password' => 'synthetic-only-password']);
            $profile = PortfolioProfile::query()->create(['user_id' => $this->fixtureUser->id,
                'name' => 'Synthetic atomicity', 'is_default' => true]);
            for ($i = 0; $i < $stockCount; $i++) {
                $stock = Stock::query()->create(['symbol' => 'AT'.$i.$tag, 'name' => 'Synthetic atomicity',
                    'exchange' => 'NSE', 'is_active' => true, 'is_benchmark' => false]);
                $this->fixtureStocks[] = $stock;
                StockMetric::query()->create(['stock_id' => $stock->id, 'tracking_active' => true,
                    'highest_close' => 123, 'latest_close' => 120, 'trailing_stop_price' => 110,
                    'stoploss_percent' => 7, 'updated_at' => '2026-01-01 00:00:00']);
                foreach (['buy', 'sell'] as $index => $type) {
                    Transaction::query()->create(['profile_id' => $profile->id, 'stock_id' => $stock->id,
                        'type' => $type, 'quantity' => 2, 'price' => 100 + $index * 10, 'fees' => 1,
                        'owner_key' => Holding::OWNER_UNMANAGED, 'source' => Transaction::SOURCE_MANUAL,
                        'transaction_date' => '2026-01-0'.($index + 1)]);
                }
                // Deliberately stale derived state: a failed rebuild must restore
                // it exactly, rather than leave a partially committed "repair".
                Holding::query()->create(['profile_id' => $profile->id, 'stock_id' => $stock->id,
                    'owner_key' => Holding::OWNER_UNMANAGED, 'strategy_id' => null, 'quantity' => 2,
                    'avg_buy_price' => 100, 'invested_amount' => 200, 'filled_amount' => 200,
                    'target_amount' => null, 'total_fees' => 1, 'realized_profit' => 0,
                    'updated_at' => '2026-01-01 00:00:00']);
            }
            $this->diagnostics->stage('before-snapshot');
            $before = $this->snapshot((int) $profile->id);
            $this->diagnostics->stage('invocation');
            $failure = new \RuntimeException('Synthetic failure after real holdings persistence');
            $service = new class(app(ProfileSettingsService::class)) extends HoldingsCalculationService {
                public int $completedStocks = 0;
                public int $failAfter;
                public \RuntimeException $failure;

                protected function persistBlendedLot(PortfolioProfile $profile, Stock $stock, Collection $transactions): Holding
                {
                    $holding = parent::persistBlendedLot($profile, $stock, $transactions);
                    if (++$this->completedStocks === $this->failAfter) {
                        throw $this->failure;
                    }
                    return $holding;
                }
            };
            $service->failAfter = $stockCount;
            $service->failure = $failure;
            $caught = null;
            try {
                if ($method === 'recalculateForProfile') {
                    $service->recalculateForProfile($profile);
                } else {
                    $service->$method($profile, $this->fixtureStocks[0]);
                }
            } catch (\Throwable $error) {
                $caught = $error;
            }
            $this->diagnostics->stage('exception-identity');
            self::assertSame($failure, $caught, 'Original failure must escape; no suppression or replacement.');
            $this->diagnostics->stage('persistence-count');
            self::assertSame($stockCount, $service->completedStocks, 'Real persistence must precede the fault.');
            $this->diagnostics->stage('transaction-depth');
            self::assertSame(0, DB::transactionLevel(), 'Application must close its transaction before returning.');
            $this->diagnostics->stage('after-snapshot');
            $after = $this->snapshot((int) $profile->id);
            $this->diagnostics->stage('snapshot-equality');
            self::assertSame($before, $after,
                'Rollback includes earlier stocks, holding identities, metrics and ledger rows.');
            $this->diagnostics->passed();
        } catch (\Throwable $error) {
            $this->diagnostics->failure($error);
            throw $error;
        }
    }

    private function snapshot(int $profile): array
    {
        $snapshot = [];
        foreach (['portfolio_holdings', 'portfolio_transactions', 'portfolio_cash_accounts',
            'portfolio_cash_ledger_entries', 'portfolio_transaction_request_receipts'] as $table) {
            $snapshot[$table] = DB::table($table)->where('profile_id', $profile)->orderBy('id')
                ->get()->map(fn ($row) => (array) $row)->all();
        }
        $snapshot['metrics'] = DB::table('portfolio_stock_metrics')
            ->whereIn('stock_id', array_map(fn (Stock $stock) => $stock->id, $this->fixtureStocks))
            ->orderBy('stock_id')->get()->map(fn ($row) => (array) $row)->all();
        return $snapshot;
    }
}
