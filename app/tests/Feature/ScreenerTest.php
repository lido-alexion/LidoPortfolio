<?php

namespace Tests\Feature;

use App\Models\Holding;
use App\Models\Screener;
use App\Models\ScreenerBacktestDay;
use App\Models\ScreenerBacktestHit;
use App\Models\ScreenerVersion;
use App\Models\ScreenerRun;
use App\Models\ScreenerRunHit;
use App\Models\StrategyScreener;
use App\Models\Setting;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\User;
use App\Services\Screener\ScreenerService;
use App\Services\StrategyConfigurationService;
use App\Services\StrategyEligibilityService;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScreenerTest extends TestCase
{
    use RefreshDatabase;

    public function test_screener_create_and_update_accept_typed_constant_right_operands(): void
    {
        $user = User::factory()->create();
        $profile = $this->defaultPortfolioFor($user);
        $definition = static fn (int $minimum): array => ['root' => [
            'type' => 'condition',
            'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
            'operator' => 'gt',
            'right' => ['type' => 'constant', 'value' => $minimum],
        ]];

        try {
            app(ScreenerService::class)->create($profile, [
                'name' => 'Malformed constant operand',
                'scope' => 'holdings',
                'telegram_enabled' => false,
                'definition_json' => ['root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
                    'operator' => 'gt',
                    'right' => ['value' => 40],
                ]],
            ]);
            self::fail('An untyped right operand must be rejected before Screener version allocation.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('Unknown indicator on right', $exception->errors()['definition_json'][0]);
        }
        self::assertSame(0, Screener::query()->where('name', 'Malformed constant operand')->count());

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Typed constant operand',
            'scope' => 'holdings',
            'telegram_enabled' => false,
            'definition_json' => $definition(40),
        ]);
        $screener = Screener::query()->findOrFail($created['id']);
        self::assertSame(1, (int) $screener->artifact_version);
        self::assertSame(['type' => 'constant', 'value' => 40], $screener->definition_json['root']['right']);

        app(ScreenerService::class)->update($screener, [
            'name' => $screener->name,
            'scope' => 'holdings',
            'telegram_enabled' => false,
            'definition_json' => $definition(50),
        ]);
        $screener->refresh();
        self::assertSame(2, (int) $screener->artifact_version);
        self::assertSame(['type' => 'constant', 'value' => 50], $screener->definition_json['root']['right']);
        self::assertSame([1, 2], ScreenerVersion::query()->where('screener_id', $screener->id)
            ->orderBy('version')->pluck('version')->map(fn ($version) => (int) $version)->all());
    }

    public function test_meta_crud_and_run_on_holdings(): void
    {
        $user = User::query()->create([
            'name' => 'Screener User',
            'email' => 'scr-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);

        $stock = Stock::query()->create([
            'symbol' => 'S'.strtoupper(Str::random(4)),
            'exchange' => 'NSE',
            'name' => 'Screener Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);

        Holding::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'quantity' => 10,
            'avg_buy_price' => 100,
            'invested_amount' => 1000,
            'total_fees' => 0,
            'realized_profit' => 0,
            'updated_at' => now(),
        ]);

        $base = now()->subDays(40)->startOfDay();
        for ($i = 0; $i < 40; $i++) {
            $c = 100 + $i;
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => $base->copy()->addDays($i)->toDateString(),
                'open_price' => $c,
                'high_price' => $c + 1,
                'low_price' => $c - 1,
                'close_price' => $c,
                'adjusted_close_price' => $c,
                'volume' => 10000,
                'provider_source' => 'test',
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }

        $this->actingAs($user);

        $this->getJson('/api/screeners/meta')
            ->assertOk()
            ->assertJsonPath('data.max_conditions', 40)
            ->assertJsonStructure(['data' => ['indicators', 'operators', 'scopes']]);

        $definition = [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'sma', 'params' => ['period' => 5]],
                        'operator' => 'gt',
                        'right' => ['indicator' => 'sma', 'params' => ['period' => 10]],
                    ],
                ],
            ],
        ];

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Uptrend SMA',
            'scope' => 'holdings',
            'telegram_enabled' => false,
            'definition_json' => $definition,
        ]);
        $this->assertSame('holdings', $created['scope']);
        $this->assertSame(10, $created['max_lookback']);
        $this->assertSame('1.0.0', $created['definition_json']['root']['children'][0]['left']['indicator_version']);
        $this->assertSame('1.0.0', $created['definition_json']['root']['children'][0]['right']['indicator_version']);
        $id = $created['id'];

        $this->getJson('/api/screeners')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->putJson("/api/screeners/{$id}", [
            'name' => 'Uptrend SMA v2',
            'scope' => 'holdings',
            'telegram_enabled' => false,
            'definition_json' => $definition,
            'schedule_enabled' => true,
            'schedule_time' => '09:15',
            'schedule_days' => [1, 2, 3, 4, 5],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Uptrend SMA v2')
            ->assertJsonPath('data.schedule_enabled', true);

        $run = $this->postJson("/api/screeners/{$id}/run");
        $run->assertOk();
        $run->assertJsonPath('completed', true);
        $run->assertJsonPath('data.status', 'completed');
        $this->assertGreaterThanOrEqual(1, $run->json('data.stats.scanned'));
        $this->assertGreaterThanOrEqual(1, $run->json('data.stats.matched'));

        $runId = $run->json('data.id');
        $this->getJson("/api/screener-runs/{$runId}")
            ->assertOk()
            ->assertJsonPath('data.hits.total', fn ($t) => $t >= 1);

        $this->getJson("/api/screeners/{$id}/runs")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $activeStrategyVersion = app(StrategyConfigurationService::class)->ensureActive($profile);
        StrategyScreener::query()->create([
            'strategy_version_id' => $activeStrategyVersion->id,
            'screener_id' => $id,
            'enabled' => true,
        ]);
        $this->deleteJson("/api/screeners/{$id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('screener');
        StrategyScreener::query()->where('strategy_version_id', $activeStrategyVersion->id)
            ->where('screener_id', $id)->delete();

        $this->deleteJson("/api/screeners/{$id}")
            ->assertOk()
            ->assertJsonPath('message', 'Screener archived. Run history was preserved.');

        $this->assertDatabaseHas('portfolio_screeners', [
            'id' => $id,
            'artifact_status' => 'archived',
            'is_enabled' => false,
            'schedule_enabled' => false,
        ]);
        $this->assertDatabaseHas('portfolio_screener_runs', ['id' => $runId, 'screener_id' => $id]);
        $this->assertGreaterThanOrEqual(1, ScreenerRunHit::query()->where('run_id', $runId)->count());
        $this->getJson("/api/screeners/{$id}/runs")
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->postJson("/api/screeners/{$id}/run")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('screener');
        $this->putJson("/api/screeners/{$id}", ['name' => 'Attempt archived edit'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('screener');
        $this->postJson("/api/screeners/{$id}/backtest", [
            'range' => '1y',
            'session_token' => 'archived-screener-test',
        ])->assertUnprocessable()->assertJsonValidationErrors('screener');

        StrategyScreener::query()->where('strategy_version_id', $activeStrategyVersion->id)->delete();
        try {
            app(StrategyEligibilityService::class)->syncStrategyScreeners($activeStrategyVersion, [[
                'screener_id' => $id,
                'enabled' => true,
            ]]);
            $this->fail('Expected archived screeners to be rejected as Strategy eligibility sources.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'Archived screeners cannot be added to an enabled Strategy.',
                $exception->errors()['eligibility_sources'][0],
            );
        }
    }

    public function test_insufficient_history_is_skipped_not_matched(): void
    {
        $user = User::query()->create([
            'name' => 'Screener Skip',
            'email' => 'scr2-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);

        $stock = Stock::query()->create([
            'symbol' => 'T'.strtoupper(Str::random(4)),
            'exchange' => 'NSE',
            'name' => 'Thin History',
            'is_active' => true,
            'is_benchmark' => false,
        ]);

        Holding::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'quantity' => 1,
            'avg_buy_price' => 10,
            'invested_amount' => 10,
            'total_fees' => 0,
            'realized_profit' => 0,
            'updated_at' => now(),
        ]);

        // Only 5 bars — not enough for EMA 50
        for ($i = 0; $i < 5; $i++) {
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => now()->subDays(5 - $i)->toDateString(),
                'open_price' => 10,
                'high_price' => 11,
                'low_price' => 9,
                'close_price' => 10 + $i,
                'volume' => 100,
                'provider_source' => 'test',
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }

        $this->actingAs($user);

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Needs history',
            'scope' => 'holdings',
            'telegram_enabled' => false,
            'definition_json' => [
                'root' => [
                    'type' => 'group',
                    'op' => 'AND',
                    'children' => [
                        [
                            'type' => 'condition',
                            'left' => ['indicator' => 'ema', 'params' => ['period' => 50]],
                            'operator' => 'gt',
                            'right' => ['type' => 'constant', 'value' => 0],
                        ],
                    ],
                ],
            ],
        ]);
        $id = $created['id'];

        $run = $this->postJson("/api/screeners/{$id}/run");
        $run->assertOk();
        $run->assertJsonPath('data.stats.matched', 0);
        $run->assertJsonPath('data.stats.skipped_insufficient_data', 1);
        $run->assertJsonPath('data.stats.scanned', 1);

        $runId = $run->json('data.id');
        $this->getJson("/api/screener-runs/{$runId}")
            ->assertOk()
            ->assertJsonPath('data.diagnostics.total', 1)
            ->assertJsonPath('data.diagnostics.data.0.outcome', 'skipped')
            ->assertJsonPath('data.diagnostics.data.0.reason', 'insufficient_data');
    }

    public function test_shared_list_and_import(): void
    {
        $user = User::query()->create([
            'name' => 'Share User',
            'email' => 'share-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $ownerProfile = $this->defaultPortfolioFor($user);
        $otherProfile = $this->createPortfolioProfile($user, 'Secondary', false);

        $definition = [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'rsi', 'params' => ['period' => 14]],
                        'operator' => 'lt',
                        'right' => ['type' => 'constant', 'value' => 30],
                    ],
                ],
            ],
        ];

        $this->actingAs($user)->withHeader('X-Profile-Id', (string) $ownerProfile->id);

        $created = app(ScreenerService::class)->create($ownerProfile, [
            'name' => 'Shared RSI',
            'scope' => 'holdings',
            'is_shared' => true,
            'definition_json' => $definition,
        ]);
        $this->assertTrue($created['is_shared']);
        $sharedId = $created['id'];

        $this->withHeader('X-Profile-Id', (string) $otherProfile->id)
            ->getJson('/api/screeners/shared')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', $sharedId)
            ->assertJsonPath('data.0.name', 'Shared RSI')
            ->assertJsonPath('data.0.definition_json.root.type', 'group')
            ->assertJsonMissingPath('data.0.source_profile')
            ->assertJsonMissingPath('data.0.profile_id')
            ->assertJsonMissingPath('data.0.schedule_enabled')
            ->assertJsonMissingPath('data.0.is_shared');

        $import = $this->withHeader('X-Profile-Id', (string) $otherProfile->id)
            ->postJson("/api/screeners/shared/{$sharedId}/import");
        $import->assertCreated();
        $import->assertJsonPath('data.name', 'Shared RSI');
        $import->assertJsonPath('data.compatibility_read_only', false);
        $import->assertJsonPath('data.is_shared', false);
        $import->assertJsonMissingPath('data.library_path');
        $copiedId = (int) $import->json('data.id');

        $this->withHeader('X-Profile-Id', (string) $otherProfile->id)
            ->getJson('/api/screeners')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', $copiedId);

        $this->withHeader('X-Profile-Id', (string) $ownerProfile->id)
            ->getJson('/api/screeners/shared')
            ->assertOk()
            ->assertJsonPath('count', 0);
    }

    public function test_name_and_description_validation_rules(): void
    {
        $user = User::query()->create([
            'name' => 'Validation User',
            'email' => 'val-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $this->actingAs($user);

        $definition = [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'close', 'params' => []],
                        'operator' => 'gt',
                        'right' => ['type' => 'constant', 'value' => 0],
                    ],
                ],
            ],
        ];

        $this->postJson('/api/screeners', [
            'name' => str_repeat('A', 121),
            'scope' => 'holdings',
            'definition_json' => $definition,
        ])->assertStatus(422)->assertJsonValidationErrors(['name']);

        $this->postJson('/api/screeners', [
            'name' => 'Bad 😀 Name',
            'scope' => 'holdings',
            'definition_json' => $definition,
        ])->assertStatus(422)->assertJsonValidationErrors(['name']);

        $this->postJson('/api/screeners', [
            'name' => 'Valid Name',
            'description' => str_repeat('B', 501),
            'scope' => 'holdings',
            'definition_json' => $definition,
        ])->assertStatus(422)->assertJsonValidationErrors(['description']);

        $this->postJson('/api/screeners', [
            'name' => 'Momentum Entry — MA200 + RSI',
            'scope' => 'holdings',
            'definition_json' => $definition,
        ])->assertCreated()->assertJsonPath('data.name', 'Momentum Entry — MA200 + RSI');
    }

    public function test_list_reports_watchlist_issue_and_last_run_warnings(): void
    {
        $user = User::query()->create([
            'name' => 'Watchlist Issue User',
            'email' => 'wl-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);
        $this->actingAs($user);

        $definition = [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'close', 'params' => []],
                        'operator' => 'gt',
                        'right' => ['type' => 'constant', 'value' => 0],
                    ],
                ],
            ],
        ];

        $create = $this->postJson('/api/screeners', [
            'name' => 'Broken watchlist screen',
            'scope' => 'watchlist',
            'watchlist_id' => 999999,
            'definition_json' => $definition,
        ]);
        $create->assertStatus(422);

        $screener = Screener::query()->create([
            'profile_id' => $profile->id,
            'name' => 'Orphan watchlist screen',
            'scope' => 'watchlist',
            'watchlist_id' => null,
            'definition_json' => $definition,
            'schedule_enabled' => false,
            'telegram_enabled' => false,
            'is_enabled' => true,
            'is_shared' => false,
        ]);

        $run = $this->postJson("/api/screeners/{$screener->id}/run");
        $run->assertOk();
        $run->assertJsonPath('data.stats.warnings.0', 'Watchlist missing; empty set.');

        $list = $this->getJson('/api/screeners');
        $list->assertOk()
            ->assertJsonPath('data.0.watchlist_issue', 'Watchlist missing or was deleted. Select a watchlist to run this screener.')
            ->assertJsonPath('data.0.last_run.stats.warnings.0', 'Watchlist missing; empty set.');
    }

    public function test_clear_run_history(): void
    {
        $user = User::query()->create([
            'name' => 'Clear Runs User',
            'email' => 'clr-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);
        $this->actingAs($user);

        $definition = [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'close', 'params' => []],
                        'operator' => 'gt',
                        'right' => ['type' => 'constant', 'value' => 0],
                    ],
                ],
            ],
        ];

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Clearable screen',
            'scope' => 'holdings',
            'definition_json' => $definition,
        ]);
        $id = $created['id'];

        $this->postJson("/api/screeners/{$id}/run")->assertOk();
        $this->getJson("/api/screeners/{$id}/runs")
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->deleteJson("/api/screeners/{$id}/runs")
            ->assertOk()
            ->assertJsonPath('deleted', 1);

        $this->getJson("/api/screeners/{$id}/runs")
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->assertDatabaseMissing('portfolio_screener_runs', ['screener_id' => $id]);
    }

    public function test_index_scope_runs_against_constituents(): void
    {
        $user = User::query()->create([
            'name' => 'Index Screener User',
            'email' => 'scr-idx-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);

        $inIndex = Stock::query()->create([
            'symbol' => 'IDXIN'.strtoupper(Str::random(2)),
            'exchange' => 'NSE',
            'name' => 'In Index',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        $outIndex = Stock::query()->create([
            'symbol' => 'IDXOUT'.strtoupper(Str::random(2)),
            'exchange' => 'NSE',
            'name' => 'Out Index',
            'is_active' => true,
            'is_benchmark' => false,
        ]);

        Setting::setValue('index_constituents_nifty50_json', json_encode([$inIndex->symbol]));
        Setting::setValue('index_constituents_nifty50_cached_at', now()->toIso8601String());

        $base = now()->subDays(30)->startOfDay();
        foreach ([$inIndex, $outIndex] as $stock) {
            for ($i = 0; $i < 25; $i++) {
                $c = 100 + $i;
                StockPrice::query()->create([
                    'stock_id' => $stock->id,
                    'price_date' => $base->copy()->addDays($i)->toDateString(),
                    'open_price' => $c,
                    'high_price' => $c + 1,
                    'low_price' => $c - 1,
                    'close_price' => $c,
                    'adjusted_close_price' => $c,
                    'volume' => 10000,
                    'provider_source' => 'test',
                    'data_source' => 'test',
                    'created_at' => now(),
                ]);
            }
        }

        $this->actingAs($user);

        $this->getJson('/api/screeners/meta')
            ->assertOk()
            ->assertJsonFragment(['id' => 'index', 'label' => 'Index constituents'])
            ->assertJsonFragment(['symbol' => 'NIFTY50']);

        $definition = [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'close', 'params' => []],
                        'operator' => 'gt',
                        'right' => ['type' => 'constant', 'value' => 0],
                    ],
                ],
            ],
        ];

        $this->postJson('/api/screeners', [
            'name' => 'Nifty50 screen',
            'scope' => 'index',
            'definition_json' => $definition,
        ])->assertStatus(422);

        $this->postJson('/api/screeners', [
            'name' => 'Nifty50 screen',
            'scope' => 'index',
            'index_symbol' => 'SENSEX',
            'definition_json' => $definition,
        ])->assertStatus(422);

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Nifty50 screen',
            'scope' => 'index',
            'index_symbol' => 'nifty50',
            'definition_json' => $definition,
            'telegram_enabled' => false,
        ]);
        $this->assertSame('index', $created['scope']);
        $this->assertSame('NIFTY50', $created['index_symbol']);
        $this->assertSame('NIFTY50', $created['index']['symbol']);
        $id = $created['id'];

        $run = $this->postJson("/api/screeners/{$id}/run")->assertOk();
        $run->assertJsonPath('data.stats.scanned', 1);
        $run->assertJsonPath('data.stats.matched', 1);
        $runId = $run->json('data.id');

        $this->getJson("/api/screener-runs/{$runId}")
            ->assertOk()
            ->assertJsonPath('data.hits.data.0.symbol', $inIndex->symbol);
    }

    public function test_index_scope_empty_constituents_warns(): void
    {
        $user = User::query()->create([
            'name' => 'Empty Index Screener',
            'email' => 'scr-empty-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);
        $this->actingAs($user);

        $definition = [
            'root' => [
                'type' => 'condition',
                'left' => ['indicator' => 'close', 'params' => []],
                'operator' => 'gt',
                'right' => ['type' => 'constant', 'value' => 0],
            ],
        ];

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Empty Nifty Bank',
            'scope' => 'index',
            'index_symbol' => 'NIFTYBANK',
            'definition_json' => $definition,
            'telegram_enabled' => false,
        ]);
        $id = $created['id'];

        $run = $this->postJson("/api/screeners/{$id}/run")->assertOk();
        $run->assertJsonPath('data.stats.scanned', 0);
        $warnings = $run->json('data.stats.warnings') ?? [];
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('constituents', strtolower(implode(' ', $warnings)));
    }

    public function test_compare_runs_matrix_stacks_hits(): void
    {
        $user = User::query()->create([
            'name' => 'Compare Runs User',
            'email' => 'scr-cmp-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);
        $this->actingAs($user);

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Compare screen',
            'scope' => 'holdings',
            'definition_json' => [
                'root' => [
                    'type' => 'group',
                    'op' => 'AND',
                    'children' => [
                        [
                            'type' => 'condition',
                            'left' => ['indicator' => 'close', 'params' => []],
                            'operator' => 'gt',
                            'right' => ['type' => 'constant', 'value' => 0],
                        ],
                    ],
                ],
            ],
        ]);
        $screenerId = (int) $created['id'];

        $stockA = Stock::query()->create([
            'symbol' => 'AAA',
            'exchange' => 'NSE',
            'name' => 'Alpha',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        $stockB = Stock::query()->create([
            'symbol' => 'BBB',
            'exchange' => 'NSE',
            'name' => 'Beta',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        $stockC = Stock::query()->create([
            'symbol' => 'CCC',
            'exchange' => 'NSE',
            'name' => 'Gamma',
            'is_active' => true,
            'is_benchmark' => false,
        ]);

        $empty = $this->getJson("/api/screeners/{$screenerId}/runs/compare")
            ->assertOk()
            ->json('data');
        $this->assertSame(0, $empty['run_count']);
        $this->assertSame([], $empty['columns']);
        $this->assertSame([], $empty['rows']);

        $runA = ScreenerRun::query()->create([
            'screener_id' => $screenerId,
            'triggered_by' => 'manual',
            'status' => 'completed',
            'started_at' => now()->subHours(3),
            'finished_at' => now()->subHours(3)->addMinutes(1),
            'stats_json' => ['matched' => 2],
        ]);
        $runB = ScreenerRun::query()->create([
            'screener_id' => $screenerId,
            'triggered_by' => 'schedule',
            'status' => 'completed',
            'started_at' => now()->subHours(2),
            'finished_at' => now()->subHours(2)->addMinutes(1),
            'stats_json' => ['matched' => 1],
        ]);
        $runC = ScreenerRun::query()->create([
            'screener_id' => $screenerId,
            'triggered_by' => 'manual',
            'status' => 'completed',
            'started_at' => now()->subHour(),
            'finished_at' => now()->subHour()->addMinutes(1),
            'stats_json' => ['matched' => 2],
        ]);
        ScreenerRun::query()->create([
            'screener_id' => $screenerId,
            'triggered_by' => 'manual',
            'status' => 'running',
            'started_at' => now(),
            'finished_at' => null,
            'stats_json' => ['matched' => 0],
        ]);

        ScreenerRunHit::query()->create([
            'run_id' => $runA->id,
            'stock_id' => $stockA->id,
            'symbol' => 'AAA',
            'exchange' => 'NSE',
            'name' => 'Alpha',
            'metrics_json' => [],
        ]);
        ScreenerRunHit::query()->create([
            'run_id' => $runA->id,
            'stock_id' => $stockB->id,
            'symbol' => 'BBB',
            'exchange' => 'NSE',
            'name' => 'Beta',
            'metrics_json' => [],
        ]);
        ScreenerRunHit::query()->create([
            'run_id' => $runB->id,
            'stock_id' => $stockA->id,
            'symbol' => 'AAA',
            'exchange' => 'NSE',
            'name' => 'Alpha',
            'metrics_json' => [],
        ]);
        ScreenerRunHit::query()->create([
            'run_id' => $runC->id,
            'stock_id' => $stockA->id,
            'symbol' => 'AAA',
            'exchange' => 'NSE',
            'name' => 'Alpha',
            'metrics_json' => [],
        ]);
        ScreenerRunHit::query()->create([
            'run_id' => $runC->id,
            'stock_id' => $stockC->id,
            'symbol' => 'CCC',
            'exchange' => 'NSE',
            'name' => 'Gamma',
            'metrics_json' => [],
        ]);

        $matrix = $this->getJson("/api/screeners/{$screenerId}/runs/compare")
            ->assertOk()
            ->json('data');

        $this->assertSame(3, $matrix['run_count']);
        $this->assertSame(3, $matrix['stock_count']);
        $this->assertSame([$runA->id, $runB->id, $runC->id], array_column($matrix['columns'], 'id'));
        $this->assertSame('Scheduled', $matrix['columns'][1]['trigger_label']);

        $bySymbol = collect($matrix['rows'])->keyBy('symbol');
        $this->assertSame([true, true, true], $bySymbol['AAA']['presence']);
        $this->assertSame([true, false, false], $bySymbol['BBB']['presence']);
        $this->assertSame([false, false, true], $bySymbol['CCC']['presence']);
        $this->assertSame('AAA', $matrix['rows'][0]['symbol']);
    }

    public function test_weight_factor_persists_and_rejects_invalid(): void
    {
        $user = User::query()->create([
            'name' => 'Weight Factor User',
            'email' => 'scr-wf-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);
        $this->actingAs($user);

        $definition = [
            'root' => [
                'type' => 'group',
                'op' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'left' => ['indicator' => 'close'],
                        'operator' => 'gt',
                        'weight_factor' => 0.5,
                        'right' => ['type' => 'constant', 'value' => 100],
                    ],
                ],
            ],
        ];

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Weighted screen',
            'scope' => 'holdings',
            'definition_json' => $definition,
        ]);

        $this->assertSame(0.5, $created['definition_json']['root']['children'][0]['weight_factor']);

        $this->postJson('/api/screeners', [
            'name' => 'Bad weight',
            'scope' => 'holdings',
            'definition_json' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'close'],
                    'operator' => 'gt',
                    'weight_factor' => 'abc',
                    'right' => ['type' => 'constant', 'value' => 1],
                ],
            ],
        ])->assertStatus(422);
    }

    public function test_left_entity_runs_against_index_bars_and_validates(): void
    {
        $user = User::query()->create([
            'name' => 'Entity User',
            'email' => 'scr-ent-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);

        // Holding stock with a wide intraday range (range_pct = 20/100 = 20%).
        $stock = Stock::query()->create([
            'symbol' => 'ENT'.strtoupper(Str::random(3)),
            'exchange' => 'NSE',
            'name' => 'Entity Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        Holding::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'quantity' => 10,
            'avg_buy_price' => 100,
            'invested_amount' => 1000,
            'total_fees' => 0,
            'realized_profit' => 0,
            'updated_at' => now(),
        ]);
        StockPrice::query()->create([
            'stock_id' => $stock->id,
            'price_date' => now()->subDay()->toDateString(),
            'open_price' => 100,
            'high_price' => 110,
            'low_price' => 90,
            'close_price' => 100,
            'adjusted_close_price' => 100,
            'volume' => 10000,
            'provider_source' => 'test',
            'data_source' => 'test',
            'created_at' => now(),
        ]);

        // NIFTY50 benchmark with a narrow range (range_pct = 100/25000 = 0.4%).
        $index = Stock::query()->create([
            'symbol' => 'NIFTY50',
            'exchange' => 'NSE',
            'name' => 'Nifty 50',
            'is_active' => true,
            'is_benchmark' => true,
        ]);
        StockPrice::query()->create([
            'stock_id' => $index->id,
            'price_date' => now()->subDay()->toDateString(),
            'open_price' => 25000,
            'high_price' => 25050,
            'low_price' => 24950,
            'close_price' => 25000,
            'adjusted_close_price' => 25000,
            'volume' => null,
            'provider_source' => 'test',
            'data_source' => 'test',
            'created_at' => now(),
        ]);

        $this->actingAs($user);

        $definition = [
            'root' => [
                'type' => 'condition',
                'left' => ['entity' => 'NIFTY50', 'indicator' => 'range_pct', 'params' => []],
                'operator' => 'lt',
                'right' => ['indicator' => 'range_pct', 'params' => []],
            ],
        ];

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Beats index range',
            'scope' => 'holdings',
            'definition_json' => $definition,
        ]);
        $this->assertSame('NIFTY50', $created['definition_json']['root']['left']['entity']);
        $id = $created['id'];

        $run = $this->postJson("/api/screeners/{$id}/run");
        $run->assertOk();
        $run->assertJsonPath('data.status', 'completed');
        $this->assertSame(1, $run->json('data.stats.matched'));

        $runId = $run->json('data.id');
        $hit = $this->getJson("/api/screener-runs/{$runId}")->json('data.hits.data.0');
        $this->assertSame('NIFTY50', $hit['metrics'][0]['left_entity']);
        $this->assertSame('Nifty 50 range_pct', $hit['metrics'][0]['left']);

        // Unknown entity on the left is rejected.
        $this->postJson('/api/screeners', [
            'name' => 'Bad entity',
            'scope' => 'holdings',
            'definition_json' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['entity' => 'NIFTYBANK', 'indicator' => 'close'],
                    'operator' => 'gt',
                    'right' => ['type' => 'constant', 'value' => 0],
                ],
            ],
        ])->assertStatus(422);

        // Entity on the right side is rejected (RHS always evaluates on the stock).
        $this->postJson('/api/screeners', [
            'name' => 'Bad RHS entity',
            'scope' => 'holdings',
            'definition_json' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'close'],
                    'operator' => 'gt',
                    'right' => ['entity' => 'NIFTY50', 'indicator' => 'close'],
                ],
            ],
        ])->assertStatus(422);
    }

    public function test_backtest_weekdays_matrix_and_session_discard(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-21 12:00:00', config('app.timezone')));

        $user = User::query()->create([
            'name' => 'Backtest User',
            'email' => 'scr-bt-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);

        $stock = Stock::query()->create([
            'symbol' => 'BT'.strtoupper(Str::random(4)),
            'exchange' => 'NSE',
            'name' => 'Backtest Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        Holding::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'quantity' => 5,
            'avg_buy_price' => 100,
            'invested_amount' => 500,
            'total_fees' => 0,
            'realized_profit' => 0,
            'updated_at' => now(),
        ]);

        $base = now()->subDays(40)->startOfDay();
        for ($i = 0; $i < 45; $i++) {
            $c = 100 + $i;
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => $base->copy()->addDays($i)->toDateString(),
                'open_price' => $c,
                'high_price' => $c + 1,
                'low_price' => $c - 1,
                'close_price' => $c,
                'adjusted_close_price' => $c,
                'volume' => 10000,
                'provider_source' => 'test',
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }

        $this->actingAs($user);

        $this->getJson('/api/screeners/meta')
            ->assertOk()
            ->assertJsonPath('data.backtest_scopes.0', 'holdings')
            ->assertJsonFragment(['id' => '15d', 'label' => '15 days']);

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Backtest screen',
            'scope' => 'holdings',
            'definition_json' => [
                'root' => [
                    'type' => 'group',
                    'op' => 'AND',
                    'children' => [
                        [
                            'type' => 'condition',
                            'left' => ['indicator' => 'close'],
                            'operator' => 'gt',
                            'weight_factor' => 1,
                            'right' => ['type' => 'constant', 'value' => 0],
                        ],
                    ],
                ],
            ],
        ]);
        $id = (int) $created['id'];
        $token = 'test-backtest-session-'.Str::random(8);

        $start = $this->postJson("/api/screeners/{$id}/backtest", [
            'range' => '15d',
            'session_token' => $token,
        ])->assertOk();

        $backtestId = (int) $start->json('data.id');
        $completed = (bool) $start->json('completed');
        $guard = 0;
        while (! $completed && $guard < 50) {
            $guard++;
            $cont = $this->postJson("/api/screener-backtests/{$backtestId}/continue")->assertOk();
            $completed = (bool) $cont->json('completed');
        }
        $this->assertTrue($completed);

        $matrix = $this->getJson("/api/screener-backtests/{$backtestId}/matrix")
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($matrix['columns']);
        foreach ($matrix['columns'] as $col) {
            $dow = Carbon::parse($col['id'])->dayOfWeek;
            $this->assertNotContains($dow, [Carbon::SATURDAY, Carbon::SUNDAY]);
        }
        $this->assertSame($stock->symbol, $matrix['rows'][0]['symbol']);
        $this->assertTrue(in_array(true, $matrix['rows'][0]['presence'], true));

        // All scopes are backtestable with the stock-major engine, including the
        // full equity universe.
        $this->getJson('/api/screeners/meta')
            ->assertOk()
            ->assertJsonFragment(['backtest_scopes' => ['holdings', 'watchlist', 'all_equities', 'index']]);

        $universeCreated = app(ScreenerService::class)->create($profile, [
            'name' => 'Universe backtest',
            'scope' => 'all_equities',
            'definition_json' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'close'],
                    'operator' => 'gt',
                    'right' => ['type' => 'constant', 'value' => 0],
                ],
            ],
        ]);
        $universeId = (int) $universeCreated['id'];

        $uniStart = $this->postJson("/api/screeners/{$universeId}/backtest", [
            'range' => '15d',
            'session_token' => $token.'-x',
        ])->assertOk();
        $uniBtId = (int) $uniStart->json('data.id');
        $uniCompleted = (bool) $uniStart->json('completed');
        $guard = 0;
        while (! $uniCompleted && $guard < 50) {
            $guard++;
            $uniCompleted = (bool) $this->postJson("/api/screener-backtests/{$uniBtId}/continue")->assertOk()->json('completed');
        }
        $this->assertTrue($uniCompleted);
        $uniMatrix = $this->getJson("/api/screener-backtests/{$uniBtId}/matrix")->assertOk()->json('data');
        $this->assertNotEmpty($uniMatrix['columns']);
        $uniSymbols = array_column($uniMatrix['rows'], 'symbol');
        $this->assertContains($stock->symbol, $uniSymbols);
        $this->deleteJson("/api/screener-backtests/session/{$token}-x")->assertOk();

        $this->deleteJson("/api/screener-backtests/session/{$token}")
            ->assertOk()
            ->assertJsonPath('deleted', 1);
        $this->assertDatabaseMissing('portfolio_screener_backtests', ['id' => $backtestId]);

        // Per-date results are persistent: they survive the session discard
        // and are served by the screener-level matrix endpoint.
        $this->assertDatabaseHas('portfolio_screener_backtest_days', ['screener_id' => $id]);
        $persisted = $this->getJson("/api/screeners/{$id}/backtest/matrix")
            ->assertOk()
            ->json('data');
        $this->assertSame(count($matrix['columns']), count($persisted['columns']));
        $this->assertSame($stock->symbol, $persisted['rows'][0]['symbol']);

        Carbon::setTestNow();
    }

    public function test_completed_run_fills_backtest_day_cache_and_backtest_reuses_it(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-21 18:30:00', config('app.timezone')));

        $user = User::query()->create([
            'name' => 'Run Cache User',
            'email' => 'scr-rc-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);

        $stock = Stock::query()->create([
            'symbol' => 'RC'.strtoupper(Str::random(4)),
            'exchange' => 'NSE',
            'name' => 'Run Cache Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        Holding::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'quantity' => 5,
            'avg_buy_price' => 100,
            'invested_amount' => 500,
            'total_fees' => 0,
            'realized_profit' => 0,
            'updated_at' => now(),
        ]);
        $base = now()->subDays(40)->startOfDay();
        for ($i = 0; $i < 45; $i++) {
            $c = 100 + $i;
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => $base->copy()->addDays($i)->toDateString(),
                'open_price' => $c,
                'high_price' => $c + 1,
                'low_price' => $c - 1,
                'close_price' => $c,
                'adjusted_close_price' => $c,
                'volume' => 10000,
                'provider_source' => 'test',
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }

        $this->actingAs($user);

        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Run cache screen',
            'scope' => 'holdings',
            'definition_json' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'close'],
                    'operator' => 'gt',
                    'right' => ['type' => 'constant', 'value' => 0],
                ],
            ],
        ]);
        $id = (int) $created['id'];

        // A completed run (manual here; scheduled cron runs use the same path)
        // writes today's result into the per-date backtest cache.
        $this->postJson("/api/screeners/{$id}/run")->assertOk();
        $today = now()->toDateString();
        $day = ScreenerBacktestDay::query()
            ->where('screener_id', $id)
            ->where('as_of_date', $today)
            ->first();
        $this->assertNotNull($day);
        $this->assertSame(1, (int) $day->matched);
        $this->assertSame($stock->symbol, ScreenerBacktestHit::query()
            ->where('screener_id', $id)
            ->where('as_of_date', $today)
            ->value('symbol'));

        // Running again the same day overwrites (still one row per date).
        $this->postJson("/api/screeners/{$id}/run")->assertOk();
        $this->assertSame(1, ScreenerBacktestDay::query()->where('screener_id', $id)->count());

        // A 15-day backtest reuses the run-filled date and computes only the rest.
        $start = $this->postJson("/api/screeners/{$id}/backtest", [
            'range' => '15d',
            'session_token' => 'rc-'.Str::random(8),
        ])->assertOk();
        $btId = (int) $start->json('data.id');
        $completed = (bool) $start->json('completed');
        $data = $start->json('data');
        $guard = 0;
        while (! $completed && $guard < 50) {
            $guard++;
            $cont = $this->postJson("/api/screener-backtests/{$btId}/continue")->assertOk();
            $completed = (bool) $cont->json('completed');
            $data = $cont->json('data');
        }
        $this->assertTrue($completed);
        $this->assertSame(1, (int) $data['stats']['days_reused']);
        $this->assertSame((int) $data['stats']['day_total'], ScreenerBacktestDay::query()->where('screener_id', $id)->count());

        Carbon::setTestNow();
    }

    public function test_backtest_reuses_saved_dates_and_clears_on_edit_or_clear_history(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-21 12:00:00', config('app.timezone')));

        $user = User::query()->create([
            'name' => 'Backtest Cache User',
            'email' => 'scr-btc-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profile = $this->defaultPortfolioFor($user);

        $stock = Stock::query()->create([
            'symbol' => 'BTC'.strtoupper(Str::random(3)),
            'exchange' => 'NSE',
            'name' => 'Backtest Cache Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        Holding::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'quantity' => 5,
            'avg_buy_price' => 100,
            'invested_amount' => 500,
            'total_fees' => 0,
            'realized_profit' => 0,
            'updated_at' => now(),
        ]);
        $base = now()->subDays(40)->startOfDay();
        for ($i = 0; $i < 45; $i++) {
            $c = 100 + $i;
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => $base->copy()->addDays($i)->toDateString(),
                'open_price' => $c,
                'high_price' => $c + 1,
                'low_price' => $c - 1,
                'close_price' => $c,
                'adjusted_close_price' => $c,
                'volume' => 10000,
                'provider_source' => 'test',
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }

        $this->actingAs($user);

        $definition = [
            'root' => [
                'type' => 'condition',
                'left' => ['indicator' => 'close'],
                'operator' => 'gt',
                'right' => ['type' => 'constant', 'value' => 0],
            ],
        ];
        $created = app(ScreenerService::class)->create($profile, [
            'name' => 'Backtest cache screen',
            'scope' => 'holdings',
            'definition_json' => $definition,
        ]);
        $id = (int) $created['id'];
        $token = 'bt-cache-'.Str::random(8);

        $runBacktest = function (string $sessionToken) use ($id) {
            $start = $this->postJson("/api/screeners/{$id}/backtest", [
                'range' => '15d',
                'session_token' => $sessionToken,
            ])->assertOk();
            $btId = (int) $start->json('data.id');
            $completed = (bool) $start->json('completed');
            $data = $start->json('data');
            $guard = 0;
            while (! $completed && $guard < 50) {
                $guard++;
                $cont = $this->postJson("/api/screener-backtests/{$btId}/continue")->assertOk();
                $completed = (bool) $cont->json('completed');
                $data = $cont->json('data');
            }
            $this->assertTrue(
                $completed,
                'Backtest did not complete: '.json_encode($data, JSON_THROW_ON_ERROR),
            );

            return $data;
        };

        // First run computes everything; nothing reused.
        $first = $runBacktest($token.'-1');
        $dayTotal = (int) $first['stats']['day_total'];
        $this->assertGreaterThan(0, $dayTotal);
        $this->assertSame(0, (int) $first['stats']['days_reused']);
        $this->assertSame($dayTotal, ScreenerBacktestDay::query()->where('screener_id', $id)->count());
        $firstVersionId = (int) ScreenerBacktestDay::query()->where('screener_id', $id)->value('screener_version_id');

        // Second run: every date already saved → fully reused, zero scanning.
        // Deleting the price history proves results come from the DB, not recomputation.
        StockPrice::query()->where('stock_id', $stock->id)->delete();
        $second = $runBacktest($token.'-2');
        $this->assertSame($dayTotal, (int) $second['stats']['days_reused']);
        $this->assertSame(0, (int) $second['stats']['scanned']);
        $matrix = $this->getJson("/api/screeners/{$id}/backtest/matrix")->assertOk()->json('data');
        $this->assertSame($stock->symbol, $matrix['rows'][0]['symbol']);

        // Saving without changing conditions keeps saved results.
        $this->putJson("/api/screeners/{$id}", [
            'name' => 'Backtest cache screen renamed',
            'scope' => 'holdings',
            'definition_json' => $definition,
        ])->assertOk();
        $this->assertSame($dayTotal, ScreenerBacktestDay::query()->where('screener_id', $id)->count());

        // Changing conditions creates a new semantic version. The old cache
        // remains available for historical audit, while the current-version
        // matrix starts empty and cannot reuse incompatible evidence.
        $this->putJson("/api/screeners/{$id}", [
            'name' => 'Backtest cache screen renamed',
            'scope' => 'holdings',
            'definition_json' => [
                'root' => [
                    'type' => 'condition',
                    'left' => ['indicator' => 'close'],
                    'operator' => 'gt',
                    'right' => ['type' => 'constant', 'value' => 5],
                ],
            ],
        ])->assertOk();
        $this->assertSame($dayTotal, ScreenerBacktestDay::query()->where('screener_id', $id)->count());
        $this->assertSame($dayTotal, ScreenerBacktestDay::query()->where('screener_id', $id)->where('screener_version_id', $firstVersionId)->count());
        $secondVersionId = (int) ScreenerVersion::query()
            ->where('screener_id', $id)
            ->where('version', (int) Screener::query()->findOrFail($id)->artifact_version)
            ->value('id');
        $this->assertNotSame($firstVersionId, $secondVersionId);
        $this->assertSame(0, ScreenerBacktestDay::query()->where('screener_id', $id)->where('screener_version_id', $secondVersionId)->count());
        $this->assertSame(0, $this->getJson("/api/screeners/{$id}/backtest/matrix")->assertOk()->json('data.run_count'));

        // Rebuild results, then Clear history wipes them too.
        // Restore the fixture bars after the cache-reuse proof; the rebuild is
        // expected to exercise evaluation for the new semantic version.
        for ($i = 0; $i < 45; $i++) {
            $c = 100 + $i;
            StockPrice::query()->create([
                'stock_id' => $stock->id,
                'price_date' => $base->copy()->addDays($i)->toDateString(),
                'open_price' => $c,
                'high_price' => $c + 1,
                'low_price' => $c - 1,
                'close_price' => $c,
                'adjusted_close_price' => $c,
                'volume' => 10000,
                'provider_source' => 'test',
                'data_source' => 'test',
                'created_at' => now(),
            ]);
        }
        $third = $runBacktest($token.'-3');
        $this->assertSame(0, (int) $third['stats']['days_reused']);
        $this->assertSame($dayTotal * 2, ScreenerBacktestDay::query()->where('screener_id', $id)->count());
        $this->deleteJson("/api/screeners/{$id}/runs")
            ->assertOk()
            ->assertJsonPath('backtest_days_cleared', $dayTotal * 2);
        $this->assertSame(0, ScreenerBacktestDay::query()->where('screener_id', $id)->count());
        $empty = $this->getJson("/api/screeners/{$id}/backtest/matrix")->assertOk()->json('data');
        $this->assertSame(0, $empty['run_count']);

        Carbon::setTestNow();
    }
}
