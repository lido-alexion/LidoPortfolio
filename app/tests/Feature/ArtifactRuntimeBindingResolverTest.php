<?php

namespace Tests\Feature;

use App\Models\TradingStrategy;
use App\Models\TradingStrategyVersion;
use App\Models\StrategyScreener;
use App\Models\ReusableArtifactDependency;
use App\Models\User;
use App\Services\Artifacts\ArtifactBindingService;
use App\Services\Artifacts\ArtifactRuntimeBindingResolver;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\ReusableArtifactLifecycleService;
use App\Services\Artifacts\StrategyArtifactRegistry;
use App\Services\Strategy\StrategyReadinessService;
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

    public function test_prospective_strategy_projection_uses_exact_screener_dependency_version_and_failed_upgrade_rolls_back(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $bindings = app(ArtifactBindingService::class);

        $screenerV1 = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::SCREENER, 'pinned_quality', 'Pinned Quality', $this->screenerEnvelope('pinned_quality', 50),
        ), $owner);
        $screenerBinding = $bindings->bind($profile, $screenerV1, $owner, [], true);
        $screenerV2 = $lifecycle->publish($lifecycle->createNextDraft($screenerV1, $owner, '1.1.0', $this->screenerEnvelope('pinned_quality', 70)), $owner);
        $screenerBinding = $bindings->upgrade($screenerBinding, $screenerV2, $owner, 0);
        $localScreener = \App\Models\Screener::query()->where('reusable_artifact_id', $screenerV1->artifact_id)->firstOrFail();
        $localCurrentSnapshot = \App\Models\ScreenerVersion::query()->where('screener_id', $localScreener->id)
            ->where('version', $localScreener->artifact_version)->firstOrFail();
        $this->assertSame($screenerV2->id, $screenerBinding->activeRevision->artifact_version_id);

        $content = $this->envelope(60);
        $content['definition']['eligibility_sources'] = [[
            'screener_slug' => 'pinned_quality', 'enabled' => true,
        ]];
        $strategyV1 = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::STRATEGY, 'prospective_identity', 'Prospective Identity', $content,
        ), $owner, [['kind' => 'uses_screener', 'artifact_version_id' => $screenerV1->id]]);
        $strategyBinding = $bindings->bind($profile, $strategyV1, $owner, [], true);
        $projected = TradingStrategy::query()->where('reusable_artifact_id', $strategyV1->artifact_id)->firstOrFail();
        $projectedVersion = $projected->activeVersion()->firstOrFail();
        $link = StrategyScreener::query()->where('strategy_version_id', $projectedVersion->id)->sole();
        $exactSnapshot = \App\Models\ScreenerVersion::query()->findOrFail($link->screener_version_id);
        $this->assertSame($screenerV1->id, $exactSnapshot->metadata_json['reusable_artifact_version_id']);
        $this->assertNotSame($localCurrentSnapshot->id, $exactSnapshot->id);
        $this->assertSame($screenerBinding->active_revision_id, $screenerBinding->fresh()->active_revision_id);
        $exported = app(StrategyArtifactRegistry::class)->exportOne($projected->slug, $profile);
        $this->assertSame('pinned_quality', $exported['definition']['eligibility_sources'][0]['screener_slug']);
        $readinessBefore = app(StrategyReadinessService::class)->assess($projected, $projectedVersion);
        $this->assertSame('ready', $readinessBefore['status']);

        // Prospective export → next Draft carries the exact dependency pin forward.
        $nextContent = $exported;
        $nextContent['definition']['recommendation_rules']['buy_threshold'] = 61;
        $nextDraft = $lifecycle->createNextDraft($strategyV1, $owner, '1.1.0', $nextContent);
        $this->assertSame($screenerV1->id, $nextDraft->dependencies->sole()->target_artifact_version_id);
        $otherScreener = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::SCREENER, 'other_quality', 'Other Quality', $this->screenerEnvelope('other_quality', 45),
        ), $owner);
        $nextStrategy = $lifecycle->publish($nextDraft, $owner, [[
            'kind' => 'uses_screener', 'artifact_version_id' => $otherScreener->id,
        ]]);

        try {
            $bindings->upgrade($strategyBinding, $nextStrategy, $owner, 0);
            $this->fail('An unresolvable pinned Screener reference must fail closed.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('exactly one pinned Screener', $error->getMessage());
        }

        $this->assertSame($strategyV1->id, $strategyBinding->fresh()->activeRevision->artifact_version_id);
        $this->assertSame($projectedVersion->id, $projected->fresh()->active_version_id);
        $this->assertSame($readinessBefore, app(StrategyReadinessService::class)->assess($projected->fresh(), $projectedVersion->fresh()));
        $this->assertSame($screenerV1->id, $exactSnapshot->metadata_json['reusable_artifact_version_id']);

        // A second local copy of the exact immutable Screener snapshot is ambiguous.
        $duplicateSnapshot = $exactSnapshot->replicate();
        $duplicateSnapshot->version = (int) \App\Models\ScreenerVersion::query()
            ->where('screener_id', $localScreener->id)->max('version') + 1;
        $duplicateSnapshot->save();
        $matchingDraft = $lifecycle->createNextDraft($strategyV1, $owner, '1.2.0', $exported);
        $matchingStrategy = $lifecycle->publish($matchingDraft, $owner);
        try {
            $bindings->upgrade($strategyBinding, $matchingStrategy, $owner, 0);
            $this->fail('Duplicate local snapshots for one pinned version must fail closed.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('exactly one matching Portfolio runtime version', $error->getMessage());
        }
        $this->assertSame($strategyV1->id, $strategyBinding->fresh()->activeRevision->artifact_version_id);

        // A legacy ID and portable slug that point at different Screeners cannot be normalized away.
        $conflict = $this->envelope(62);
        $conflict['definition']['eligibility_sources'] = [[
            'screener_id' => $localScreener->id, 'screener_slug' => 'other_quality', 'enabled' => true,
        ]];
        $conflictVersion = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::STRATEGY, 'conflicting_identity', 'Conflicting Identity', $conflict,
        ), $owner, [['kind' => 'uses_screener', 'artifact_version_id' => $screenerV1->id]]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('conflicting local and portable identities');
        $bindings->bind($profile, $conflictVersion, $owner, [], true);
    }

    public function test_runtime_resolution_fails_closed_for_missing_or_mismatched_screener_pins(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $bindings = app(ArtifactBindingService::class);
        $screener = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::SCREENER, 'runtime_pin', 'Runtime Pin', $this->screenerEnvelope('runtime_pin', 50),
        ), $owner);
        $bindings->bind($profile, $screener, $owner, [], true);

        $strategyContent = $this->envelope(60);
        $strategyContent['definition']['eligibility_sources'] = [[
            'screener_slug' => 'runtime_pin', 'enabled' => true,
        ]];
        $strategyContent['definition']['exit_strategy'] = [
            'enabled' => true,
            'mode' => 'any',
            'rules' => [[
                'key' => 'screener_exit',
                'screener_slug' => 'runtime_pin',
                'enabled' => true,
            ]],
        ];
        $strategyArtifact = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::STRATEGY, 'runtime_pin_strategy', 'Runtime Pin Strategy', $strategyContent,
        ), $owner, [['kind' => 'uses_screener', 'artifact_version_id' => $screener->id]]);
        $bindings->bind($profile, $strategyArtifact, $owner, [], true);
        $strategy = TradingStrategy::query()->where('profile_id', $profile->id)
            ->where('reusable_artifact_id', $strategyArtifact->artifact_id)->firstOrFail();
        $legacyVersion = $strategy->activeVersion()->firstOrFail();
        $link = StrategyScreener::query()->where('strategy_version_id', $legacyVersion->id)->sole();
        $resolver = app(ArtifactRuntimeBindingResolver::class);

        $resolved = $resolver->forStrategyVersion($profile, $legacyVersion);
        $this->assertNotNull($resolved);
        $this->assertArrayHasKey('screener_id', $resolved->definition['eligibility_sources'][0], json_encode($resolved->definition));
        $this->assertSame((int) $link->screener_id, (int) $resolved->definition['eligibility_sources'][0]['screener_id']);
        $this->assertSame((int) $link->screener_version_id, (int) $resolved->definition['eligibility_sources'][0]['screener_version_id']);
        $this->assertSame((int) $link->screener_id, (int) $resolved->definition['exit_strategy']['rules'][0]['screener_id']);
        $this->assertSame((int) $link->screener_version_id, (int) $resolved->definition['exit_strategy']['rules'][0]['screener_version_id']);
        $link->forceFill(['enabled' => false])->save();
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));
        $link->forceFill(['enabled' => true])->save();

        // A legacy ID that conflicts with the portable dependency must not be
        // allowed to select another current Portfolio Screener.
        $foreignArtifact = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::SCREENER, 'foreign_runtime_pin', 'Foreign Runtime Pin',
            $this->screenerEnvelope('foreign_runtime_pin', 35),
        ), $owner);
        $bindings->bind($profile, $foreignArtifact, $owner, [], true);
        $foreignScreener = \App\Models\Screener::query()->where('profile_id', $profile->id)
            ->where('reusable_artifact_id', $foreignArtifact->artifact_id)->firstOrFail();
        $poisonedContent = $strategyArtifact->fresh()->content_json;
        $poisonedContent['definition']['eligibility_sources'][0]['screener_id'] = (int) $foreignScreener->id;
        \Illuminate\Support\Facades\DB::table('portfolio_reusable_artifact_versions')
            ->where('id', $strategyArtifact->id)->update(['content_json' => json_encode($poisonedContent)]);
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));

        // Missing immutable dependency evidence must not reach the downstream
        // portable-slug resolver, which could otherwise choose the current pin.
        ReusableArtifactDependency::query()->where('source_version_id', $strategyArtifact->id)->delete();
        $restoredContent = $strategyArtifact->fresh()->content_json;
        unset($restoredContent['definition']['eligibility_sources'][0]['screener_id']);
        \Illuminate\Support\Facades\DB::table('portfolio_reusable_artifact_versions')
            ->where('id', $strategyArtifact->id)->update(['content_json' => json_encode($restoredContent)]);
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));

        // A legacy-only ID is not a fallback when immutable dependency evidence
        // is absent, even if it names an enabled current Screener in this Portfolio.
        $currentScreener = \App\Models\Screener::query()->findOrFail($link->screener_id);
        $restoredContent['definition']['eligibility_sources'][0]['screener_id'] = (int) $currentScreener->id;
        \Illuminate\Support\Facades\DB::table('portfolio_reusable_artifact_versions')
            ->where('id', $strategyArtifact->id)->update(['content_json' => json_encode($restoredContent)]);
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));
        unset($restoredContent['definition']['eligibility_sources'][0]['screener_id']);
        \Illuminate\Support\Facades\DB::table('portfolio_reusable_artifact_versions')
            ->where('id', $strategyArtifact->id)->update(['content_json' => json_encode($restoredContent)]);

        // A StrategyScreener link to a different runtime snapshot is equally
        // unresolved, even when the local Screener identity itself still agrees.
        $dependency = ReusableArtifactDependency::query()->create([
            'source_version_id' => $strategyArtifact->id,
            'target_artifact_version_id' => $screener->id,
            'kind' => 'uses_screener',
            'required' => true,
        ]);

        // Missing runtime pin and ambiguous immutable dependency records both
        // fail closed instead of selecting a current or first matching version.
        $pinnedVersionId = $link->screener_version_id;
        $link->forceFill(['screener_version_id' => null])->save();
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));
        $link->forceFill(['screener_version_id' => $pinnedVersionId])->save();
        $ambiguousDependency = $dependency->replicate();
        $ambiguousDependency->save();
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));
        $ambiguousDependency->delete();

        $screenerVersion = \App\Models\ScreenerVersion::query()->findOrFail($link->screener_version_id);
        \Illuminate\Support\Facades\DB::table('portfolio_screener_versions')->where('id', $screenerVersion->id)->update([
            'metadata_json' => json_encode([
            ...($screenerVersion->metadata_json ?? []),
            'reusable_artifact_version_id' => $foreignArtifact->id,
            ]),
        ]);
        $this->assertNull($resolver->forStrategyVersion($profile, $legacyVersion));
        $this->assertSame($strategyArtifact->id, $dependency->fresh()->source_version_id);
    }

    public function test_strategy_content_cannot_spoof_legacy_projection_marker_for_eligibility_or_exit_screeners(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $lifecycle = app(ReusableArtifactLifecycleService::class);
        $bindings = app(ArtifactBindingService::class);
        $target = $lifecycle->publish($lifecycle->createDraft(
            $owner, ArtifactType::SCREENER, 'marker_target', 'Marker Target', $this->screenerEnvelope('marker_target', 50),
        ), $owner);
        $bindings->bind($profile, $target, $owner, [], true);

        foreach (['eligibility', 'exit'] as $referenceKind) {
            $content = $this->envelope(60);
            $spoof = ['screener_slug' => 'missing_screener', '__legacy_unpinned_projection' => true, 'enabled' => true];
            if ($referenceKind === 'eligibility') {
                $content['definition']['eligibility_sources'] = [$spoof];
            } else {
                $content['definition']['exit_strategy'] = [
                    'enabled' => true,
                    'mode' => 'any',
                    'rules' => [['key' => 'screener_exit', ...$spoof]],
                ];
            }
            $strategy = $lifecycle->publish($lifecycle->createDraft(
                $owner, ArtifactType::STRATEGY, 'marker_spoof_'.$referenceKind, 'Marker Spoof', $content,
            ), $owner, [['kind' => 'uses_screener', 'artifact_version_id' => $target->id]]);

            try {
                $bindings->bind($profile, $strategy, $owner, [], true);
                $this->fail("A supplied legacy marker must not bypass {$referenceKind} dependency pin resolution.");
            } catch (\InvalidArgumentException $error) {
                $this->assertStringContainsString(
                    $referenceKind === 'eligibility'
                        ? 'Cannot resolve Screener reference'
                        : 'exactly one pinned Screener artifact version',
                    $error->getMessage(),
                );
            }
        }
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

    private function screenerEnvelope(string $slug, int $minimumRsi): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'screener',
            'slug' => $slug,
            'name' => 'Pinned Quality',
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
                    'operator' => 'gte',
                    'right' => ['type' => 'constant', 'value' => $minimumRsi],
                ],
            ],
        ];
    }
}
