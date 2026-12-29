<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../Fixtures/holdings-rollback-diagnostics-contract.php';

final class HoldingsRollbackDiagnosticsTest extends TestCase
{
    public function test_bounded_rollback_stage_diagnostics(): void
    {
        checkHoldingsRollbackDiagnostics(fn (bool $passed, string $label) => self::assertTrue($passed, $label));
    }
}
