<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\CashLedgerEntry;
use App\Models\Holding;
use App\Models\PortfolioProfile;
use App\Models\Stock;
use App\Models\StockMetric;
use App\Models\TradingStrategy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\HoldingsCalculationService;
use App\Services\TransactionRealizationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Fixtures\HoldingsGetDiagnostics;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/holdings-get-ci-guard.php';
require_once __DIR__.'/../Fixtures/HoldingsGetDiagnostics.php';

/**
 * Hosted-only regression candidate: expected RED on unfixed source.
 * No RefreshDatabase: fixtures must be committed and visible to both workers.
 * No database creation, migrations, hooks, schema edits or disabled constraints.
 */
class HoldingsGetConcurrencyTest extends TestCase
{
    private array $users = [];
    private array $stocks = [];
    private array $processes = [];
    private ?string $directory = null;
    private bool $connectionVerified = false;

    private ?HoldingsGetDiagnostics $diagnostics = null;

    protected function setUp(): void
    {
        $this->diagnostics = new HoldingsGetDiagnostics(str_contains($this->name(), 'sell_navigation') ? 'mixed-get' : 'holdings-get');
        try {
            $this->diagnostics->stage('host-guard');
            $this->setUpHosted();
        } catch (\Throwable $error) {
            $this->diagnostics->failure($error);
            throw $error;
        }
    }

    private function setUpHosted(): void
    {
        if (getenv('GITHUB_ACTIONS') !== 'true') {
            $this->markTestSkipped('Requires the existing disposable GitHub-hosted MySQL backend; never run on the production host.');
        }
        assertHoldingsGetHostedEnvironment();
        $this->diagnostics->stage('bootstrap');
        parent::setUp();
        $this->diagnostics->stage('connection-guard');
        assertHoldingsGetConnectionConfiguration(config('database.connections.'.config('database.default')));
        $this->connectionVerified = true;
        Http::preventStrayRequests();
        config(['api_failure_reporting.enabled' => false]);
        $this->diagnostics->stage('schema-preflight');
        self::assertSame(0, DB::transactionLevel(), 'Committed fixtures required; do not add RefreshDatabase/DatabaseTransactions.');
        self::assertStringStartsWith('8.4.', (string) DB::selectOne('SELECT VERSION() AS version')->version);
        self::assertSame(1, (int) DB::selectOne('SELECT @@foreign_key_checks AS enabled')->enabled);
        $index = DB::select("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'portfolio_holdings'
            AND INDEX_NAME = 'pph_prof_stock_owner_uq' AND NON_UNIQUE = 0 ORDER BY SEQ_IN_INDEX");
        self::assertSame(['profile_id', 'stock_id', 'owner_key'], array_column($index, 'COLUMN_NAME'));
        self::assertNotEmpty(DB::select("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'portfolio_holdings'
            AND COLUMN_NAME = 'profile_id' AND REFERENCED_TABLE_NAME = 'portfolio_profiles'
            AND REFERENCED_COLUMN_NAME = 'id'"), 'The real FK is the barrier; do not add a fixture FK.');
    }

    protected function tearDown(): void
    {
        $this->diagnostics?->stage('cleanup');
        try {
            foreach ($this->processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            if ($this->connectionVerified) {
                if (config('database.connections.holdings_get_gate')) {
                    $gate = DB::connection('holdings_get_gate');
                    if ($gate->transactionLevel() > 0) {
                        $gate->rollBack();
                    }
                    DB::purge('holdings_get_gate');
                }
                foreach ($this->users as $user) {
                    $user->tokens()->delete();
                    $user->delete(); // Only this test's profiles and dependent fixtures.
                }
                foreach ($this->stocks as $stock) {
                    $stock->delete();
                }
            }
            if ($this->directory !== null) {
                foreach (['start', 'ready-0', 'ready-1', 'ready-0.tmp', 'ready-1.tmp'] as $name) {
                    if (is_file($this->directory.'/'.$name)) {
                        unlink($this->directory.'/'.$name);
                    }
                }
                rmdir($this->directory);
            }
        } catch (\Throwable $error) {
            $this->diagnostics?->failure($error);
            throw $error;
        } finally {
            try {
                parent::tearDown();
            } catch (\Throwable $error) {
                $this->diagnostics?->failure($error);
                throw $error;
            }
        }
    }

    public function test_sell_navigation_transaction_get_and_holdings_get_preserve_financial_state(): void
    {
        $this->assertConcurrentGets(['/api/transactions?scope=open&per_page=500', '/api/holdings']);
    }

    public function test_overlapping_holdings_gets_preserve_financial_state(): void
    {
        $this->assertConcurrentGets(['/api/holdings', '/api/holdings']);
    }

    private function assertConcurrentGets(array $uris): void
    {
        try {
            $this->runConcurrentGets($uris);
            $this->diagnostics->stage('complete');
            $this->diagnostics->publish('passed');
        } catch (\Throwable $error) {
            $this->recordWorkerCategories();
            $this->diagnostics->failure($error);
            throw $error; // Preserve the exact canonical PHPUnit failure.
        }
    }

    private function runConcurrentGets(array $uris): void
    {
        $this->diagnostics->stage('fixtures');
        [$user, $profile, $foreign, $closed, $open, $prefill, $a, $b] = $this->fixtures();
        $profileIds = [$profile->id, $foreign->id];
        $ledgerBefore = $this->ledgerSnapshot($profileIds);
        $foreignBefore = $this->foreignHoldingsSnapshot((int) $foreign->id);
        $expectedHoldings = $this->holdingsSnapshot([$profile->id]);
        $token = $user->createToken('holdings-get-synthetic', ['portfolio:read'])->plainTextToken;

        // First prove both real routes work serially with these credentials/data.
        // Exact economic expectations below prevent blessing a corrupt serial oracle.
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Profile-Id' => (string) $profile->id]);
        $this->diagnostics->stage('serial-transactions');
        $this->getJson('/api/transactions?scope=open&per_page=500')->assertOk();
        $this->diagnostics->stage('serial-holdings');
        $this->getJson('/api/holdings')->assertOk();
        $this->diagnostics->stage('serial-invariant');
        self::assertSame($expectedHoldings, $this->holdingsSnapshot([$profile->id]));
        self::assertSame($ledgerBefore, $this->ledgerSnapshot($profileIds));

        $this->diagnostics->stage('gate-setup');
        $this->directory = sys_get_temp_dir().'/stox_holdings_get_'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->directory, 0700));
        config(['database.connections.holdings_get_gate' => config('database.connections.mysql')]);
        $gate = DB::connection('holdings_get_gate');
        $gateId = (int) $gate->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $gate->beginTransaction();
        $gate->table('portfolio_profiles')->where('id', $profile->id)->lockForUpdate()->firstOrFail();
        $workerIds = [];
        $phases = [];
        try {
            foreach ($uris as $worker => $uri) {
                $process = new Process([PHP_BINARY, base_path('tests/Fixtures/holdings-get-http.php')], base_path(), [
                    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
                    'APP_KEY' => 'base64:'.base64_encode(str_repeat('x', 32)),
                    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
                    'DB_DATABASE' => 'lidoportfolio_ci', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => 'root',
                    'DB_URL' => '', 'DB_SOCKET' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
                    'QUEUE_CONNECTION' => 'database', 'API_FAILURE_REPORTING_ENABLED' => 'false',
                    'TELESCOPE_ENABLED' => 'false', 'PULSE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
                ], json_encode(['worker' => $worker, 'uri' => $uri, 'profile' => $profile->id,
                    'token' => $token, 'directory' => $this->directory], JSON_THROW_ON_ERROR), 45);
                $this->processes[] = $process;
                $process->start();
            }
            $this->diagnostics->stage('workers-ready');
            $this->await(function () use (&$workerIds): bool {
                foreach ([0, 1] as $worker) {
                    $file = $this->directory.'/ready-'.$worker;
                    if (! is_file($file)) {
                        return false;
                    }
                    $workerIds[$worker] = (int) file_get_contents($file);
                }
                return true;
            }, 'Both HTTP workers must bootstrap and report their actual connections.');
            self::assertCount(2, array_unique($workerIds));
            self::assertNotContains($gateId, $workerIds);
            $this->diagnostics->stage('barrier');
            touch($this->directory.'/start');
            $this->await(function () use ($workerIds, $gateId, $profile, &$phases): bool {
                $phases = $this->blockedPhases($workerIds, $gateId, (int) $profile->id);
                $this->diagnostics->waits($phases);
                return count($phases) === 2;
            }, 'Exact barrier not observed: both workers must wait on this profile at INSERT or profile admission. This is a fixture limitation, not a reproduced race.');
            $this->diagnostics->publish(count(array_unique($phases)) !== 1 ? 'mixed'
                : (reset($phases) === 'holding-insert' ? 'qualified-insert' : 'qualified-admission'));
            self::assertCount(1, array_unique($phases), 'Mixed barriers are not an accepted schedule.');
        } finally {
            $gate->rollBack(); // Only releases the external row lock; no data mutated.
        }

        $this->diagnostics->stage('worker-result');
        $responses = [];
        foreach ($this->processes as $worker => $process) {
            $process->wait();
            $this->recordWorkerCategories();
            self::assertTrue($process->isSuccessful(), 'Synthetic worker failed before completion; no HTTP success is inferred.');
            $responses[$worker] = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($workerIds[$worker], $responses[$worker]['connection'], 'No connection switch/reconnect allowed.');
        }

        $this->diagnostics->publish(HoldingsGetDiagnostics::race($phases, $responses));

        // Assert persistence before status, so a 500 cannot hide financial drift.
        $this->diagnostics->stage('ledger-invariant');
        self::assertSame($ledgerBefore, $this->ledgerSnapshot($profileIds), 'GET must not change ledger, fees, realized fields or cash.');
        $this->diagnostics->stage('foreign-invariant');
        self::assertSame($foreignBefore, $this->foreignHoldingsSnapshot((int) $foreign->id), 'Foreign profile rows, including identity/timestamps, isolated.');
        $this->diagnostics->stage('holdings-invariant');
        self::assertSame($expectedHoldings, $this->holdingsSnapshot([$profile->id]), 'Owner values/targets equal serial result.');
        $this->diagnostics->stage('response-invariant');
        foreach ($responses as $worker => $response) {
            self::assertSame(200, $response['status'], 'Both GETs must succeed; observed gate phases: '.implode(',', $phases));
            $rows = $response['data'];
            self::assertIsArray($rows);
            if ($uris[$worker] === '/api/holdings') {
                self::assertCount(3, $rows);
                self::assertEqualsCanonicalizing([Holding::ownerKeyFor($a->id), Holding::ownerKeyFor($b->id), 'unmanaged'], array_column($rows, 'owner_key'));
            } else {
                self::assertCount(4, $rows); // Closed history excluded from open scope.
            }
            self::assertSame([$open->id], array_values(array_unique(array_map('intval', array_column($rows, 'stock_id')))));
        }
        $this->diagnostics->stage('repeat-invariant');
        // A further GET must not compound or repair drift left by the concurrent pair.
        $this->getJson('/api/holdings')->assertOk();
        self::assertSame($expectedHoldings, $this->holdingsSnapshot([$profile->id]));
        self::assertSame($ledgerBefore, $this->ledgerSnapshot($profileIds));
    }

    private function blockedPhases(array $workers, int $gate, int $profile): array
    {
        $rows = DB::select("SELECT rt.PROCESSLIST_ID AS worker, rt.PROCESSLIST_INFO AS statement
            FROM performance_schema.data_lock_waits w
            JOIN performance_schema.data_locks r ON r.ENGINE = w.ENGINE AND r.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
            JOIN performance_schema.threads rt ON rt.THREAD_ID = w.REQUESTING_THREAD_ID
            JOIN performance_schema.threads bt ON bt.THREAD_ID = w.BLOCKING_THREAD_ID
            WHERE rt.PROCESSLIST_ID IN (?, ?) AND bt.PROCESSLIST_ID = ?
              AND r.OBJECT_SCHEMA = DATABASE() AND r.OBJECT_NAME = 'portfolio_profiles'
              AND r.INDEX_NAME = 'PRIMARY' AND r.LOCK_TYPE = 'RECORD' AND r.LOCK_DATA = ?",
            [$workers[0], $workers[1], $gate, (string) $profile]);
        $phases = [];
        foreach ($rows as $row) {
            $sql = strtolower(str_replace('`', '', trim((string) $row->statement)));
            if (preg_match('/^insert into portfolio_holdings\s*\(/', $sql)) {
                $phases[(int) $row->worker] = 'holding-insert';
            } elseif (str_starts_with($sql, 'select ') && str_contains($sql, 'from portfolio_profiles') && str_contains($sql, 'for update')) {
                $phases[(int) $row->worker] = 'profile-admission';
            }
        }
        return $phases;
    }

    private function await(callable $condition, string $failure): void
    {
        $deadline = microtime(true) + 15;
        do {
            if ($condition()) {
                return;
            }
            foreach ($this->processes as $process) {
                $running = $process->isRunning();
                if (! $running) {
                    $this->recordWorkerCategories();
                    $this->diagnostics->publish('early-exit');
                }
                self::assertTrue($running, $failure.' Worker exited before barrier.');
            }
            usleep(10_000); // Poll proven state; elapsed time is never success.
        } while (microtime(true) < $deadline);
        $this->diagnostics->publish('timeout');
        self::fail($failure);
    }

    /** Decode privately; only allowlisted categories cross the summary boundary. */
    private function recordWorkerCategories(): void
    {
        foreach ($this->processes as $slot => $process) {
            try {
                if ($process->isRunning()) {
                    $this->diagnostics->worker($slot, 'pending', 'none', 'unknown');
                    continue;
                }
                $row = json_decode(trim($process->getOutput()), true);
                $row = is_array($row) ? $row : [];
                $this->diagnostics->worker($slot,
                    ! $process->isSuccessful() ? 'process-failed' : ($row['status'] ?? 'invalid-output'),
                    $row['exception'] ?? 'other', $row['phase'] ?? 'unknown');
            } catch (\Throwable) {
                // Diagnostic collection must never replace a process/test failure.
                $this->diagnostics->worker($slot, 'process-failed', 'other', 'unknown');
            }
        }
    }

    private function fixtures(): array
    {
        $tag = bin2hex(random_bytes(6));
        $profiles = [];
        $strategies = [];
        foreach (['main', 'foreign'] as $name) {
            $user = User::query()->create(['name' => 'Synthetic '.$name, 'email' => $name.'-'.$tag.'@example.test', 'password' => 'synthetic-only-password']);
            $this->users[] = $user;
            $profiles[] = PortfolioProfile::query()->create(['user_id' => $user->id, 'name' => 'Synthetic '.$name, 'is_default' => true]);
        }
        [$profile, $foreign] = $profiles;
        foreach (['closed', 'open', 'prefill'] as $name) {
            $stock = Stock::query()->create(['symbol' => strtoupper(substr($name, 0, 2).$tag), 'name' => 'Synthetic '.$name, 'exchange' => 'NSE', 'is_active' => true, 'is_benchmark' => false]);
            $this->stocks[] = $stock;
            StockMetric::query()->create(['stock_id' => $stock->id, 'tracking_active' => false, 'stoploss_percent' => 10, 'updated_at' => now()]);
        }
        [$closed, $open, $prefill] = $this->stocks;
        foreach (['a', 'b'] as $name) {
            $strategies[] = TradingStrategy::query()->create(['profile_id' => $profile->id, 'name' => 'Synthetic '.$name, 'slug' => $name.'-'.$tag, 'status' => TradingStrategy::STATUS_DRAFT, 'allocation_pct' => 50, 'is_factory' => false]);
        }
        [$a, $b] = $strategies;
        foreach ([
            [$profile, $closed, 'buy', 2, 100, 1, 'unmanaged'],
            [$profile, $closed, 'sell', 2, 110, 1, 'unmanaged'],
            [$profile, $open, 'buy', 10, 100, 2, Holding::ownerKeyFor($a->id)],
            [$profile, $open, 'sell', 4, 120, 1, Holding::ownerKeyFor($a->id)],
            [$profile, $open, 'buy', 5, 200, 3, Holding::ownerKeyFor($b->id)],
            [$profile, $open, 'buy', 3, 50, 1, 'unmanaged'],
            [$foreign, $open, 'buy', 1, 777, 0, 'unmanaged'],
        ] as $i => [$p, $s, $type, $quantity, $price, $fees, $owner]) {
            Transaction::query()->create(['profile_id' => $p->id, 'stock_id' => $s->id, 'type' => $type, 'quantity' => $quantity,
                'price' => $price, 'fees' => $fees, 'owner_key' => $owner, 'source' => Transaction::SOURCE_MANUAL,
                'transaction_date' => '2026-01-'.sprintf('%02d', $i + 1)]);
        }
        foreach ($profiles as $p) {
            $balance = 10000;
            CashLedgerEntry::query()->create(['profile_id' => $p->id, 'entry_type' => 'deposit', 'amount' => $balance, 'balance_after' => $balance, 'entry_date' => '2025-12-31', 'reason' => 'Synthetic opening balance', 'user_id' => $p->user_id]);
            foreach (Transaction::query()->where('profile_id', $p->id)->orderBy('id')->get() as $tx) {
                $amount = ($tx->type === 'buy' ? -1 : 1) * (float) $tx->quantity * (float) $tx->price - (float) $tx->fees;
                $balance += $amount;
                CashLedgerEntry::query()->create(['profile_id' => $p->id, 'entry_type' => $tx->type, 'amount' => $amount,
                    'balance_after' => $balance, 'entry_date' => $tx->transaction_date, 'transaction_id' => $tx->id, 'user_id' => $p->user_id]);
            }
            CashAccount::query()->create(['profile_id' => $p->id, 'balance' => $balance]);
            app(HoldingsCalculationService::class)->recalculateForProfile($p);
        }
        foreach ([[$profile, $closed], [$profile, $open], [$foreign, $open]] as [$p, $s]) {
            app(TransactionRealizationService::class)->recalculateForProfileStock($p, $s);
        }
        foreach ([$a->id => 1200, $b->id => 1600] as $sid => $target) {
            Holding::query()->where('profile_id', $profile->id)->where('stock_id', $open->id)->where('owner_key', Holding::ownerKeyFor($sid))->update(['target_amount' => $target]);
        }
        Holding::query()->create(['profile_id' => $profile->id, 'stock_id' => $prefill->id, 'owner_key' => Holding::ownerKeyFor($a->id),
            'strategy_id' => $a->id, 'quantity' => 0, 'avg_buy_price' => 0, 'invested_amount' => 0, 'filled_amount' => 0, 'target_amount' => 700, 'total_fees' => 0, 'realized_profit' => 0]);
        $lots = Holding::query()->where('profile_id', $profile->id)->where('stock_id', $open->id)->get()->keyBy('owner_key');
        foreach ([Holding::ownerKeyFor($a->id) => [6, 100, 600, 3, 79, 1200], Holding::ownerKeyFor($b->id) => [5, 200, 1000, 3, 0, 1600], 'unmanaged' => [3, 50, 150, 1, 0, null]] as $owner => $values) {
            foreach (array_combine(['quantity', 'avg_buy_price', 'invested_amount', 'total_fees', 'realized_profit', 'target_amount'], $values) as $field => $expected) {
                self::assertSame($expected === null ? null : number_format($expected, 4, '.', ''), $lots[$owner]->$field);
            }
            self::assertSame($lots[$owner]->invested_amount, $lots[$owner]->filled_amount);
        }
        $zero = Holding::query()->where('profile_id', $profile->id)->where('stock_id', $closed->id)->sole();
        self::assertSame('unmanaged', $zero->owner_key);
        self::assertNull($zero->strategy_id);
        foreach (['quantity', 'avg_buy_price', 'invested_amount', 'filled_amount', 'total_fees'] as $field) {
            self::assertSame('0.0000', $zero->$field);
        }
        self::assertSame('19.0000', $zero->realized_profit);
        self::assertNull($zero->target_amount);
        return [$this->users[0], $profile, $foreign, $closed, $open, $prefill, $a, $b];
    }

    private function ledgerSnapshot(array $profiles): array
    {
        $snapshot = [];
        foreach (['portfolio_transactions', 'portfolio_cash_accounts', 'portfolio_cash_ledger_entries',
            'portfolio_tos_strategies', 'portfolio_tos_recommendations', 'portfolio_tos_orders',
            'portfolio_holding_adoptions', 'portfolio_transaction_request_receipts'] as $table) {
            $snapshot[$table] = DB::table($table)->whereIn('profile_id', $profiles)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }
        return $snapshot;
    }

    private function foreignHoldingsSnapshot(int $profile): array
    {
        return DB::table('portfolio_holdings')->where('profile_id', $profile)->orderBy('id')
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    private function holdingsSnapshot(array $profiles): array
    {
        // Row IDs/update timestamps are intentionally excluded: the existing
        // full-exit compatibility path deletes/recreates its zero placeholder.
        return DB::table('portfolio_holdings')->whereIn('profile_id', $profiles)
            ->orderBy('profile_id')->orderBy('stock_id')->orderBy('owner_key')
            ->get(['profile_id', 'stock_id', 'owner_key', 'strategy_id', 'quantity', 'avg_buy_price',
                'invested_amount', 'filled_amount', 'target_amount', 'total_fees', 'realized_profit'])
            ->map(fn ($row) => (array) $row)->all();
    }
}
