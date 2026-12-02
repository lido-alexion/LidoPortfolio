<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Explicitly invoked by the parent intent test; not a discovered suite case. */
class KiteIntentVisibilityWorkerTest extends TestCase
{
    public function test_intent_visibility_worker_entrypoint(): void
    {
        self::assertSame('1', getenv('KITE_INTENT_VISIBILITY_WORKER'), 'Explicit synthetic worker invocation required.');
        self::assertTrue(app()->environment('testing'));
        self::assertSame(0, DB::transactionLevel());

        $this->requireDisposableMysql();
        $key = (string) getenv('KITE_INTENT_VISIBILITY_KEY');
        $expected = getenv('KITE_INTENT_VISIBILITY_EXPECTED') === 'present';
        self::assertSame($expected, DB::table('portfolio_tos_orders')->where('submission_key', $key)->limit(1)->exists());
        self::assertSame($expected, DB::table('stox_kite_open_order_reservations')->where('submission_key', $key)->limit(1)->exists());
    }

    private function requireDisposableMysql(): void
    {
        self::assertSame('mysql', config('database.default'));
        self::assertSame('lidoportfolio_ci', config('database.connections.mysql.database'));
        self::assertSame('127.0.0.1', config('database.connections.mysql.host'));
        self::assertSame(3306, (int) config('database.connections.mysql.port'));
        self::assertSame('root', config('database.connections.mysql.username'));
        self::assertSame('root', config('database.connections.mysql.password'));
        self::assertEmpty(config('database.connections.mysql.url'));
        self::assertEmpty(config('database.connections.mysql.unix_socket'));
    }
}
