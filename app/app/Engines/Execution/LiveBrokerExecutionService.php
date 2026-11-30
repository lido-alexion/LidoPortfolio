<?php

namespace App\Engines\Execution;

use App\Engines\Recommendation\RecommendationEngine;
use App\Exceptions\DomainException;
use App\Models\ExecutionBatch;
use App\Models\ExecutionDecision;
use App\Models\BrokerConnection;
use App\Models\Holding;
use App\Models\PortfolioProfile;
use App\Models\Stock;
use App\Models\TradingOrder;
use App\Models\TradingRecommendation;
use App\Models\TradingStrategy;
use App\Models\User;
use App\Services\Broker\BrokerAmbiguousException;
use App\Services\Broker\BrokerGateway;
use App\Services\Broker\BrokerOrderPolicy;
use App\Services\Broker\BrokerOrderRequest;
use App\Services\Broker\BrokerOrderSnapshot;
use App\Services\Execution\InternalRecommendationMatcher;
use App\Services\Execution\RecommendationExecutionLifetime;
use App\Services\Execution\KitePerOrderBuyingPowerPolicy;
use App\Services\Lending\RecommendationLendingCoordinator;
use App\Services\PortfolioLoggerService;
use App\Services\Protection\PositionProtectionService;
use App\Services\Reconciliation\PortfolioReconciliationService;
use App\Services\StockQuoteService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Broker submit + reconcile. Does not mark recommendations executed; that is
 * RecommendationEngine::markExecuted after an actual ledger fill (V4-FEAT-024).
 */
class LiveBrokerExecutionService
{
    public function __construct(
        protected ExecutionGate $gate,
        protected ExecutionEngine $execution,
        protected RecommendationEngine $recommendation,
        protected BrokerGateway $broker,
        protected RecommendationLendingCoordinator $lending,
        protected PortfolioLoggerService $logger,
        protected InternalRecommendationMatcher $internalMatcher,
        protected RecommendationExecutionLifetime $executionLifetime,
        protected PortfolioReconciliationService $portfolioReconciliation,
        protected StockQuoteService $quotes,
    ) {}

    /**
     * @param  list<int>  $recommendationIds
     * @return array{submitted:int,skipped:int,blocked:int,results:list<array<string,mixed>>}
     */
    public function submitSelected(
        User $user,
        PortfolioProfile $profile,
        array $recommendationIds,
        #[\SensitiveParameter] ?string $totpCode = null,
        #[\SensitiveParameter] ?string $recoveryCode = null,
    ): array {
        $this->gate->assertCanSubmitBroker($user, $profile, ExecutionGate::TRIGGER_SEMI, $totpCode, $recoveryCode);
        $ids = array_values(array_unique(array_map('intval', $recommendationIds)));
        if ($ids === []) {
            throw new DomainException('Select at least one recommendation.', 'VALIDATION_ERROR', 422);
        }

        $profiles = PortfolioProfile::query()
            ->where('user_id', $user->id)
            ->whereIn('execution_mode', [
                PortfolioProfile::EXECUTION_MODE_AUTOMATIC,
                PortfolioProfile::EXECUTION_MODE_SEMI_AUTOMATIC,
            ])
            ->get();
        $summary = $this->submitInvestorCycle($user, $profiles, $profile, $ids);

        return $summary;
    }

    /**
     * Unattended Automatic path — enrolled TOTP is required; no per-order code.
     *
     * @return array{submitted:int,skipped:int,blocked:int,results:list<array<string,mixed>>}
     */
    public function submitAutomaticForProfile(PortfolioProfile $profile): array
    {
        $user = $profile->user ?? User::query()->find($profile->user_id);
        if (! $user) {
            return ['submitted' => 0, 'skipped' => 0, 'blocked' => 1, 'results' => []];
        }

        try {
            $this->gate->assertCanSubmitBroker($user, $profile, ExecutionGate::TRIGGER_AUTOMATIC);
        } catch (DomainException $e) {
            $this->logger->event('LiveBrokerExecutionService', 'execution.automatic_blocked', 'warning', 'Automatic submit blocked', [
                'profile_id' => $profile->id,
                'user_id' => $user->id,
                'reason' => $e->errorCode(),
            ]);

            return [
                'submitted' => 0,
                'skipped' => 0,
                'blocked' => 1,
                'results' => [['reason' => $e->errorCode(), 'message' => $e->getMessage()]],
            ];
        }

        $recs = TradingRecommendation::query()
            ->forProfile($profile)
            ->orderBy('id')
            ->get()
            ->filter(fn (TradingRecommendation $r) => $this->isAutomaticCandidate($r));

        $results = [];
        $submitted = 0;
        $skipped = 0;
        foreach ($recs as $rec) {
            $row = $this->submitOne($user, $profile, (int) $rec->id, ExecutionGate::TRIGGER_AUTOMATIC);
            $results[] = $row;
            if (($row['outcome'] ?? '') === ExecutionDecision::OUTCOME_SUBMITTED) {
                $submitted++;
            } else {
                $skipped++;
            }
        }

        return [
            'submitted' => $submitted,
            'skipped' => $skipped,
            'blocked' => 0,
            'results' => $results,
        ];
    }

    /**
     * FEAT-039 account coordinator: one deterministic cycle across all of an
     * Investor's Automatic portfolios, with residual sells submitted before buys.
     *
     * @param  iterable<PortfolioProfile>  $profiles
     * @return array{submitted:int,skipped:int,blocked:int,results:list<array<string,mixed>>}
     */
    public function submitAutomaticForUser(User $user, iterable $profiles): array
    {
        return $this->submitInvestorCycle($user, $profiles);
    }

    /**
     * One Investor-scoped cycle. Scheduled runs admit Automatic intent only;
     * an authenticated Semi-Automatic run also admits its explicitly selected
     * approved intent so both modes can net and sequence against each other.
     *
     * @param  iterable<PortfolioProfile>  $profiles
     * @param  list<int>  $selectedSemiIds
     * @return array{submitted:int,skipped:int,blocked:int,results:list<array<string,mixed>>}
     */
    protected function submitInvestorCycle(
        User $user,
        iterable $profiles,
        ?PortfolioProfile $authorizedSemiProfile = null,
        array $selectedSemiIds = [],
    ): array {
        $profileCollection = collect($profiles);
        $profileScope = $profileCollection->pluck('id')->map(fn ($id) => (int) $id)->sort()->implode(',');
        $semiScope = collect($selectedSemiIds)->map(fn ($id) => (int) $id)->sort()->implode(',');
        $cycleKey = implode('|', [
            $this->broker->provider(),
            $user->id,
            now()->timezone('Asia/Kolkata')->format('Y-m-d-H-i'),
            $profileScope,
            $authorizedSemiProfile ? 'semi:'.$authorizedSemiProfile->id.':'.$semiScope : 'automatic',
        ]);
        $batch = ExecutionBatch::query()->firstOrCreate(
            ['cycle_key' => $cycleKey],
            [
                'user_id' => $user->id,
                'provider' => $this->broker->provider(),
                'status' => 'running',
                'started_at' => now(),
            ],
        );
        if (! $batch->wasRecentlyCreated) {
            return is_array($batch->summary)
                ? $batch->summary
                : ['submitted' => 0, 'skipped' => 1, 'blocked' => 0, 'results' => [['reason' => 'cycle_in_progress']]];
        }

        $readyProfiles = $profileCollection
            ->filter(fn (PortfolioProfile $profile) => (int) $profile->user_id === (int) $user->id)
            ->filter(fn (PortfolioProfile $profile) => $profile->executionMode() === PortfolioProfile::EXECUTION_MODE_AUTOMATIC)
            ->keyBy('id');
        $blocked = 0;
        foreach ($readyProfiles as $id => $profile) {
            try {
                $this->gate->assertCanSubmitBroker($user, $profile, ExecutionGate::TRIGGER_AUTOMATIC);
            } catch (DomainException $e) {
                $readyProfiles->forget($id);
                $blocked++;
                $this->logger->event('LiveBrokerExecutionService', 'execution.automatic_blocked', 'warning', 'Automatic submit blocked', [
                    'profile_id' => $profile->id,
                    'user_id' => $user->id,
                    'reason' => $e->errorCode(),
                ]);
            }
        }

        if ($authorizedSemiProfile
            && (int) $authorizedSemiProfile->user_id === (int) $user->id
            && $authorizedSemiProfile->executionMode() === PortfolioProfile::EXECUTION_MODE_SEMI_AUTOMATIC) {
            $readyProfiles->put($authorizedSemiProfile->id, $authorizedSemiProfile);
        }

        $recommendations = TradingRecommendation::query()
            ->whereIn('profile_id', $readyProfiles->keys())
            ->get()
            ->filter(function (TradingRecommendation $row) use ($user, $readyProfiles, $authorizedSemiProfile, $selectedSemiIds): bool {
                $profile = $readyProfiles->get($row->profile_id);
                if (! $profile || ! $this->passesCurrentStateRevalidation($user, $profile, $row)) {
                    return false;
                }
                if ($authorizedSemiProfile && (int) $row->profile_id === (int) $authorizedSemiProfile->id) {
                    return in_array((int) $row->id, $selectedSemiIds, true) && $row->canExecuteManually();
                }

                return $this->isAutomaticCandidate($row);
            })
            ->sort(function (TradingRecommendation $left, TradingRecommendation $right): int {
                $leftSide = $left->orderSide() === 'sell' ? 0 : 1;
                $rightSide = $right->orderSide() === 'sell' ? 0 : 1;

                return [$leftSide, $left->generated_at?->getTimestamp() ?? 0, $left->id]
                    <=> [$rightSide, $right->generated_at?->getTimestamp() ?? 0, $right->id];
            });

        $this->internalMatcher->match($batch, $recommendations);
        $recommendations = TradingRecommendation::query()
            ->whereIn('id', $recommendations->pluck('id'))
            ->get()
            ->filter(function (TradingRecommendation $row) use ($authorizedSemiProfile, $selectedSemiIds): bool {
                if ($authorizedSemiProfile && (int) $row->profile_id === (int) $authorizedSemiProfile->id) {
                    return in_array((int) $row->id, $selectedSemiIds, true) && $row->canExecuteManually();
                }

                return $this->isAutomaticCandidate($row);
            })
            ->sort(function (TradingRecommendation $left, TradingRecommendation $right): int {
                return [$left->orderSide() === 'sell' ? 0 : 1, $left->generated_at?->getTimestamp() ?? 0, $left->id]
                    <=> [$right->orderSide() === 'sell' ? 0 : 1, $right->generated_at?->getTimestamp() ?? 0, $right->id];
            });

        $results = [];
        $submitted = 0;
        $skipped = 0;
        foreach ($recommendations as $recommendation) {
            $profile = $readyProfiles->get($recommendation->profile_id);
            if (! $profile) {
                continue;
            }
            $trigger = $authorizedSemiProfile && (int) $profile->id === (int) $authorizedSemiProfile->id
                ? ExecutionGate::TRIGGER_SEMI
                : ExecutionGate::TRIGGER_AUTOMATIC;
            $row = $this->submitOne($user, $profile, (int) $recommendation->id, $trigger);
            $results[] = $row;
            if (($row['outcome'] ?? '') === ExecutionDecision::OUTCOME_SUBMITTED) {
                $submitted++;
            } else {
                $skipped++;
            }
        }

        $summary = compact('submitted', 'skipped', 'blocked', 'results');
        $batch->forceFill(['status' => 'completed', 'completed_at' => now(), 'summary' => $summary])->save();

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function submitOne(
        User $user,
        PortfolioProfile $profile,
        int $recommendationId,
        string $trigger,
        ?float $quantityOverride = null,
        int $insufficientFundsRetry = 0,
    ): array {
        $recommendation = TradingRecommendation::query()
            ->forProfile($profile)
            ->where('id', $recommendationId)
            ->first();

        if (! $recommendation) {
            return $this->decisionRow($profile, $user, $recommendationId, $trigger, ExecutionDecision::OUTCOME_BLOCKED, 'not_found');
        }

        if (! $this->passesCurrentStateRevalidation($user, $profile, $recommendation)) {
            return $this->decisionRow(
                $profile,
                $user,
                $recommendationId,
                $trigger,
                ExecutionDecision::OUTCOME_SKIPPED,
                (string) $recommendation->fresh()->cancellation_reason,
            );
        }

        if (! $this->executionLifetime->isExecutionOpportunity($recommendation)) {
            return $this->decisionRow(
                $profile,
                $user,
                $recommendationId,
                $trigger,
                ExecutionDecision::OUTCOME_SKIPPED,
                'outside_execution_opportunity',
            );
        }

        try {
            $recommendation = $this->ensurePendingExecution($user, $profile, $recommendation, $trigger);
        } catch (Throwable $e) {
            $reason = $e instanceof DomainException ? $e->errorCode() : 'prepare_failed';
            $this->recordDecision($profile, $user, $recommendation, $trigger, ExecutionDecision::OUTCOME_BLOCKED, $reason);

            return [
                'recommendation_id' => $recommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_BLOCKED,
                'reason' => $reason,
            ];
        }

        if ($this->hasInFlightBrokerOrder($profile, $recommendation)) {
            $existing = $this->existingBrokerOrder($profile, $recommendation);
            if ($existing) {
                $this->reconcileOrder($profile, $existing);
            }

            return [
                'recommendation_id' => $recommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_SKIPPED,
                'reason' => 'already_in_flight',
                'order_id' => $existing?->id,
            ];
        }

        $side = $recommendation->orderSide();
        $stock = $recommendation->security ?? Stock::query()->find($recommendation->security_id);
        if (! $stock) {
            return $this->decisionRow($profile, $user, $recommendation->id, $trigger, ExecutionDecision::OUTCOME_BLOCKED, 'security_missing');
        }
        if (app(\App\Services\DataQualityGuardService::class)->isBlockedStock($stock)) {
            return $this->decisionRow($profile, $user, $recommendation->id, $trigger, ExecutionDecision::OUTCOME_BLOCKED, 'data_quality_blocked');
        }

        $sizing = $quantityOverride !== null
            ? ['quantity' => $quantityOverride, 'price' => (float) $recommendation->reference_price, 'source' => 'override']
            : $this->quantityFor($user, $recommendation, $stock);
        $qty = $sizing['quantity'];
        if ($qty !== null && $side === 'buy') {
            $funds = $this->broker->availableEquityFunds((int) $user->id);
            $price = (float) ($sizing['price'] ?? $recommendation->reference_price);
            if ($funds === null) {
                $this->recordDecision($profile, $user, $recommendation, $trigger, ExecutionDecision::OUTCOME_BLOCKED, 'broker_funds_unavailable');

                return [
                    'recommendation_id' => $recommendation->id,
                    'outcome' => ExecutionDecision::OUTCOME_BLOCKED,
                    'reason' => 'broker_funds_unavailable',
                ];
            }
            if ($price > 0) {
                $qty = min($qty, (float) floor($funds / $price));
            }
        }
        if ($qty === null || $qty < 1 || $side === null) {
            $reason = ($sizing['blocked_reason'] ?? null) === 'live_quote_unavailable'
                ? 'live_quote_unavailable'
                : 'not_actionable';
            $this->recordDecision($profile, $user, $recommendation, $trigger, ExecutionDecision::OUTCOME_SKIPPED, $reason);

            return [
                'recommendation_id' => $recommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_SKIPPED,
                'reason' => $reason,
            ];
        }

        $lastOrder = TradingOrder::query()->where('profile_id', $profile->id)->where('recommendation_id', $recommendation->id)->whereNotNull('broker_order_id')->orderByDesc('id')->first();
        $retryAttempt = $lastOrder && in_array($lastOrder->broker_status, [TradingOrder::BROKER_CANCELLED, TradingOrder::BROKER_REJECTED], true)
            ? TradingOrder::query()->where('profile_id', $profile->id)->where('recommendation_id', $recommendation->id)->count() + 1
            : 1;
        $submissionKey = $this->submissionKey($profile, $recommendation, $side, $qty, $retryAttempt);
        $existingByKey = TradingOrder::query()->where('submission_key', $submissionKey)->first();
        if ($existingByKey) {
            if ($existingByKey->hasInFlightBrokerOrder() || $existingByKey->broker_status === TradingOrder::BROKER_UNKNOWN) {
                $this->reconcileOrder($profile, $existingByKey);

                return [
                    'recommendation_id' => $recommendation->id,
                    'outcome' => ExecutionDecision::OUTCOME_SKIPPED,
                    'reason' => 'duplicate_prevented',
                    'order_id' => $existingByKey->id,
                ];
            }
            if (in_array($existingByKey->broker_status, [TradingOrder::BROKER_FILLED, TradingOrder::BROKER_REJECTED, TradingOrder::BROKER_CANCELLED], true)) {
                return [
                    'recommendation_id' => $recommendation->id,
                    'outcome' => ExecutionDecision::OUTCOME_SKIPPED,
                    'reason' => 'already_terminal',
                    'order_id' => $existingByKey->id,
                ];
            }
        }

        $freshUser = User::query()->find($user->id);
        $freshProfile = PortfolioProfile::query()->find($profile->id);
        if (! $freshUser || ! $freshProfile) {
            return $this->decisionRow($profile, $user, $recommendation->id, $trigger, ExecutionDecision::OUTCOME_BLOCKED, 'PORTFOLIO_ACCESS_DENIED');
        }
        $freshRecommendation = TradingRecommendation::query()
            ->forProfile($freshProfile)
            ->where('id', $recommendationId)
            ->first();
        if (! $freshRecommendation) {
            return $this->decisionRow($freshProfile, $freshUser, $recommendationId, $trigger, ExecutionDecision::OUTCOME_BLOCKED, 'not_found');
        }
        if (! $this->passesCurrentStateRevalidation($freshUser, $freshProfile, $freshRecommendation)) {
            return $this->decisionRow(
                $freshProfile,
                $freshUser,
                $recommendationId,
                $trigger,
                ExecutionDecision::OUTCOME_SKIPPED,
                (string) $freshRecommendation->fresh()->cancellation_reason,
            );
        }
        if (! $this->executionLifetime->isExecutionOpportunity($freshRecommendation)) {
            return $this->decisionRow(
                $freshProfile,
                $freshUser,
                $recommendationId,
                $trigger,
                ExecutionDecision::OUTCOME_SKIPPED,
                'outside_execution_opportunity',
            );
        }
        try {
            $recommendation = $this->ensurePendingExecution($freshUser, $freshProfile, $freshRecommendation, $trigger);
            $this->gate->assertCurrentBrokerSubmissionState($freshUser, $freshProfile, $trigger);
        } catch (Throwable $e) {
            $reason = $e instanceof DomainException ? $e->errorCode() : 'prepare_failed';
            $this->recordDecision($freshProfile, $freshUser, $freshRecommendation, $trigger, ExecutionDecision::OUTCOME_BLOCKED, $reason);

            return [
                'recommendation_id' => $freshRecommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_BLOCKED,
                'reason' => $reason,
            ];
        }
        if (app(\App\Services\DataQualityGuardService::class)->isBlockedStock($stock)) {
            return $this->decisionRow($freshProfile, $freshUser, $freshRecommendation->id, $trigger,
                ExecutionDecision::OUTCOME_BLOCKED, 'data_quality_blocked');
        }
        $user = $freshUser;
        $profile = $freshProfile;

        // Serialize the final claim per recommendation. The unique submission-key index remains
        // the last line of defense, while this lock makes racing retry requests return cleanly.
        $claim = DB::transaction(function () use ($profile, $recommendation, $user, $trigger, $stock, $side, $qty, $sizing): array {
            app(\App\Services\Strategy\StrategyLifecycleAdmission::class)
                ->lockForNewObligation((int) $profile->id, [$recommendation->owningStrategyId()]);
            $lockedRecommendation = TradingRecommendation::query()->whereKey($recommendation->id)->lockForUpdate()->firstOrFail();
            if (! $lockedRecommendation->canExecuteManually()) {
                return ['blocked' => true];
            }
            $activeOrder = TradingOrder::query()
                ->where('profile_id', $profile->id)
                ->where('recommendation_id', $lockedRecommendation->id)
                ->where('status', TradingOrder::STATUS_PENDING)
                ->where(function ($query): void {
                    $query->whereNull('broker_order_id')->orWhereIn('broker_status', [
                        TradingOrder::BROKER_SUBMITTED,
                        TradingOrder::BROKER_OPEN,
                        TradingOrder::BROKER_PARTIAL,
                        TradingOrder::BROKER_UNKNOWN,
                    ]);
                })
                ->orderByDesc('id')
                ->first();
            if ($activeOrder) {
                return ['duplicate_order' => $activeOrder];
            }

            $lastOrder = TradingOrder::query()->where('profile_id', $profile->id)->where('recommendation_id', $lockedRecommendation->id)->whereNotNull('broker_order_id')->orderByDesc('id')->first();
            $retryAttempt = $lastOrder && in_array($lastOrder->broker_status, [TradingOrder::BROKER_CANCELLED, TradingOrder::BROKER_REJECTED], true)
                ? TradingOrder::query()->where('profile_id', $profile->id)->where('recommendation_id', $lockedRecommendation->id)->count() + 1
                : 1;
            $submissionKey = $this->submissionKey($profile, $lockedRecommendation, $side, $qty, $retryAttempt);
            $existing = TradingOrder::query()->where('submission_key', $submissionKey)->first();
            if ($existing) {
                return ['duplicate_order' => $existing];
            }

            $decision = $this->recordDecision($profile, $user, $lockedRecommendation, $trigger, ExecutionDecision::OUTCOME_SUBMITTED, null);
            $order = TradingOrder::query()->create([
                'profile_id' => $profile->id,
                'recommendation_id' => $lockedRecommendation->id,
                'reusable_artifact_version_id' => $lockedRecommendation->reusable_artifact_version_id,
                'artifact_binding_revision_id' => $lockedRecommendation->artifact_binding_revision_id,
                'security_id' => $stock->id,
                'side' => $side,
                'quantity' => $qty,
                'order_type' => 'market',
                'limit_price' => $sizing['price'] ?? null,
                'status' => TradingOrder::STATUS_PENDING,
                'broker_provider' => $this->broker->provider(),
                'broker_status' => TradingOrder::BROKER_UNKNOWN,
                'filled_quantity' => 0,
                'submission_key' => $submissionKey,
                'execution_decision_id' => $decision->id,
            ]);

            return compact('decision', 'order', 'submissionKey');
        });
        if ($claim['blocked'] ?? false) {
            return [
                'recommendation_id' => $recommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_BLOCKED,
                'reason' => 'recommendation_no_longer_pending',
            ];
        }
        if (isset($claim['duplicate_order'])) {
            return [
                'recommendation_id' => $recommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_SKIPPED,
                'reason' => 'duplicate_prevented',
                'order_id' => $claim['duplicate_order']->id,
            ];
        }
        $decision = $claim['decision'];
        $order = $claim['order'];
        $submissionKey = $claim['submissionKey'];

        $request = new BrokerOrderRequest(
            userId: $user->id,
            profileId: $profile->id,
            recommendationId: $recommendation->id,
            stockId: $stock->id,
            symbol: (string) $stock->symbol,
            exchange: $stock->exchange ?: 'NSE',
            side: $side,
            quantity: $qty,
            submissionKey: $submissionKey,
        );

        try {
            if ($this->broker->provider() === 'kite' && config('broker.kite_per_order_buying_power_gate_enabled')) {
                $connection = BrokerConnection::query()->where('user_id', $user->id)->where('provider', 'kite')->first();
                $capturedAt = now()->toImmutable();
                $available = null;
                if ($connection && $connection->isUsable() && $connection->broker_user_id) {
                    try { $available = $this->broker->availableEquityFunds((int) $user->id); } catch (Throwable) { $available = null; }
                }
                $assessment = app(KitePerOrderBuyingPowerPolicy::class)->assess([
                    'status' => $available === null ? 'error' : 'success',
                    'account_id' => $connection && $connection->isUsable() ? (string) $connection->broker_user_id : '',
                    'available_equity' => $available,
                    'captured_at' => $capturedAt->toISOString(),
                ], (string) ($connection?->broker_user_id ?? ''), $side, 'MARKET', (float) $qty, null,
                    $capturedAt, (int) config('broker.kite_per_order_buying_power_max_age_seconds'),
                    (float) config('broker.kite_per_order_buying_power_charge_buffer_pct'));
                if (! $assessment['allowed']) {
                    throw new DomainException('Kite per-order buying-power evidence is not sufficient for this order: '.$assessment['reason'].'.', 'KITE_PER_ORDER_BUYING_POWER_'.$assessment['reason'], 422);
                }
            }
            $placed = $this->broker->placeOrder($request);
        } catch (BrokerAmbiguousException $e) {
            $order->forceFill([
                'broker_status' => TradingOrder::BROKER_UNKNOWN,
                'last_broker_sync_at' => now(),
            ])->save();
            $decision->forceFill([
                'outcome' => ExecutionDecision::OUTCOME_AMBIGUOUS,
                'reason' => 'ambiguous_place',
                'order_id' => $order->id,
            ])->save();
            $this->logger->event('LiveBrokerExecutionService', 'execution.broker_ambiguous', 'warning', 'Broker place result unknown; will not resubmit', [
                'profile_id' => $profile->id,
                'recommendation_id' => $recommendation->id,
                'order_id' => $order->id,
                'user_id' => $user->id,
            ]);

            return [
                'recommendation_id' => $recommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_AMBIGUOUS,
                'reason' => 'ambiguous_place',
                'order_id' => $order->id,
            ];
        } catch (DomainException $e) {
            $order->forceFill([
                'broker_status' => TradingOrder::BROKER_REJECTED,
                'status' => TradingOrder::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'broker_error_message' => mb_substr($e->getMessage(), 0, 500),
                'broker_error_type' => $e->errorCode(),
                'last_broker_sync_at' => now(),
            ])->save();
            $decision->forceFill([
                'outcome' => ExecutionDecision::OUTCOME_BLOCKED,
                'reason' => $e->errorCode(),
                'order_id' => $order->id,
            ])->save();

            if ($e->errorCode() === 'BROKER_INSUFFICIENT_FUNDS'
                && $side === 'buy'
                && $insufficientFundsRetry < 2) {
                $reduced = (float) floor($qty * 0.95);
                if ($reduced >= 1 && $reduced < $qty) {
                    $retryResult = $this->submitOne(
                        $user,
                        $profile,
                        $recommendationId,
                        $trigger,
                        $reduced,
                        $insufficientFundsRetry + 1,
                    );
                    $retryResult['insufficient_funds_retries'] = max(
                        (int) ($retryResult['insufficient_funds_retries'] ?? 0),
                        $insufficientFundsRetry + 1,
                    );

                    return $retryResult;
                }
            }

            return [
                'recommendation_id' => $recommendation->id,
                'outcome' => ExecutionDecision::OUTCOME_BLOCKED,
                'reason' => $e->errorCode(),
                'order_id' => $order->id,
            ];
        }

        $brokerStatus = $placed->status === 'rejected' ? TradingOrder::BROKER_REJECTED : TradingOrder::BROKER_SUBMITTED;
        $order->forceFill([
            'broker_order_id' => $placed->brokerOrderId,
            'broker_status' => $brokerStatus,
            'broker_variety' => $placed->variety,
            'broker_error_message' => $placed->message,
            'broker_error_type' => $placed->errorType,
            'last_broker_sync_at' => now(),
            'broker_cancel_requested_at' => null,
        ])->save();
        if ($brokerStatus === TradingOrder::BROKER_REJECTED) {
            $order->forceFill([
                'status' => TradingOrder::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();
        }
        $decision->forceFill(['order_id' => $order->id])->save();

        $this->logger->event('LiveBrokerExecutionService', 'execution.broker_submitted', 'info', 'Broker order submitted', [
            'profile_id' => $profile->id,
            'recommendation_id' => $recommendation->id,
            'order_id' => $order->id,
            'broker_order_id' => $placed->brokerOrderId,
            'user_id' => $user->id,
            'trigger' => $trigger,
            'quote_source' => $sizing['source'] ?? null,
            'sizing_price' => $sizing['price'] ?? null,
        ]);

        if ($brokerStatus === TradingOrder::BROKER_SUBMITTED) {
            $this->reconcileOrder($profile, $order->fresh());
        }

        return [
            'recommendation_id' => $recommendation->id,
            'outcome' => $brokerStatus === TradingOrder::BROKER_REJECTED
                ? ExecutionDecision::OUTCOME_BLOCKED
                : ExecutionDecision::OUTCOME_SUBMITTED,
            'order_id' => $order->id,
            'broker_order_id' => $placed->brokerOrderId,
            'broker_status' => $order->fresh()->broker_status,
        ];
    }

    public function reconcileOrder(PortfolioProfile $profile, TradingOrder $order): TradingOrder
    {
        if ((int) $order->profile_id !== (int) $profile->id) {
            throw new DomainException('Order not found for this portfolio.', 'NOT_FOUND', 404);
        }
        if (! $order->broker_order_id) {
            return $order;
        }

        $snapshot = $this->broker->fetchOrder((int) $profile->user_id, (string) $order->broker_order_id);
        if (! $snapshot) {
            $order->forceFill(['last_broker_sync_at' => now()])->save();

            return $order->fresh();
        }

        return $this->applySnapshot($profile, $order, $snapshot);
    }

    public function cancelOrder(PortfolioProfile $profile, TradingOrder $order): array
    {
        $decision = DB::transaction(function () use ($profile, $order): array {
            $locked = TradingOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || (int) $locked->profile_id !== (int) $profile->id) {
                throw new DomainException('Order not found for this portfolio.', 'NOT_FOUND', 404);
            }

            if ($locked->status === TradingOrder::STATUS_CANCELLED && $locked->broker_status === TradingOrder::BROKER_CANCELLED) {
                return ['kind' => 'result', 'result' => ['order' => $locked->fresh(['security', 'recommendation']), 'cancellation_status' => 'confirmed']];
            }
            if ($locked->status === TradingOrder::STATUS_CANCELLED && $locked->broker_status === TradingOrder::BROKER_REJECTED) {
                return ['kind' => 'result', 'result' => ['order' => $locked->fresh(['security', 'recommendation']), 'cancellation_status' => 'failed']];
            }
            if ($locked->status !== TradingOrder::STATUS_PENDING) {
                throw new DomainException('Only pending orders can be cancelled.', 'ORDER_NOT_CANCELLABLE', 422);
            }

            if (! $locked->broker_order_id) {
                return ['kind' => 'result', 'result' => ['order' => $this->execution->cancelOrder($profile, $locked), 'cancellation_status' => 'confirmed']];
            }

            $requestedAt = $locked->broker_cancel_requested_at;
            if ($requestedAt !== null) {
                // Every explicit retry reads Kite first. Scheduler reconciliation only calls reconcileOrder().
                $snapshot = $this->broker->fetchOrder((int) $profile->user_id, (string) $locked->broker_order_id);
                if (! $snapshot) {
                    return ['kind' => 'result', 'result' => ['order' => $locked->fresh(['security', 'recommendation']), 'cancellation_status' => 'pending']];
                }

                $locked = $this->applySnapshot($profile, $locked, $snapshot);
                if (in_array($locked->broker_status, [TradingOrder::BROKER_CANCELLED, TradingOrder::BROKER_REJECTED, TradingOrder::BROKER_FILLED], true)) {
                    return ['kind' => 'result', 'result' => $this->cancellationResult($locked)];
                }

                $cooldown = max(1, (int) config('broker.kite.cancel_retry_cooldown_seconds', 60));
                if ($requestedAt->copy()->addSeconds($cooldown)->isFuture()) {
                    return ['kind' => 'result', 'result' => $this->cancellationResult($locked)];
                }
            }

            // This timestamp is a durable resend lease. The row lock serializes concurrent investor retries;
            // the lock is released before the network request, so the next click sees a fresh cooldown.
            $sentAt = now();
            $locked->forceFill(['broker_cancel_requested_at' => $sentAt])->save();

            return [
                'kind' => 'send',
                'order_id' => $locked->id,
                'broker_order_id' => (string) $locked->broker_order_id,
                'broker_variety' => (string) ($locked->broker_variety ?: BrokerOrderPolicy::REGULAR),
            ];
        });

        if ($decision['kind'] === 'result') {
            return $decision['result'];
        }

        try {
            $snapshot = $this->broker->cancelOrder(
                (int) $profile->user_id,
                $decision['broker_order_id'],
                $decision['broker_variety'],
            );
        } catch (DomainException $exception) {
            if ($exception->errorCode() === 'BROKER_CANCEL_FAILED') {
                DB::transaction(function () use ($decision): void {
                    $locked = TradingOrder::query()->whereKey($decision['order_id'])->lockForUpdate()->first();
                    if ($locked && $locked->status === TradingOrder::STATUS_PENDING) {
                        $locked->forceFill(['broker_cancel_requested_at' => null])->save();
                    }
                });
            }

            throw $exception;
        }

        $updated = DB::transaction(function () use ($profile, $decision, $snapshot): TradingOrder {
            $locked = TradingOrder::query()->whereKey($decision['order_id'])->lockForUpdate()->firstOrFail();

            return $this->applySnapshot($profile, $locked, $snapshot);
        });

        return $this->cancellationResult($updated);
    }

    /** @return array{order:TradingOrder,cancellation_status:string} */
    protected function cancellationResult(TradingOrder $order): array
    {
        if ($order->broker_status === TradingOrder::BROKER_CANCELLED) {
            return ['order' => $order->fresh(['security', 'recommendation']), 'cancellation_status' => 'confirmed'];
        }
        if (in_array($order->broker_status, [TradingOrder::BROKER_REJECTED, TradingOrder::BROKER_FILLED], true)
            || $order->status === TradingOrder::STATUS_EXECUTED) {
            return ['order' => $order->fresh(['security', 'recommendation']), 'cancellation_status' => 'failed'];
        }

        return ['order' => $order->fresh(['security', 'recommendation']), 'cancellation_status' => 'pending'];
    }

    public function reconcileOpenForProfile(PortfolioProfile $profile): int
    {
        $orders = TradingOrder::query()
            ->where('profile_id', $profile->id)
            ->whereNotNull('broker_order_id')
            ->whereIn('broker_status', TradingOrder::IN_FLIGHT_BROKER_STATUSES)
            ->get();

        $n = 0;
        foreach ($orders as $order) {
            $this->reconcileOrder($profile, $order);
            $n++;
        }

        return $n;
    }

    public function applySnapshot(PortfolioProfile $profile, TradingOrder $order, BrokerOrderSnapshot $snapshot): TradingOrder
    {
        $previousFilled = (float) $order->filled_quantity;
        $mapped = $this->mapBrokerStatus($snapshot->status);
        $order->forceFill([
            'broker_status' => $mapped,
            'filled_quantity' => $snapshot->filledQuantity,
            'average_fill_price' => $snapshot->averagePrice,
            'last_broker_sync_at' => now(),
            'broker_cancel_requested_at' => in_array($mapped, [TradingOrder::BROKER_CANCELLED, TradingOrder::BROKER_REJECTED, TradingOrder::BROKER_FILLED], true) ? null : $order->broker_cancel_requested_at,
        ])->save();

        $target = (float) $order->quantity;
        $filled = (float) $snapshot->filledQuantity;
        $terminalFilled = in_array($mapped, [TradingOrder::BROKER_FILLED], true)
            || ($filled + 0.0001 >= $target && $target > 0);
        $terminalUnfilled = in_array($mapped, [TradingOrder::BROKER_REJECTED, TradingOrder::BROKER_CANCELLED], true);

        if ($terminalFilled) {
            $this->execution->applyBrokerFill($profile, $order->fresh(), $filled, (float) ($snapshot->averagePrice ?? 0));
            $this->maybeAutoProtectAfterBuy($profile, $order);
        } elseif ($terminalUnfilled && $filled > 0.0001) {
            $this->execution->applyBrokerFill($profile, $order->fresh(), $filled, (float) ($snapshot->averagePrice ?? 0), completeRecommendation: false);
            $this->maybeAutoProtectAfterBuy($profile, $order);
            if ($order->fresh()->status === TradingOrder::STATUS_PENDING) {
                $order->forceFill([
                    'status' => TradingOrder::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                ])->save();
            }
        } elseif ($terminalUnfilled) {
            $order->forceFill([
                'status' => TradingOrder::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();
        }

        if (($terminalFilled || $terminalUnfilled) && $filled > $previousFilled + 0.0001) {
            try {
                $this->portfolioReconciliation->run($profile->fresh(), 'post_trade');
            } catch (Throwable $error) {
                $this->logger->event('LiveBrokerExecutionService', 'reconciliation.post_trade_failed', 'warning', 'Post-trade Portfolio reconciliation could not start', [
                    'profile_id' => $profile->id, 'order_id' => $order->id, 'error' => $error->getMessage(),
                ]);
            }
        }

        $this->logger->event('LiveBrokerExecutionService', 'execution.broker_reconciled', 'info', 'Broker order reconciled', [
            'profile_id' => $profile->id,
            'order_id' => $order->id,
            'recommendation_id' => $order->recommendation_id,
            'broker_order_id' => $order->broker_order_id,
            'broker_status' => $mapped,
            'filled_quantity' => $filled,
        ]);

        return $order->fresh(['security', 'recommendation']);
    }

    protected function maybeAutoProtectAfterBuy(PortfolioProfile $profile, TradingOrder $order): void
    {
        if (strtolower((string) $order->side) !== 'buy') {
            return;
        }
        if ($order->order_type === 'gtt_protection') {
            return;
        }
        $holding = Holding::query()
            ->where('profile_id', $profile->id)
            ->where('stock_id', $order->security_id)
            ->whereNotNull('strategy_id')
            ->where('quantity', '>', 0)
            ->orderByDesc('id')
            ->first();
        if (! $holding) {
            return;
        }
        try {
            app(PositionProtectionService::class)
                ->afterAutomaticBuyFill($profile, $holding);
        } catch (Throwable $e) {
            $this->logger->event('LiveBrokerExecutionService', 'protection.automatic_failed', 'warning', 'Automatic GTT protection failed after buy fill', [
                'profile_id' => $profile->id,
                'holding_id' => $holding->id,
                'reason' => $e instanceof DomainException ? $e->errorCode() : 'protection_failed',
            ]);
        }
    }

    protected function ensurePendingExecution(
        User $user,
        PortfolioProfile $profile,
        TradingRecommendation $recommendation,
        string $trigger,
    ): TradingRecommendation {
        if ($recommendation->canExecuteManually()) {
            $this->lending->assertCanExecute($recommendation);

            return $recommendation;
        }

        if ($trigger === ExecutionGate::TRIGGER_AUTOMATIC
            && $recommendation->isActionable()
            && $recommendation->canBeReviewed()) {
            return $this->recommendation->recordReview(
                $profile,
                $user,
                $recommendation,
                TradingRecommendation::DECISION_APPROVED,
                'Automatic execution: internal approval',
            );
        }

        throw new DomainException(
            'Recommendation is not eligible for broker submission (status: '.$recommendation->status.').',
            'RECOMMENDATION_NOT_ELIGIBLE',
            422,
        );
    }

    protected function isAutomaticCandidate(TradingRecommendation $r): bool
    {
        if (! $r->isActionable()) {
            return false;
        }
        if ($r->canExecuteManually()) {
            return true;
        }

        return $r->canBeReviewed();
    }

    /**
     * FEAT-039 current-state gate. Once a broker order exists, Order Lifecycle
     * remains authoritative and this method deliberately leaves the intent alone.
     */
    protected function passesCurrentStateRevalidation(
        User $user,
        PortfolioProfile $profile,
        TradingRecommendation $recommendation,
    ): bool {
        if ($recommendation->execution_anchor_date === null
            || $recommendation->isImmutable()
            || $this->hasInFlightBrokerOrder($profile, $recommendation)) {
            return true;
        }

        $reason = null;
        $stock = Stock::query()->find($recommendation->security_id);
        if (! $stock || ! $stock->isEffectivelyActive()) {
            $reason = 'stock_inactive';
        } elseif ($recommendation->strategy_version_id !== null) {
            $strategyId = $recommendation->owningStrategyId();
            $strategy = $strategyId === null ? null : TradingStrategy::query()->find($strategyId);
            if (! $strategy || (int) $strategy->profile_id !== (int) $profile->id) {
                $reason = 'strategy_ownership_changed';
            }
        }

        if ($reason === null) {
            return true;
        }

        $recommendation->forceFill([
            'status' => TradingRecommendation::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ])->save();
        $this->recommendation->releaseReservation($recommendation);
        $this->logger->event('LiveBrokerExecutionService', 'execution.intent_cancelled', 'info', 'Execution intent cancelled during current-state revalidation', [
            'profile_id' => $profile->id,
            'recommendation_id' => $recommendation->id,
            'user_id' => $user->id,
            'reason' => $reason,
        ]);

        return false;
    }

    protected function hasInFlightBrokerOrder(PortfolioProfile $profile, TradingRecommendation $recommendation): bool
    {
        return $this->existingBrokerOrder($profile, $recommendation)?->hasInFlightBrokerOrder() ?? false;
    }

    protected function existingBrokerOrder(PortfolioProfile $profile, TradingRecommendation $recommendation): ?TradingOrder
    {
        return TradingOrder::query()
            ->where('profile_id', $profile->id)
            ->where('recommendation_id', $recommendation->id)
            ->whereNotNull('broker_order_id')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{quantity:?float,price:?float,source:string,blocked_reason?:string}
     */
    protected function quantityFor(User $user, TradingRecommendation $recommendation, Stock $stock): array
    {
        if ($recommendation->remaining_target_amount !== null && $recommendation->reference_price !== null) {
            $live = $this->broker->liveQuote((int) $user->id, $stock);
            $source = 'live_quote';
            if ($live === null || $live <= 0) {
                if ($user->liveQuotePolicy() === User::LIVE_QUOTE_POLICY_STRICT) {
                    return [
                        'quantity' => null,
                        'price' => null,
                        'source' => 'live_quote',
                        'blocked_reason' => 'live_quote_unavailable',
                    ];
                }
                $live = $this->quotes->latestClose((int) $stock->id);
                $source = 'closing_price_fallback';
            }
            $price = (float) $live;
            $remaining = max(0.0, (float) $recommendation->remaining_target_amount);
            if ($recommendation->requiresCashReservation() && $recommendation->capital_resolved_amount !== null) {
                $remainingCapital = max(
                    0.0,
                    (float) $recommendation->capital_resolved_amount
                        - (float) $recommendation->external_executed_amount,
                );
                $remaining = min($remaining, $remainingCapital);
            }
            if ($price <= 0 || $remaining < $price) {
                return ['quantity' => null, 'price' => $price, 'source' => $source];
            }

            return ['quantity' => (float) floor($remaining / $price), 'price' => $price, 'source' => $source];
        }

        $qty = $recommendation->suggestedQuantity();
        if ($qty === null || $qty <= 0) {
            return ['quantity' => null, 'price' => null, 'source' => 'suggested_quantity'];
        }

        return [
            'quantity' => (float) max(1, (int) round($qty)),
            'price' => $recommendation->reference_price !== null ? (float) $recommendation->reference_price : null,
            'source' => 'suggested_quantity',
        ];
    }

    protected function submissionKey(PortfolioProfile $profile, TradingRecommendation $recommendation, string $side, float $qty, int $attempt = 1): string
    {
        $material = $profile->id.'|'.$recommendation->id.'|'.$side.'|'.$qty;
        if ($attempt > 1) {
            $material .= '|retry:'.$attempt;
        }

        return substr(hash('sha256', $material), 0, 40);
    }

    protected function mapBrokerStatus(string $status): string
    {
        return match ($status) {
            'submitted' => TradingOrder::BROKER_SUBMITTED,
            'open' => TradingOrder::BROKER_OPEN,
            'partial' => TradingOrder::BROKER_PARTIAL,
            'filled' => TradingOrder::BROKER_FILLED,
            'rejected' => TradingOrder::BROKER_REJECTED,
            'cancelled' => TradingOrder::BROKER_CANCELLED,
            default => TradingOrder::BROKER_UNKNOWN,
        };
    }

    protected function recordDecision(
        PortfolioProfile $profile,
        User $user,
        TradingRecommendation $recommendation,
        string $trigger,
        string $outcome,
        ?string $reason,
    ): ExecutionDecision {
        return ExecutionDecision::query()->create([
            'profile_id' => $profile->id,
            'recommendation_id' => $recommendation->id,
            'user_id' => $user->id,
            'mode' => $profile->executionMode(),
            'trigger' => $trigger,
            'outcome' => $outcome,
            'reason' => $reason,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decisionRow(
        PortfolioProfile $profile,
        User $user,
        int $recommendationId,
        string $trigger,
        string $outcome,
        string $reason,
    ): array {
        return [
            'recommendation_id' => $recommendationId,
            'outcome' => $outcome,
            'reason' => $reason,
        ];
    }
}
