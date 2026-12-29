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

    public function test_observer_preserves_selected_exception_statement_pair(): void
    {
        $insert = 'insert into portfolio_holdings (id) values (?)';
        $delete = 'delete from portfolio_holdings where id = ?';
        $duplicate = $this->queryError(['23000', 1062, "Duplicate entry 'synthetic' for key 'pph_prof_stock_owner_uq'"], $insert);
        $deadlock = $this->queryError(['40001', 1213, 'synthetic-private'], $delete);
        $other = new \RuntimeException('synthetic-private');
        foreach ([
            [[$duplicate, $deadlock, $other, $duplicate], 'owner-duplicate', 'holdings-insert'],
            [[$deadlock, $other], 'other', 'unknown'],
            [[$deadlock, $deadlock], 'deadlock', 'holdings-delete'],
            [[$deadlock, $duplicate], 'owner-duplicate', 'holdings-insert'],
        ] as [$errors, $expectedException, $expectedStatement]) {
            $exception = 'none';
            $statement = 'unknown';
            foreach ($errors as $error) {
                HoldingsGetDiagnostics::observe($error, $exception, $statement);
            }
            self::assertSame($expectedException, $exception);
            self::assertSame($expectedStatement, $statement);
        }
    }

    public function test_statement_observation_failure_preserves_error_and_emits_nothing(): void
    {
        $previous = new \PDOException('synthetic-private');
        $previous->errorInfo = ['40001', 1213, 'synthetic-private'];
        $error = new class('synthetic', 'delete from portfolio_holdings where id = ?', [123], $previous) extends QueryException {
            public int $reads = 0;
            public function getSql(): string
            {
                if (++$this->reads > 1) {
                    throw new \RuntimeException('synthetic-private observation failure');
                }
                return parent::getSql();
            }
        };
        $error->reads = 0;
        $exception = 'none';
        $statement = 'unknown';
        ob_start();
        try {
            try {
                throw $error;
            } catch (\Throwable $original) {
                HoldingsGetDiagnostics::observe($original, $exception, $statement);
                self::assertSame($error, $original);
                self::assertSame($previous, $original->getPrevious());
            }
        } finally {
            $output = ob_get_clean();
        }
        self::assertSame('', $output);
        self::assertSame('deadlock', $exception);
        self::assertSame('unknown', $statement);
        // Failure during error classification also stays inside the observation boundary.
        HoldingsGetDiagnostics::observe($error, $exception, $statement);
        self::assertSame('other', $exception);
        self::assertSame('unknown', $statement);
    }

    private function queryError(array $info, string $sql): QueryException
    {
        $previous = new \PDOException('synthetic-private');
        $previous->errorInfo = $info;
        return new QueryException('synthetic', $sql, [123], $previous);
    }
}
