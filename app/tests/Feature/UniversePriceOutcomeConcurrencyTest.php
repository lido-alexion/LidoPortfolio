<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\UniversePrice\UniversePriceOutcomeService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UniversePriceOutcomeConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_parallel_direct_record_run_calls_upsert_one_trusted_receipt(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Direct concurrent recordRun behavior requires the MySQL backend used by CI.');
        }
        if (! function_exists('pcntl_fork') || ! function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('pcntl is required to run concurrent database callers.');
        }

        $stock = Stock::query()->create([
            'symbol' => 'DIRECT_RUN_RACE', 'name' => 'DIRECT_RUN_RACE', 'exchange' => 'NSE', 'series' => 'EQ',
            'isin' => 'INE001A01010', 'is_active' => true, 'is_benchmark' => false,
        ]);
        $stock->forceFill(['created_at' => '2026-01-01 00:00:00'])->save();
        $date = '2026-11-10';
        StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => $date, 'open_price' => 10, 'high_price' => 11,
            'low_price' => 9, 'close_price' => 10, 'adjusted_close_price' => 10,
            'volume' => 100, 'provider_source' => 'nse_bhavcopy', 'data_source' => 'nse_bhavcopy',
        ]);
        // The forked workers need committed fixtures; cleanup below is explicit.
        DB::commit();
        $sourceDigest = hash('sha256', 'concurrent-direct-record-run-source');
        $stats = ['bulk' => [
            'expected_files' => [['exchange' => 'NSE', 'date' => $date]],
            'files' => [[
                'exchange' => 'NSE', 'date' => $date, 'status' => 'applied',
                'source_revision_sha256' => $sourceDigest,
            ]],
        ]];

        $barrier = sys_get_temp_dir().'/price-outcome-race-'.bin2hex(random_bytes(8));
        mkdir($barrier, 0700);
        $children = [];
        try {
            for ($worker = 1; $worker <= 2; $worker++) {
                $pid = pcntl_fork();
                if ($pid === -1) $this->fail('Could not fork a direct recordRun worker.');
                if ($pid === 0) {
                    try {
                        DB::purge();
                        DB::reconnect();
                        $paused = false;
                        DB::listen(function (QueryExecuted $query) use ($barrier, $worker, &$paused): void {
                            $sql = strtolower($query->sql);
                            if ($paused || ! str_starts_with(ltrim($sql), 'select')
                                || ! str_contains($sql, 'portfolio_universe_price_session_outcomes')
                                || ! str_contains($sql, 'stock_id') || ! str_contains($sql, 'session_date')) return;
                            $paused = true;
                            file_put_contents($barrier.'/read-'.$worker, 'ready', LOCK_EX);
                            $deadline = microtime(true) + 15;
                            $other = $worker === 1 ? 2 : 1;
                            while (! file_exists($barrier.'/read-'.$other)
                                && ! file_exists($barrier.'/error-'.$other)
                                && ! file_exists($barrier.'/release')
                                && microtime(true) < $deadline) {
                                usleep(10000);
                            }
                            if (! file_exists($barrier.'/read-'.$other)) {
                                throw new \RuntimeException('Timed out waiting for both recordRun readers at the outcome query.');
                            }
                        });
                        app(UniversePriceOutcomeService::class)->recordRun(
                            $stats, collect([Stock::query()->findOrFail($stock->id)]), 'parallel-direct-'.$worker,
                        );
                        exit(0);
                    } catch (\Throwable $error) {
                        file_put_contents($barrier.'/error-'.$worker, $error::class.': '.$error->getMessage(), LOCK_EX);
                        exit(1);
                    }
                }
                $children[$worker] = $pid;
            }

            $deadline = microtime(true) + 20;
            while ((! file_exists($barrier.'/read-1') || ! file_exists($barrier.'/read-2'))
                && ! file_exists($barrier.'/error-1') && ! file_exists($barrier.'/error-2')
                && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($barrier.'/read-1', @file_get_contents($barrier.'/error-1') ?: 'First worker did not reach the outcome read.');
            $this->assertFileExists($barrier.'/read-2', @file_get_contents($barrier.'/error-2') ?: 'Second worker did not reach the outcome read.');

            foreach ($children as $worker => $pid) {
                $workerDeadline = microtime(true) + 20;
                do {
                    $waited = pcntl_waitpid($pid, $status, WNOHANG);
                    if ($waited === $pid) break;
                    usleep(10000);
                } while (microtime(true) < $workerDeadline);
                $this->assertSame($pid, $waited, "Concurrent worker {$worker} exceeded the bounded completion wait.");
                $this->assertTrue(pcntl_wifexited($status), @file_get_contents($barrier.'/error-'.$worker) ?: "Concurrent worker {$worker} terminated abnormally.");
                $this->assertSame(0, pcntl_wexitstatus($status), @file_get_contents($barrier.'/error-'.$worker) ?: 'Concurrent worker failed.');
            }
            $this->assertFileExists($barrier.'/read-1');
            $this->assertFileExists($barrier.'/read-2');

            $rows = DB::table('portfolio_universe_price_session_outcomes')->where('stock_id', $stock->id)
                ->where('session_date', $date)->get();
            $this->assertCount(1, $rows);
            $this->assertSame('covered', $rows[0]->outcome);
            $this->assertSame($sourceDigest, $rows[0]->source_revision_sha256);
            $this->assertSame($sourceDigest, $rows[0]->price_source_revision_sha256);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $rows[0]->price_row_sha256);
            $this->assertSame('nse_bhavcopy', $rows[0]->resolved_by_source);
        } finally {
            touch($barrier.'/release');
            foreach ($children as $pid) {
                $waited = pcntl_waitpid($pid, $status, WNOHANG);
                if ($waited === 0) {
                    if (function_exists('posix_kill')) posix_kill($pid, SIGTERM);
                    $cleanupDeadline = microtime(true) + 2;
                    do {
                        $waited = pcntl_waitpid($pid, $status, WNOHANG);
                        if ($waited === $pid || $waited === -1) break;
                        usleep(10000);
                    } while (microtime(true) < $cleanupDeadline);
                    if ($waited === 0) pcntl_waitpid($pid, $status, WNOHANG);
                }
            }
            foreach (glob($barrier.'/*') ?: [] as $path) @unlink($path);
            @rmdir($barrier);
            DB::table('portfolio_universe_price_session_outcomes')->where('stock_id', $stock->id)->delete();
            DB::table('portfolio_universe_price_symbol_states')->where('stock_id', $stock->id)->delete();
            StockPrice::query()->where('stock_id', $stock->id)->delete();
            $stock->delete();
        }
    }
}
