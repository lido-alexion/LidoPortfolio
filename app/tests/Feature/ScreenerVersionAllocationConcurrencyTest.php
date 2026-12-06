<?php

namespace Tests\Feature;

use App\Models\Screener;
use App\Models\ScreenerVersion;
use App\Models\ReusableArtifact;
use App\Models\ReusableArtifactVersion;
use App\Models\User;
use App\Services\Artifacts\ArtifactType;
use App\Services\Artifacts\DefinitionHasher;
use App\Services\Screener\ScreenerService;
use App\Services\Screener\ScreenerVersioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Native InnoDB regression for a stale RR snapshot competing with an update allocator. */
class ScreenerVersionAllocationConcurrencyTest extends TestCase
{
    private ?string $barrierDirectory = null;

    private ?int $screenerId = null;

    private ?int $profileId = null;

    private ?int $userId = null;

    private ?int $artifactId = null;

    private ?int $artifactVersionId = null;

    protected function tearDown(): void
    {
        if ($this->screenerId !== null) {
            ScreenerVersion::query()->where('screener_id', $this->screenerId)->delete();
            Screener::query()->whereKey($this->screenerId)->delete();
        }
        if ($this->profileId !== null) {
            DB::table('portfolio_profiles')->where('id', $this->profileId)->delete();
        }
        if ($this->artifactVersionId !== null) {
            DB::table('portfolio_reusable_artifact_versions')->where('id', $this->artifactVersionId)->delete();
        }
        if ($this->artifactId !== null) {
            DB::table('portfolio_reusable_artifacts')->where('id', $this->artifactId)->delete();
        }
        if ($this->userId !== null) {
            User::query()->whereKey($this->userId)->delete();
        }
        if ($this->barrierDirectory !== null
            && preg_match('#^'.preg_quote(sys_get_temp_dir(), '#').'/stox_screener_alloc_[a-f0-9-]+$#', $this->barrierDirectory)) {
            foreach (glob($this->barrierDirectory.'/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->barrierDirectory);
        }
        parent::tearDown();
    }

    public function test_screener_service_update_serializes_after_an_earlier_repeatable_read_snapshot(): void
    {
        $this->requireDedicatedNativeMysql();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');

        $user = User::factory()->create();
        $this->userId = (int) $user->id;
        $profile = $this->defaultPortfolioFor($user);
        $this->profileId = (int) $profile->id;
        $definition = $this->definition(40);
        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Native allocation '.Str::lower(Str::random(8)),
            'scope' => 'holdings',
            'telegram_enabled' => false,
            'definition_json' => $definition,
        ]);
        $this->screenerId = (int) $created['id'];
        $screener = Screener::query()->findOrFail($this->screenerId);
        $initialRows = ScreenerVersion::query()->where('screener_id', $screener->id)->count();
        self::assertSame(1, $initialRows);

        $this->barrierDirectory = sys_get_temp_dir().'/stox_screener_alloc_'.Str::uuid();
        if (! mkdir($this->barrierDirectory, 0700)) {
            self::fail('Could not create the owned native concurrency barrier.');
        }

        $lockerConnection = DB::connection();
        $lockerConnectionId = (int) $lockerConnection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $lockerConnection->beginTransaction();
        $lockerConnection->table('portfolio_screeners')->where('id', $screener->id)->lockForUpdate()->firstOrFail();

        $worker = new Process([
            PHP_BINARY,
            base_path('tests/Fixtures/screener-version-allocation-worker.php'),
            (string) $screener->id,
            $this->barrierDirectory,
        ], base_path(), $this->databaseEnvironment(), null, 35);
        $worker->start();
        $workerMayCommit = false;
        try {
            $this->awaitFiles(['snapshot-ready']);
            file_put_contents($this->barrierDirectory.'/continue', 'go', LOCK_EX);
            $this->awaitFiles(['update-attempting']);
            $workerConnectionId = (int) json_decode(
                (string) file_get_contents($this->barrierDirectory.'/snapshot-ready'), true, flags: JSON_THROW_ON_ERROR,
            )['connection_id'];
            $this->awaitMysqlLockWait($workerConnectionId, $lockerConnectionId, (int) $screener->id);

            // This service allocation commits version 2 while the competing
            // ScreenerService update is blocked after establishing its older RR snapshot.
            $parent = Screener::query()->findOrFail($screener->id);
            $parentPreviousHash = $parent->definition_hash;
            $parent->forceFill(['definition_json' => $this->definition(50)])->save();
            app(ScreenerVersioningService::class)->afterUpdate(
                $parent->fresh(), $parentPreviousHash, 'Native concurrent versioning allocation',
            );
            $workerMayCommit = true;
        } finally {
            if ($lockerConnection->transactionLevel() > 0) {
                $workerMayCommit ? $lockerConnection->commit() : $lockerConnection->rollBack();
            }
            if ($worker->isRunning()) {
                try {
                    $worker->wait();
                } catch (\Throwable $exception) {
                    $worker->stop(1, SIGKILL);
                    throw $exception;
                }
            }
        }

        self::assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode((string) file_get_contents($this->barrierDirectory.'/result.json'), true, flags: JSON_THROW_ON_ERROR);
        $earlierSnapshot = json_decode((string) file_get_contents($this->barrierDirectory.'/snapshot-ready'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $earlierSnapshot['count']);
        self::assertSame(1, $earlierSnapshot['max']);
        self::assertSame(1, $result['snapshot_version_count']);

        $final = Screener::query()->findOrFail($screener->id);
        $versions = ScreenerVersion::query()->where('screener_id', $screener->id)->orderBy('version')->get();
        self::assertSame([1, 2, 3], $versions->pluck('version')->map(fn ($value) => (int) $value)->all());
        self::assertSame(3, (int) $final->artifact_version);
        self::assertSame('Native service update', $final->name);
        foreach ($versions as $version) {
            self::assertSame(DefinitionHasher::hash([
                'definition' => $version->definition_json,
                'scope' => $version->scope,
                'watchlist_id' => $version->watchlist_id,
                'index_symbol' => $version->index_symbol,
            ]), $version->definition_hash, 'Immutable version '.$version->version.' must retain its full semantic hash.');
        }

        $expectedParent = [
            'definition' => $this->definition(50), 'scope' => 'holdings', 'watchlist_id' => null, 'index_symbol' => null,
        ];
        $expectedWorker = [
            'definition' => $final->definition_json, 'scope' => 'holdings', 'watchlist_id' => null, 'index_symbol' => null,
        ];
        $expectedParent['definition'] = $versions[1]->definition_json;
        self::assertSame(DefinitionHasher::hash($expectedParent), $versions[1]->definition_hash);
        self::assertSame(DefinitionHasher::hash($expectedWorker), $versions[2]->definition_hash);
        // JSON objects are unordered; retain strict scalar, list-order and shape checks.
        self::assertSame(self::canonicalJsonStructure($this->definition(50)),
            self::canonicalJsonStructure($versions[1]->definition_json));
        self::assertSame(60, $versions[2]->definition_json['root']['right']['value']);
        self::assertSame($expectedWorker['definition'], $versions[2]->definition_json);
        self::assertSame($versions[2]->definition_hash, $final->definition_hash);
        self::assertSame($versions[2]->definition_json, $final->definition_json);
        self::assertSame($versions[2]->scope, $final->scope);
        self::assertSame($versions[2]->watchlist_id, $final->watchlist_id);
        self::assertSame($versions[2]->index_symbol, $final->index_symbol);
        self::assertSame(DefinitionHasher::hash([
            'definition' => $final->definition_json, 'scope' => $final->scope,
            'watchlist_id' => $final->watchlist_id, 'index_symbol' => $final->index_symbol,
        ]), $final->definition_hash);
        self::assertSame('holdings', $final->scope);
        self::assertNull($final->watchlist_id);
        self::assertNull($final->index_symbol);
        self::assertSame('holdings', $versions[1]->scope);
        self::assertSame('holdings', $versions[2]->scope);
        self::assertNull($versions[1]->watchlist_id);
        self::assertNull($versions[2]->watchlist_id);
        self::assertNull($versions[1]->index_symbol);
        self::assertNull($versions[2]->index_symbol);
        self::assertSame(1, ScreenerVersion::query()->where('screener_id', $screener->id)->where('version', 2)->count());
        self::assertSame(1, ScreenerVersion::query()->where('screener_id', $screener->id)->where('version', 3)->count());
        self::assertSame(3, (int) $result['allocated_version']);
        self::assertSame(1, (int) $result['snapshot_max_version']);

        // Capture an exact published dependency on native InnoDB after the race.
        // This creates a Portfolio-local immutable row and must not rewrite the
        // current projection or infer the selected version from its binding.
        $artifact = ReusableArtifact::query()->create([
            'artifact_uuid' => (string) Str::uuid(), 'owner_user_id' => $user->id,
            'artifact_type' => ArtifactType::SCREENER, 'slug' => 'native-pinned-screener',
            'name' => 'Native pinned Screener', 'origin' => 'user',
        ]);
        $this->artifactId = (int) $artifact->id;
        $artifactVersion = ReusableArtifactVersion::query()->create([
            'artifact_id' => $artifact->id, 'semver' => '1.0.0', 'status' => ReusableArtifactVersion::STATUS_PUBLISHED,
            'draft_slot' => null, 'content_json' => ['definition' => $this->definition(70)],
            'definition_hash' => hash('sha256', 'synthetic-native-artifact'), 'created_by_user_id' => $user->id,
            'published_at' => now(),
        ]);
        $this->artifactVersionId = (int) $artifactVersion->id;
        $final->forceFill(['reusable_artifact_id' => $artifact->id])->save();
        $projectionBeforeDependencyCapture = $final->fresh()->only([
            'definition_json', 'scope', 'watchlist_id', 'index_symbol', 'artifact_version', 'definition_hash',
        ]);
        $pinnedDefinition = $this->definition(70);
        $pinnedScope = ['scope' => 'index', 'watchlist_id' => null, 'index_symbol' => 'NIFTY50'];
        $pinnedSnapshot = app(ScreenerVersioningService::class)->captureArtifactDependencyVersion(
            $final->fresh(), $artifactVersion->load('artifact'), $pinnedDefinition, $pinnedScope,
        );
        self::assertSame((int) $artifactVersion->id, (int) $pinnedSnapshot->metadata_json['reusable_artifact_version_id']);
        self::assertSame(self::canonicalJsonStructure($pinnedDefinition),
            self::canonicalJsonStructure($pinnedSnapshot->definition_json));
        self::assertSame('index', $pinnedSnapshot->scope);
        self::assertNull($pinnedSnapshot->watchlist_id);
        self::assertSame('NIFTY50', $pinnedSnapshot->index_symbol);
        self::assertSame(DefinitionHasher::hash([
            'definition' => $pinnedDefinition, 'scope' => 'index', 'watchlist_id' => null, 'index_symbol' => 'NIFTY50',
        ]), $pinnedSnapshot->definition_hash);
        self::assertSame($projectionBeforeDependencyCapture, $final->fresh()->only([
            'definition_json', 'scope', 'watchlist_id', 'index_symbol', 'artifact_version', 'definition_hash',
        ]));
    }

    public function test_json_definition_comparison_preserves_shape_types_and_list_order(): void
    {
        $expected = ['root' => ['conditions' => [['value' => 1, 'type' => 'constant'], ['value' => 2]]]];
        $reordered = ['root' => ['conditions' => [['type' => 'constant', 'value' => 1], ['value' => 2]]]];
        self::assertSame(self::canonicalJsonStructure($expected), self::canonicalJsonStructure($reordered));

        foreach ([
            ['root' => ['conditions' => [['value' => '1', 'type' => 'constant'], ['value' => 2]]]],
            ['root' => ['conditions' => [['value' => 1.0, 'type' => 'constant'], ['value' => 2]]]],
            ['root' => ['conditions' => [['value' => true, 'type' => 'constant'], ['value' => 2]]]],
            ['root' => ['conditions' => [['value' => 2], ['value' => 1, 'type' => 'constant']]]],
            ['root' => ['conditions' => [['value' => 1], ['value' => 2]]]],
            ['root' => ['conditions' => [1 => ['value' => 2], 0 => ['value' => 1, 'type' => 'constant']]]],
        ] as $different) {
            self::assertNotSame(self::canonicalJsonStructure($expected), self::canonicalJsonStructure($different));
        }
    }

    private static function canonicalJsonStructure(mixed $value): array
    {
        if (! is_array($value)) {
            return ['scalar', $value];
        }

        if (array_is_list($value)) {
            return ['list', array_map(self::canonicalJsonStructure(...), $value)];
        }

        // Tag before sorting so an object-like numeric map cannot become a list.
        ksort($value, SORT_STRING);

        return ['object', array_map(self::canonicalJsonStructure(...), $value)];
    }

    private function requireDedicatedNativeMysql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('Native version allocation serialization is verified by the dedicated MySQL CI database.');
        }
        $connection = config('database.connections.mysql');
        $database = (string) ($connection['database'] ?? '');
        $host = (string) ($connection['host'] ?? '');
        if (! app()->environment('testing')
            || ! preg_match('/^[A-Za-z0-9_]+_(?:test|testing|ci)$/i', $database)
            || $host !== '127.0.0.1'
            || trim((string) ($connection['unix_socket'] ?? '')) !== '') {
            self::fail('Native concurrency test requires APP_ENV=testing, a test-suffixed database, and explicit local TCP MySQL with no Unix socket.');
        }
        $identity = DB::selectOne('SELECT DATABASE() AS db, VERSION() AS version, @@version_comment AS version_comment');
        self::assertSame($database, (string) $identity->db);
        self::assertMatchesRegularExpression('/^8\.4\./', (string) $identity->version, 'Native qualification targets hosted MySQL 8.4.');
        self::assertStringContainsString('mysql', strtolower((string) $identity->version_comment));
        self::assertSame('REPEATABLE-READ', strtoupper(str_replace('_', '-', (string) DB::selectOne('SELECT @@transaction_isolation AS isolation')->isolation)));
        self::assertSame('InnoDB', (string) DB::selectOne(
            'SELECT ENGINE AS engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['portfolio_screeners'],
        )->engine);
    }

    /** @param list<string> $names */
    private function awaitFiles(array $names): void
    {
        $deadline = microtime(true) + 15;
        do {
            if (collect($names)->every(fn (string $name): bool => is_file($this->barrierDirectory.'/'.$name))) {
                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        self::fail('Timed out waiting for native concurrency barrier files: '.implode(', ', $names));
    }

    private function awaitMysqlLockWait(int $requesterConnectionId, int $blockingConnectionId, int $screenerId): void
    {
        $deadline = microtime(true) + 15;
        do {
            $wait = DB::selectOne(
                'SELECT COUNT(*) AS waiting
                 FROM performance_schema.data_lock_waits AS waits
                 JOIN performance_schema.data_locks AS requested
                   ON requested.ENGINE = waits.ENGINE
                  AND requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                 JOIN performance_schema.data_locks AS blocking
                   ON blocking.ENGINE = waits.ENGINE
                  AND blocking.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
                 JOIN performance_schema.threads AS requester
                   ON requester.THREAD_ID = waits.REQUESTING_THREAD_ID
                 JOIN performance_schema.threads AS blocker
                   ON blocker.THREAD_ID = waits.BLOCKING_THREAD_ID
                 WHERE requester.PROCESSLIST_ID = ?
                   AND blocker.PROCESSLIST_ID = ?
                   AND requested.OBJECT_SCHEMA = DATABASE()
                   AND requested.OBJECT_NAME = ?
                   AND requested.INDEX_NAME = ?
                   AND requested.LOCK_DATA = ?
                   AND blocking.OBJECT_SCHEMA = DATABASE()
                   AND blocking.OBJECT_NAME = requested.OBJECT_NAME
                   AND blocking.INDEX_NAME = requested.INDEX_NAME
                   AND blocking.LOCK_DATA = requested.LOCK_DATA',
                [$requesterConnectionId, $blockingConnectionId, 'portfolio_screeners', 'PRIMARY', (string) $screenerId],
            );
            if ((int) $wait->waiting === 1) {
                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        self::fail('The expected worker connection did not wait on the locker connection for this Screener primary-key row.');
    }

    /** @return array<string, string> */
    private function databaseEnvironment(): array
    {
        $connection = config('database.connections.mysql');

        return [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
            'DB_HOST' => (string) $connection['host'], 'DB_PORT' => (string) ($connection['port'] ?? 3306),
            'DB_DATABASE' => (string) $connection['database'], 'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''), 'DB_SOCKET' => '',
        ];
    }

    /** @return array<string, mixed> */
    private function definition(int $minimum): array
    {
        return ['root' => ['type' => 'condition', 'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
            'operator' => 'gt', 'right' => ['type' => 'constant', 'value' => $minimum]]];
    }
}
