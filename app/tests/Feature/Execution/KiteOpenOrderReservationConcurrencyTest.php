<?php

namespace Tests\Feature\Execution;

use App\Models\BrokerConnection;
use App\Models\KiteOpenOrderReservation;
use App\Models\User;
use App\Services\Execution\KiteOpenOrderReservationLedger;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** MySQL-only multi-process regression; fixtures are committed and cleaned explicitly. */
class KiteOpenOrderReservationConcurrencyTest extends TestCase
{
    public function test_concurrent_connections_cannot_oversubscribe_and_accounts_remain_isolated(): void
    {
        if (config('database.default') !== 'mysql') {
            self::markTestSkipped('Row-lock concurrency is verified only by canonical MySQL CI.');
        }

        $this->requireDisposableMysql();

        $users = [];
        $connections = [];
        $accountRows = [];
        $firstUseBrokerId = null;
        $directory = sys_get_temp_dir().'/kite-reservation-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            $suffix = strtoupper(bin2hex(random_bytes(5)));
            foreach (["KITE-CONCURRENT-A-{$suffix}", "KITE-CONCURRENT-A-{$suffix}", "KITE-ISOLATED-B-{$suffix}"] as $brokerId) {
                $user = User::factory()->create();
                $users[] = $user;
                $connection = BrokerConnection::query()->create([
                    'user_id' => $user->id,
                    'provider' => BrokerConnection::PROVIDER_KITE,
                    'broker_user_id' => $brokerId,
                ]);
                $connections[] = $connection;
                $accountRows[] = $this->ensureReservationAccount($brokerId);
            }

            $ledger = new KiteOpenOrderReservationLedger;
            $initial = $ledger->reserve($connections[0], 'committed-baseline', '60', '100');
            self::assertNotNull(KiteOpenOrderReservation::query()->find($initial->id));

            $workers = [];
            foreach ([0, 1] as $index) {
                $workers[] = $this->startWorker($directory, $index, $connections[$index]->id, 'concurrent-'.$index, $directory);
            }
            $this->awaitFiles($directory, ['ready-0', 'ready-1']);
            file_put_contents($directory.'/go', 'go');
            foreach ($workers as $worker) {
                $this->finishWorker($worker, 15);
            }

            $outcomes = [trim((string) file_get_contents($directory.'/result-0')), trim((string) file_get_contents($directory.'/result-1'))];
            self::assertSame(1, count(array_filter($outcomes, fn (string $outcome): bool => $outcome === 'accepted')));
            self::assertSame(1, count(array_filter($outcomes, fn (string $outcome): bool => $outcome === 'capacity_rejected')));

            $otherAccount = $ledger->reserve($connections[2], 'isolated-account', '30', '100');
            self::assertSame('30.0000', $otherAccount->reserved_amount);
            $winnerIndex = $outcomes[0] === 'accepted' ? 0 : 1;
            $retry = $ledger->reserve($connections[$winnerIndex], 'concurrent-'.$winnerIndex, '30', '100');
            self::assertSame('30.0000', $retry->reserved_amount);
            self::assertSame(1, KiteOpenOrderReservation::query()->where('reservation_account_id', $accountRows[0]->id)->where('submission_key', 'concurrent-'.$winnerIndex)->count());

            // First use starts with no account mutex row. Both independent
            // transactions race to create it, then must serialize capacity admission.
            $firstUseBrokerId = "KITE-FIRST-USE-{$suffix}";
            foreach ([$firstUseBrokerId, $firstUseBrokerId] as $brokerId) {
                $user = User::factory()->create();
                $users[] = $user;
                $connections[] = BrokerConnection::query()->create([
                    'user_id' => $user->id,
                    'provider' => BrokerConnection::PROVIDER_KITE,
                    'broker_user_id' => $brokerId,
                ]);
            }
            self::assertDatabaseMissing('stox_kite_reservation_accounts', ['broker_account_id' => $firstUseBrokerId]);
            $firstUseWorkers = [
                $this->startWorker($directory, 2, $connections[3]->id, 'first-use-0', $directory, '60', '100'),
                $this->startWorker($directory, 3, $connections[4]->id, 'first-use-1', $directory, '60', '100'),
            ];
            $this->awaitFiles($directory, ['ready-2', 'ready-3']);
            file_put_contents($directory.'/go-first-use', 'go');
            foreach ($firstUseWorkers as $worker) {
                $this->finishWorker($worker, 15);
            }
            $firstUseOutcomes = [trim((string) file_get_contents($directory.'/result-2')), trim((string) file_get_contents($directory.'/result-3'))];
            self::assertSame(1, count(array_filter($firstUseOutcomes, fn (string $outcome): bool => $outcome === 'accepted')));
            self::assertSame(1, count(array_filter($firstUseOutcomes, fn (string $outcome): bool => $outcome === 'capacity_rejected')));
            $firstUseAccount = $this->ensureReservationAccount($firstUseBrokerId);
            $accountRows[] = $firstUseAccount;
            self::assertSame(1, KiteOpenOrderReservation::query()->where('reservation_account_id', $firstUseAccount->id)->count());
        } finally {
            foreach ([...($workers ?? []), ...($firstUseWorkers ?? [])] as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
            $accountIds = array_map(fn ($row) => $row->id, $accountRows);
            if ($firstUseBrokerId !== null) {
                $firstUseAccountId = \Illuminate\Support\Facades\DB::table('stox_kite_reservation_accounts')->where('broker_account_id', $firstUseBrokerId)->value('id');
                if ($firstUseAccountId !== null) {
                    $accountIds[] = $firstUseAccountId;
                }
            }
            if ($accountIds !== []) {
                KiteOpenOrderReservation::query()->whereIn('reservation_account_id', $accountIds)->delete();
                \Illuminate\Support\Facades\DB::table('stox_kite_reservation_accounts')->whereIn('id', $accountIds)->delete();
            }
            foreach ($connections as $connection) {
                $connection->delete();
            }
            foreach ($users as $user) {
                $user->delete();
            }
            foreach (glob($directory.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    /** Child PHPUnit invocation: a separate PHP process and independent PDO connection. */
    public function test_concurrent_worker_entrypoint(): void
    {
        if (getenv('KITE_RESERVATION_WORKER') !== '1') {
            self::markTestSkipped('Internal subprocess entrypoint.');
        }

        $this->requireDisposableMysql();

        $dir = (string) getenv('KITE_RESERVATION_DIR');
        $index = (int) getenv('KITE_RESERVATION_INDEX');
        $connection = BrokerConnection::query()->findOrFail((int) getenv('KITE_RESERVATION_CONNECTION'));
        file_put_contents($dir.'/ready-'.$index, 'ready');
        $this->awaitFiles($dir, [$index < 2 ? 'go' : 'go-first-use']);
        \Illuminate\Support\Facades\DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        try {
            (new KiteOpenOrderReservationLedger)->reserve($connection, (string) getenv('KITE_RESERVATION_KEY'), (string) getenv('KITE_RESERVATION_AMOUNT'), (string) getenv('KITE_RESERVATION_CEILING'));
            $result = 'accepted';
        } catch (ValidationException $exception) {
            $result = str_contains($exception->getMessage(), 'account_reservation_capacity_exceeded') ? 'capacity_rejected' : 'unexpected_rejection';
        }
        file_put_contents($dir.'/result-'.$index, $result);
        self::assertContains($result, ['accepted', 'capacity_rejected']);
    }

    private function requireDisposableMysql(): void
    {
        self::assertTrue(app()->environment('testing'), 'Only a testing application may run committed fixtures.');
        self::assertSame('mysql', config('database.default'));
        self::assertSame('lidoportfolio_ci', config('database.connections.mysql.database'), 'Use only the canonical disposable CI database.');
        self::assertSame('127.0.0.1', config('database.connections.mysql.host'), 'Use only the loopback CI service.');
        self::assertSame(3306, (int) config('database.connections.mysql.port'), 'Use only the canonical CI service port.');
        self::assertSame('root', config('database.connections.mysql.username'), 'Use only the canonical CI service account.');
        self::assertSame('root', config('database.connections.mysql.password'), 'Use only the canonical CI service credential.');
        self::assertEmpty(config('database.connections.mysql.url'), 'Do not override the dedicated CI connection.');
        self::assertEmpty(config('database.connections.mysql.unix_socket'), 'Do not use a host database socket.');
    }

    private function startWorker(string $directory, int $index, int $connectionId, string $key, string $barrier, string $amount = '30', string $ceiling = '100'): Process
    {
        $process = new Process([
            PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--filter', 'test_concurrent_worker_entrypoint',
            'tests/Feature/Execution/KiteOpenOrderReservationConcurrencyTest.php',
        ], dirname(__DIR__, 3), [
            'APP_ENV' => 'testing',
            'KITE_RESERVATION_WORKER' => '1',
            'KITE_RESERVATION_DIR' => $barrier,
            'KITE_RESERVATION_INDEX' => (string) $index,
            'KITE_RESERVATION_CONNECTION' => (string) $connectionId,
            'KITE_RESERVATION_KEY' => $key,
            'KITE_RESERVATION_AMOUNT' => $amount,
            'KITE_RESERVATION_CEILING' => $ceiling,
        ] + array_filter(getenv(), 'is_string'));
        $process->start();
        return $process;
    }

    private function finishWorker(Process $process, int $timeout): void
    {
        $process->setTimeout($timeout);
        $process->wait();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
    }

    private function awaitFiles(string $directory, array $files): void
    {
        $deadline = microtime(true) + 10;
        do {
            if (count(array_filter($files, fn (string $file): bool => is_file($directory.'/'.$file))) === count($files)) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        self::fail('Timed out waiting for concurrent worker barrier: '.implode(', ', $files));
    }

    private function ensureReservationAccount(string $brokerId): object
    {
        \Illuminate\Support\Facades\DB::table('stox_kite_reservation_accounts')->upsert([[
            'broker_account_id' => $brokerId, 'created_at' => now(), 'updated_at' => now(),
        ]], ['broker_account_id'], ['updated_at']);
        return \Illuminate\Support\Facades\DB::table('stox_kite_reservation_accounts')->where('broker_account_id', $brokerId)->first();
    }
}
