<?php

namespace App\Services;

use App\Engines\Strategy\ExitStrategyEvaluator;
use App\Engines\Strategy\FactoryMomentumStrategy;
use App\Engines\Strategy\MinerviniTrendTemplateScreener;
use App\Engines\Strategy\SupportedIndicators;
use App\Models\PortfolioProfile;
use App\Models\Screener;
use App\Models\TradingStrategy;
use App\Models\TradingStrategyVersion;
use App\Services\Artifacts\DefinitionHasher;
use App\Services\Indicators\IndicatorRegistry;
use App\Services\Strategy\StrategyReadinessService;
use App\Services\Strategy\StrategyRegistrySupport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Strategy Configuration (SD-027 / SD-028 / SD-030).
 * A portfolio may have multiple enabled (STATUS_ACTIVE) strategies (V3 identity).
 * GET /strategy without strategy_id still returns one editor strategy (first enabled, or factory seed).
 * Scoring + portfolio rules; eligibility via Screeners (not duplicated conditions).
 */
class StrategyConfigurationService
{
    public function __construct(
        protected StrategyEligibilityService $eligibility,
        protected IndicatorRegistry $indicatorRegistry,
        protected StrategyRegistrySupport $strategySupport,
        protected StrategyReadinessService $readiness,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function defaultConfig(): array
    {
        return FactoryMomentumStrategy::config();
    }

    /**
     * Return the enabled strategy version, or seed only an uninitialized profile.
     */
    public function ensureActive(PortfolioProfile $profile): TradingStrategyVersion
    {
        $strategy = TradingStrategy::query()
            ->where('profile_id', $profile->id)
            ->where('status', TradingStrategy::STATUS_ACTIVE)
            ->orderBy('id')
            ->with('activeVersion')
            ->first();

        if ($strategy?->activeVersion) {
            return $strategy->activeVersion;
        }

        return DB::transaction(function () use ($profile) {
            $existing = TradingStrategy::query()
                ->where('profile_id', $profile->id)
                ->where('status', TradingStrategy::STATUS_ACTIVE)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($existing?->active_version_id) {
                $ver = TradingStrategyVersion::query()->find($existing->active_version_id);
                if ($ver) {
                    return $ver;
                }
            }

            $anyStrategy = TradingStrategy::query()->where('profile_id', $profile->id)->orderBy('id')->first();
            if ($anyStrategy) {
                $version = $anyStrategy->activeVersion
                    ?? TradingStrategyVersion::query()->where('strategy_id', $anyStrategy->id)->orderByDesc('id')->first();
                if ($version) {
                    return $version;
                }

                throw ValidationException::withMessages([
                    'strategy_id' => ['No enabled strategy is available. Select and enable a strategy before running the decision pipeline.'],
                ]);
            }

            return $this->seedFactoryStrategy($profile)->activeVersion;
        });
    }

    /**
     * Create the default Momentum / Minervini strategy (idempotent per profile).
     * Editable in place — not protected after seed.
     */
    public function seedFactoryStrategy(PortfolioProfile $profile): TradingStrategy
    {
        return DB::transaction(function () use ($profile) {
            $factory = TradingStrategy::query()
                ->where('profile_id', $profile->id)
                ->where('factory_key', FactoryMomentumStrategy::FACTORY_KEY)
                ->lockForUpdate()
                ->first();

            if ($factory?->active_version_id) {
                $ver = TradingStrategyVersion::query()->find($factory->active_version_id);
                if ($ver) {
                    if ($factory->status !== TradingStrategy::STATUS_ACTIVE) {
                        $factory->forceFill(['status' => TradingStrategy::STATUS_ACTIVE])->save();
                    }
                    $this->ensureEligibilityLinked($profile, $ver);

                    return $factory->fresh(['activeVersion']);
                }
            }

            if (! $factory) {
                $factory = TradingStrategy::query()->create([
                    'profile_id' => $profile->id,
                    'name' => FactoryMomentumStrategy::NAME,
                    'description' => FactoryMomentumStrategy::DESCRIPTION,
                    'status' => TradingStrategy::STATUS_ACTIVE,
                    'allocation_pct' => 100,
                    'is_factory' => true,
                    'factory_key' => FactoryMomentumStrategy::FACTORY_KEY,
                    'slug' => 'momentum_strategy',
                    'intent' => 'Trade stage-2 trend names with momentum-weighted scoring and explicit exits.',
                    'summary' => 'Eligibility via Minervini Trend Template Screener reference. Scoring uses Registry composites.',
                    'tags_json' => ['momentum', 'minervini', 'factory'],
                    'duplicated_from_id' => null,
                ]);
            } else {
                $factory->forceFill([
                    'name' => FactoryMomentumStrategy::NAME,
                    'description' => FactoryMomentumStrategy::DESCRIPTION,
                    'status' => TradingStrategy::STATUS_ACTIVE,
                    'allocation_pct' => $factory->allocation_pct ?: 100,
                    'is_factory' => true,
                    'slug' => $factory->slug ?: 'momentum_strategy',
                    'intent' => $factory->intent ?: 'Trade stage-2 trend names with momentum-weighted scoring and explicit exits.',
                    'summary' => $factory->summary ?: 'Eligibility via Minervini Trend Template Screener reference. Scoring uses Registry composites.',
                    'tags_json' => $factory->tags_json ?: ['momentum', 'minervini', 'factory'],
                ])->save();
            }

            $minervini = $this->eligibility->ensureMinerviniScreener($profile);
            $config = $this->normalizeConfig($this->defaultConfig());
            $config['eligibility_sources'] = [
                [
                    'screener_id' => $minervini->id,
                    'screener_name' => $minervini->name,
                    'factory_key' => MinerviniTrendTemplateScreener::FACTORY_KEY,
                    'screener_factory_key' => MinerviniTrendTemplateScreener::FACTORY_KEY,
                    'screener_slug' => $minervini->slug ?: MinerviniTrendTemplateScreener::FACTORY_KEY,
                    'enabled' => true,
                    'priority' => 1,
                    'display_order' => 0,
                ],
            ];
            $this->validateConfig($config);

            $version = TradingStrategyVersion::query()->create([
                'strategy_id' => $factory->id,
                'version' => 1,
                'version_label' => FactoryMomentumStrategy::VERSION_LABEL,
                'config_json' => $config,
                'status' => TradingStrategyVersion::STATUS_ACTIVE,
                'change_notes' => 'Default Momentum Strategy — eligibility: Minervini Trend Template',
                'activated_at' => now(),
            ]);

            $this->eligibility->syncStrategyScreeners($version, $config['eligibility_sources']);

            $factory->forceFill([
                'active_version_id' => $version->id,
            ])->save();

            return $factory->fresh(['activeVersion']);
        });
    }

    public function getActiveStrategy(PortfolioProfile $profile, ?int $strategyId = null): array
    {
        $version = $this->resolveEditorVersion($profile, $strategyId);
        // Resolve the owning strategy from the immutable FK and active
        // portfolio, rather than relying on a possibly stale relationship
        // instance returned by the selected version.
        $strategy = TradingStrategy::query()
            ->where('profile_id', $profile->id)
            ->whereKey($version->strategy_id)
            ->firstOrFail();

        return $this->serializeStrategy($strategy, $version);
    }

    /**
     * V8 FEAT-064: create an account-owned Strategy row (not Artifact Library) from the factory template.
     *
     * @return array<string, mixed>
     */
    public function createInvestorStrategy(PortfolioProfile $profile, string $name, ?string $description = null): array
    {
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => ['Strategy name is required.'],
            ]);
        }

        $description = trim((string) ($description ?? ''));
        $slug = $this->strategySupport->uniqueSlug($profile, $this->strategySupport->slugify($name, null));
        $config = $this->normalizeConfig($this->defaultConfig());
        $config['eligibility_sources'] = [];

        return DB::transaction(function () use ($profile, $name, $description, $slug, $config) {
            $strategy = TradingStrategy::query()->create([
                'profile_id' => $profile->id,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'status' => TradingStrategy::STATUS_DRAFT,
                'allocation_pct' => 0,
                'is_factory' => false,
                'factory_key' => null,
                'duplicated_from_id' => null,
                'reusable_artifact_id' => null,
            ]);

            $version = TradingStrategyVersion::query()->create([
                'strategy_id' => $strategy->id,
                'version' => 1,
                'version_label' => '1.0',
                'config_json' => $config,
                'status' => TradingStrategyVersion::STATUS_DRAFT,
                'change_notes' => 'Created from Strategy page',
            ]);

            $strategy->forceFill(['active_version_id' => $version->id])->save();

            return $this->serializeStrategy($strategy->fresh(['reusableArtifact']), $version);
        });
    }

    /**
     * V8 FEAT-064: persist validated registry envelope as account-owned Strategy + draft version.
     *
     * @param  array<string, mixed>  $envelope
     * @param  array<string, mixed>  $config  Normalized strategy config (post eligibility resolution).
     * @return array<string, mixed>
     */
    public function createInvestorStrategyFromEnvelope(PortfolioProfile $profile, array $envelope, array $config): array
    {
        $meta = is_array($envelope['metadata'] ?? null) ? $envelope['metadata'] : [];
        $name = trim((string) ($envelope['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => ['Strategy name is required.'],
            ]);
        }

        $this->validateConfig($config);

        $slugRaw = trim((string) ($envelope['slug'] ?? ''));
        $slug = $slugRaw !== ''
            ? $this->strategySupport->uniqueSlug($profile, $slugRaw)
            : $this->strategySupport->uniqueSlug($profile, $this->strategySupport->slugify($name, null));

        $description = trim((string) ($meta['description'] ?? ''));
        $intent = trim((string) ($meta['intent'] ?? ''));
        $summary = trim((string) ($meta['summary'] ?? ''));
        $tags = is_array($meta['tags'] ?? null) ? array_values($meta['tags']) : [];
        $hash = $this->strategySupport->hashDefinition($config);

        return DB::transaction(function () use ($profile, $name, $slug, $description, $intent, $summary, $tags, $config, $hash) {
            $strategy = TradingStrategy::query()->create([
                'profile_id' => $profile->id,
                'name' => $name,
                'slug' => $slug,
                'description' => $description !== '' ? $description : null,
                'intent' => $intent !== '' ? $intent : null,
                'summary' => $summary !== '' ? $summary : null,
                'tags_json' => $tags,
                'definition_hash' => $hash,
                'status' => TradingStrategy::STATUS_DRAFT,
                'allocation_pct' => 0,
                'is_factory' => false,
                'factory_key' => null,
                'duplicated_from_id' => null,
                'reusable_artifact_id' => null,
            ]);

            $version = TradingStrategyVersion::query()->create([
                'strategy_id' => $strategy->id,
                'version' => 1,
                'version_label' => '1.0',
                'config_json' => $config,
                'definition_hash' => $hash,
                'status' => TradingStrategyVersion::STATUS_DRAFT,
                'change_notes' => 'Imported trading artifact envelope',
            ]);

            $this->eligibility->syncStrategyScreeners($version, $config['eligibility_sources'] ?? []);

            $strategy->forceFill(['active_version_id' => $version->id])->save();

            return $this->serializeStrategy($strategy->fresh(['reusableArtifact']), $version);
        });
    }

    /**
     * Editor strategy: optional strategy_id (UI selection), else first enabled, else factory seed.
     * This is not an exclusive-active domain rule.
     */
    public function resolveEditorVersion(PortfolioProfile $profile, ?int $strategyId = null): TradingStrategyVersion
    {
        if ($strategyId !== null && $strategyId > 0) {
            $strategy = TradingStrategy::query()
                ->where('profile_id', $profile->id)
                ->where('id', $strategyId)
                ->with('activeVersion')
                ->first();
            if (! $strategy?->activeVersion) {
                throw ValidationException::withMessages([
                    'strategy_id' => ['Unknown strategy for this portfolio.'],
                ]);
            }

            return $strategy->activeVersion;
        }

        $enabled = TradingStrategy::query()->where('profile_id', $profile->id)
            ->where('status', TradingStrategy::STATUS_ACTIVE)->with('activeVersion')->orderBy('id')->first();
        if ($enabled?->activeVersion) {
            return $enabled->activeVersion;
        }
        $available = TradingStrategy::query()->where('profile_id', $profile->id)
            ->where('status', '!=', TradingStrategy::STATUS_ARCHIVED)->with('activeVersion')->orderBy('id')->first();
        if ($available?->activeVersion) {
            return $available->activeVersion;
        }

        return $this->ensureActive($profile);
    }

    /**
     * Update a strategy in place (no version fork, no duplicate).
     *
     * @param  array<string, mixed>  $config
     */
    public function updateActiveConfig(
        PortfolioProfile $profile,
        array $config,
        ?string $name = null,
        ?string $description = null,
        ?string $changeNotes = null,
        ?int $strategyId = null,
    ): array {
        $normalized = $this->normalizeConfig($config);
        $this->validateConfig($normalized);
        $version = $this->resolveEditorVersion($profile, $strategyId);
        $strategy = TradingStrategy::query()->findOrFail($version->strategy_id);
        if ($strategy->reusable_artifact_id !== null) {
            throw ValidationException::withMessages([
                'artifact' => ['This Strategy is managed by the Artifact Library. Create or edit a Draft there, then publish and explicitly upgrade its Portfolio binding.'],
            ]);
        }

        return DB::transaction(function () use ($strategy, $version, $normalized, $name, $description, $changeNotes) {
            $lockedStrategy = TradingStrategy::query()->whereKey($strategy->id)->lockForUpdate()->firstOrFail();
            $lockedVersion = TradingStrategyVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();

            if ($lockedStrategy->isReadOnly()) {
                throw ValidationException::withMessages([
                    'strategy_id' => ['Archived strategies are read-only. Restore this strategy before editing it.'],
                ]);
            }

            $configChanged = $this->configHash($lockedVersion->config_json ?? []) !== $this->configHash($normalized);
            // A legacy lineage-only dependency must be adopted through a new
            // immutable Strategy version even if the editor fields are unchanged.
            $dependenciesUnresolved = $this->eligibility->unresolvedPinnedScreeners($normalized, $lockedVersion) !== [];
            $trimmedName = $name !== null ? trim($name) : null;
            $nameChanged = $trimmedName !== null && $trimmedName !== '' && $trimmedName !== $lockedStrategy->name;
            $descriptionChanged = $description !== null && $description !== $lockedStrategy->description;

            if (! $configChanged && ! $dependenciesUnresolved && ! $nameChanged && ! $descriptionChanged) {
                return $this->serializeStrategy($lockedStrategy, $lockedVersion);
            }

            if (! $configChanged && ! $dependenciesUnresolved) {
                $lockedStrategy->forceFill([
                    'name' => $nameChanged ? $trimmedName : $lockedStrategy->name,
                    'description' => $descriptionChanged ? $description : $lockedStrategy->description,
                ])->save();

                return $this->serializeStrategy($lockedStrategy->fresh(), $lockedVersion);
            }

            if ($lockedVersion->status !== TradingStrategyVersion::STATUS_SUPERSEDED) {
                $lockedVersion->forceFill(['status' => TradingStrategyVersion::STATUS_SUPERSEDED])->save();
            }

            $nextVersionNumber = ((int) $lockedStrategy->versions()->max('version')) + 1;
            $newVersion = TradingStrategyVersion::query()->create([
                'strategy_id' => $lockedStrategy->id,
                'version' => $nextVersionNumber,
                'version_label' => $nextVersionNumber.'.0',
                'config_json' => $normalized,
                'definition_hash' => $this->configHash($normalized),
                'status' => TradingStrategyVersion::STATUS_ACTIVE,
                'change_notes' => $changeNotes ?? 'Strategy saved',
                'activated_at' => now(),
            ]);

            $lockedStrategy->forceFill([
                'name' => $nameChanged ? $trimmedName : $lockedStrategy->name,
                'description' => $descriptionChanged ? $description : $lockedStrategy->description,
                'status' => $lockedStrategy->status,
                'active_version_id' => $newVersion->id,
                'definition_hash' => $newVersion->definition_hash,
                'is_factory' => false,
            ])->save();

            $this->eligibility->syncStrategyScreeners($newVersion, $normalized['eligibility_sources'] ?? []);

            return $this->serializeStrategy($lockedStrategy->fresh(['reusableArtifact']), $newVersion);
        });
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function configHash(array $config): string
    {
        return DefinitionHasher::hash($this->normalizeConfig($config));
    }

    /**
     * @param  array<string, float|int|null>  $indicatorScores
     * @param  array<string, mixed>  $config
     * @return array{
     *     overall_score: float,
     *     breakdown: list<array<string, mixed>>,
     *     enabled_factor_count: int,
     *     enabled_indicator_count: int
     * }
     */
    public function score(array $indicatorScores, array $config): array
    {
        $config = $this->normalizeConfig($config);
        $scores = SupportedIndicators::canonicalizeScoreMap($indicatorScores);
        $indicators = $config['indicators'] ?? [];
        $breakdown = [];
        $totalWeight = 0.0;
        $earned = 0.0;
        $enabled = 0;

        foreach ($indicators as $indicator) {
            if (! ($indicator['enabled'] ?? false)) {
                continue;
            }
            $enabled++;
            $key = (string) ($indicator['key'] ?? '');
            $weight = (float) ($indicator['weight'] ?? 0);
            if ($weight <= 0 || $key === '' || ! SupportedIndicators::isSupported($key)) {
                continue;
            }
            $totalWeight += $weight;
            $raw = $scores[$key] ?? null;
            $value = is_numeric($raw) ? (float) $raw : null;
            $gated = false;

            if ($value === null) {
                $contribution = 0.0;
                $gated = true;
            } else {
                $min = isset($indicator['minimum']) && $indicator['minimum'] !== null && $indicator['minimum'] !== ''
                    ? (float) $indicator['minimum'] : null;
                $max = isset($indicator['maximum']) && $indicator['maximum'] !== null && $indicator['maximum'] !== ''
                    ? (float) $indicator['maximum'] : null;

                if ($min !== null && $value < $min) {
                    $contribution = 0.0;
                    $gated = true;
                } elseif ($max !== null && $value > $max) {
                    $contribution = 0.0;
                    $gated = true;
                } else {
                    $normalized = max(0.0, min(100.0, $value)) / 100.0;
                    if ($key === SupportedIndicators::RISK_SCORE && $max !== null && $max > 0) {
                        $normalized = max(0.0, min(1.0, 1.0 - ($value / 100.0)));
                    }
                    $contribution = round($normalized * $weight, 4);
                }
            }

            $earned += $contribution;
            $breakdown[] = [
                'key' => $key,
                'category' => (string) ($indicator['category'] ?? ''),
                'display_name' => (string) ($indicator['display_name'] ?? $key),
                'weight' => $weight,
                'value' => $value,
                'contribution' => $contribution,
                'max_contribution' => $weight,
                'gated' => $gated,
            ];
        }

        $overall = $totalWeight > 0
            ? round(($earned / $totalWeight) * 100.0, 4)
            : 0.0;

        return [
            'overall_score' => max(0.0, min(100.0, $overall)),
            'breakdown' => $breakdown,
            'enabled_factor_count' => $enabled,
            'enabled_indicator_count' => $enabled,
        ];
    }

    public function allocationPctForScore(float $score, array $config): float
    {
        $bands = $config['capital_allocation']['score_bands'] ?? [];
        $default = (float) ($config['portfolio_rules']['default_position_size_pct'] ?? 5);

        foreach ($bands as $band) {
            $min = (float) ($band['min'] ?? 0);
            $max = (float) ($band['max'] ?? 100);
            if ($score >= $min && $score < $max) {
                return (float) ($band['allocation_pct'] ?? $default);
            }
            if ($score >= $min && $score <= $max && $max >= 100) {
                return (float) ($band['allocation_pct'] ?? $default);
            }
        }

        return $default;
    }

    /**
     * Enabled indicator weight total (for UI / validation messages).
     *
     * @param  array<string, mixed>  $config
     */
    public function enabledWeightTotal(array $config): float
    {
        $sum = 0.0;
        foreach ($config['indicators'] ?? [] as $indicator) {
            if ($indicator['enabled'] ?? false) {
                $sum += (float) ($indicator['weight'] ?? 0);
            }
        }

        return round($sum, 4);
    }

    /**
     * Merge incoming config onto factory defaults; drop unknown indicator keys.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function normalizeConfig(array $config): array
    {
        $base = $this->defaultConfig();
        $incomingList = $config['indicators'] ?? $config['scoring_model'] ?? $config['factors'] ?? [];
        $byKey = [];
        if (is_array($incomingList)) {
            foreach ($incomingList as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $key = SupportedIndicators::canonicalizeKey((string) ($row['key'] ?? ''));
                if (! SupportedIndicators::isSupported($key)) {
                    continue;
                }
                $byKey[$key] = $row;
            }
        }

        $baseByKey = [];
        foreach ($base['indicators'] as $row) {
            $baseByKey[$row['key']] = $row;
        }

        $indicators = [];
        foreach (SupportedIndicators::definitions() as $def) {
            $key = $def['key'];
            $row = $byKey[$key] ?? [];
            $factoryRow = $baseByKey[$key] ?? [];
            $params = is_array($row['parameters'] ?? null) ? $row['parameters'] : [];
            $defaultParams = [];
            foreach ($def['parameters'] as $paramKey => $meta) {
                $defaultParams[$paramKey] = $params[$paramKey]
                    ?? ($factoryRow['parameters'][$paramKey] ?? $meta['default']);
            }

            $requestedVersion = isset($row['indicator_version']) ? (string) $row['indicator_version'] : null;
            if ($requestedVersion !== null && $this->indicatorRegistry->findVersion($key, $requestedVersion) === null) {
                throw new InvalidArgumentException("Unknown indicator version: {$key}@{$requestedVersion}");
            }
            $indicatorVersion = $requestedVersion ?? $this->indicatorRegistry->get($key)->version;

            $indicators[] = [
                'key' => $key,
                'indicator_version' => $indicatorVersion,
                'category' => $def['category'],
                'display_name' => $def['display_name'],
                'description' => $def['description'],
                'enabled' => array_key_exists('enabled', $row)
                    ? (bool) $row['enabled']
                    : (bool) ($factoryRow['enabled'] ?? $def['default_enabled']),
                'weight' => array_key_exists('weight', $row)
                    ? (float) $row['weight']
                    : (float) ($factoryRow['weight'] ?? $def['default_weight']),
                'minimum' => array_key_exists('minimum', $row)
                    ? ($row['minimum'] === null || $row['minimum'] === '' ? null : (float) $row['minimum'])
                    : ($factoryRow['minimum'] ?? $def['default_minimum']),
                'maximum' => array_key_exists('maximum', $row)
                    ? ($row['maximum'] === null || $row['maximum'] === '' ? null : (float) $row['maximum'])
                    : ($factoryRow['maximum'] ?? $def['default_maximum']),
                'supports_maximum' => (bool) $def['supports_maximum'],
                'parameters' => $defaultParams,
            ];
        }

        $eligibility = [];
        $incomingEligibility = $config['eligibility_sources'] ?? null;
        if (is_array($incomingEligibility)) {
            foreach ($incomingEligibility as $i => $src) {
                if (! is_array($src)) {
                    continue;
                }
                $sid = (int) ($src['screener_id'] ?? 0);
                if ($sid < 1) {
                    continue;
                }
                $eligibility[] = [
                    'screener_id' => $sid,
                    'screener_name' => (string) ($src['screener_name'] ?? ''),
                    'factory_key' => $src['factory_key'] ?? $src['screener_factory_key'] ?? null,
                    'screener_factory_key' => $src['screener_factory_key'] ?? $src['factory_key'] ?? null,
                    'screener_slug' => $src['screener_slug'] ?? null,
                    // Artifact projection supplies this exact immutable runtime
                    // version. Dropping it here lets junction sync silently
                    // replace the dependency pin with the Screener's current version.
                    'screener_version_id' => isset($src['screener_version_id'])
                        ? (int) $src['screener_version_id']
                        : null,
                    'enabled' => (bool) ($src['enabled'] ?? true),
                    'priority' => (int) ($src['priority'] ?? ($i + 1)),
                    'display_order' => (int) ($src['display_order'] ?? $i),
                ];
            }
        }

        $exitBase = $base['exit_strategy'] ?? [
            'enabled' => true,
            'mode' => 'any',
            'rules' => ExitStrategyEvaluator::defaultRules(),
        ];
        $exitIncoming = is_array($config['exit_strategy'] ?? null) ? $config['exit_strategy'] : [];
        $exitRules = is_array($exitIncoming['rules'] ?? null)
            ? $exitIncoming['rules']
            : ($exitBase['rules'] ?? ExitStrategyEvaluator::defaultRules());
        $exitRules = ExitStrategyEvaluator::mergeWithDefaults(is_array($exitRules) ? $exitRules : []);

        $indicators = $this->redistributeEnabledWeights($indicators);

        return [
            'eligibility_sources' => $eligibility,
            'indicators' => $indicators,
            'scoring_model' => $indicators,
            'thresholds' => array_merge($base['thresholds'], is_array($config['thresholds'] ?? null) ? $config['thresholds'] : []),
            'portfolio_rules' => array_merge($base['portfolio_rules'], is_array($config['portfolio_rules'] ?? null) ? $config['portfolio_rules'] : []),
            'capital_allocation' => array_replace_recursive(
                $base['capital_allocation'],
                is_array($config['capital_allocation'] ?? null) ? $config['capital_allocation'] : []
            ),
            'cash_rules' => array_merge(
                $base['cash_rules'] ?? [],
                is_array($config['cash_rules'] ?? null) ? $config['cash_rules'] : []
            ),
            'exit_strategy' => [
                'enabled' => array_key_exists('enabled', $exitIncoming)
                    ? (bool) $exitIncoming['enabled']
                    : (bool) ($exitBase['enabled'] ?? true),
                'mode' => (string) ($exitIncoming['mode'] ?? $exitBase['mode'] ?? 'any'),
                'rules' => $exitRules,
            ],
            'market_gates' => array_merge(
                $base['market_gates'] ?? [
                    'enabled' => false,
                    'min_sentiment' => 45,
                    'allowed_phases' => [],
                    'max_risk_raw' => 70,
                ],
                is_array($config['market_gates'] ?? null) ? $config['market_gates'] : []
            ),
            'recommendation_behaviour' => array_merge(
                $base['recommendation_behaviour'],
                is_array($config['recommendation_behaviour'] ?? null) ? $config['recommendation_behaviour'] : []
            ),
            'risk' => array_merge($base['risk'], is_array($config['risk'] ?? null) ? $config['risk'] : []),
            'recommended_minimum_holdings' => array_key_exists('recommended_minimum_holdings', $config)
                ? $config['recommended_minimum_holdings']
                : ($base['recommended_minimum_holdings'] ?? null),
        ];
    }

    /**
     * Backfill Minervini eligibility on older factory versions (SD-030 migration).
     */
    protected function ensureEligibilityLinked(PortfolioProfile $profile, TradingStrategyVersion $version): void
    {
        $config = is_array($version->config_json) ? $version->config_json : [];
        $sources = $config['eligibility_sources'] ?? [];
        if (is_array($sources) && $sources !== []) {
            $this->eligibility->syncStrategyScreeners($version, $sources);

            return;
        }

        $minervini = $this->eligibility->ensureMinerviniScreener($profile);
        $sources = [
            [
                'screener_id' => $minervini->id,
                'screener_name' => $minervini->name,
                'factory_key' => MinerviniTrendTemplateScreener::FACTORY_KEY,
                'screener_factory_key' => MinerviniTrendTemplateScreener::FACTORY_KEY,
                'screener_slug' => $minervini->slug ?: MinerviniTrendTemplateScreener::FACTORY_KEY,
                'enabled' => true,
                'priority' => 1,
                'display_order' => 0,
            ],
        ];
        $config = $this->normalizeConfig(array_merge($config, ['eligibility_sources' => $sources]));
        $version->forceFill(['config_json' => $config])->save();
        $this->eligibility->syncStrategyScreeners($version, $sources);

        $strategy = TradingStrategy::query()->find($version->strategy_id);
        if ($strategy && ($strategy->slug === null || $strategy->slug === '')) {
            $strategy->forceFill([
                'slug' => $strategy->factory_key === FactoryMomentumStrategy::FACTORY_KEY
                    ? 'momentum_strategy'
                    : ('strategy_'.$strategy->id),
            ])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function validateConfig(array $config): void
    {
        $indicators = $config['indicators'] ?? null;
        if (! is_array($indicators) || $indicators === []) {
            throw ValidationException::withMessages(['indicators' => ['Indicator configuration is required.']]);
        }

        $weightSum = 0.0;
        $enabled = [];
        $seen = [];
        foreach ($indicators as $i => $indicator) {
            $key = (string) ($indicator['key'] ?? '');
            if (! SupportedIndicators::isSupported($key)) {
                throw ValidationException::withMessages(["indicators.$i.key" => ["Unsupported indicator: {$key}"]]);
            }
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["indicators.$i.key" => ['Duplicate indicator key.']]);
            }
            $seen[$key] = true;
            if ($indicator['enabled'] ?? false) {
                $w = (float) ($indicator['weight'] ?? 0);
                if ($w < 0) {
                    throw ValidationException::withMessages(["indicators.$i.weight" => ['Weight cannot be negative.']]);
                }
                $weightSum += $w;
                $enabled[] = [
                    'key' => $key,
                    'display_name' => (string) ($indicator['display_name'] ?? $key),
                    'weight' => $w,
                ];
            }
        }

        foreach (SupportedIndicators::keys() as $requiredKey) {
            if (! isset($seen[$requiredKey])) {
                throw ValidationException::withMessages(['indicators' => ["Missing catalogue indicator: {$requiredKey}"]]);
            }
        }

        if ($weightSum <= 0) {
            throw ValidationException::withMessages(['indicators' => ['At least one enabled indicator must have a positive weight.']]);
        }

        // Persist path always runs redistributeEnabledWeights via normalizeConfig first.
        // Keep a soft check for callers that skip normalizeConfig.
        if (abs($weightSum - 100.0) > 0.01) {
            throw ValidationException::withMessages([
                'indicators' => [
                    "Enabled indicator weights must sum to 100 after normalisation (current total: {$weightSum}). Call normalizeConfig before validateConfig.",
                ],
                'weight_total' => [$weightSum],
            ]);
        }
    }

    /**
     * Scale enabled indicator weights so they sum to exactly 100 (2 d.p., largest-remainder).
     * Disabled rows keep their stored weight unchanged. No-op when already ~100 or sum ≤ 0.
     *
     * @param  list<array<string, mixed>>  $indicators
     * @return list<array<string, mixed>>
     */
    public function redistributeEnabledWeights(array $indicators): array
    {
        $enabledIndexes = [];
        $sum = 0.0;
        foreach ($indicators as $i => $indicator) {
            if (! ($indicator['enabled'] ?? false)) {
                continue;
            }
            $w = max(0.0, (float) ($indicator['weight'] ?? 0));
            $enabledIndexes[] = $i;
            $sum += $w;
        }

        if ($enabledIndexes === [] || $sum <= 0.0) {
            return $indicators;
        }

        if (abs($sum - 100.0) <= 0.01) {
            return $indicators;
        }

        $floors = [];
        $fracs = [];
        foreach ($enabledIndexes as $i) {
            $w = max(0.0, (float) ($indicators[$i]['weight'] ?? 0));
            $scaled = ($w / $sum) * 100.0;
            $floor = floor($scaled * 100) / 100;
            $floors[$i] = $floor;
            $fracs[$i] = $scaled - $floor;
        }

        $floorSum = array_sum($floors);
        $remainderHundredths = (int) round((100.0 - $floorSum) * 100);

        arsort($fracs, SORT_NUMERIC);
        foreach (array_keys($fracs) as $i) {
            if ($remainderHundredths <= 0) {
                break;
            }
            $floors[$i] = round($floors[$i] + 0.01, 2);
            $remainderHundredths--;
        }

        foreach ($floors as $i => $weight) {
            $indicators[$i]['weight'] = $weight;
        }

        return $indicators;
    }

    public function enabledIndicatorCount(array $config): int
    {
        $n = 0;
        foreach ($config['indicators'] ?? $config['factors'] ?? [] as $f) {
            if ($f['enabled'] ?? false) {
                $n++;
            }
        }

        return $n;
    }

    /** @deprecated use enabledIndicatorCount */
    public function enabledFactorCount(array $config): int
    {
        return $this->enabledIndicatorCount($config);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeStrategy(TradingStrategy $strategy, TradingStrategyVersion $version): array
    {
        $config = $this->normalizeConfig($version->config_json ?? []);
        $indicators = $config['indicators'] ?? [];
        $weightTotal = $this->enabledWeightTotal($config);
        $versionLabel = $version->version_label
            ?: ((string) $version->version).(str_contains((string) $version->version, '.') ? '' : '.0');

        $eligibility = [];
        foreach ($config['eligibility_sources'] ?? [] as $src) {
            $screener = Screener::query()->find((int) ($src['screener_id'] ?? 0));
            $eligibility[] = array_merge($src, [
                'screener_name' => $screener?->name ?? ($src['screener_name'] ?? ''),
                'description' => $screener?->description,
                'scope' => $screener?->scope,
                'is_factory_screener' => (bool) ($screener?->is_factory),
                'condition_count' => $this->countScreenerConditions($screener?->definition_json),
            ]);
        }
        $config['eligibility_sources'] = $eligibility;

        $readiness = $this->readiness->assess($strategy, $version);

        return [
            'id' => $strategy->id,
            'name' => $strategy->name,
            'slug' => $strategy->slug,
            'definition_hash' => $strategy->definition_hash ?? $version->definition_hash,
            'description' => $strategy->description,
            'intent' => $strategy->intent,
            'summary' => $strategy->summary,
            'tags' => is_array($strategy->tags_json) ? $strategy->tags_json : [],
            'status' => $strategy->status,
            'archive_reason' => $strategy->archive_reason,
            'archived_at' => $strategy->archived_at?->toIso8601String(),
            'readiness' => $readiness,
            'setup_required' => ! $readiness['ready'],
            'allocation_pct' => $strategy->allocation_pct !== null ? (float) $strategy->allocation_pct : 100.0,
            'recommended_minimum_holdings' => $this->recommendedMinimumHoldingsFromConfig($config),
            'is_factory' => (bool) $strategy->is_factory,
            'is_protected' => false,
            'factory_key' => $strategy->factory_key,
            'duplicated_from_id' => $strategy->duplicated_from_id,
            'reusable_artifact_id' => $strategy->reusable_artifact_id,
            'reusable_artifact_uuid' => $strategy->reusableArtifact?->artifact_uuid,
            'compatibility_read_only' => $strategy->reusable_artifact_id !== null,
            'version' => $version->version,
            'version_label' => $versionLabel,
            'version_id' => $version->id,
            'version_status' => $version->status,
            'change_notes' => $version->change_notes,
            'created_at' => optional($strategy->created_at)?->toIso8601String(),
            'modified_at' => optional($version->updated_at ?? $strategy->updated_at)?->toIso8601String(),
            'activated_at' => optional($version->activated_at)?->toIso8601String(),
            'enabled_indicator_count' => $this->enabledIndicatorCount($config),
            'enabled_factor_count' => $this->enabledIndicatorCount($config),
            'weight_total' => $weightTotal,
            'weights_valid' => abs($weightTotal - 100.0) <= 0.01,
            'catalogue' => SupportedIndicators::byCategory(),
            'config' => $config,
            'eligibility_sources' => $eligibility,
            'indicators' => $indicators,
            'scoring_model' => $indicators,
            'factors' => $indicators,
            'thresholds' => $config['thresholds'] ?? [],
            'portfolio_rules' => $config['portfolio_rules'] ?? [],
            'capital_allocation' => $config['capital_allocation'] ?? [],
            'cash_rules' => $config['cash_rules'] ?? [],
            'exit_strategy' => $config['exit_strategy'] ?? [],
            'market_gates' => $config['market_gates'] ?? [],
            'recommendation_behaviour' => $config['recommendation_behaviour'] ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $definition
     */
    protected function countScreenerConditions(?array $definition): int
    {
        if ($definition === null) {
            return 0;
        }
        $count = 0;
        $walk = function ($node) use (&$walk, &$count): void {
            if (! is_array($node)) {
                return;
            }
            if (($node['type'] ?? '') === 'condition') {
                $count++;

                return;
            }
            foreach ($node['children'] ?? [] as $child) {
                $walk($child);
            }
        };
        $walk($definition['root'] ?? $definition);

        return $count;
    }

    public function summaryCard(PortfolioProfile $profile): array
    {
        $payload = $this->getActiveStrategy($profile);

        return [
            'name' => $payload['name'],
            'version' => $payload['version'],
            'version_label' => $payload['version_label'],
            'is_factory' => $payload['is_factory'],
            'modified_at' => $payload['modified_at'],
            'enabled_factor_count' => $payload['enabled_indicator_count'],
            'enabled_indicator_count' => $payload['enabled_indicator_count'],
            'eligibility_source_count' => count($payload['eligibility_sources'] ?? []),
            'weight_total' => $payload['weight_total'],
            'status' => $payload['status'],
        ];
    }

    /**
     * OD-24 divisor. Unset / 0 remains unresolved — do not invent a default count.
     */
    protected function recommendedMinimumHoldingsFromConfig(array $config): ?int
    {
        $raw = $config['recommended_minimum_holdings']
            ?? ($config['portfolio_rules']['recommended_minimum_holdings'] ?? null);
        if ($raw === null || $raw === '') {
            return null;
        }
        $n = (int) $raw;

        return $n > 0 ? $n : null;
    }
}
