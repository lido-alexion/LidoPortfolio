<?php

namespace App\Services\Artifacts;

use App\Models\ArtifactBinding;
use App\Models\PortfolioProfile;
use App\Models\ReusableArtifactVersion;
use App\Models\Screener;
use App\Models\ScreenerVersion;
use App\Models\StrategyScreener;
use App\Models\TradingStrategy;
use App\Models\TradingStrategyVersion;

final class ArtifactRuntimeBindingResolver
{
    public function forScreener(Screener $screener): ?ScreenerRuntimeSelection
    {
        if ($screener->reusable_artifact_id === null) {
            return null;
        }

        $binding = ArtifactBinding::query()
            ->where('profile_id', $screener->profile_id)
            ->where('artifact_id', $screener->reusable_artifact_id)
            ->where('status', ArtifactBinding::STATUS_ENABLED)
            ->whereIn('usability_state', [ArtifactBinding::USABLE, ArtifactBinding::WARNING])
            ->with('activeRevision.artifactVersion.artifact')
            ->first();
        $revision = $binding?->activeRevision;
        $version = $revision?->artifactVersion;
        $definition = $version?->content_json['definition'] ?? null;
        if (! $revision
            || ! $version
            || $version->status !== ReusableArtifactVersion::STATUS_PUBLISHED
            || $version->artifact->artifact_type !== ArtifactType::SCREENER
            || ! is_array($definition)
            || ! is_array($definition['root'] ?? null)) {
            return null;
        }

        return new ScreenerRuntimeSelection($screener, $version, $revision, $definition);
    }

    public function forStrategyVersion(
        PortfolioProfile $profile,
        TradingStrategyVersion $legacyVersion,
    ): ?ArtifactRuntimeSelection {
        $strategy = TradingStrategy::query()->find($legacyVersion->strategy_id);
        if (! $strategy
            || (int) $strategy->profile_id !== (int) $profile->id
            || $strategy->reusable_artifact_id === null) {
            return null;
        }

        $binding = ArtifactBinding::query()
            ->where('profile_id', $profile->id)
            ->where('artifact_id', $strategy->reusable_artifact_id)
            ->where('status', ArtifactBinding::STATUS_ENABLED)
            ->whereIn('usability_state', [ArtifactBinding::USABLE, ArtifactBinding::WARNING])
            ->with('activeRevision.artifactVersion.artifact')
            ->first();
        $revision = $binding?->activeRevision;
        $version = $revision?->artifactVersion;
        $definition = $version?->content_json['definition'] ?? null;
        if (! $revision
            || ! $version
            || $version->status !== ReusableArtifactVersion::STATUS_PUBLISHED
            || $version->artifact->artifact_type !== ArtifactType::STRATEGY
            || $legacyVersion->definition_hash !== $version->definition_hash
            || ! is_array($definition)) {
            return null;
        }

        $definition = $this->restorePinnedScreenerRuntimeIds($profile, $legacyVersion, $version, $definition);
        if ($definition === null) {
            return null;
        }

        return new ArtifactRuntimeSelection($legacyVersion, $version, $revision, $definition);
    }

    /**
     * Published Strategy definitions carry portable Screener slugs. Runtime
     * evaluation needs the Portfolio-local identities, and the immutable
     * StrategyScreener rows are the authority for those exact projections.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>|null
     */
    private function restorePinnedScreenerRuntimeIds(
        PortfolioProfile $profile,
        TradingStrategyVersion $legacyVersion,
        ReusableArtifactVersion $artifactVersion,
        array $definition,
    ): ?array {
        $references = [];
        foreach (is_array($definition['eligibility_sources'] ?? null) ? $definition['eligibility_sources'] : [] as $index => $_source) {
            $references[] = ['path' => 'eligibility_sources', 'index' => $index];
        }
        foreach (is_array($definition['exit_strategy']['rules'] ?? null) ? $definition['exit_strategy']['rules'] : [] as $index => $rule) {
            if (is_array($rule) && ($rule['key'] ?? '') === 'screener_exit') {
                $references[] = ['path' => 'exit_strategy.rules', 'index' => $index];
            }
        }
        if ($references === []) {
            return $definition;
        }

        $dependencies = $artifactVersion->dependencies()
            ->where('kind', 'uses_screener')
            ->whereNotNull('target_artifact_version_id')
            ->with('targetVersion.artifact')
            ->get();

        foreach ($references as ['path' => $path, 'index' => $index]) {
            $source = $path === 'eligibility_sources'
                ? ($definition['eligibility_sources'][$index] ?? null)
                : ($definition['exit_strategy']['rules'][$index] ?? null);
            if (! is_array($source)) {
                return null;
            }
            if (! ($source['enabled'] ?? true)) {
                continue;
            }
            $slug = trim((string) ($source['screener_slug'] ?? ''));
            $factoryKey = trim((string) ($source['screener_factory_key'] ?? $source['factory_key'] ?? ''));
            $legacyId = (int) ($source['screener_id'] ?? 0);
            $matches = $dependencies->filter(function ($dependency) use ($slug, $factoryKey): bool {
                $target = $dependency->targetVersion;
                $artifact = $target?->artifact;
                $metadata = is_array($target?->content_json['metadata'] ?? null) ? $target->content_json['metadata'] : [];

                return $artifact?->artifact_type === ArtifactType::SCREENER
                    && $target?->status === ReusableArtifactVersion::STATUS_PUBLISHED
                    && ($slug !== '' || $factoryKey !== '')
                    && ($slug === '' || $slug === (string) $artifact->slug)
                    && ($factoryKey === '' || $factoryKey === (string) ($metadata['factory_key'] ?? ''));
            });
            if ($matches->count() !== 1) {
                return null;
            }

            $target = $matches->first()->targetVersion;
            $screener = Screener::query()->where('profile_id', $profile->id)
                ->where('reusable_artifact_id', $target->artifact_id)->first();
            if (! $screener || ($legacyId > 0 && $legacyId !== (int) $screener->id)) {
                return null;
            }

            $pins = StrategyScreener::query()->where('strategy_version_id', $legacyVersion->id)
                ->where('screener_id', $screener->id)->get();
            if ($pins->count() !== 1
                || ! $pins->sole()->enabled
                || (int) $pins->sole()->screener_version_id < 1) {
                return null;
            }
            $pin = $pins->sole();

            $exactRuntimeVersions = ScreenerVersion::query()->whereKey($pin->screener_version_id)
                ->where('screener_id', $screener->id)
                ->where('metadata_json->reusable_artifact_version_id', $target->id)->get();
            if ($exactRuntimeVersions->count() !== 1) {
                return null;
            }

            if ($path === 'eligibility_sources') {
                $definition['eligibility_sources'][$index]['screener_id'] = (int) $screener->id;
                $definition['eligibility_sources'][$index]['screener_version_id'] = (int) $pin->screener_version_id;
            } else {
                $definition['exit_strategy']['rules'][$index]['screener_id'] = (int) $screener->id;
                $definition['exit_strategy']['rules'][$index]['screener_version_id'] = (int) $pin->screener_version_id;
            }
        }

        return $definition;
    }
}
