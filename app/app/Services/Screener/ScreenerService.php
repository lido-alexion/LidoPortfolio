<?php

namespace App\Services\Screener;

use App\Models\PortfolioProfile;
use App\Models\Screener;
use App\Models\ScreenerRun;
use App\Models\StrategyScreener;
use App\Models\Watchlist;
use App\Services\Artifacts\ArtifactStatus;
use App\Services\ExternalStockLinkService;
use App\Services\IndexCatalogService;
use App\Services\Indicators\IndicatorRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ScreenerService
{
    private const NAME_ALLOWED_PATTERN = '/^[\pL\pN\s\-\x{2013}\x{2014}\._,\&\(\)\/:\+\#%\'"]+$/u';

    private const DESCRIPTION_ALLOWED_PATTERN = '/^[\pL\pN\s\-\._,\&\(\)\/:\+\#%\'"\?\!]*$/u';

    public function __construct(
        protected ScreenerDefinitionValidator $validator,
        protected ExternalStockLinkService $externalStockLinks,
        protected IndexCatalogService $indexCatalog,
        protected ScreenerVersioningService $versioning,
        protected IndicatorRegistry $indicatorRegistry,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function meta(): array
    {
        $meta = ScreenerCatalog::meta();
        $meta['external_stock_links'] = $this->externalStockLinks->enabledTemplates();
        $meta['indexes'] = $this->constituentCapableIndexes();

        return $meta;
    }

    /**
     * Indexes that can be used as a screener universe (NSE broad/sector with constituents).
     *
     * @return list<array{symbol:string,name:string,exchange:string}>
     */
    public function constituentCapableIndexes(): array
    {
        $out = [];
        foreach ($this->indexCatalog->enabledDefinitions() as $def) {
            if (! $this->indexCatalog->supportsConstituents($def)) {
                continue;
            }
            $out[] = [
                'symbol' => $def['symbol'],
                'name' => $def['name'],
                'exchange' => $def['exchange'],
            ];
        }

        return $out;
    }

    /**
     * @return Collection<int, Screener>
     */
    public function listForProfile(PortfolioProfile $profile): Collection
    {
        return Screener::query()
            ->where('profile_id', $profile->id)
            ->with([
                'watchlist:id,name',
                'runs' => fn ($q) => $q->orderByDesc('id')->limit(1),
            ])
            ->orderBy('name')
            ->get()
            ->map(fn (Screener $s) => $this->format($s));
    }

    /**
     * @return Collection<int, array<string,mixed>>
     */
    public function listSharedForProfile(PortfolioProfile $profile): Collection
    {
        return Screener::query()
            ->sharedVisibleTo($profile)
            ->where('artifact_status', '!=', ArtifactStatus::ARCHIVED)
            ->orderBy('name')
            ->get()
            ->map(fn (Screener $s) => $this->formatShared($s));
    }

    /**
     * Copy a shared screener from another portfolio of the same user into the active portfolio.
     *
     * @return array<string,mixed>
     */
    public function importShared(PortfolioProfile $profile, int $sourceId): array
    {
        $source = Screener::query()
            ->sharedVisibleTo($profile)
            ->where('id', $sourceId)
            ->firstOrFail();

        $scope = $source->scope === 'watchlist' ? 'holdings' : $source->scope;
        $name = $this->uniqueNameForProfile($profile, $source->name);
        $indexSymbol = $scope === 'index' ? $source->index_symbol : null;

        $screener = Screener::query()->create([
            'profile_id' => $profile->id,
            'name' => $name,
            'description' => $source->description,
            'intent' => $source->intent,
            'summary' => $source->summary,
            'tags_json' => $source->tags_json,
            'scope' => $scope,
            'watchlist_id' => null,
            'index_symbol' => $indexSymbol,
            'definition_json' => $source->definition_json,
            'schedule_enabled' => false,
            'schedule_time' => null,
            'schedule_days' => [],
            'telegram_enabled' => false,
            'is_enabled' => true,
            'is_shared' => false,
        ]);

        $screener = $this->versioning->afterCreate($screener, 'Imported from shared screener #'.$sourceId);

        return $this->format($screener->fresh(['watchlist:id,name']));
    }

    public function find(PortfolioProfile $profile, int $id): Screener
    {
        return Screener::query()
            ->where('profile_id', $profile->id)
            ->where('id', $id)
            ->firstOrFail();
    }

    /**
     * @param  array<string,mixed>  $input
     */
    public function create(PortfolioProfile $profile, array $input): array
    {
        $data = $this->normalizeInput($profile, $input, null);
        $screener = Screener::query()->create($data);
        $screener = $this->versioning->afterCreate(
            $screener,
            isset($input['change_notes']) ? (string) $input['change_notes'] : 'Created'
        );

        return $this->format($screener->fresh(['watchlist:id,name']));
    }

    /**
     * @param  array<string,mixed>  $input
     */
    public function update(Screener $screener, array $input): array
    {
        return DB::transaction(function () use ($screener, $input): array {
            $screener = Screener::query()->lockForUpdate()->findOrFail($screener->id);
            $this->assertLegacyMutable($screener);
            if ($screener->artifact_status === ArtifactStatus::ARCHIVED) {
                throw ValidationException::withMessages([
                    'screener' => 'Archived screeners are read-only. Create a new screener to make changes.',
                ]);
            }
            $profile = PortfolioProfile::query()->findOrFail($screener->profile_id);
            $previousHash = $screener->definition_hash;
            $data = $this->normalizeInput($profile, $input, $screener);
            $screener->fill($data);

            // Keep the Screener row lock through both the projection write and
            // version allocation so dependency snapshots cannot claim the same number.
            $screener->save();
            $screener = $this->versioning->afterUpdate(
                $screener->fresh(),
                $previousHash,
                isset($input['change_notes']) ? (string) $input['change_notes'] : null
            );

            return $this->format($screener->fresh(['watchlist:id,name']));
        });
    }

    public function archive(Screener $screener): void
    {
        $this->assertLegacyMutable($screener);

        if ($screener->artifact_status === ArtifactStatus::ARCHIVED) {
            return;
        }

        $hasActiveStrategyDependency = StrategyScreener::query()
            ->where('screener_id', $screener->id)
            ->where('enabled', true)
            ->whereHas('strategyVersion', fn ($query) => $query
                ->where('status', 'active')
                ->whereHas('strategy', fn ($strategy) => $strategy->where('status', 'active')))
            ->exists();

        if ($hasActiveStrategyDependency) {
            throw ValidationException::withMessages([
                'screener' => 'An active Strategy still uses this screener. Update or archive that Strategy before archiving the screener.',
            ]);
        }

        $screener->forceFill([
            'artifact_status' => ArtifactStatus::ARCHIVED,
            'is_enabled' => false,
            'schedule_enabled' => false,
            'schedule_time' => null,
            'schedule_days' => [],
            'telegram_enabled' => false,
            'is_shared' => false,
        ])->save();
    }

    /**
     * @return array<string,mixed>
     */
    public function format(Screener $screener): array
    {
        $definition = is_array($screener->definition_json) ? $screener->definition_json : ['root' => $screener->definition_json];
        $eval = app(ScreenerEvaluationService::class);

        return [
            'id' => $screener->id,
            'profile_id' => $screener->profile_id,
            'name' => $screener->name,
            'slug' => $screener->slug,
            'artifact_version' => (int) ($screener->artifact_version ?? 1),
            'definition_hash' => $screener->definition_hash,
            'description' => $screener->description,
            'intent' => $screener->intent,
            'summary' => $screener->summary,
            'tags' => is_array($screener->tags_json) ? $screener->tags_json : [],
            'artifact_status' => $screener->artifact_status ?? ($screener->is_enabled ? 'active' : 'draft'),
            'scope' => $screener->scope,
            'watchlist_id' => $screener->watchlist_id,
            'index_symbol' => $screener->index_symbol,
            'index' => $this->formatIndexRef($screener),
            'watchlist' => $screener->relationLoaded('watchlist') && $screener->watchlist
                ? ['id' => $screener->watchlist->id, 'name' => $screener->watchlist->name]
                : null,
            'definition_json' => $definition,
            'max_lookback' => $eval->maxLookback($definition),
            'schedule_enabled' => (bool) $screener->schedule_enabled,
            'schedule_time' => $screener->schedule_time,
            'schedule_days' => $screener->schedule_days ?? [],
            'telegram_enabled' => (bool) $screener->telegram_enabled,
            'is_enabled' => (bool) $screener->is_enabled,
            'is_shared' => (bool) $screener->is_shared,
            'is_factory' => (bool) $screener->is_factory,
            'factory_key' => $screener->factory_key,
            'reusable_artifact_id' => $screener->reusable_artifact_id,
            'reusable_artifact_uuid' => $screener->reusableArtifact?->artifact_uuid,
            'compatibility_read_only' => $screener->reusable_artifact_id !== null,
            'watchlist_issue' => $this->watchlistIssue($screener),
            'index_issue' => $this->indexIssue($screener),
            'last_run_at' => optional($screener->last_run_at)?->toIso8601String(),
            'last_run' => $this->formatLastRunSummary(
                $screener->relationLoaded('runs') ? $screener->runs->first() : null
            ),
            'created_at' => optional($screener->created_at)?->toIso8601String(),
            'updated_at' => optional($screener->updated_at)?->toIso8601String(),
        ];
    }

    private function watchlistIssue(Screener $screener): ?string
    {
        if ($screener->scope !== 'watchlist') {
            return null;
        }

        if (! $screener->watchlist_id) {
            return 'Watchlist missing or was deleted. Select a watchlist to run this screener.';
        }

        if ($screener->relationLoaded('watchlist') && $screener->watchlist === null) {
            return 'Watchlist no longer exists. Select a different watchlist.';
        }

        return null;
    }

    private function indexIssue(Screener $screener): ?string
    {
        if ($screener->scope !== 'index') {
            return null;
        }

        $symbol = strtoupper(trim((string) $screener->index_symbol));
        if ($symbol === '') {
            return 'Index missing. Select an index to run this screener.';
        }

        $def = $this->indexCatalog->definitionForSymbol($symbol);
        if ($def === null || ! $this->indexCatalog->supportsConstituents($def)) {
            return 'Index is not supported for constituents. Choose another index.';
        }

        return null;
    }

    /**
     * @return array{symbol:string,name:string}|null
     */
    private function formatIndexRef(Screener $screener): ?array
    {
        $symbol = strtoupper(trim((string) $screener->index_symbol));
        if ($symbol === '') {
            return null;
        }
        $def = $this->indexCatalog->definitionForSymbol($symbol);

        return [
            'symbol' => $symbol,
            'name' => $def['name'] ?? $symbol,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function formatLastRunSummary(?ScreenerRun $run): ?array
    {
        if ($run === null) {
            return null;
        }

        $stats = $run->stats_json ?? [];

        return [
            'id' => $run->id,
            'status' => $run->status,
            'finished_at' => optional($run->finished_at)?->toIso8601String(),
            'stats' => [
                'matched' => (int) ($stats['matched'] ?? 0),
                'scanned' => (int) ($stats['scanned'] ?? 0),
                'skipped_insufficient_data' => (int) ($stats['skipped_insufficient_data'] ?? 0),
                'errors' => (int) ($stats['errors'] ?? 0),
                'warnings' => is_array($stats['warnings'] ?? null) ? $stats['warnings'] : [],
            ],
            'error_message' => $run->error_message,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    /**
     * F060 shared-list/detail contract: name + definition/conditions (+ id for import).
     *
     * @return array<string,mixed>
     */
    public function formatShared(Screener $screener): array
    {
        $definition = is_array($screener->definition_json)
            ? $screener->definition_json
            : ['root' => $screener->definition_json];

        return [
            'id' => $screener->id,
            'name' => $screener->name,
            'definition_json' => $definition,
        ];
    }

    private function uniqueNameForProfile(PortfolioProfile $profile, string $base): string
    {
        $base = trim($base);
        if ($base === '') {
            $base = 'Imported screener';
        }
        $name = $base;
        $suffix = 1;
        while (Screener::query()->where('profile_id', $profile->id)->where('name', $name)->exists()) {
            $name = $base.' ('.$suffix.')';
            $suffix++;
        }

        return $name;
    }

    private function assertLegacyMutable(Screener $screener): void
    {
        if ($screener->reusable_artifact_id !== null) {
            throw ValidationException::withMessages([
                'artifact' => 'This Screener is managed by the Artifact Library. Create or edit a Draft there, then publish and explicitly upgrade its Portfolio binding.',
            ]);
        }
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function normalizeInput(PortfolioProfile $profile, array $input, ?Screener $existing): array
    {
        $name = trim((string) ($input['name'] ?? $existing?->name ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name is required.']);
        }
        if (mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Name max 120 characters.']);
        }
        if (! preg_match(self::NAME_ALLOWED_PATTERN, $name)) {
            throw ValidationException::withMessages(['name' => 'Name has unsupported characters.']);
        }

        $dup = Screener::query()
            ->where('profile_id', $profile->id)
            ->where('name', $name)
            ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
            ->exists();
        if ($dup) {
            throw ValidationException::withMessages(['name' => 'A screener with this name already exists.']);
        }

        $scope = (string) ($input['scope'] ?? $existing?->scope ?? 'holdings');
        if (! in_array($scope, ScreenerCatalog::SCOPES, true)) {
            throw ValidationException::withMessages(['scope' => 'Invalid scope.']);
        }

        $watchlistId = $input['watchlist_id'] ?? $existing?->watchlist_id;
        if ($scope === 'watchlist') {
            if (! $watchlistId) {
                throw ValidationException::withMessages(['watchlist_id' => 'Watchlist is required for watchlist scope.']);
            }
            $wl = Watchlist::query()
                ->where('profile_id', $profile->id)
                ->where('id', (int) $watchlistId)
                ->first();
            if ($wl === null) {
                throw ValidationException::withMessages(['watchlist_id' => 'Watchlist not found.']);
            }
            $watchlistId = $wl->id;
        } else {
            $watchlistId = null;
        }

        $indexSymbol = null;
        if ($scope === 'index') {
            $rawIndex = $input['index_symbol'] ?? $existing?->index_symbol ?? '';
            $indexSymbol = strtoupper(trim((string) $rawIndex));
            if ($indexSymbol === '') {
                throw ValidationException::withMessages(['index_symbol' => 'Index is required for index scope.']);
            }
            $def = $this->indexCatalog->definitionForSymbol($indexSymbol);
            if ($def === null || ! $this->indexCatalog->supportsConstituents($def)) {
                throw ValidationException::withMessages(['index_symbol' => 'Index does not support constituents.']);
            }
            $indexSymbol = $def['symbol'];
        }

        $definitionInput = $input['definition_json'] ?? $existing?->definition_json ?? null;
        if (! is_array($definitionInput)) {
            throw ValidationException::withMessages(['definition_json' => 'definition_json is required.']);
        }
        try {
            $definition = $this->validator->validate($this->pinIndicatorVersions($definitionInput));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['definition_json' => $e->getMessage()]);
        }

        $scheduleEnabled = (bool) ($input['schedule_enabled'] ?? $existing?->schedule_enabled ?? false);
        $scheduleTime = $input['schedule_time'] ?? $existing?->schedule_time;
        if ($scheduleEnabled) {
            if (! is_string($scheduleTime) || ! preg_match('/^\d{2}:\d{2}$/', $scheduleTime)) {
                throw ValidationException::withMessages(['schedule_time' => 'schedule_time must be HH:mm.']);
            }
        } else {
            $scheduleTime = is_string($scheduleTime) && preg_match('/^\d{2}:\d{2}$/', $scheduleTime)
                ? $scheduleTime
                : null;
        }

        $scheduleDays = $input['schedule_days'] ?? $existing?->schedule_days ?? [];
        if (! is_array($scheduleDays)) {
            $scheduleDays = [];
        }
        $scheduleDays = array_values(array_unique(array_map('intval', $scheduleDays)));
        foreach ($scheduleDays as $d) {
            if ($d < 0 || $d > 6) {
                throw ValidationException::withMessages(['schedule_days' => 'Days must be 0–6 (Sun–Sat).']);
            }
        }

        $description = $input['description'] ?? $existing?->description;
        if ($description !== null) {
            $description = trim((string) $description);
            if ($description === '') {
                $description = null;
            } elseif (mb_strlen($description) > 500) {
                throw ValidationException::withMessages(['description' => 'Description max 500 characters.']);
            } elseif (! preg_match(self::DESCRIPTION_ALLOWED_PATTERN, $description)) {
                throw ValidationException::withMessages(['description' => 'Description has unsupported characters.']);
            }
        }

        $intent = array_key_exists('intent', $input) ? $input['intent'] : $existing?->intent;
        if ($intent !== null) {
            $intent = trim((string) $intent);
            if ($intent === '') {
                $intent = null;
            } elseif (mb_strlen($intent) > 500) {
                throw ValidationException::withMessages(['intent' => 'Intent max 500 characters.']);
            }
        }

        $summary = array_key_exists('summary', $input) ? $input['summary'] : $existing?->summary;
        if ($summary !== null) {
            $summary = trim((string) $summary);
            if ($summary === '') {
                $summary = null;
            }
        }

        $tags = array_key_exists('tags', $input)
            ? $input['tags']
            : (array_key_exists('tags_json', $input) ? $input['tags_json'] : $existing?->tags_json);
        if ($tags === null) {
            $tagsJson = null;
        } elseif (is_array($tags)) {
            $tagsJson = array_values(array_filter(array_map(static fn ($t) => is_scalar($t) ? trim((string) $t) : '', $tags)));
        } else {
            throw ValidationException::withMessages(['tags' => 'Tags must be an array.']);
        }

        $slug = array_key_exists('slug', $input) ? trim((string) $input['slug']) : ($existing?->slug);
        if ($slug !== null && $slug !== '') {
            $slug = preg_replace('/[^a-z0-9_]+/', '_', strtolower($slug)) ?: null;
            $slug = $slug ? trim($slug, '_') : null;
            if ($slug !== null) {
                $slugDup = Screener::query()
                    ->where('profile_id', $profile->id)
                    ->where('slug', $slug)
                    ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
                    ->exists();
                if ($slugDup) {
                    throw ValidationException::withMessages(['slug' => 'A screener with this slug already exists.']);
                }
            }
        } else {
            $slug = $existing?->slug;
        }

        $artifactStatus = array_key_exists('artifact_status', $input)
            ? trim((string) $input['artifact_status'])
            : ($existing?->artifact_status);
        if ($artifactStatus === '') {
            $artifactStatus = null;
        }

        $out = [
            'profile_id' => $profile->id,
            'name' => $name,
            'description' => $description,
            'intent' => $intent,
            'summary' => $summary,
            'tags_json' => $tagsJson,
            'scope' => $scope,
            'watchlist_id' => $watchlistId,
            'index_symbol' => $indexSymbol,
            'definition_json' => $definition,
            'schedule_enabled' => $scheduleEnabled,
            'schedule_time' => $scheduleTime,
            'schedule_days' => $scheduleDays,
            'telegram_enabled' => (bool) ($input['telegram_enabled'] ?? $existing?->telegram_enabled ?? false),
            'is_enabled' => (bool) ($input['is_enabled'] ?? $existing?->is_enabled ?? true),
            'is_shared' => (bool) ($input['is_shared'] ?? $existing?->is_shared ?? false),
        ];
        if ($slug !== null && $slug !== '') {
            $out['slug'] = $slug;
        }
        if ($artifactStatus !== null) {
            $out['artifact_status'] = $artifactStatus;
        }
        if (array_key_exists('factory_key', $input)) {
            $out['factory_key'] = $input['factory_key'] !== null && $input['factory_key'] !== ''
                ? (string) $input['factory_key']
                : null;
        }
        if (array_key_exists('is_factory', $input)) {
            $out['is_factory'] = (bool) $input['is_factory'];
        }

        return $out;
    }

    /**
     * Pin each authored operand to an exact Registry version. Existing persisted
     * definitions are not rewritten; they receive their legacy baseline only when saved.
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function pinIndicatorVersions(array $definition): array
    {
        $walk = function (array $node) use (&$walk): array {
            if (($node['type'] ?? '') === 'group') {
                $node['children'] = array_map(
                    static fn ($child) => is_array($child) ? $walk($child) : $child,
                    is_array($node['children'] ?? null) ? $node['children'] : [],
                );

                return $node;
            }
            if (($node['type'] ?? '') !== 'condition') {
                return $node;
            }
            foreach (['left', 'right'] as $side) {
                $operand = $node[$side] ?? null;
                if (! is_array($operand) || ! isset($operand['indicator'])) {
                    continue;
                }
                $id = (string) $operand['indicator'];
                if (! $this->indicatorRegistry->has($id)) {
                    continue;
                }
                $requested = isset($operand['indicator_version']) ? (string) $operand['indicator_version'] : null;
                if ($requested !== null && $this->indicatorRegistry->findVersion($id, $requested) === null) {
                    throw new InvalidArgumentException("Unknown indicator version: {$id}@{$requested}");
                }
                $node[$side]['indicator_version'] = $requested ?? $this->indicatorRegistry->get($id)->version;
            }

            return $node;
        };

        if (isset($definition['root']) && is_array($definition['root'])) {
            $definition['root'] = $walk($definition['root']);
        }

        return $definition;
    }

    /**
     * Default empty definition for new screeners in UI.
     *
     * @return array{root:array}
     */
    public static function defaultDefinition(): array
    {
        return [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'ema', 'params' => ['period' => 50]],
                        'operator' => 'gt',
                        'weight_factor' => 1,
                        'right' => ['indicator' => 'ema', 'params' => ['period' => 200]],
                    ],
                ],
            ],
        ];
    }
}
