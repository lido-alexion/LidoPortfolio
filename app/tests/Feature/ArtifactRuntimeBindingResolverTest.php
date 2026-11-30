<?php

namespace Tests\Feature;

use App\Models\TradingStrategy;
use App\Models\TradingStrategyVersion;
use App\Models\User;
use App\Services\Artifacts\ArtifactBindingService;
use App\Services\Artifacts\ArtifactRuntimeBindingResolver;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\ReusableArtifactLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArtifactRuntimeBindingResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_runtime_selection_uses_only_enabled_usable_exact_binding_revision(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $this->legacyStrategy($profile->id);
        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $v1 = $lifecycle->publish(
            $lifecycle->createDraft($owner, ArtifactType::STRATEGY, 'runtime', 'Runtime', $this->envelope(60)),
            $owner,
        );
        $binding = app(ArtifactBindingService::class)->bind($profile, $v1, $owner, [], true);
        $strategy = TradingStrategy::query()
            ->where('profile_id', $profile->id)
            ->where('reusable_artifact_id', $v1->artifact_id)
            ->firstOrFail();
        $legacyVersion = $strategy->activeVersion()->firstOrFail();
        $resolver = app(ArtifactRuntimeBindingResolver::class);

        $selected = $resolver->forStrategyVersion($profile, $legacyVersion);
        $this->assertSame($v1->id, $selected->artifactVersion->id);
        $this->assertSame($binding->active_revision_id, $selected->bindingRevision->id);
        $this->assertSame(60, $selected->definition['recommendation_rules']['buy_threshold']);

        $v11 = $lifecycle->publish(
            $lifecycle->createNextDraft($v1, $owner, '1.1.0', $this->envelope(70)),
            $owner,
        );
        $historicalHash = $legacyVersion->definition_hash;
        $historicalConfig = $legacyVersion->config_json;
        $this->assertSame($v1->id, $resolver->forStrategyVersion($profile, $legacyVersion)->artifactVersion->id);

        $binding = app(ArtifactBindingService::class)->upgrade($binding, $v11, $owner, 0);
        // A prospective owner upgrade may create a new current compatibility
        // version; it must not rewrite the old version or make it resolve
        // against the new artifact/binding revision.
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));
        $this->assertSame($historicalHash, $legacyVersion->fresh()->definition_hash);
        $this->assertSame($historicalConfig, $legacyVersion->fresh()->config_json);
        $upgradedLegacyVersion = $strategy->fresh()->activeVersion()->firstOrFail();
        $this->assertSame($v11->id, $resolver->forStrategyVersion($profile, $upgradedLegacyVersion)->artifactVersion->id);
        $this->assertSame($binding->active_revision_id, $resolver->forStrategyVersion($profile, $upgradedLegacyVersion)->bindingRevision->id);
    }

    public function test_runtime_selection_fails_closed_for_disabled_blocked_unmapped_or_cross_portfolio_bindings(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        [, $legacyVersion] = $this->legacyStrategy($profile->id);
        $resolver = app(ArtifactRuntimeBindingResolver::class);
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));

        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $published = $lifecycle->publish(
            $lifecycle->createDraft($owner, ArtifactType::STRATEGY, 'disabled', 'Disabled', $this->envelope(60)),
            $owner,
        );
        $binding = app(ArtifactBindingService::class)->bind($profile, $published, $owner, [], false);
        $strategy = TradingStrategy::query()
            ->where('profile_id', $profile->id)
            ->where('reusable_artifact_id', $published->artifact_id)
            ->firstOrFail();
        $legacyVersion = $strategy->activeVersion()->firstOrFail();
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));

        $binding->forceFill(['status' => 'enabled', 'usability_state' => 'blocked'])->save();
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));

        $otherProfile = $this->defaultPortfolioFor(User::factory()->create());
        $this->assertNull($resolver->forStrategyVersion($otherProfile, $legacyVersion));
    }

    public function test_registry_read_preserves_artifact_hash_on_legacy_projection(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $version = app(ReusableArtifactLifecycleService::class)->publish(
            app(ReusableArtifactLifecycleService::class)->createDraft(
                $owner,
                ArtifactType::STRATEGY,
                'registry-hash',
                'Registry Hash',
                $this->envelope(61),
            ),
            $owner,
        );

        $binding = app(ArtifactBindingService::class)->bind($profile, $version, $owner, [], true);
        $strategy = TradingStrategy::query()
            ->where('profile_id', $profile->id)
            ->where('reusable_artifact_id', $version->artifact_id)
            ->firstOrFail();
        $legacyVersion = $strategy->activeVersion()->firstOrFail();

        // Construction must pin the compatibility version to the immutable
        // artifact hash before testing registry-read behavior.
        $this->assertSame($version->definition_hash, $legacyVersion->definition_hash);

        $this->actingAs($owner)->getJson('/api/v1/strategy-registry')->assertOk();

        $legacyVersion->refresh();
        $this->assertSame($version->definition_hash, $legacyVersion->definition_hash);
        $this->assertNotSame(
            $version->definition_hash,
            app(\App\Services\Strategy\StrategyRegistrySupport::class)->hashDefinition($legacyVersion->config_json),
        );
        $this->assertNotNull(app(ArtifactRuntimeBindingResolver::class)->forStrategyVersion($profile, $legacyVersion));
        $this->assertSame($binding->active_revision_id, $binding->fresh()->active_revision_id);
    }

    /** @return array{0:TradingStrategy,1:TradingStrategyVersion} */
    private function legacyStrategy(int $profileId): array
    {
        $strategy = TradingStrategy::query()->create([
            'profile_id' => $profileId,
            'name' => 'Legacy',
            'slug' => 'legacy',
            'status' => TradingStrategy::STATUS_ACTIVE,
            'allocation_pct' => 100,
        ]);
        $version = $this->createTestStrategyVersion([
            'strategy_id' => $strategy->id,
            'version' => 1,
            'config_json' => ['recommendation_rules' => ['buy_threshold' => 55]],
            'status' => TradingStrategyVersion::STATUS_ACTIVE,
            'activated_at' => now(),
        ]);
        $strategy->forceFill(['active_version_id' => $version->id])->save();

        return [$strategy->fresh(), $version->fresh('strategy')];
    }

    /** @return array<string, mixed> */
    private function envelope(int $threshold): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'strategy',
            'slug' => 'runtime',
            'name' => 'Runtime',
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'scoring_model' => [[
                    'key' => 'momentum_score',
                    'enabled' => true,
                    'weight' => 100,
                    'parameters' => ['rsi_period' => 14],
                ]],
                'eligibility_sources' => [],
                'recommendation_rules' => ['buy_threshold' => $threshold],
            ],
        ];
    }
}
