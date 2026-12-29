<?php

namespace App\Services\Artifacts;

use App\Models\ArtifactBinding;
use App\Models\PortfolioProfile;
use App\Models\ReusableArtifactDependency;
use App\Models\ReusableArtifactVersion;
use App\Models\Screener;
use App\Models\ScreenerVersion;
use App\Models\TradingStrategy;
use App\Models\TradingStrategyVersion;
use App\Models\Watchlist;
use App\Services\Screener\ScreenerCatalog;
use App\Services\Screener\ScreenerDefinitionValidator;
use App\Services\Screener\ScreenerVersioningService;
use App\Services\Strategy\StrategyRegistrySupport;
use App\Services\StrategyConfigurationService;
use App\Services\StrategyEligibilityService;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Keeps the existing Strategy/Screener identities as runtime-compatible projections
 * of authoritative immutable Library bindings.
 */
final class ArtifactLegacyProjectionService
{
    public function __construct(
        private StrategyRegistrySupport $strategySupport,
        private StrategyConfigurationService $strategyConfiguration,
        private StrategyEligibilityService $strategyEligibility,
        private ScreenerDefinitionValidator $screenerValidator,
        private ScreenerVersioningService $screenerVersioning,
    ) {}

    public function sync(ArtifactBinding $binding, ReusableArtifactVersion $version): void
    {
        $binding->loadMissing('profile', 'artifact');
        // The revision FK may just have changed on an instance with the old relation cached.
        $binding->load('activeRevision');
        $content = is_array($version->content_json) ? $version->content_json : [];
        $definition = is_array($content['definition'] ?? null) ? $content['definition'] : [];
        $settings = is_array($binding->activeRevision?->settings_json) ? $binding->activeRevision->settings_json : [];

        match ($binding->artifact->artifact_type) {
            ArtifactType::STRATEGY => $this->syncStrategy($binding->profile, $binding, $version, $content, $definition, $settings),
            ArtifactType::SCREENER => $this->syncScreener($binding->profile, $binding, $version, $content, $definition, $settings),
            default => null,
        };
    }

    /** @param array<string,mixed> $content @param array<string,mixed> $definition @param array<string,mixed> $settings */
    private function syncStrategy(
        PortfolioProfile $profile,
        ArtifactBinding $binding,
        ReusableArtifactVersion $version,
        array $content,
        array $definition,
        array $settings,
    ): void {
        // Track legacy-only references outside the definition. Definition JSON
        // is supplied artifact content and cannot establish an internal trust marker.
        $legacyEligibility = [];
        foreach (($definition['eligibility_sources'] ?? []) as $source) {
            if (is_array($source)) {
                $legacyEligibility[] = trim((string) ($source['screener_slug'] ?? '')) === ''
                    && trim((string) ($source['screener_factory_key'] ?? $source['factory_key'] ?? '')) === ''
                    && (int) ($source['screener_id'] ?? 0) > 0;
            }
        }
        $legacyExit = false;
        foreach (($definition['exit_strategy']['rules'] ?? []) as $rule) {
            if (is_array($rule) && ($rule['key'] ?? '') === 'screener_exit') {
                $legacyExit = (bool) ($rule['enabled'] ?? false)
                    && trim((string) ($rule['screener_slug'] ?? '')) === ''
                    && trim((string) ($rule['screener_factory_key'] ?? $rule['factory_key'] ?? '')) === ''
                    && (int) ($rule['screener_id'] ?? 0) > 0;
            }
        }
        foreach (($definition['eligibility_sources'] ?? []) as $index => $source) {
            if (is_array($source)) {
                unset($definition['eligibility_sources'][$index]['__legacy_unpinned_projection']);
            }
        }
        foreach (($definition['exit_strategy']['rules'] ?? []) as $index => $rule) {
            if (is_array($rule)) {
                unset($definition['exit_strategy']['rules'][$index]['__legacy_unpinned_projection']);
            }
        }
        // Resolve portable references through the Strategy's immutable dependency
        // pins before consulting Portfolio-local slugs. Runtime projection may
        // normalize a portable slug (for example, "clone-quality" to
        // "clone_quality"), so slug lookup alone is not an identity check.
        $definition = $this->pinStrategyScreenersToDependencies($profile, $version, $definition, $legacyEligibility, $legacyExit);
        $sources = is_array($definition['eligibility_sources'] ?? null) ? $definition['eligibility_sources'] : [];
        $strategy = TradingStrategy::query()
            ->where('profile_id', $profile->id)
            ->where('reusable_artifact_id', $binding->artifact_id)
            ->first();
        if ($binding->status === ArtifactBinding::STATUS_ENABLED) {
            $sources = is_array($definition['eligibility_sources'] ?? null) ? $definition['eligibility_sources'] : [];
            if ($sources !== []) {
                foreach ($sources as $source) {
                    if (! is_array($source) || (int) ($source['screener_id'] ?? 0) < 1) {
                        continue;
                    }
                    $slug = trim((string) ($source['screener_slug'] ?? ''));
                    $factoryKey = trim((string) ($source['screener_factory_key'] ?? $source['factory_key'] ?? ''));
                    if ($slug === '' && $factoryKey === '') {
                        continue;
                    }
                    $referenced = Screener::query()->where('profile_id', $profile->id)->find((int) $source['screener_id']);
                    $portableArtifactSlugMatches = $referenced
                        && $slug !== ''
                        && (int) $referenced->reusable_artifact_id > 0
                        && $slug === (string) $referenced->reusableArtifact?->slug;
                    if (! $referenced
                        || ($slug !== '' && $slug !== (string) $referenced->slug && ! $portableArtifactSlugMatches)
                        || ($factoryKey !== '' && $factoryKey !== (string) $referenced->factory_key)) {
                        throw new InvalidArgumentException('Strategy Screener reference contains conflicting local and portable identities.');
                    }
                }
                $resolvedSources = $this->strategySupport->resolveEligibilitySources($profile, $sources);
                foreach ($resolvedSources as $index => &$resolvedSource) {
                    if (isset($sources[$index]['screener_version_id'])) {
                        $resolvedSource['screener_version_id'] = (int) $sources[$index]['screener_version_id'];
                    }
                }
                unset($resolvedSource);
                $definition['eligibility_sources'] = $resolvedSources;
            }
            $definition = $this->strategyConfiguration->normalizeConfig($definition);
            $this->strategyConfiguration->validateConfig($definition);
        }
        if (! $strategy) {
            $strategy = TradingStrategy::query()->create([
                'profile_id' => $profile->id,
                'name' => $this->uniqueName(TradingStrategy::query()->where('profile_id', $profile->id), (string) ($content['name'] ?? $binding->artifact->name)),
                'slug' => $this->uniqueSlug(TradingStrategy::query()->where('profile_id', $profile->id), (string) ($content['slug'] ?? $binding->artifact->slug)),
                'definition_hash' => $version->definition_hash,
                'description' => (string) ($content['metadata']['description'] ?? ''),
                'intent' => (string) ($content['metadata']['intent'] ?? ''),
                'summary' => (string) ($content['metadata']['summary'] ?? ''),
                'tags_json' => is_array($content['metadata']['tags'] ?? null) ? $content['metadata']['tags'] : [],
                'status' => TradingStrategy::STATUS_DRAFT,
                'allocation_pct' => (float) ($settings['allocation_pct'] ?? 100),
                'is_factory' => $binding->artifact->origin === ArtifactOrigin::FACTORY,
                'factory_key' => $content['metadata']['factory_key'] ?? null,
                'reusable_artifact_id' => $binding->artifact_id,
            ]);
        }

        $legacyVersion = $strategy->activeVersion;
        // An explicit binding revision can adopt current Screener versions for
        // a legacy unpinned projection. Preserve the old Strategy version.
        $needsDependencyAdoption = $legacyVersion
            && $this->strategyEligibility->unresolvedPinnedScreeners($definition, $legacyVersion) !== [];
        if (! $legacyVersion || $legacyVersion->definition_hash !== $version->definition_hash || $needsDependencyAdoption) {
            if ($legacyVersion) {
                $legacyVersion->forceFill(['status' => TradingStrategyVersion::STATUS_SUPERSEDED])->save();
            }
            $legacyVersion = TradingStrategyVersion::query()->create([
                'strategy_id' => $strategy->id,
                'version' => ((int) $strategy->versions()->max('version')) + 1,
                'version_label' => $version->semver,
                'config_json' => $definition,
                'definition_hash' => $version->definition_hash,
                'status' => TradingStrategyVersion::STATUS_DRAFT,
                'change_notes' => 'Compatibility projection of immutable artifact '.$version->semver,
            ]);
        }
        $enabled = $binding->status === ArtifactBinding::STATUS_ENABLED;
        $legacyVersion->forceFill([
            'config_json' => $definition,
            'status' => $enabled ? TradingStrategyVersion::STATUS_ACTIVE : TradingStrategyVersion::STATUS_DRAFT,
            'activated_at' => $enabled ? ($legacyVersion->activated_at ?? now()) : null,
        ])->save();
        $strategy->forceFill([
            'status' => $enabled ? TradingStrategy::STATUS_ACTIVE : TradingStrategy::STATUS_DRAFT,
            'active_version_id' => $legacyVersion->id,
            'definition_hash' => $version->definition_hash,
            'allocation_pct' => (float) ($settings['allocation_pct'] ?? $strategy->allocation_pct ?? 100),
        ])->save();
        $this->strategyEligibility->syncStrategyScreeners(
            $legacyVersion,
            is_array($definition['eligibility_sources'] ?? null) ? $definition['eligibility_sources'] : [],
        );
    }

    /**
     * Resolve portable Strategy Screener references through their exact published
     * dependency pins. A local Screener's current version is not an identity
     * substitute for the dependency selected by the Strategy artifact.
     *
     * @param array<string,mixed> $definition
     * @return array<string,mixed>
     */
    private function pinStrategyScreenersToDependencies(
        PortfolioProfile $profile,
        ReusableArtifactVersion $strategyVersion,
        array $definition,
        array $legacyEligibility,
        bool $legacyExit,
    ): array {
        $sources = is_array($definition['eligibility_sources'] ?? null) ? $definition['eligibility_sources'] : [];
        foreach (($definition['exit_strategy']['rules'] ?? []) as $rule) {
            if (is_array($rule) && ($rule['key'] ?? '') === 'screener_exit' && ($rule['enabled'] ?? false)) {
                $sources[] = $rule;
            }
        }
        if ($sources === []) {
            return $definition;
        }

        $dependencies = ReusableArtifactDependency::query()
            ->where('source_version_id', $strategyVersion->id)
            ->where('kind', 'uses_screener')
            ->whereNotNull('target_artifact_version_id')
            ->with('targetVersion.artifact')
            ->get();
        $pinSource = function (array $source, bool $legacyOnly, bool $eligibilitySource = false) use ($profile, $dependencies): array {
            $slug = trim((string) ($source['screener_slug'] ?? ''));
            $factoryKey = trim((string) ($source['screener_factory_key'] ?? $source['factory_key'] ?? ''));
            // Preserve the explicit-revision adoption path for pre-artifact
            // definitions that contain only a Portfolio-local legacy ID.
            if ($legacyOnly) {
                return $source;
            }
            $legacyId = (int) ($source['screener_id'] ?? 0);
            $localReference = $legacyId > 0
                ? Screener::query()->where('profile_id', $profile->id)->find($legacyId)
                : null;
            if ($legacyId > 0 && ! $localReference) {
                throw new InvalidArgumentException('Strategy Screener reference contains an unknown Portfolio-local Screener identity.');
            }
            $matches = $dependencies->filter(function (ReusableArtifactDependency $dependency) use ($slug, $factoryKey, $localReference): bool {
                $target = $dependency->targetVersion;
                $artifact = $target?->artifact;
                $metadata = is_array($target?->content_json['metadata'] ?? null) ? $target->content_json['metadata'] : [];
                if ($target?->status !== ReusableArtifactVersion::STATUS_PUBLISHED
                    || $artifact?->artifact_type !== ArtifactType::SCREENER) {
                    return false;
                }
                $slugMatches = $slug !== '' && $slug === (string) $artifact->slug;
                $factoryMatches = $factoryKey !== '' && $factoryKey === (string) ($metadata['factory_key'] ?? '');
                // Supplied identity fields must all agree; they are not fallbacks
                // once another identity field has selected a different artifact.
                if (($slug !== '' && ! $slugMatches) || ($factoryKey !== '' && ! $factoryMatches)) {
                    return false;
                }
                return ($slug !== '' || $factoryKey !== '')
                    && (! $localReference || (int) $localReference->reusable_artifact_id === (int) $target->artifact_id);
            });
            if ($matches->count() !== 1) {
                if ($eligibilitySource && $localReference) {
                    throw new InvalidArgumentException('Strategy Screener reference contains conflicting local and portable identities.');
                }
                if ($eligibilitySource && $matches->isEmpty()) {
                    $localIdentity = Screener::query()->where('profile_id', $profile->id)
                        ->where(function ($query) use ($slug, $factoryKey): void {
                            if ($slug !== '') {
                                $query->where('slug', $slug)->orWhere('factory_key', $slug);
                            }
                            if ($factoryKey !== '') {
                                $query->orWhere('factory_key', $factoryKey);
                            }
                        })->when($slug === '' && $factoryKey === '', fn ($query) => $query->whereRaw('1 = 0'))
                        ->exists();
                    if (! $localIdentity) {
                        $label = $factoryKey ?: ($slug ?: ('#'.$legacyId));
                        throw new InvalidArgumentException(
                            "Cannot resolve Screener reference \"{$label}\" in this portfolio. Import or create the Screener first (strategies never embed Screener definitions)."
                        );
                    }
                }
                throw new InvalidArgumentException('Strategy Screener reference must resolve to exactly one pinned Screener artifact version.');
            }
            $target = $matches->first()->targetVersion;
            $local = Screener::query()->where('profile_id', $profile->id)
                ->where('reusable_artifact_id', $target->artifact_id)->first();
            if (! $local) {
                throw new InvalidArgumentException('Pinned Screener artifact has no Portfolio runtime projection. Bind it before upgrading this Strategy.');
            }
            $runtimeVersions = ScreenerVersion::query()->where('screener_id', $local->id)->get()
                ->filter(fn (ScreenerVersion $row) => (int) (($row->metadata_json ?? [])['reusable_artifact_version_id'] ?? 0) === (int) $target->id);
            if ($runtimeVersions->count() > 1) {
                throw new InvalidArgumentException('Pinned Screener artifact version must have exactly one matching Portfolio runtime version. Rebind the exact Screener version before upgrading this Strategy.');
            }
            if ($runtimeVersions->isEmpty()) {
                if ($target->status !== ReusableArtifactVersion::STATUS_PUBLISHED
                    || $target->artifact?->artifact_type !== ArtifactType::SCREENER
                    || (int) $target->artifact_id !== (int) $local->reusable_artifact_id) {
                    throw new InvalidArgumentException('Pinned Screener dependency must resolve to its exact published artifact version.');
                }
                $targetDefinition = is_array($target->content_json['definition'] ?? null)
                    ? $target->content_json['definition']
                    : [];
                $targetDefinition = $this->screenerValidator->validate($targetDefinition);
                $scopeEvidence = $this->screenerScopeEvidence($profile, $target);
                $runtimeVersion = $this->screenerVersioning->captureArtifactDependencyVersion(
                    $local,
                    $target,
                    $targetDefinition,
                    $scopeEvidence,
                );
            } else {
                $runtimeVersion = $runtimeVersions->sole();
            }
            $source['screener_id'] = (int) $local->id;
            $source['screener_version_id'] = (int) $runtimeVersion->id;
            return $source;
        };

        if (isset($definition['eligibility_sources']) && is_array($definition['eligibility_sources'])) {
            $sourceIndex = 0;
            $definition['eligibility_sources'] = array_map(
                function ($source) use (&$sourceIndex, $legacyEligibility, $pinSource) {
                    $legacyOnly = $legacyEligibility[$sourceIndex] ?? false;
                    if (! is_array($source)) {
                        return $source;
                    }
                    $sourceIndex++;
                    return $pinSource($source, $legacyOnly, true);
                },
                $definition['eligibility_sources'],
            );
        }
        if (isset($definition['exit_strategy']['rules']) && is_array($definition['exit_strategy']['rules'])) {
            foreach ($definition['exit_strategy']['rules'] as $index => $rule) {
                if (is_array($rule) && ($rule['key'] ?? '') === 'screener_exit' && ($rule['enabled'] ?? false)) {
                    $definition['exit_strategy']['rules'][$index] = $pinSource($rule, $legacyExit);
                }
            }
        }

        return $definition;
    }

    /** @return array{scope:string,watchlist_id:?int,index_symbol:?string} */
    private function screenerScopeEvidence(PortfolioProfile $profile, ReusableArtifactVersion $version): array
    {
        $metadata = is_array($version->content_json['metadata'] ?? null) ? $version->content_json['metadata'] : [];
        $settings = is_array($metadata['suggested_binding_settings'] ?? null) ? $metadata['suggested_binding_settings'] : [];
        $universe = $metadata['universe'] ?? null;
        $settingScope = $settings['scope'] ?? null;
        $known = [...ScreenerCatalog::SCOPES, 'all', 'all_active_equities', 'portfolio', 'holding'];
        if (($universe !== null && (! is_string($universe) || ! in_array($universe, $known, true)))
            || ($settingScope !== null && (! is_string($settingScope) || ! in_array($settingScope, $known, true)))) {
            throw new InvalidArgumentException('Pinned Screener dependency has invalid immutable universe evidence.');
        }
        $universeScope = is_string($universe) ? ScreenerCatalog::normalizeUniverseScope($universe) : null;
        $settingsScope = is_string($settingScope) ? ScreenerCatalog::normalizeUniverseScope($settingScope) : null;
        if ($universeScope !== null && $settingsScope !== null && $universeScope !== $settingsScope) {
            throw new InvalidArgumentException('Pinned Screener dependency has conflicting immutable universe evidence.');
        }
        $scope = $settingsScope ?? $universeScope;
        if ($scope === null) {
            throw new InvalidArgumentException('Pinned Screener dependency is missing immutable universe evidence.');
        }

        $watchlistId = $scope === 'watchlist' ? (int) ($settings['watchlist_id'] ?? 0) : 0;
        $indexSymbol = $scope === 'index' ? strtoupper(trim((string) ($settings['index_symbol'] ?? ''))) : '';
        if ($scope === 'watchlist' && ($watchlistId < 1 || ! Watchlist::query()->whereKey($watchlistId)->where('profile_id', $profile->id)->exists())) {
            // Watchlist IDs are Portfolio-local and cannot be inferred from the current Screener row.
            throw new InvalidArgumentException('Pinned watchlist Screener dependency has no unambiguous Portfolio-local watchlist mapping.');
        }
        if ($scope === 'index' && $indexSymbol === '') {
            throw new InvalidArgumentException('Pinned index Screener dependency is missing its immutable index symbol.');
        }

        return ['scope' => $scope, 'watchlist_id' => $scope === 'watchlist' ? $watchlistId : null, 'index_symbol' => $scope === 'index' ? $indexSymbol : null];
    }

    /** @param array<string,mixed> $content @param array<string,mixed> $definition @param array<string,mixed> $settings */
    private function syncScreener(
        PortfolioProfile $profile,
        ArtifactBinding $binding,
        ReusableArtifactVersion $version,
        array $content,
        array $definition,
        array $settings,
    ): void {
        $definition = $this->screenerValidator->validate($definition);
        $screener = Screener::query()
            ->where('profile_id', $profile->id)
            ->where('reusable_artifact_id', $binding->artifact_id)
            ->first();
        $metadata = is_array($content['metadata'] ?? null) ? $content['metadata'] : [];
        if (! $screener) {
            $universe = (string) ($settings['scope'] ?? $metadata['universe'] ?? 'all_equities');
            $scope = ScreenerCatalog::normalizeUniverseScope($universe);
            [$watchlistId, $indexSymbol] = $this->screenerScopeSettings($profile, $scope, $settings);
            $screener = Screener::query()->create([
                'profile_id' => $profile->id,
                'name' => $this->uniqueName(Screener::query()->where('profile_id', $profile->id), (string) ($content['name'] ?? $binding->artifact->name)),
                'slug' => $this->uniqueSlug(Screener::query()->where('profile_id', $profile->id), (string) ($content['slug'] ?? $binding->artifact->slug)),
                'artifact_version' => 1,
                'definition_hash' => $version->definition_hash,
                'description' => (string) ($metadata['description'] ?? ''),
                'intent' => (string) ($metadata['intent'] ?? ''),
                'summary' => (string) ($metadata['summary'] ?? ''),
                'tags_json' => is_array($metadata['tags'] ?? null) ? $metadata['tags'] : [],
                'artifact_status' => ArtifactStatus::ACTIVE,
                'scope' => $scope,
                'watchlist_id' => $watchlistId,
                'index_symbol' => $indexSymbol,
                'definition_json' => $definition,
                'telegram_enabled' => false,
                'is_enabled' => false,
                'is_factory' => $binding->artifact->origin === ArtifactOrigin::FACTORY,
                'factory_key' => $metadata['factory_key'] ?? null,
                'reusable_artifact_id' => $binding->artifact_id,
            ]);
        }
        $universe = (string) ($settings['scope'] ?? $metadata['universe'] ?? $screener->scope);
        $scope = ScreenerCatalog::normalizeUniverseScope($universe);
        [$watchlistId, $indexSymbol] = $this->screenerScopeSettings($profile, $scope, $settings, $screener);
        $screener->forceFill([
            'definition_json' => $definition,
            'definition_hash' => $version->definition_hash,
            'is_enabled' => $binding->status === ArtifactBinding::STATUS_ENABLED,
            'scope' => $scope,
            'watchlist_id' => $watchlistId,
            'index_symbol' => $indexSymbol,
            'schedule_enabled' => (bool) ($settings['schedule_enabled'] ?? $screener->schedule_enabled ?? false),
            'schedule_time' => $settings['schedule_time'] ?? $screener->schedule_time,
            'schedule_days' => is_array($settings['schedule_days'] ?? null) ? $settings['schedule_days'] : ($screener->schedule_days ?? []),
            'telegram_enabled' => (bool) ($settings['telegram_enabled'] ?? $screener->telegram_enabled ?? false),
        ])->save();

        // A binding revision is the explicit adoption point. Scope/selector
        // changes are semantic even when the artifact definition is unchanged.
        $this->screenerVersioning->captureArtifactBindingVersion(new ScreenerRuntimeSelection(
            $screener, $version, $binding->activeRevision, $definition,
        ));
    }

    /** @param array<string,mixed> $settings @return array{0:?int,1:?string} */
    private function screenerScopeSettings(
        PortfolioProfile $profile,
        string $scope,
        array $settings,
        ?Screener $existing = null,
    ): array {
        if ($scope === 'watchlist') {
            $watchlistId = (int) ($settings['watchlist_id'] ?? $existing?->watchlist_id ?? 0);
            if ($watchlistId < 1 || ! Watchlist::query()->whereKey($watchlistId)->where('profile_id', $profile->id)->exists()) {
                throw new InvalidArgumentException('Watchlist Screener bindings require a watchlist_id owned by this Portfolio.');
            }

            return [$watchlistId, null];
        }
        if ($scope === 'index') {
            $indexSymbol = strtoupper(trim((string) ($settings['index_symbol'] ?? $existing?->index_symbol ?? '')));
            if ($indexSymbol === '') {
                throw new InvalidArgumentException('Index Screener bindings require an index_symbol.');
            }

            return [null, $indexSymbol];
        }

        return [null, null];
    }

    private function uniqueName($query, string $desired): string
    {
        $base = trim($desired) !== '' ? trim($desired) : 'Artifact';
        $candidate = $base;
        $suffix = 2;
        while ((clone $query)->where('name', $candidate)->exists()) {
            $candidate = $base.' ('.$suffix++.')';
        }

        return $candidate;
    }

    private function uniqueSlug($query, string $desired): string
    {
        $base = Str::slug($desired, '_') ?: 'artifact';
        $candidate = $base;
        $suffix = 2;
        while ((clone $query)->where('slug', $candidate)->exists()) {
            $candidate = $base.'_'.$suffix++;
        }

        return $candidate;
    }
}
