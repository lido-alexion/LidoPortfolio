<?php

namespace Tests\Feature;

use App\Models\ArtifactBinding;
use App\Models\BacktestRun;
use App\Models\ReusableArtifact;
use App\Models\ReusableArtifactVersion;
use App\Models\Screener;
use App\Models\ScreenerBacktest;
use App\Models\ScreenerVersion;
use App\Models\TradingStrategy;
use App\Models\TradingStrategyVersion;
use App\Models\User;
use App\Services\Artifacts\LegacyArtifactBackfillService;
use App\Services\Artifacts\ScreenerArtifactRegistry;
use App\Services\Artifacts\StrategyArtifactRegistry;
use App\Services\Backtest\BacktestSimulationEngine;
use App\Services\Screener\ScreenerBacktestService;
use App\Services\Screener\ScreenerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class LegacyArtifactBackfillServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_is_screener_first_exact_and_idempotent(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $screener = $this->legacyScreener($profile->id);
        app(ScreenerArtifactRegistry::class)->exportOne((string) $screener->id, $profile);
        $strategy = $this->legacyStrategy($profile->id, $screener);
        $legacySnapshotMetadata = ScreenerVersion::query()->where('screener_id', $screener->id)
            ->get()->mapWithKeys(fn (ScreenerVersion $version) => [$version->id => $version->metadata_json])->all();
        $this->assertNotEmpty($legacySnapshotMetadata, 'Synthetic legacy export must establish the historical snapshot that backfill must preserve.');
        $service = app(LegacyArtifactBackfillService::class);

        $first = $service->backfill($profile);

        $this->assertSame(['created' => 2, 'skipped' => 0, 'failed' => 0, 'failures' => []], $first);
        $screener->refresh();
        $strategy->refresh();
        $this->assertNotNull($screener->reusable_artifact_id);
        $this->assertNotNull($strategy->reusable_artifact_id);
        $this->assertSame(2, ReusableArtifact::query()->where('owner_user_id', $owner->id)->count());
        $this->assertSame(2, ArtifactBinding::query()->where('profile_id', $profile->id)->where('status', ArtifactBinding::STATUS_ENABLED)->count());
        $strategyVersion = ReusableArtifactVersion::query()
            ->where('artifact_id', $strategy->reusable_artifact_id)
            ->where('status', ReusableArtifactVersion::STATUS_PUBLISHED)
            ->sole();
        $screenerVersion = ReusableArtifactVersion::query()
            ->where('artifact_id', $screener->reusable_artifact_id)
            ->where('status', ReusableArtifactVersion::STATUS_PUBLISHED)
            ->sole();
        $this->assertTrue($strategyVersion->dependencies()->where('target_artifact_version_id', $screenerVersion->id)->exists());
        $this->assertTrue($strategyVersion->dependencies()->where('indicator_id', 'momentum_score')->where('indicator_version', '1.0.0')->exists());
        $runtimeVersions = ScreenerVersion::query()->where('screener_id', $screener->id)->get()
            ->filter(fn (ScreenerVersion $version) => (int) ($version->metadata_json['reusable_artifact_version_id'] ?? 0) === $screenerVersion->id);
        $this->assertCount(1, $runtimeVersions, 'Backfill must preserve one exact runtime snapshot for the pinned Screener artifact version.');
        foreach ($legacySnapshotMetadata as $versionId => $metadata) {
            $this->assertSame($metadata, ScreenerVersion::query()->findOrFail($versionId)->metadata_json, 'Backfill must not retrofit historical runtime evidence.');
        }

        $second = $service->backfill($profile);
        $this->assertSame(0, $second['created']);
        $this->assertSame(2, $second['skipped']);
        $this->assertSame(0, $second['failed']);
        $this->assertSame(2, ReusableArtifact::query()->count());
    }

    public function test_invalid_legacy_row_reports_failure_without_partial_mapping_or_artifact(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $invalid = Screener::query()->create([
            'profile_id' => $profile->id,
            'name' => 'Invalid',
            'slug' => 'invalid',
            'artifact_version' => 1,
            'artifact_status' => 'active',
            'scope' => 'all_equities',
            'definition_json' => ['root' => []],
            'is_enabled' => true,
        ]);

        $result = app(LegacyArtifactBackfillService::class)->backfill($profile);

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame('screener', $result['failures'][0]['type']);
        $this->assertNull($invalid->fresh()->reusable_artifact_id);
        $this->assertSame(0, ReusableArtifact::query()->count());
        $this->assertSame(0, ArtifactBinding::query()->count());
    }

    public function test_command_can_limit_backfill_to_one_profile(): void
    {
        $first = $this->defaultPortfolioFor(User::factory()->create());
        $second = $this->defaultPortfolioFor(User::factory()->create());
        $one = $this->legacyScreener($first->id);
        $two = $this->legacyScreener($second->id);

        $this->artisan('portfolio:backfill-reusable-artifacts', ['--profile' => $first->id])
            ->expectsOutput('Artifact backfill: 1 created; 0 skipped; 0 failed.')
            ->assertSuccessful();

        $this->assertNotNull($one->fresh()->reusable_artifact_id);
        $this->assertNull($two->fresh()->reusable_artifact_id);
    }

    public function test_dry_run_inventories_exact_changes_and_rolls_back_every_write(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $screener = $this->legacyScreener($profile->id);
        $strategy = $this->legacyStrategy($profile->id, $screener);

        $this->artisan('portfolio:backfill-reusable-artifacts', [
            '--profile' => $profile->id,
            '--dry-run' => true,
        ])->expectsOutput('Artifact backfill dry run: 2 would be created; 0 already mapped; 0 failed. No changes were committed.')
            ->assertSuccessful();

        $this->assertNull($screener->fresh()->reusable_artifact_id);
        $this->assertNull($strategy->fresh()->reusable_artifact_id);
        $this->assertSame(0, ReusableArtifact::query()->where('owner_user_id', $owner->id)->count());
        $this->assertSame(0, ArtifactBinding::query()->where('profile_id', $profile->id)->count());

        $result = app(LegacyArtifactBackfillService::class)->backfill($profile);
        $this->assertSame(2, $result['created']);
        $this->assertSame(0, $result['failed']);
    }

    public function test_dry_run_returns_failure_for_invalid_rows_without_retaining_partial_data(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $invalid = Screener::query()->create([
            'profile_id' => $profile->id,
            'name' => 'Invalid preview row',
            'slug' => 'invalid_preview_row',
            'artifact_version' => 1,
            'artifact_status' => 'active',
            'scope' => 'all_equities',
            'definition_json' => ['root' => []],
            'is_enabled' => true,
        ]);

        $this->artisan('portfolio:backfill-reusable-artifacts', [
            '--profile' => $profile->id,
            '--dry-run' => true,
        ])->expectsOutput('Artifact backfill dry run: 0 would be created; 0 already mapped; 1 failed. No changes were committed.')
            ->assertFailed();

        $this->assertNull($invalid->fresh()->reusable_artifact_id);
        $this->assertSame(0, ReusableArtifact::query()->where('owner_user_id', $owner->id)->count());
        $this->assertSame(0, ArtifactBinding::query()->where('profile_id', $profile->id)->count());
    }

    public function test_mapped_legacy_rows_are_read_only_compatibility_projections(): void
    {
        $profile = $this->defaultPortfolioFor(User::factory()->create());
        $screener = $this->legacyScreener($profile->id);
        $strategy = $this->legacyStrategy($profile->id, $screener);
        $this->assertSame(0, app(LegacyArtifactBackfillService::class)->backfill($profile)['failed']);
        $screener = $screener->fresh();
        $strategy = $strategy->fresh();

        $formatted = app(ScreenerService::class)->format($screener);
        $this->assertTrue($formatted['compatibility_read_only']);
        $this->assertSame($screener->reusable_artifact_id, $formatted['reusable_artifact_id']);

        try {
            app(ScreenerService::class)->update($screener, ['name' => 'Bypass']);
            $this->fail('Mapped Screener updates must use the Artifact Library lifecycle.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('artifact', $error->errors());
        }

        $envelope = app(StrategyArtifactRegistry::class)->get((string) $strategy->id, $profile);
        $this->assertTrue($envelope['metadata']['compatibility_read_only']);
        $this->assertSame($strategy->reusable_artifact_id, $envelope['metadata']['reusable_artifact_id']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('managed by the Artifact Library');
        app(StrategyArtifactRegistry::class)->activate((string) $strategy->id, $profile);
    }

    public function test_mapped_backtests_pin_exact_artifact_and_binding_evidence(): void
    {
        $owner = User::factory()->create();
        $profile = $this->defaultPortfolioFor($owner);
        $screener = $this->legacyScreener($profile->id);
        $strategy = $this->legacyStrategy($profile->id, $screener);
        $this->assertSame(0, app(LegacyArtifactBackfillService::class)->backfill($profile)['failed']);
        $screener->refresh();
        $strategy->refresh();
        $this->actingAs($owner);

        app(ScreenerBacktestService::class)->start($screener, '15d', 'artifact-pin-screener');
        $screenerBacktest = ScreenerBacktest::query()->latest('id')->firstOrFail();
        $this->assertNotNull($screenerBacktest->reusable_artifact_version_id);
        $this->assertNotNull($screenerBacktest->artifact_binding_revision_id);
        $this->assertSame(
            $screener->definition_json,
            $screenerBacktest->stats_json['definition_snapshot'],
        );

        app(BacktestSimulationEngine::class)->start($profile, [
            'range_key' => 'custom',
            'from_date' => '2026-09-07',
            'to_date' => '2026-09-07',
            'initial_capital' => 100000,
            'session_token' => 'artifact-pin-strategy',
            'strategy_version_id' => $strategy->active_version_id,
        ]);
        $strategyBacktest = BacktestRun::query()->latest('id')->firstOrFail();
        $this->assertNotNull($strategyBacktest->reusable_artifact_version_id);
        $this->assertNotNull($strategyBacktest->artifact_binding_revision_id);
        $entry = $strategyBacktest->entry_screener_versions_json[0];
        $this->assertNotNull($entry['reusable_artifact_version_id']);
        $this->assertNotNull($entry['artifact_binding_revision_id']);
        $this->assertSame($screener->definition_json, $entry['definition_snapshot']);
    }

    private function legacyScreener(int $profileId): Screener
    {
        return Screener::query()->create([
            'profile_id' => $profileId,
            'name' => 'Legacy Quality',
            'slug' => 'legacy_quality',
            'artifact_version' => 2,
            'artifact_status' => 'active',
            'scope' => 'all_equities',
            'definition_json' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
                    'operator' => 'gte',
                    'right' => ['type' => 'constant', 'value' => 50],
                ],
            ],
            'is_enabled' => true,
            'schedule_enabled' => true,
            'schedule_time' => '09:30',
            'schedule_days' => [1, 2, 3, 4, 5],
        ]);
    }

    private function legacyStrategy(int $profileId, Screener $screener): TradingStrategy
    {
        $strategy = TradingStrategy::query()->create([
            'profile_id' => $profileId,
            'name' => 'Legacy Strategy',
            'slug' => 'legacy_strategy',
            'status' => TradingStrategy::STATUS_ACTIVE,
            'allocation_pct' => 100,
        ]);
        $version = $this->createTestStrategyVersion([
            'strategy_id' => $strategy->id,
            'version' => 3,
            'config_json' => [
                'scoring_model' => [[
                    'key' => 'momentum_score',
                    'enabled' => true,
                    'weight' => 100,
                    'parameters' => ['rsi_period' => 14],
                ]],
                'eligibility_sources' => [[
                    'screener_id' => $screener->id,
                    'screener_slug' => $screener->slug,
                    'enabled' => true,
                    'priority' => 1,
                ]],
            ],
            'status' => TradingStrategyVersion::STATUS_ACTIVE,
            'activated_at' => now(),
        ]);
        $strategy->forceFill(['active_version_id' => $version->id])->save();

        return $strategy->fresh('activeVersion');
    }
}
