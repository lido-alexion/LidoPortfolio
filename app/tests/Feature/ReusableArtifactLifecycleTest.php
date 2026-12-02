<?php

namespace Tests\Feature;

use App\Models\ReusableArtifactVersion;
use App\Models\User;
use App\Services\Artifacts\ArtifactOrigin;
use App\Services\Artifacts\ArtifactSharingService;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\ReusableArtifactLifecycleService;
use App\Services\StrategyConfigurationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class ReusableArtifactLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_freezes_exact_version_and_dependencies(): void
    {
        $owner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $screener = $service->createDraft($owner, ArtifactType::SCREENER, 'quality', 'Quality', $this->screenerEnvelope('quality'));
        $publishedScreener = $service->publish($screener, $owner, [[
            'kind' => 'uses_indicator',
            'indicator_id' => 'rsi',
            'indicator_version' => '1.0.0',
        ]]);
        $strategy = $service->createDraft($owner, ArtifactType::STRATEGY, 'quality_strategy', 'Quality Strategy', $this->strategyEnvelope('quality_strategy'));
        $publishedStrategy = $service->publish($strategy, $owner, [[
            'kind' => 'uses_screener',
            'artifact_version_id' => $publishedScreener->id,
        ]]);

        $this->assertSame(ReusableArtifactVersion::STATUS_PUBLISHED, $publishedStrategy->status);
        $this->assertSame($publishedScreener->id, $publishedStrategy->dependencies->first()->target_artifact_version_id);
        $this->assertNull($publishedStrategy->draft_slot);

        $this->expectException(LogicException::class);
        $publishedStrategy->forceFill(['change_summary' => 'mutated'])->save();
    }

    public function test_one_draft_and_optimistic_concurrency_are_enforced(): void
    {
        $owner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $draft = $service->createDraft($owner, ArtifactType::SCREENER, 'one', 'One', $this->screenerEnvelope('one'));

        $updated = $service->updateDraft($draft, $owner, 0, $this->screenerEnvelope('one'), [], 'first save');
        $this->assertSame(1, $updated->lock_version);

        $this->expectException(RuntimeException::class);
        $service->updateDraft($updated, $owner, 0, $this->screenerEnvelope('one'));
    }

    public function test_next_draft_and_fork_preserve_history_without_identity_theft(): void
    {
        $owner = User::factory()->create();
        $recipient = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $published = $service->publish(
            $service->createDraft($owner, ArtifactType::SCREENER, 'source', 'Source', $this->screenerEnvelope('source')),
            $owner,
        );
        $next = $service->createNextDraft($published, $owner, '1.1.0');
        $this->assertSame(ReusableArtifactVersion::STATUS_DRAFT, $next->status);
        $this->assertSame($published->artifact_id, $next->artifact_id);
        $service->publish($next, $owner);

        $grant = app(ArtifactSharingService::class)->share($published, $owner, $recipient);
        app(ArtifactSharingService::class)->adopt($grant, $recipient);
        $fork = $service->fork($published, $recipient, 'adopted', 'Adopted');
        $this->assertSame('1.0.0', $fork->semver);
        $this->assertNotSame($published->artifact_id, $fork->artifact_id);
        $this->assertSame(ArtifactOrigin::FORK, $fork->artifact->origin);
        $this->assertSame($published->artifact->artifact_uuid, $fork->artifact->provenance_json['source_artifact_uuid']);
    }

    public function test_publish_rejects_unpinned_or_unknown_dependencies(): void
    {
        $owner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $draft = $service->createDraft($owner, ArtifactType::SCREENER, 'bad_dep', 'Bad dep', $this->screenerEnvelope('bad_dep'));

        $this->expectException(InvalidArgumentException::class);
        $service->publish($draft, $owner, [['indicator_id' => 'rsi']]);
    }

    public function test_next_draft_and_implicit_publish_preserve_exact_artifact_and_indicator_pins(): void
    {
        $owner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $screener = $service->publish(
            $service->createDraft($owner, ArtifactType::SCREENER, 'pinned_source', 'Pinned Source', $this->screenerEnvelope('pinned_source')),
            $owner,
        );
        $strategyRules = app(StrategyConfigurationService::class)->defaultConfig();
        $strategyRules['portfolio_rules'] = ['maximum_positions' => 7, 'custom_exit_rules' => [['key' => 'synthetic_rule', 'enabled' => true]]];
        $strategyContent = $this->strategyEnvelope('pinned_strategy');
        $strategyContent['definition'] = $strategyRules;
        $effectiveRulesBefore = app(StrategyConfigurationService::class)->normalizeConfig($strategyRules);
        $strategy = $service->publish(
            $service->createDraft($owner, ArtifactType::STRATEGY, 'pinned_strategy', 'Pinned Strategy', $strategyContent),
            $owner,
            [
                ['kind' => 'uses_screener', 'artifact_version_id' => $screener->id, 'required' => true],
                ['kind' => 'uses_indicator', 'indicator_id' => 'rsi', 'indicator_version' => '1.0.0', 'required' => true],
            ],
        );

        $next = $service->createNextDraft($strategy, $owner, '1.1.0');
        $this->assertSame($screener->id, $next->dependencies->firstWhere('kind', 'uses_screener')->target_artifact_version_id);
        $this->assertSame('1.0.0', $next->dependencies->firstWhere('kind', 'uses_indicator')->indicator_version);
        $this->assertEquals($strategyContent, $next->content_json);

        $published = $service->publish($next, $owner);
        $this->assertCount(2, $published->dependencies);
        $this->assertSame($screener->id, $published->dependencies->firstWhere('kind', 'uses_screener')->target_artifact_version_id);
        $this->assertSame('1.0.0', $published->dependencies->firstWhere('kind', 'uses_indicator')->indicator_version);
        $this->assertEquals($strategyContent, $published->content_json);
        $this->assertEquals($effectiveRulesBefore, app(StrategyConfigurationService::class)->normalizeConfig($published->content_json['definition']));
    }

    public function test_publish_replaces_inherited_dependencies_exactly_and_rolls_back_invalid_replacement(): void
    {
        $owner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $first = $service->publish($service->createDraft($owner, ArtifactType::SCREENER, 'first_pin', 'First', $this->screenerEnvelope('first_pin')), $owner);
        $second = $service->publish($service->createDraft($owner, ArtifactType::SCREENER, 'second_pin', 'Second', $this->screenerEnvelope('second_pin')), $owner);
        $base = $service->publish($service->createDraft($owner, ArtifactType::STRATEGY, 'replacement', 'Replacement', $this->strategyEnvelope('replacement')), $owner, [
            ['kind' => 'uses_screener', 'artifact_version_id' => $first->id],
        ]);
        $changed = $service->createNextDraft($base, $owner, '1.1.0');

        try {
            $service->publish($changed, $owner, [['kind' => 'uses_screener', 'artifact_version_id' => 999999999]]);
            $this->fail('Invalid replacement must fail.');
        } catch (InvalidArgumentException) {
            $this->assertSame(ReusableArtifactVersion::STATUS_DRAFT, $changed->fresh()->status);
            $this->assertCount(1, $changed->fresh('dependencies')->dependencies);
        }

        $published = $service->publish($changed, $owner, [['kind' => 'uses_screener', 'artifact_version_id' => $second->id]]);
        $this->assertCount(1, $published->dependencies);
        $this->assertSame($second->id, $published->dependencies->sole()->target_artifact_version_id);

        $empty = $service->createNextDraft($published, $owner, '1.2.0');
        $publishedEmpty = $service->publish($empty, $owner, []);
        $this->assertCount(0, $publishedEmpty->dependencies);
        $this->assertCount(1, $published->fresh('dependencies')->dependencies);
    }

    public function test_dependency_pin_cannot_mix_artifact_and_indicator_identity(): void
    {
        $owner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $target = $service->publish(
            $service->createDraft($owner, ArtifactType::SCREENER, 'target', 'Target', $this->screenerEnvelope('target')),
            $owner,
        );
        $draft = $service->createDraft($owner, ArtifactType::STRATEGY, 'mixed_pin', 'Mixed Pin', $this->strategyEnvelope('mixed_pin'));

        $this->expectException(InvalidArgumentException::class);
        $service->publish($draft, $owner, [[
            'artifact_version_id' => $target->id,
            'indicator_id' => 'rsi',
            'indicator_version' => '1.0.0',
        ]]);
    }

    public function test_duplicate_exact_dependency_pins_are_rejected_as_ambiguous(): void
    {
        $owner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $draft = $service->createDraft($owner, ArtifactType::STRATEGY, 'duplicate_pin', 'Duplicate Pin', $this->strategyEnvelope('duplicate_pin'));
        $pin = ['kind' => 'uses_indicator', 'indicator_id' => 'rsi', 'indicator_version' => '1.0.0'];

        $this->expectException(InvalidArgumentException::class);
        $service->publish($draft, $owner, [$pin, $pin]);
    }

    public function test_next_draft_fails_closed_when_an_exact_dependency_pin_is_no_longer_accessible(): void
    {
        $sourceOwner = User::factory()->create();
        $dependencyOwner = User::factory()->create();
        $service = app(ReusableArtifactLifecycleService::class);
        $dependency = $service->publish(
            $service->createDraft($dependencyOwner, ArtifactType::SCREENER, 'restricted_pin', 'Restricted Pin', $this->screenerEnvelope('restricted_pin')),
            $dependencyOwner,
        );
        $sharing = app(ArtifactSharingService::class);
        $grant = $sharing->share($dependency, $dependencyOwner, $sourceOwner);
        $strategy = $service->publish(
            $service->createDraft($sourceOwner, ArtifactType::STRATEGY, 'restricted_strategy', 'Restricted Strategy', $this->strategyEnvelope('restricted_strategy')),
            $sourceOwner,
            [['kind' => 'uses_screener', 'artifact_version_id' => $dependency->id]],
        );
        $sharing->revoke($grant, $dependencyOwner);

        try {
            $service->createNextDraft($strategy, $sourceOwner, '1.1.0');
            $this->fail('Creating a Draft with an inaccessible exact dependency pin must fail.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Dependency version is not available in the owner Library.', $error->getMessage());
        }
        $this->assertSame(0, $strategy->artifact->versions()->where('status', ReusableArtifactVersion::STATUS_DRAFT)->count());
    }

    /** @return array<string, mixed> */
    private function screenerEnvelope(string $slug): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'screener',
            'slug' => $slug,
            'name' => ucfirst($slug),
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
                    'operator' => 'gte',
                    'right' => ['type' => 'constant', 'value' => 50],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function strategyEnvelope(string $slug): array
    {
        return [
            'schema_version' => '1.0',
            'artifact_type' => 'strategy',
            'slug' => $slug,
            'name' => ucfirst($slug),
            'metadata' => ['scope' => 'account', 'status' => 'draft', 'origin' => 'user'],
            'definition' => [
                'scoring_model' => [[
                    'key' => 'momentum_score',
                    'enabled' => true,
                    'weight' => 100,
                    'parameters' => ['rsi_period' => 14],
                ]],
                'eligibility_sources' => [],
            ],
        ];
    }
}
