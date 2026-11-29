<?php

namespace App\Services\Broker;

use App\Models\BrokerConnection;
use App\Models\BrokerInstrument;
use App\Models\Holding;
use App\Models\PortfolioProfile;
use App\Models\Stock;
use RuntimeException;

/** Transient, operator-selected quantity comparison. It creates no attribution or persisted evidence. */
final class KiteCurrentQuantityComparison
{
    public function __construct(private KiteCurrentAccountEvidence $capture) {}

    public function compare(string $ownerId, string $profileId, string $expectedAccount): array
    {
        if (! $this->validId($ownerId) || ! $this->validId($profileId)
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $expectedAccount) !== 1) {
            throw new RuntimeException('selection_invalid');
        }
        $profile = $this->selectedProfile($ownerId, $profileId);
        $connection = $this->selectedConnection($ownerId, $expectedAccount);
        $before = $this->localHoldings($profile);
        $captured = $this->capture->captureForCurrentQuantityComparison($connection);
        $report = $captured['report'];

        if ($captured['positions_net_rows'] !== [] || $captured['positions_day_rows'] !== []) {
            throw new RuntimeException('positions_not_empty');
        }
        $broker = $this->brokerHoldings($captured['holdings_rows']);
        $afterProfile = $this->selectedProfile($ownerId, $profileId);
        $afterConnection = $this->selectedConnection($ownerId, $expectedAccount);
        $after = $this->localHoldings($afterProfile);
        if ($before['fingerprint'] !== $after['fingerprint'] || ! $this->sameSelectedSession($connection, $afterConnection)) {
            throw new RuntimeException('local_state_changed');
        }

        $ids = array_unique([...array_keys($before['quantities']), ...array_keys($broker)]);
        $counts = ['securities_compared' => 0, 'quantity_matches' => 0, 'quantity_mismatches' => 0,
            'local_only' => 0, 'broker_only' => 0];
        foreach ($ids as $id) {
            $hasLocal = array_key_exists($id, $before['quantities']);
            $hasBroker = array_key_exists($id, $broker);
            if ($hasLocal && $hasBroker) {
                $counts['securities_compared']++;
                if (abs($before['quantities'][$id] - $broker[$id]) < 0.0001) $counts['quantity_matches']++;
                else $counts['quantity_mismatches']++;
            } elseif ($hasLocal) $counts['local_only']++;
            else $counts['broker_only']++;
        }

        $equal = $counts['quantity_mismatches'] === 0 && $counts['local_only'] === 0 && $counts['broker_only'] === 0;
        return [
            'passed' => $equal,
            'comparison_completed' => true,
            'equal' => $equal,
            'comparison' => 'operator_selected_current_quantity_only',
            'pair_scope' => 'operator_selected_owner_live_profile_expected_broker_account; not historical attribution',
            'counts' => $counts,
            'observation' => $report['observation'],
            'claim' => 'current_quantity_comparison_only; not historical attribution, settlement, full portfolio acceptance, funds, or execution-gate evidence',
        ];
    }

    private function selectedProfile(string $ownerId, string $profileId): PortfolioProfile
    {
        $profiles = PortfolioProfile::query()->where('user_id', (int) $ownerId)->where('portfolio_type', PortfolioProfile::TYPE_LIVE)
            ->whereNull('deleted_at')->limit(2)->get();
        if ($profiles->count() !== 1 || (string) $profiles->first()->getKey() !== $profileId) {
            throw new RuntimeException('live_profile_selection_ambiguous');
        }
        return $profiles->first();
    }

    private function selectedConnection(string $ownerId, string $expectedAccount): BrokerConnection
    {
        $connections = BrokerConnection::query()->where('user_id', (int) $ownerId)
            ->where('provider', BrokerConnection::PROVIDER_KITE)->limit(2)->get();
        if ($connections->count() !== 1 || ! hash_equals($expectedAccount, (string) $connections->first()->broker_user_id)
            || ! $connections->first()->isUsable()) {
            throw new RuntimeException('connected_session_selection_ambiguous');
        }
        return $connections->first();
    }

    /** @return array{quantities:array<int,float>,fingerprint:string} */
    private function localHoldings(PortfolioProfile $profile): array
    {
        $rows = Holding::query()->where('profile_id', $profile->id)->with('stock')->orderBy('id')->limit(5001)->get();
        if ($rows->count() > 5000) throw new RuntimeException('local_holdings_unbounded');
        $quantities = [];
        $mapping = [];
        $snapshot = [];
        foreach ($rows as $row) {
            $stock = $row->stock;
            if (! $stock || ! $this->validQuantity($row->quantity) || ! $this->validIsin($stock->isin)) throw new RuntimeException('local_holding_invalid');
            $key = strtoupper(trim($stock->isin));
            $snapshot[] = [(int) $row->id, (int) $row->stock_id, (string) $row->quantity, $key, (string) ($stock->isin ?? '')];
            if ((float) $row->quantity === 0.0) continue;
            if (isset($mapping[$key]) && $mapping[$key] !== (int) $stock->id) throw new RuntimeException('local_identity_ambiguous');
            $mapping[$key] = (int) $stock->id;
            $quantities[$stock->id] = ($quantities[$stock->id] ?? 0.0) + (float) $row->quantity;
            if ($quantities[$stock->id] > 2147483647) throw new RuntimeException('local_quantity_unbounded');
        }
        // Zero rows and zero-only rows are valid empty holdings. They must not
        // create a local-only mismatch or prevent comparison with an empty broker set.
        $snapshot[] = ['identity_catalog', $this->identityCatalogFingerprint()];
        $snapshot[] = ['broker_registry', $this->brokerRegistryFingerprint()];
        return ['quantities' => $quantities, 'mapping' => $mapping, 'fingerprint' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR))];
    }

    /** Hash identity inputs incrementally so full national catalogues stay bounded in memory. */
    private function identityCatalogFingerprint(): string
    {
        $hash = hash_init('sha256');
        Stock::query()->orderBy('id')->select(['id', 'exchange', 'symbol', 'isin', 'is_dual_listed'])
            ->chunkById(500, function ($stocks) use ($hash): void {
                foreach ($stocks as $stock) {
                    hash_update($hash, json_encode([(int) $stock->id, strtoupper(trim((string) $stock->exchange)), strtoupper(trim((string) $stock->symbol)), strtoupper(trim((string) ($stock->isin ?? ''))), (bool) $stock->is_dual_listed], JSON_THROW_ON_ERROR)."\\n");
                }
            });
        return hash_final($hash);
    }

    private function brokerRegistryFingerprint(): string
    {
        $hash = hash_init('sha256');
        BrokerInstrument::query()->where('provider', BrokerConnection::PROVIDER_KITE)->orderBy('id')
            ->select(['id', 'stock_id', 'exchange', 'trading_symbol', 'is_active'])
            ->chunkById(500, function ($rows) use ($hash): void {
                foreach ($rows as $row) {
                    hash_update($hash, json_encode([(int) $row->id, (int) $row->stock_id, strtoupper(trim((string) $row->exchange)), strtoupper(trim((string) $row->trading_symbol)), (bool) $row->is_active], JSON_THROW_ON_ERROR)."\\n");
                }
            });
        return hash_final($hash);
    }

    /** @return array<int,float> */
    private function brokerHoldings(array $rows): array
    {
        if (count($rows) > 5000) throw new RuntimeException('broker_rows_unbounded');
        $isins = [];
        foreach ($rows as $row) {
            if (! is_object($row) || ! property_exists($row, 'isin') || ! $this->validIsin($row->isin)) throw new RuntimeException('broker_identity_invalid');
            $isins[] = strtoupper(trim($row->isin));
        }
        if (count($isins) !== count(array_unique($isins))) throw new RuntimeException('broker_identity_ambiguous');
        $isins = array_values(array_unique($isins));
        $byIdentity = [];
        foreach ($isins as $isin) {
            $matches = Stock::query()->whereRaw('UPPER(TRIM(isin)) = ?', [$isin])->limit(2)->get(['id', 'exchange', 'symbol', 'isin', 'is_dual_listed']);
            foreach ($matches as $stock) $byIdentity[$isin][] = $stock;
        }
        $seen = [];
        $quantities = [];
        foreach ($rows as $row) {
            foreach (['exchange', 'tradingsymbol', 'quantity', 't1_quantity', 'used_quantity'] as $field) {
                if (! property_exists($row, $field)) throw new RuntimeException('broker_row_incomplete');
            }
            if (! is_string($row->exchange) || trim($row->exchange) === '' || ! is_string($row->tradingsymbol) || trim($row->tradingsymbol) === ''
                || ! in_array(strtoupper(trim($row->exchange)), ['NSE', 'BSE'], true)
                || ! $this->validQuantity($row->quantity) || (float) $row->quantity === 0.0
                || ! $this->isZero($row->t1_quantity) || ! $this->isZero($row->used_quantity)) {
                throw new RuntimeException('broker_row_unsupported');
            }
            $key = strtoupper(trim($row->isin));
            if (isset($seen[$key])) throw new RuntimeException('broker_identity_ambiguous');
            $seen[$key] = true;
            $matches = $byIdentity[$key] ?? [];
            if (count($matches) === 0) throw new RuntimeException('broker_catalog_match_missing');
            if (count($matches) > 1) throw new RuntimeException('broker_catalog_match_ambiguous');
            if (! hash_equals($key, strtoupper(trim((string) $matches[0]->isin)))) throw new RuntimeException('broker_identity_conflict');
            $stockExchange = strtoupper(trim((string) $matches[0]->exchange));
            $brokerExchange = strtoupper(trim($row->exchange));
            $stockSymbol = strtoupper(trim((string) $matches[0]->symbol));
            $brokerSymbol = strtoupper(trim($row->tradingsymbol));
            $sameVenueIdentity = $stockExchange === $brokerExchange && $stockSymbol === $brokerSymbol;
            $alternateVenue = $stockExchange === 'NSE' && (bool) $matches[0]->is_dual_listed && $brokerExchange === 'BSE';
            // Check the venue/symbol globally, not only within the proposed stock:
            // a second active mapping or a conflicting canonical row is not proof.
            $registry = BrokerInstrument::query()->where('provider', BrokerConnection::PROVIDER_KITE)
                ->whereRaw('UPPER(TRIM(exchange)) = ?', [$brokerExchange])
                ->whereRaw('UPPER(TRIM(trading_symbol)) = ?', [$brokerSymbol])
                ->where('is_active', true)->limit(2)->get(['stock_id']);
            $venueStocks = Stock::query()->whereRaw('UPPER(TRIM(exchange)) = ?', [$brokerExchange])
                ->whereRaw('UPPER(TRIM(symbol)) = ?', [$brokerSymbol])->limit(2)->get(['id']);
            if ($registry->count() > 1 || ($registry->isNotEmpty() && (int) $registry->first()->stock_id !== (int) $matches[0]->id)
                || $venueStocks->count() > 1 || ($venueStocks->isNotEmpty() && (int) $venueStocks->first()->id !== (int) $matches[0]->id)) {
                throw new RuntimeException('broker_identity_conflict');
            }
            $registeredAlternate = $alternateVenue && $registry->count() === 1;
            if (! $sameVenueIdentity && ! $registeredAlternate) {
                throw new RuntimeException('broker_identity_conflict');
            }
            $quantities[(int) $matches[0]->id] = (float) $row->quantity;
        }
        return $quantities;
    }

    private function validQuantity(mixed $value): bool
    {
        return (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
            && is_finite((float) $value) && (float) $value >= 0 && (float) $value <= 2147483647
            && floor((float) $value) === (float) $value;
    }

    private function isZero(mixed $value): bool
    {
        return $this->validQuantity($value) && (float) $value === 0.0;
    }

    private function identity(string $exchange, string $symbol): string
    {
        return strtoupper(trim($exchange)).'|'.strtoupper(trim($symbol));
    }

    private function validIsin(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/D', strtoupper(trim($value))) === 1;
    }

    private function sameSelectedSession(BrokerConnection $a, BrokerConnection $b): bool
    {
        return (string) $a->getKey() === (string) $b->getKey() && (string) $a->user_id === (string) $b->user_id
            && $a->provider === $b->provider && hash_equals((string) $a->broker_user_id, (string) $b->broker_user_id)
            && hash_equals((string) $a->access_token, (string) $b->access_token)
            && $a->connected_at?->equalTo($b->connected_at) && $a->expires_at?->equalTo($b->expires_at)
            && $b->isUsable();
    }

    private function validId(string $value): bool
    {
        return preg_match('/^[1-9][0-9]*$/D', $value) === 1 && strlen($value) <= strlen((string) PHP_INT_MAX)
            && (strlen($value) < strlen((string) PHP_INT_MAX) || strcmp($value, (string) PHP_INT_MAX) <= 0);
    }
}
