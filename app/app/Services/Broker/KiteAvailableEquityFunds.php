<?php

namespace App\Services\Broker;

/**
 * Extract Kite's live equity balance for BUY affordability checks.
 *
 * Aggregate net margin and collateral are not substitutes for live balance.
 */
final class KiteAvailableEquityFunds
{
    public static function liveBalance(array $data): ?float
    {
        $available = $data['available'] ?? null;
        if (! is_array($available)) {
            return null;
        }

        $value = $available['live_balance'] ?? null;
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            return null;
        }

        return (float) $value;
    }
}
