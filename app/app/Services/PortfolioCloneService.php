<?php

namespace App\Services;

use App\Models\ArtifactBinding;
use App\Models\ArtifactBindingRevision;
use App\Models\Holding;
use App\Models\PortfolioProfile;
use App\Models\ReusableArtifactVersion;
use App\Models\Screener;
use App\Models\User;
use App\Services\Artifacts\ArtifactLegacyProjectionService;
use App\Services\Artifacts\ArtifactType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PortfolioCloneService
{
    public function __construct(
        protected CashManagementService $cash,
        protected WatchlistService $watchlists,
        protected ArtifactLegacyProjectionService $legacyProjection,
    ) {}

    public function cloneAsPaper(
        User $user,
        PortfolioProfile $source,
        string $name,
        bool $copyHoldings,
        float $startingCash,
        string $priceMethod,
        bool $initiallyPaused = false,
    ): PortfolioProfile {
        return DB::transaction(function () use ($user, $source, $name, $copyHoldings, $startingCash, $priceMethod, $initiallyPaused): PortfolioProfile {
            $initialSimulationState = $initiallyPaused
                ? PortfolioProfile::SIMULATION_PAUSED
                : PortfolioProfile::SIMULATION_ACTIVE;
            $paper = PortfolioProfile::query()->create([
                'user_id' => $user->id,
                'name' => $name,
                'is_default' => false,
                'portfolio_type' => PortfolioProfile::TYPE_PAPER,
                'simulation_state' => $initialSimulationState,
                'simulation_price_method' => $priceMethod,
                'simulation_evidence' => [
                    'provenance' => 'clone_as_paper',
                    'source_profile_id' => $source->id,
                    'source_profile_name' => $source->name,
                    'copy_holdings' => $copyHoldings,
                    'starting_cash' => $startingCash,
                    'initial_simulation_state' => $initialSimulationState,
                    'created_at' => now()->toISOString(),
                ],
            ]);
            $this->watchlists->ensureDefaultWatchlist($paper);
            $this->cash->deposit($paper, $startingCash, 'Paper clone starting simulated cash', $user);

            if ($copyHoldings) {
                $this->copyHoldings($source, $paper);
            }
            $this->copyActiveArtifactBindings($source, $paper, $user);

            return $paper->fresh();
        });
    }

    protected function copyHoldings(PortfolioProfile $source, PortfolioProfile $paper): void
    {
        Holding::query()
            ->where('profile_id', $source->id)
            ->where('quantity', '>', 0)
            ->orderBy('id')
            ->each(function (Holding $holding) use ($paper): void {
                Holding::query()->create([
                    'profile_id' => $paper->id,
                    'stock_id' => $holding->stock_id,
                    'strategy_id' => null,
                    'owner_key' => Holding::OWNER_UNMANAGED,
                    'quantity' => $holding->quantity,
                    'avg_buy_price' => $holding->avg_buy_price,
                    'invested_amount' => $holding->invested_amount,
                    'target_amount' => $holding->target_amount,
                    'filled_amount' => $holding->filled_amount,
                    'total_fees' => $holding->total_fees,
                    'realized_profit' => 0,
                    'updated_at' => now(),
                ]);
            });
    }

    protected function copyActiveArtifactBindings(PortfolioProfile $source, PortfolioProfile $paper, User $actor): void
    {
        $projections = [];
        ArtifactBinding::query()
            ->with('activeRevision.artifactVersion', 'artifact')
            ->where('profile_id', $source->id)
            ->whereNotNull('active_revision_id')
            ->orderBy('id')
            ->each(function (ArtifactBinding $binding) use ($source, $paper, $actor, &$projections): void {
                $sourceRevision = $binding->activeRevision;
                if (! $sourceRevision) {
                    return;
                }

                $settings = is_array($sourceRevision->settings_json) ? $sourceRevision->settings_json : [];
                if ($binding->artifact?->artifact_type === ArtifactType::SCREENER) {
                    $sourceScreener = Screener::query()
                        ->where('profile_id', $source->id)
                        ->where('reusable_artifact_id', $binding->artifact_id)
                        ->first();
                    $scope = (string) ($settings['scope'] ?? $sourceScreener?->scope ?? '');
                    if ($scope === 'watchlist') {
                        throw new InvalidArgumentException(
                            'Paper cloning cannot project a Watchlist Screener until the source Watchlist has an explicit Paper Portfolio mapping.'
                        );
                    }

                    // Paper processing is driven by the Paper simulation lifecycle.
                    // Do not copy a live Screener schedule or its external Telegram
                    // delivery setting into the independent Paper Portfolio.
                    $settings['schedule_enabled'] = false;
                    $settings['schedule_time'] = null;
                    $settings['schedule_days'] = [];
                    $settings['telegram_enabled'] = false;
                }

                $clone = ArtifactBinding::query()->create([
                    'binding_uuid' => (string) Str::uuid(),
                    'profile_id' => $paper->id,
                    'artifact_id' => $binding->artifact_id,
                    'status' => $binding->status,
                    'usability_state' => $binding->usability_state,
                    'usability_reasons_json' => $binding->usability_reasons_json,
                    'lock_version' => 0,
                ]);

                $revision = ArtifactBindingRevision::query()->create([
                    'binding_id' => $clone->id,
                    'revision_number' => 1,
                    'artifact_version_id' => $sourceRevision->artifact_version_id,
                    'settings_json' => $settings,
                    'binding_status' => $sourceRevision->binding_status,
                    'usability_state' => $sourceRevision->usability_state,
                    'usability_reasons_json' => $sourceRevision->usability_reasons_json,
                    'action' => 'clone_as_paper',
                    'change_summary' => 'Pinned from source portfolio clone.',
                    'activated_by_user_id' => $actor->id,
                    'activated_at' => now(),
                ]);

                $clone->forceFill(['active_revision_id' => $revision->id])->save();
                $projections[] = [$clone, $sourceRevision->artifactVersion];
            });

        // Strategy projections resolve exact pinned Screener runtime versions.
        // Project cloned Screeners first so Strategy projection never substitutes
        // an unrelated current version or a Portfolio-local identity.
        usort($projections, static function (array $left, array $right): int {
            $rank = static fn ($pair): int => match ($pair[0]->artifact?->artifact_type) {
                ArtifactType::SCREENER => 0,
                ArtifactType::STRATEGY => 1,
                default => 2,
            };

            return $rank($left) <=> $rank($right);
        });
        foreach ($projections as [$binding, $version]) {
            if ($version instanceof ReusableArtifactVersion) {
                $this->legacyProjection->sync($binding, $version);
            }
        }
    }
}
