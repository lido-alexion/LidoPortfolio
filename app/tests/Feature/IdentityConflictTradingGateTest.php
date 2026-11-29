<?php

namespace Tests\Feature;

use App\Engines\Execution\ExecutionEngine;
use App\Models\Stock;
use App\Models\TradingOrder;
use App\Models\TradingRecommendation;
use App\Models\User;
use App\Services\IdentityConflictQuarantineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Tests\TestCase;

class IdentityConflictTradingGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_recommendation_execution_fails_closed_on_active_identity_quarantine(): void
    {
        $user = User::query()->create(['name' => 'Quarantine Trading Gate',
            'email' => 'identity-gate-'.Str::random(8).'@example.test', 'password' => 'synthetic-test-password']);
        $profile = $this->defaultPortfolioFor($user);
        $stock = Stock::query()->create(['symbol' => 'IDG'.Str::random(4), 'exchange' => 'NSE',
            'name' => 'Identity Gate Fixture', 'is_active' => true, 'is_benchmark' => false]);
        $recommendation = TradingRecommendation::query()->create([
            'profile_id' => $profile->id, 'security_id' => $stock->id,
            'recommendation_type' => TradingRecommendation::ACTION_OPEN_POSITION,
            'status' => TradingRecommendation::STATUS_PENDING_EXECUTION, 'priority' => 1,
            'strategy_score' => 80, 'confidence' => 0.8, 'risk_level' => 'medium',
            'suggested_allocation_amount' => 100, 'reference_price' => 100,
            'execution_plan' => ['side' => 'buy', 'suggested_quantity' => 1, 'suggested_investment_amount' => 100],
            'approved_at' => now(), 'generated_at' => now(), 'reservation_status' => TradingRecommendation::RESERVATION_NONE,
            'reserved_amount' => 0,
        ]);
        $order = TradingOrder::query()->create(['profile_id' => $profile->id, 'recommendation_id' => $recommendation->id,
            'security_id' => $stock->id, 'side' => 'buy', 'quantity' => 1, 'order_type' => 'market',
            'status' => TradingOrder::STATUS_PENDING]);
        app(IdentityConflictQuarantineService::class)->record('NSE', now()->toDateString(), str_repeat('a', 64), [
            $stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => []],
        ]);

        try {
            app(ExecutionEngine::class)->executeOrder($profile, $order, ['price' => 100]);
            $this->fail('An unresolved identity quarantine must prevent recommendation execution.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stock', $exception->errors());
        }
        $this->assertSame(0, $order->orderTransactions()->count());
    }
}
