<?php

namespace App\Services;

use App\Models\Holding;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/** Read-only purchase evidence; never a claim about the eventual sale venue. */
class HoldingSellVenueService
{
    public function __construct(private HoldingsCalculationService $holdings) {}

    public function forHolding(Holding $holding): array
    {
        return $this->forHoldings(collect([$holding]))->first();
    }

    /** Read and replay each stock/profile ledger once, with no cross-request cache. */
    public function forHoldings(Collection $holdings): Collection
    {
        $results = collect();
        foreach ($holdings->groupBy(fn (Holding $holding) => $holding->profile_id.':'.$holding->stock_id, preserveKeys: true) as $siblings) {
            $holding = $siblings->first();
            $transactions = Transaction::query()
                ->with('recommendation.strategyVersion')
                ->where('profile_id', $holding->profile_id)
                ->where('stock_id', $holding->stock_id)
                ->orderBy('transaction_date')->orderBy('id')->get();
            $lots = $this->remainingLots($transactions);
            foreach ($siblings as $key => $sibling) {
                $results->put($key, $this->venueForHolding($sibling, $lots));
            }
        }

        return $results;
    }

    private function remainingLots(Collection $transactions): ?array
    {
        // A fully closed stock episode has no remaining purchases. Historical
        // attribution gaps in that episode must not taint a subsequent entry.
        $balance = 0.0;
        $start = 0;
        foreach ($transactions as $index => $transaction) {
            $balance += ($transaction->type === 'buy' ? 1 : -1) * (float) $transaction->quantity;
            if ($balance < -0.00001) {
                return null;
            }
            if (abs($balance) <= 0.00001) {
                $start = $index + 1;
            }
        }
        $transactions = $transactions->slice($start)->values();
        $partition = $this->holdings->partitionTransactionsByOwner($transactions);
        if (! $partition['attributable']) {
            return null;
        }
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
                return null;
            }
            if ($transaction->type === 'buy') {
                $venue = $transaction->execution_exchange;
                // Use recorded purchase venues regardless of fee policy or date.
                // Synthetic shares are not purchase fills.
                if ($transaction->corporate_action_id !== null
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
                    return null;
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
                return null;
            }
        }

        return $lots;
    }

    private function venueForHolding(Holding $holding, ?array $lots): array
    {
        $unknown = ['status' => 'unknown', 'execution_exchange' => null];
        if ($lots === null) {
            return $unknown;
        }
        $owner = $holding->owner_key ?: Holding::OWNER_UNMANAGED;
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
