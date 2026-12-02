<?php

namespace App\Services\Bhavcopy;

use App\Models\DataQualityIssue;
use App\Models\Stock;
use App\Services\ML\NseHistoricalIdentityEvidence;

/** Reuses only the pure lineage validator; ML policy and membership stay separate. */
class NsePriceIdentityEvidence extends NseHistoricalIdentityEvidence
{
    public function document(): array
    {
        return config('universe_nse_price_identities', []);
    }

    public function canonicalIsin(array $member, string $date): ?string
    {
        $symbol = strtoupper(trim((string) ($member['symbol'] ?? '')));
        $isin = strtoupper(trim((string) ($member['isin'] ?? '')));
        if (! $this->validIsoDate($date)) {
            return null;
        }
        $databaseAvailable = false;
        try {
            $databaseAvailable = \Illuminate\Support\Facades\Schema::hasTable('portfolio_stocks')
                && \Illuminate\Support\Facades\Schema::hasTable('portfolio_data_quality_issues');
        } catch (\Throwable) {
            // The pure resolver is also used by config and matcher unit tests
            // without a booted database connection.
        }
        if ($databaseAvailable && preg_match('/\AINE[A-Z0-9]{9}\z/', $isin)) {
            $stocks = Stock::query()->where('symbol', $symbol)->where('exchange', 'NSE')->limit(2)->get();
            if ($stocks->count() > 1) {
                return null;
            }
            $stock = $stocks->first();
            if ($stock !== null && strtoupper(trim((string) $stock->isin)) !== $isin) {
                $transitions = DataQualityIssue::query()
                    ->where('stock_id', $stock->id)->where('issue_type', DataQualityIssue::TYPE_CORPORATE_ACTION)
                    ->where('issue_status', DataQualityIssue::STATUS_ACCEPTED)
                    ->with('linkedResolution')->get();
                // Accepted corporate actions without historical ISIN context are
                // ordinary price adjustments, not identity evidence. They must not
                // shadow an independently reviewed static identity catalogue.
                $transitions = $transitions->filter(function (DataQualityIssue $transition): bool {
                    $context = $transition->linkedResolution?->metadata['manual_override_context'] ?? [];

                    return array_key_exists('historical_isin', $context)
                        || array_key_exists('historical_valid_from', $context);
                })->values();

                if ($transitions->isNotEmpty()) {
                    $intervals = [];
                    foreach ($transitions as $transition) {
                        $context = $transition->linkedResolution?->metadata['manual_override_context'] ?? [];
                        $metadata = $transition->linkedResolution?->metadata ?? [];
                        if ($transition->linkedResolution === null || $transition->linkedResolution->resolved_by === null
                            || $transition->linkedResolution->resolution_status !== DataQualityIssue::STATUS_ACCEPTED
                            || ($metadata['human_approval_required'] ?? false) !== true
                            || ($metadata['auto_resolved'] ?? true) !== false) {
                            return null;
                        }
                        $from = (string) ($context['historical_valid_from'] ?? '');
                        $until = $transition->ex_date?->toDateString() ?? '';

                        $historicalIsin = strtoupper(trim((string) ($context['historical_isin'] ?? '')));
                        if (! preg_match('/\AINE[A-Z0-9]{9}\z/', $historicalIsin)
                            || ! $this->validIsoDate($from) || ! $this->validIsoDate($until) || $from >= $until) {
                            return null;
                        }
                        $intervals[] = [$historicalIsin, $from, $until];
                    }

                    // Overlapping approved records are ambiguous even when only one
                    // happens to contain this lookup date.
                    usort($intervals, fn (array $left, array $right): int => $left[1] <=> $right[1]);
                    $matchingIntervals = 0;
                    $previousUntil = null;
                    foreach ($intervals as [$historicalIsin, $from, $until]) {
                        if ($previousUntil !== null && $from < $previousUntil) {
                            return null;
                        }
                        $previousUntil = $previousUntil === null ? $until : max($previousUntil, $until);
                        if ($historicalIsin === $isin && $date >= $from && $date < $until) {
                            $matchingIntervals++;
                        }
                    }

                    // Once accepted database evidence exists for this stock, it
                    // owns the decision. Static catalogue fallback must not
                    // override a conflicting or uncovered approved interval.
                    return $matchingIntervals === 1 ? strtoupper(trim((string) $stock->isin)) : null;
                }
            }
        }

        return parent::canonicalIsin($member, $date);
    }

    private function validIsoDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
