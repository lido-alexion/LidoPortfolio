<?php

namespace Tests\Unit;

use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\HoldingsGetDiagnostics;

require_once __DIR__.'/../Fixtures/holdings-get-diagnostics-contract.php';

final class HoldingsGetDiagnosticsTest extends TestCase
{
    public function test_synthetic_diagnostics_are_bounded_and_do_not_disclose_private_inputs(): void
    {
        \checkHoldingsGetDiagnostics(fn (bool $passed, string $label) => self::assertTrue($passed, $label));
    }
    public function test_real_query_exception_is_classified_without_a_connection(): void
    {
        $previous = new \PDOException('synthetic private detail');
        $previous->errorInfo = ['23000', 1062, "Duplicate entry 'synthetic' for key 'portfolio_holdings.pph_prof_stock_owner_uq'"];
        $error = new QueryException('synthetic', 'insert into `portfolio_holdings` (`profile_id`) values (?)', [123], $previous);

        self::assertSame('owner-duplicate', HoldingsGetDiagnostics::exceptionCategory($error));
        self::assertSame($previous, $error->getPrevious());
    }
}
