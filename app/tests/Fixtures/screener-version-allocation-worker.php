<?php

// Owned native MySQL worker for ScreenerVersionAllocationConcurrencyTest only.
require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$script, $screenerId, $barrierDirectory] = $argv;
if (! preg_match('#^'.preg_quote(sys_get_temp_dir(), '#').'/stox_screener_alloc_[a-f0-9-]+$#', $barrierDirectory)
    || ! ctype_digit($screenerId)
    || config('database.default') !== 'mysql'
    || (string) env('APP_ENV') !== 'testing'
    || ! app()->environment('testing')
    || ! preg_match('/^[A-Za-z0-9_]+_(?:test|testing|ci)$/i', (string) config('database.connections.mysql.database'))
    || (string) config('database.connections.mysql.host') !== '127.0.0.1'
    || trim((string) config('database.connections.mysql.unix_socket', '')) !== '') {
    fwrite(STDERR, "Worker refused an unsafe database or barrier configuration.\n");
    exit(2);
}

$dbIdentity = \Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() AS db, VERSION() AS version, @@version_comment AS version_comment');
if ((string) $dbIdentity->db !== (string) config('database.connections.mysql.database')
    || ! preg_match('/^8\.4\./', (string) $dbIdentity->version)
    || ! str_contains(strtolower((string) $dbIdentity->version_comment), 'mysql')) {
    fwrite(STDERR, "Worker database identity did not match the dedicated native test target.\n");
    exit(2);
}

$connection = \Illuminate\Support\Facades\DB::connection();
$connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$connection->beginTransaction();
try {
    // This ordinary read establishes the worker's InnoDB consistent snapshot
    // before it waits for the parent-row locking read in ScreenerService.
    $snapshotCount = \App\Models\ScreenerVersion::query()->where('screener_id', (int) $screenerId)->count();
    $snapshotMax = (int) (\App\Models\ScreenerVersion::query()->where('screener_id', (int) $screenerId)->max('version') ?? 0);
    file_put_contents($barrierDirectory.'/snapshot-ready', json_encode([
        'count' => $snapshotCount, 'max' => $snapshotMax,
        'connection_id' => (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id,
    ], JSON_THROW_ON_ERROR), LOCK_EX);

    $deadline = microtime(true) + 15;
    while (! is_file($barrierDirectory.'/continue')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for parent to release the owned worker barrier.');
        }
        usleep(20_000);
    }
    file_put_contents($barrierDirectory.'/update-attempting', 'attempting', LOCK_EX);

    $screener = \App\Models\Screener::query()->findOrFail((int) $screenerId);
    $updated = app(\App\Services\Screener\ScreenerService::class)->update($screener, [
        'name' => 'Native service update',
        'scope' => 'holdings',
        'telegram_enabled' => false,
        'definition_json' => ['root' => [
            'type' => 'condition',
            'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
            'operator' => 'gt',
            'right' => ['type' => 'constant', 'value' => 60],
        ]],
    ]);
    $connection->commit();
    file_put_contents($barrierDirectory.'/result.json', json_encode([
        'snapshot_version_count' => $snapshotCount,
        'snapshot_max_version' => $snapshotMax,
        'allocated_version' => (int) $updated['artifact_version'],
    ], JSON_THROW_ON_ERROR), LOCK_EX);
} catch (Throwable $exception) {
    if ($connection->transactionLevel() > 0) {
        $connection->rollBack();
    }
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
