<?php

namespace App\Services\Execution;

use App\Models\BrokerConnection;
use App\Models\KiteOpenOrderReservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Durable account-scoped reservation primitives. Deliberately has no broker/provider dependency. */
final class KiteOpenOrderReservationLedger
{
    /**
     * Atomically admits one claim against an account-local ceiling. The account row is the
     * serialization point, so concurrent callers cannot both spend the same remaining capacity.
     */
    public function reserve(BrokerConnection $connection, string $submissionKey, string $amount, string $ceiling): KiteOpenOrderReservation
    {
        if ($connection->provider !== BrokerConnection::PROVIDER_KITE || ! $connection->exists || ! is_string($connection->broker_user_id) || $connection->broker_user_id === '' || ! $connection->user_id) {
            throw ValidationException::withMessages(['account' => 'kite_account_required']);
        }
        $this->assertPositiveDecimal($amount, 'amount');
        $this->assertPositiveDecimal($ceiling, 'ceiling');
        if ($submissionKey === '' || strlen($submissionKey) > 128) {
            throw ValidationException::withMessages(['submission_key' => 'invalid_submission_key']);
        }

        return DB::transaction(function () use ($connection, $submissionKey, $amount, $ceiling): KiteOpenOrderReservation {
            $locked = BrokerConnection::query()->whereKey($connection->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->provider !== BrokerConnection::PROVIDER_KITE || (string) $locked->broker_user_id !== (string) $connection->broker_user_id || (string) $locked->user_id !== (string) $connection->user_id) {
                throw ValidationException::withMessages(['account' => 'kite_account_changed']);
            }
            $accountId = (string) $locked->broker_user_id;
            // Acquire the account mutex with a write. INSERT IGNORE can leave two
            // first-use transactions holding shared locks on the duplicate row;
            // both then upgrade to FOR UPDATE and deadlock. An upsert serializes
            // the contenders at the unique account key while remaining inside
            // the reservation transaction (so caller rollback removes a new row).
            DB::table('stox_kite_reservation_accounts')->upsert([[
                'broker_account_id' => $accountId, 'created_at' => now(), 'updated_at' => now(),
            ]], ['broker_account_id'], ['updated_at']);
            $account = DB::table('stox_kite_reservation_accounts')->where('broker_account_id', $accountId)->lockForUpdate()->first();
            if (! $account) {
                throw ValidationException::withMessages(['account' => 'reservation_lock_unavailable']);
            }
            $existing = KiteOpenOrderReservation::query()->where('reservation_account_id', $account->id)
                ->where('submission_key', $submissionKey)->lockForUpdate()->first();
            if ($existing) {
                if ((string) $existing->principal_id !== (string) $locked->user_id) {
                    throw ValidationException::withMessages(['submission_key' => 'idempotency_owner_mismatch']);
                }
                if (bccomp((string) $existing->reserved_amount, $amount, 4) !== 0) {
                    throw ValidationException::withMessages(['submission_key' => 'idempotency_payload_mismatch']);
                }
                return $existing;
            }

            $activeRows = KiteOpenOrderReservation::query()->where('reservation_account_id', $account->id)
                ->whereIn('state', KiteOpenOrderReservation::ACTIVE_STATES)->lockForUpdate()->get(['reserved_amount']);
            $active = '0.0000';
            foreach ($activeRows as $activeRow) {
                $active = bcadd($active, (string) $activeRow->reserved_amount, 4);
            }
            if (bccomp(bcadd($active, $amount, 4), $ceiling, 4) > 0) {
                throw ValidationException::withMessages(['amount' => 'account_reservation_capacity_exceeded']);
            }

            return KiteOpenOrderReservation::query()->create([
                'reservation_account_id' => $account->id, 'broker_connection_id' => $locked->id, 'principal_id' => $locked->user_id, 'submission_key' => $submissionKey,
                'state' => 'reserved', 'reserved_amount' => $amount, 'currency' => 'INR',
            ]);
        });
    }

    /** Associate an external identifier after IO; unique per account and replay-safe. */
    public function associate(KiteOpenOrderReservation $reservation, string $brokerOrderId): KiteOpenOrderReservation
    {
        if ($brokerOrderId === '' || strlen($brokerOrderId) > 96) {
            throw ValidationException::withMessages(['broker_order_id' => 'invalid_broker_order_id']);
        }
        return DB::transaction(function () use ($reservation, $brokerOrderId): KiteOpenOrderReservation {
            $row = KiteOpenOrderReservation::query()->whereKey($reservation->id)->firstOrFail();
            if (! DB::table('stox_kite_reservation_accounts')->where('id', $row->reservation_account_id)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['account' => 'reservation_lock_unavailable']);
            }
            $row = KiteOpenOrderReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $conflict = KiteOpenOrderReservation::query()->where('reservation_account_id', $row->reservation_account_id)
                ->where('broker_order_id', $brokerOrderId)->where('id', '<>', $row->id)->lockForUpdate()->first(['id']);
            if ($conflict || ($row->broker_order_id !== null && $row->broker_order_id !== $brokerOrderId)) {
                throw ValidationException::withMessages(['broker_order_id' => 'broker_order_association_conflict']);
            }
            $row->broker_order_id = $brokerOrderId;
            $row->save();
            return $row;
        });
    }

    /** Caller assertions can record only nonterminal status; terminal release needs a future trusted evidence path. */
    public function observe(KiteOpenOrderReservation $reservation, string $state, string $filledQuantity = '0'): KiteOpenOrderReservation
    {
        $allowed = ['reserved', 'unknown', 'partial'];
        if (! in_array($state, $allowed, true)) {
            throw ValidationException::withMessages(['state' => 'invalid_order_reservation_state']);
        }
        if (! preg_match('/^(?:0|[1-9]\d{0,15})(?:\.\d{1,4})?$/', $filledQuantity)) {
            throw ValidationException::withMessages(['filled_quantity' => 'invalid_filled_quantity']);
        }
        $hasFill = bccomp($filledQuantity, '0', 4) > 0;
        if (($state === 'reserved' && $hasFill) || ($state === 'partial' && ! $hasFill)) {
            throw ValidationException::withMessages(['filled_quantity' => 'filled_quantity_inconsistent_with_state']);
        }
        return DB::transaction(function () use ($reservation, $state, $filledQuantity): KiteOpenOrderReservation {
            $row = KiteOpenOrderReservation::query()->whereKey($reservation->id)->firstOrFail();
            if (! DB::table('stox_kite_reservation_accounts')->where('id', $row->reservation_account_id)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['account' => 'reservation_lock_unavailable']);
            }
            $row = KiteOpenOrderReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $transitions = ['reserved' => ['reserved', 'unknown', 'partial'], 'unknown' => ['unknown', 'partial'], 'partial' => ['partial']];
            if (! in_array($state, $transitions[$row->state] ?? [], true)) {
                throw ValidationException::withMessages(['state' => 'invalid_order_reservation_transition']);
            }
            if (bccomp($filledQuantity, (string) $row->filled_quantity, 4) < 0) {
                throw ValidationException::withMessages(['filled_quantity' => 'filled_quantity_cannot_decrease']);
            }
            if ($row->state === 'partial' && bccomp($filledQuantity, (string) $row->filled_quantity, 4) === 0 && $state === 'partial') {
                return $row;
            }
            $row->state = $state;
            $row->filled_quantity = $filledQuantity;
            $row->last_observed_at = now();
            $row->save();
            return $row;
        });
    }

    private function assertPositiveDecimal(string $value, string $field): void
    {
        if (! preg_match('/^(?:0|[1-9]\d{0,15})(?:\.\d{1,4})?$/', $value) || bccomp($value, '0', 4) <= 0) {
            throw ValidationException::withMessages([$field => 'invalid_positive_decimal']);
        }
    }
}
