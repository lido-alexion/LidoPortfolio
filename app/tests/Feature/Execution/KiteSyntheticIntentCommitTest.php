<?php

namespace Tests\Feature\Execution;

use App\Models\BrokerConnection;
use App\Models\PortfolioProfile;
use App\Models\Stock;
use App\Models\TradingOrder;
use App\Models\TradingRecommendation;
use App\Models\User;
use App\Services\Execution\KiteOpenOrderReservationLedger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SQLite uses only a fresh in-memory schema; MySQL uses the disposable CI service and
 * explicitly owned fixtures. No framework transaction wrapper hides the real boundary.
 */
class KiteSyntheticIntentCommitTest extends TestCase
{
    private array $ownedKeys = [];
    private array $ownedBrokerIds = [];
    private array $ownedUsers = [];
    private array $ownedRecommendationIds = [];
    private array $ownedProfileIds = [];
    private array $ownedStockIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame('testing', app()->environment());

        if (config('database.default') === 'sqlite') {
            self::assertSame(':memory:', config('database.connections.sqlite.database'));
            // Rebuild only the process-owned in-memory schema. Never migrate shared MySQL.
            $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        } elseif (config('database.default') === 'mysql') {
            $this->requireDisposableMysql();
        } else {
            self::markTestSkipped('Intent atomicity proof supports only SQLite memory and disposable CI MySQL.');
        }
        self::assertSame(0, DB::transactionLevel());
    }

    protected function tearDown(): void
    {
        if (config('database.default') === 'mysql' && app()->environment('testing')) {
            foreach ($this->ownedKeys as $key) {
                DB::table('portfolio_tos_orders')->where('submission_key', $key)->delete();
                DB::table('stox_kite_open_order_reservations')->where('submission_key', $key)->delete();
            }
            foreach ($this->ownedBrokerIds as $brokerId) {
                $accountId = DB::table('stox_kite_reservation_accounts')->where('broker_account_id', $brokerId)->value('id');
                if ($accountId !== null) {
                    DB::table('stox_kite_open_order_reservations')->where('reservation_account_id', $accountId)->delete();
                    DB::table('stox_kite_reservation_accounts')->where('id', $accountId)->delete();
                }
            }
            foreach ($this->ownedUsers as $userId) {
                DB::table('portfolio_broker_connections')->where('user_id', $userId)->delete();
            }
            DB::table('portfolio_tos_recommendations')->whereIn('id', $this->ownedRecommendationIds)->delete();
            DB::table('portfolio_profiles')->whereIn('id', $this->ownedProfileIds)->delete();
            DB::table('portfolio_stocks')->whereIn('id', $this->ownedStockIds)->delete();
            DB::table('portfolio_users')->whereIn('id', $this->ownedUsers)->delete();
        }
        parent::tearDown();
    }

    public function test_synthetic_reservation_and_intent_commit_before_provider_io_and_unknown_is_retained(): void
    {
        [$user, $profile, $recommendation, $connection] = $this->fixture();
        $ledger = app(KiteOpenOrderReservationLedger::class);
        $key = 'synthetic-intent-'.$recommendation->id;
        $this->ownedKeys[] = $key;

        self::assertSame(0, DB::transactionLevel(), 'Fixture must begin outside a transaction.');
        $reservation = DB::transaction(function () use ($ledger, $connection, $key, $profile, $recommendation) {
            $reservation = $ledger->reserve($connection, $key, '500.0000', '1000.0000');
            $this->insertIntent($key, $profile, $recommendation);

            return $reservation;
        });

        self::assertSame(0, DB::transactionLevel(), 'The reservation and intent transaction must commit to the connection.');
        self::assertDatabaseHas('portfolio_tos_orders', ['submission_key' => $key, 'broker_status' => TradingOrder::BROKER_UNKNOWN]);
        self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $reservation->id, 'state' => 'reserved']);
        $this->assertIndependentProcessVisibility($key, true);

        // Synthetic ambiguous outcome only: no gateway call and no production caller wiring.
        $ledger->observe($reservation, 'unknown');
        self::assertSame($reservation->id, $ledger->reserve($connection, $key, '500.0000', '1000.0000')->id);
        self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $reservation->id, 'state' => 'unknown']);
        self::assertSame(1, TradingOrder::query()->where('submission_key', $key)->count());
    }

    public function test_intent_insert_failure_rolls_back_reservation_and_account_claim(): void
    {
        [$user, $profile, $recommendation, $connection] = $this->fixture();
        $ledger = app(KiteOpenOrderReservationLedger::class);
        $key = 'synthetic-rollback-'.$recommendation->id;
        $this->ownedKeys[] = $key;

        self::assertSame(0, DB::transactionLevel(), 'Fixture must begin outside a transaction.');
        try {
            DB::transaction(function () use ($ledger, $connection, $key) {
                $ledger->reserve($connection, $key, '500.0000', '1000.0000');
                // A NULL required field makes this intent insert fail after reservation admission.
                try {
                    DB::table('portfolio_tos_orders')->insert(['profile_id' => null]);
                } catch (QueryException $exception) {
                    throw new SyntheticIntentInsertFailure(previous: $exception);
                }
            });
            self::fail('The invalid intent insert should fail.');
        } catch (SyntheticIntentInsertFailure $exception) {
            // Expected failure proves the transaction unwinds after reservation creation.
            self::assertInstanceOf(QueryException::class, $exception->getPrevious());
        }

        self::assertSame(0, DB::transactionLevel());
        self::assertDatabaseMissing('stox_kite_open_order_reservations', ['submission_key' => $key]);
        self::assertDatabaseMissing('stox_kite_reservation_accounts', ['broker_account_id' => 'SYNTHETIC-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT)]);
        self::assertDatabaseMissing('portfolio_tos_orders', ['profile_id' => $profile->id, 'recommendation_id' => $recommendation->id]);
        $this->assertIndependentProcessVisibility($key, false);
    }
    private function fixture(): array
    {
        $user = User::factory()->create();
        $this->ownedUsers[] = $user->id;
        $profile = PortfolioProfile::query()->create([
            'user_id' => $user->id,
            'name' => 'Synthetic persistence profile',
            'is_default' => true,
            'portfolio_type' => PortfolioProfile::TYPE_LIVE,
        ]);
        $this->ownedProfileIds[] = $profile->id;
        $stock = Stock::query()->create([
            'symbol' => 'T'.strtoupper(Str::random(5)), 'exchange' => 'NSE', 'name' => 'Synthetic stock',
            'is_active' => true, 'is_benchmark' => false,
        ]);
        $this->ownedStockIds[] = $stock->id;
        $recommendation = TradingRecommendation::query()->create([
            'profile_id' => $profile->id, 'security_id' => $stock->id,
            'recommendation_type' => 'OPEN_POSITION', 'status' => TradingRecommendation::STATUS_PENDING_EXECUTION,
            'priority' => 1, 'strategy_score' => 80, 'confidence' => 0.8, 'risk_level' => 'medium',
            'suggested_allocation_amount' => 500, 'reference_price' => 100,
            'execution_plan' => ['suggested_quantity' => 5, 'suggested_investment_amount' => 500, 'side' => 'buy'],
            'approved_at' => now(), 'generated_at' => now(),
            'reservation_status' => TradingRecommendation::RESERVATION_NONE, 'reserved_amount' => 0,
        ]);
        $this->ownedRecommendationIds[] = $recommendation->id;
        $connection = BrokerConnection::query()->create([
            'user_id' => $user->id, 'provider' => BrokerConnection::PROVIDER_KITE,
            'access_token' => 'synthetic-only', 'connected_at' => now(), 'expires_at' => now()->addDay(),
            'broker_user_id' => 'SYNTHETIC-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
        ]);
        $this->ownedBrokerIds[] = $connection->broker_user_id;

        return [$user, $profile, $recommendation, $connection];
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

    /** A second PHPUnit process proves committed visibility and rollback absence on MySQL. */
    private function assertIndependentProcessVisibility(string $key, bool $exists): void
    {
        if (config('database.default') !== 'mysql') {
            return;
        }

        $process = new \Symfony\Component\Process\Process([
            PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--filter', 'test_intent_visibility_worker_entrypoint',
            'tests/Feature/Execution/KiteSyntheticIntentCommitTest.php',
        ], dirname(__DIR__, 3), [
            'APP_ENV' => 'testing',
            'KITE_INTENT_VISIBILITY_WORKER' => '1',
            'KITE_INTENT_VISIBILITY_KEY' => $key,
            'KITE_INTENT_VISIBILITY_EXPECTED' => $exists ? 'present' : 'absent',
        ] + array_filter(getenv(), 'is_string'));
        $process->setTimeout(20);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
    }

    public function test_intent_visibility_worker_entrypoint(): void
    {
        if (getenv('KITE_INTENT_VISIBILITY_WORKER') !== '1') {
            self::markTestSkipped('Internal process visibility entrypoint.');
        }

        $this->requireDisposableMysql();
        $key = (string) getenv('KITE_INTENT_VISIBILITY_KEY');
        $expected = getenv('KITE_INTENT_VISIBILITY_EXPECTED') === 'present';
        self::assertSame($expected, DB::table('portfolio_tos_orders')->where('submission_key', $key)->limit(1)->exists());
        self::assertSame($expected, DB::table('stox_kite_open_order_reservations')->where('submission_key', $key)->limit(1)->exists());
    }

    private function insertIntent(string $key, PortfolioProfile $profile, TradingRecommendation $recommendation): void
    {
        TradingOrder::query()->create([
            'profile_id' => $profile->id, 'recommendation_id' => $recommendation->id,
            'security_id' => $recommendation->security_id, 'side' => 'buy', 'quantity' => 5,
            'order_type' => 'limit', 'limit_price' => 100, 'status' => TradingOrder::STATUS_PENDING,
            'broker_provider' => 'kite', 'broker_status' => TradingOrder::BROKER_UNKNOWN,
            'filled_quantity' => 0, 'submission_key' => $key,
        ]);
    }
}

/** Distinguishes the deliberate invalid intent insert from reservation/query failures. */
final class SyntheticIntentInsertFailure extends \RuntimeException {}
