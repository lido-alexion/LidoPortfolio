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
        } catch (Throwable) {
            $report = ['passed' => false, 'stage' => 'selection_or_comparison',
                'claim' => 'no comparison result; selectors, identity, source rows, positions, or stability check failed'];
        }
        $this->line((string) json_encode($report, JSON_UNESCAPED_SLASHES));
        return $report['passed'] ? self::SUCCESS : self::FAILURE;
    }
}
