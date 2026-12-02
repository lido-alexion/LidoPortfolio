<?php

namespace Tests\Support;

use App\Models\BrokerConnection;
use App\Services\Execution\KiteOpenOrderReservationLedger;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Explicitly invoked by the parent concurrency test; not a discovered suite case. */
class KiteReservationWorkerTest extends TestCase
{
    /** Child PHPUnit invocation: a separate PHP process and independent PDO connection. */
    public function test_concurrent_worker_entrypoint(): void
    {
        self::assertSame('1', getenv('KITE_RESERVATION_WORKER'), 'Explicit synthetic worker invocation required.');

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
}
