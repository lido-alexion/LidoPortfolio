<?php

namespace Tests\Feature\Execution;

use App\Models\BrokerConnection;
use App\Models\KiteOpenOrderReservation;
use App\Models\User;
use App\Services\Execution\KiteOpenOrderReservationLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class KiteOpenOrderReservationLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $brokerUserId): BrokerConnection
    {
        $user = User::factory()->create();
        return BrokerConnection::query()->create([
            'user_id' => $user->id, 'provider' => 'kite', 'broker_user_id' => $brokerUserId,
        ]);
    }

    public function test_capacity_is_durable_idempotent_and_isolated_by_broker_account(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $firstAccount = $this->account('KITE-A');
        $sameBrokerAccount = $this->account('KITE-A');
        $otherAccount = $this->account('KITE-B');

        $first = $ledger->reserve($firstAccount, 'attempt-1', '60.0000', '100.0000');
        self::assertSame($first->id, $ledger->reserve($firstAccount, 'attempt-1', '60.0000', '100.0000')->id);
        self::assertSame(1, KiteOpenOrderReservation::query()->where('broker_connection_id', $firstAccount->id)->count());
        self::assertSame('reserved', $ledger->reserve($otherAccount, 'attempt-1', '60.0000', '100.0000')->state);

        try {
            $ledger->reserve($sameBrokerAccount, 'attempt-2', '41.0000', '100.0000');
            self::fail('Account capacity should not be oversubscribed.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('account_reservation_capacity_exceeded', $error->getMessage());
        }
    }

    public function test_association_is_account_scoped_idempotent_and_conflicts_are_rejected(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');
        $other = $this->account('KITE-B');
        $one = $ledger->reserve($account, 'attempt-1', '10', '100');
        $two = $ledger->reserve($account, 'attempt-2', '10', '100');
        $otherOrder = $ledger->reserve($other, 'attempt-1', '10', '100');

        self::assertSame($one->id, $ledger->associate($one, 'broker-order-1')->id);
        self::assertSame($one->id, $ledger->associate($one, 'broker-order-1')->id);
        $ledger->associate($otherOrder, 'broker-order-1');

        $this->expectException(ValidationException::class);
        $ledger->associate($two, 'broker-order-1');
    }

    public function test_unknown_and_partial_observations_retain_capacity_until_terminal_confirmation(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');
        $claim = $ledger->reserve($account, 'attempt-1', '80', '100');

        $ledger->observe($claim, 'unknown');
        try {
            $ledger->reserve($account, 'attempt-2', '21', '100');
            self::fail('Unknown broker outcome must retain the full reservation.');
        } catch (ValidationException) {
            self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $claim->id, 'state' => 'unknown']);
        }

        $ledger->observe($claim, 'partial', '2');
        try {
            $ledger->reserve($account, 'attempt-3', '21', '100');
            self::fail('Partial fill must conservatively retain the full reservation.');
        } catch (ValidationException) {
            self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $claim->id, 'state' => 'partial', 'reserved_amount' => '80.0000']);
        }

        try {
            $ledger->observe($claim, 'cancelled', '2');
            self::fail('A caller state string is not terminal broker evidence.');
        } catch (ValidationException) {
            self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $claim->id, 'state' => 'partial']);
        }
        try {
            $ledger->reserve($account, 'attempt-4', '21', '100');
            self::fail('Without trusted terminal evidence capacity remains occupied.');
        } catch (ValidationException) {
            self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $claim->id, 'reserved_amount' => '80.0000']);
        }
    }

    public function test_connection_deletion_does_not_delete_claim_and_submission_key_is_principal_owned(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');
        $other = $this->account('KITE-A');
        $claim = $ledger->reserve($account, 'owned-key', '25', '100');
        $account->delete();

        self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $claim->id, 'state' => 'reserved']);
        try {
            $ledger->reserve($other, 'owned-key', '25', '100');
            self::fail('A different principal must not take over an idempotency key.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('idempotency_owner_mismatch', $error->getMessage());
        }
    }

    public function test_terminal_state_is_immutable_and_fills_cannot_decrease(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');
        $claim = $ledger->reserve($account, 'attempt-1', '10', '100');
        $ledger->observe($claim, 'partial', '2.5');

        try {
            $ledger->observe($claim, 'partial', '2');
            self::fail('Filled quantity must be monotonic.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('filled_quantity_cannot_decrease', $error->getMessage());
        }

        try {
            $ledger->observe($claim, 'cancelled', '2.5');
            self::fail('Terminal states require trusted evidence.');
        } catch (ValidationException) {
            self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $claim->id, 'state' => 'partial', 'filled_quantity' => '2.5000']);
        }
        $this->expectException(ValidationException::class);
        $ledger->observe($claim, 'unknown', '2.5');
    }

    public function test_idempotency_key_is_account_wide_across_principals(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $one = $this->account('KITE-A');
        $two = $this->account('KITE-A');
        $ledger->reserve($one, 'shared-key', '10', '100');
        try {
            $ledger->reserve($two, 'shared-key', '10', '100');
            self::fail('Account-wide idempotency key cannot be reused by another principal.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('idempotency_owner_mismatch', $error->getMessage());
        }
    }

    public function test_stale_connection_snapshot_after_relink_fails_closed(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');
        $stale = clone $account;
        $account->broker_user_id = 'KITE-B';
        $account->save();
        $this->expectException(ValidationException::class);
        $ledger->reserve($stale, 'stale-key', '10', '100');
    }

    public function test_decimal_bounds_reject_values_that_exceed_storage_precision(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');

        $this->expectException(ValidationException::class);
        $ledger->reserve($account, 'too-large', '10000000000000000', '10000000000000000');
    }

    public function test_fill_quantity_uses_the_same_decimal_storage_bound(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');
        $claim = $ledger->reserve($account, 'quantity-bound', '10', '100');
        $this->expectException(ValidationException::class);
        $ledger->observe($claim, 'partial', '10000000000000000');
    }

    public function test_fill_quantity_must_match_reserved_or_partial_state(): void
    {
        $ledger = new KiteOpenOrderReservationLedger;
        $account = $this->account('KITE-A');
        $claim = $ledger->reserve($account, 'state-fill-consistency', '10', '100');

        try {
            $ledger->observe($claim, 'reserved', '1');
            self::fail('A reserved state cannot claim an observed fill.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('filled_quantity_inconsistent_with_state', $error->getMessage());
        }

        try {
            $ledger->observe($claim, 'partial', '0');
            self::fail('A partial state must include a positive observed fill.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('filled_quantity_inconsistent_with_state', $error->getMessage());
        }
        self::assertDatabaseHas('stox_kite_open_order_reservations', ['id' => $claim->id, 'state' => 'reserved', 'filled_quantity' => '0.0000']);
    }
}
