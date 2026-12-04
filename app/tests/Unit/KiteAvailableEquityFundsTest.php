<?php

namespace Tests\Unit;

use App\Services\Broker\KiteAvailableEquityFunds;
use PHPUnit\Framework\TestCase;

final class KiteAvailableEquityFundsTest extends TestCase
{
    public function test_uses_valid_live_balance_even_when_aggregate_net_differs(): void
    {
        self::assertSame(1250.5, KiteAvailableEquityFunds::liveBalance([
            'available' => ['live_balance' => '1250.50', 'collateral' => 9000],
            'net' => 12000,
        ]));
        self::assertSame(0.0, KiteAvailableEquityFunds::liveBalance([
            'available' => ['live_balance' => 0],
            'net' => 10000,
        ]));
    }

    public function test_missing_live_balance_fails_closed_without_net_or_collateral_substitution(): void
    {
        foreach ([
            ['net' => 5000],
            ['available' => ['collateral' => 5000], 'net' => 6000],
            ['available' => ['live_balance' => null], 'net' => 7000],
            [],
        ] as $data) {
            self::assertNull(KiteAvailableEquityFunds::liveBalance($data));
        }
    }

    public function test_invalid_live_balance_fails_closed(): void
    {
        foreach (['not-a-number', '1e999', INF, NAN, -0.01] as $value) {
            self::assertNull(KiteAvailableEquityFunds::liveBalance([
                'available' => ['live_balance' => $value],
                'net' => 5000,
            ]));
        }
    }
}
