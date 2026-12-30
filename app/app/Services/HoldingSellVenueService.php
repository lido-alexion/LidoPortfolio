<?php

namespace App\Services;

use App\Models\Holding;
use App\Models\Transaction;

/** Read-only purchase evidence; never a claim about the eventual sale venue. */
class HoldingSellVenueService
{
    public function __construct(private HoldingsCalculationService $holdings) {}

    public function forHolding(Holding $holding): array
    {
        $unknown = ['status' => 'unknown', 'execution_exchange' => null];
        $transactions = Transaction::query()
            ->with('recommendation.strategyVersion')
            ->where('profile_id', $holding->profile_id)
            ->where('stock_id', $holding->stock_id)
            ->orderBy('transaction_date')->orderBy('id')->get();
        // A fully closed stock episode has no remaining purchases. Historical
        // attribution gaps in that episode must not taint a subsequent entry.
        $balance = 0.0;
        $start = 0;
        foreach ($transactions as $index => $transaction) {
            $balance += ($transaction->type === 'buy' ? 1 : -1) * (float) $transaction->quantity;
            if ($balance < -0.00001) {
                return $unknown;
            }
            if (abs($balance) <= 0.00001) {
                $start = $index + 1;
            }
        }
        $transactions = $transactions->slice($start)->values();
        $partition = $this->holdings->partitionTransactionsByOwner($transactions);
        if (! $partition['attributable']) {
            return $unknown;
        }
        $owner = $holding->owner_key ?: Holding::OWNER_UNMANAGED;
        $owners = [];
        foreach ($partition['lots'] as $key => $rows) {
            foreach ($rows as $row) {
                $owners[$row->id] = $key;
            }
        }
        $lots = [];
        foreach ($transactions as $transaction) {
            $quantity = (float) $transaction->quantity;
            if ($quantity <= 0) {
                return $unknown;
            }
            if ($transaction->type === 'buy') {
                $venue = $transaction->execution_exchange;
                // Legacy rows were defaulted to NSE by migration, not evidenced
                // purchases. Enrollment proves the newer cash-backed write path;
                // BSE was never a migration default. Synthetic shares are not fills.
                if (($venue === 'NSE' && ! $transaction->dp_policy_enrolled)
                    || $transaction->corporate_action_id !== null
                    || in_array($transaction->source, [Transaction::SOURCE_SPLIT, Transaction::SOURCE_BONUS], true)) {
                    $venue = null;
                }
                $lots[] = ['quantity' => $quantity, 'venue' => $venue, 'owner' => $owners[$transaction->id]];

                continue;
            }
            // Consume purchases in ledger order, as in TransactionRealizationService.
            foreach ($lots as &$lot) {
                if ($lot['quantity'] <= 0.00001) {
                    continue;
                }
                // Existing realization is stock-wide FIFO. If that allocation crosses
                // an explicit owner boundary, it cannot prove this owner's venue.
                if ($lot['owner'] !== $owners[$transaction->id]) {
                    return $unknown;
                }
                $used = min($quantity, $lot['quantity']);
                $lot['quantity'] -= $used;
                $quantity -= $used;
                if ($quantity <= 0.00001) {
                    break;
                }
            }
            unset($lot);
            if ($quantity > 0.00001) {
                return $unknown;
            }
        }
        $open = array_filter($lots, fn ($lot) => $lot['quantity'] > 0.00001 && $lot['owner'] === $owner);
        if ($open === [] || abs(array_sum(array_column($open, 'quantity')) - (float) $holding->quantity) > 0.00001) {
            return $unknown;
        }
        $venues = array_unique(array_column($open, 'venue'));
        if (in_array('NSE', $venues, true) && in_array('BSE', $venues, true)) {
            return ['status' => 'mixed', 'execution_exchange' => null];
        }
        if (count($venues) !== 1 || ! in_array(reset($venues), ['NSE', 'BSE'], true)) {
            return $unknown;
        }

        return ['status' => 'known', 'execution_exchange' => reset($venues)];
    }
}
