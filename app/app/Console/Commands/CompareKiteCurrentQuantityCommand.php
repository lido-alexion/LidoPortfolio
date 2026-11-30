<?php

namespace App\Console\Commands;

use App\Services\Broker\KiteCurrentQuantityComparison;
use Illuminate\Console\Command;
use Throwable;

final class CompareKiteCurrentQuantityCommand extends Command
{
    protected $signature = 'stox:kite-current-quantity-compare {user_id : Operator-selected existing owner}
        {profile_id : Operator-selected existing live profile}
        {expected_account : Expected Kite broker account identity}';
    protected $description = 'Compare current quantities for an operator-selected live profile and Kite account';

    public function handle(KiteCurrentQuantityComparison $comparison): int
    {
        try {
            $report = $comparison->compare((string) $this->argument('user_id'), (string) $this->argument('profile_id'), (string) $this->argument('expected_account'));
        } catch (Throwable $exception) {
            // Only exact, locally defined codes are eligible for operator output.
            // Never expose exception text: framework/provider exceptions can contain
            // identifiers, payload fragments, URLs, or credentials.
            [$stage, $reason] = $this->safeFailure($exception->getMessage());
            $report = ['passed' => false, 'stage' => $stage, 'reason_code' => $reason,
                'claim' => 'no comparison result; validation or evidence check failed'];
        }
        $this->line((string) json_encode($report, JSON_UNESCAPED_SLASHES));
        return $report['passed'] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{string,string} */
    private function safeFailure(string $message): array
    {
        $codes = [
            'selection_invalid' => ['selection', 'selection_invalid'],
            'live_profile_selection_ambiguous' => ['selection', 'profile_selection_ambiguous'],
            'connected_session_selection_ambiguous' => ['selection', 'session_selection_ambiguous'],
            'local_holdings_unbounded' => ['local_snapshot', 'row_limit_exceeded'],
            'local_holding_invalid' => ['local_snapshot', 'row_invalid'],
            'local_identity_ambiguous' => ['local_snapshot', 'identity_ambiguous'],
            'local_quantity_unbounded' => ['local_snapshot', 'quantity_out_of_bounds'],
            'session_unavailable' => ['provider_capture', 'session_unavailable'],
            'session_changed' => ['provider_capture', 'session_changed'],
            'configuration_rejected' => ['provider_capture', 'configuration_rejected'],
            'provider_request_failed' => ['provider_capture', 'request_failed'],
            'provider_response_rejected' => ['provider_capture', 'response_rejected'],
            'provider_response_malformed' => ['provider_capture', 'response_malformed'],
            'provider_identity_mismatch' => ['provider_capture', 'identity_mismatch'],
            'provider_shape_rejected' => ['provider_capture', 'response_shape_rejected'],
            'observation_time_rejected' => ['provider_capture', 'observation_window_rejected'],
            'positions_not_empty' => ['positions_validation', 'positions_present'],
            'broker_rows_unbounded' => ['broker_validation', 'row_limit_exceeded'],
            'broker_identity_invalid' => ['broker_validation', 'identity_invalid'],
            'broker_identity_ambiguous' => ['broker_validation', 'identity_ambiguous'],
            'broker_row_incomplete' => ['broker_validation', 'row_incomplete'],
            'broker_row_unsupported' => ['broker_validation', 'row_unsupported'],
            'broker_catalog_match_missing' => ['broker_validation', 'catalog_match_missing'],
            'broker_catalog_match_ambiguous' => ['broker_validation', 'catalog_match_ambiguous'],
            'broker_identity_conflict' => ['broker_validation', 'identity_conflict'],
            'local_state_changed' => ['stability_validation', 'local_state_changed'],
        ];

        return $codes[$message] ?? ['comparison', 'unexpected_failure'];
    }
}
