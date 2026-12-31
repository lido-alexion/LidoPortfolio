<?php

namespace App\Services;

use App\Models\CorporateAction;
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
        $profileActions = [];
        $stocksByProfile = $holdings->groupBy('profile_id')->map(fn ($rows) => $rows->pluck('stock_id')->unique());
        foreach ($holdings->groupBy(fn (Holding $holding) => $holding->profile_id.':'.$holding->stock_id, preserveKeys: true) as $siblings) {
            $holding = $siblings->first();
            $transactions = Transaction::query()
                ->with('recommendation.strategyVersion')
                ->where('profile_id', $holding->profile_id)
                ->where('stock_id', $holding->stock_id)
                ->orderBy('transaction_date')->orderBy('id')->get();
            $splitPurchases = [];
            if ($transactions->contains(fn ($tx) => $tx->corporate_action_id !== null)) {
                // A supported edit can move a bonus to another stock before a
                // split replaces its link. Include portfolio-wide bonus history,
                // but only use this stock's split snapshots as positive evidence.
                // Load once per profile per call, shared by all stocks and owners.
                $actions = $profileActions[$holding->profile_id] ??= CorporateAction::query()
                    ->where('profile_id', $holding->profile_id)
                    ->where(fn ($query) => $query
                        ->whereIn('stock_id', $stocksByProfile[$holding->profile_id])
                        ->orWhere('action_type', 'bonus'))
                    ->orderBy('id')->get(['id', 'stock_id', 'action_type', 'applied_at', 'metadata']);
                $splitPurchases = $this->splitPurchaseEvidence($actions, (int) $holding->stock_id);
            }
            $lots = $this->remainingLots($transactions, $splitPurchases);
            foreach ($siblings as $key => $sibling) {
                $results->put($key, $this->venueForHolding($sibling, $lots));
            }
        }

        return $results;
    }

    /**
     * Split snapshots prove a row existed as a paid buy before adjustment.
     * Source, price and date are editable, and another split replaces the action
     * link. Once bonus history exists anywhere in this portfolio, a newly
     * encountered row could be an edited bonus: without earlier purchase
     * evidence it must remain unknown.
     * This deliberately leaves ambiguous legacy histories unknown.
     */
    private function splitPurchaseEvidence(Collection $actions, int $stockId): array
    {
        $evidence = [];
        $rejected = [];
        $bonusSeen = false;
        foreach ($actions as $action) {
            if ($action->action_type === 'bonus') {
                $bonusSeen = true;
            }
            if ($action->stock_id !== $stockId || $action->action_type !== 'split' || $action->applied_at === null) {
                continue;
            }
            $adjustments = $action->metadata['adjustments'] ?? null;
            if (! is_array($adjustments)) {
                continue;
            }
            foreach ($adjustments as $row) {
                if (! is_array($row) || ! isset($row['transaction_id'])) {
                    continue;
                }
                $id = $row['transaction_id'];
                if (! is_int($id) && (! is_string($id) || ! ctype_digit($id))) {
                    continue;
                }
                if (($row['type'] ?? null) !== 'buy'
                    || ! is_numeric($row['old_price'] ?? null) || (float) $row['old_price'] <= 0
                    || ! is_numeric($row['old_quantity'] ?? null) || (float) $row['old_quantity'] <= 0) {
                    $rejected[$id] = true;
                    unset($evidence[$id]);

                    continue;
                }
                if (! isset($rejected[$id]) && (! $bonusSeen || isset($evidence[$id]))) {
                    $evidence[$id][$action->id] = true;
                }
            }
        }

        return $evidence;
    }

    private function remainingLots(Collection $transactions, array $splitPurchases): ?array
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
                // Corporate-action links need historical purchase evidence, not
                // just a mutable non-synthetic source or the latest action type.
                if (in_array($transaction->source, [Transaction::SOURCE_SPLIT, Transaction::SOURCE_BONUS], true)
                    || ($transaction->corporate_action_id !== null
                        && ! isset($splitPurchases[$transaction->id][$transaction->corporate_action_id]))) {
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
