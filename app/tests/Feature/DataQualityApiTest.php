<?php

namespace Tests\Feature;

use App\Jobs\DiscoverCorporateActionSources;
use App\Models\CorporateAction;
use App\Models\DataQualityIssue;
use App\Models\DataQualityIssueResolution;
use App\Models\IdentityConflictQuarantine;
use App\Models\Setting;
use App\Models\PortfolioProfile;
use App\Models\PriceAdjustmentFactor;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\CorporateActionPriceRepairService;
use App\Services\DataQualityLegacyCorporateActionMigrationService;
use App\Services\DataQualityCorporateActionSyncService;
use App\Services\DataQualityResolutionService;
use App\Services\Bhavcopy\NsePriceIdentityEvidence;
use App\Services\Bhavcopy\BhavcopyStockMatcher;
use App\Http\Middleware\EnsureAuthSessionRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesDataQualityFixtures;
use Tests\TestCase;

class DataQualityApiTest extends TestCase
{
    use CreatesDataQualityFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->withHeaders([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost',
        ]);
    }

    public function test_admin_can_accept_pending_issue(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/accept", ['notes' => 'Approved'])
            ->assertOk()
            ->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_ACCEPTED);
    }

    public function test_identity_quarantine_admin_visibility_and_exact_corrected_source_resolution(): void
    {
        $admin = $this->createAdminUser();
        $stock = $this->createDataQualityStock('IDQ');
        $oldSha = str_repeat('a', 64);
        $newSha = str_repeat('b', 64);
        app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', '2026-11-27', $oldSha, [
            $stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => []],
        ]);
        \Illuminate\Support\Facades\DB::table('portfolio_universe_price_session_outcomes')->insert([
            'stock_id' => $stock->id, 'exchange' => 'NSE', 'session_date' => '2026-11-27',
            'outcome' => 'systemic_error', 'reason' => 'identity_conflict', 'failure_stage' => 'identity_validation',
            'source_revision_sha256' => $oldSha, 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = IdentityConflictQuarantine::query()->firstOrFail();
        $canonical = ['symbol' => (string) $stock->symbol, 'series' => (string) $stock->series, 'isin' => strtoupper(trim((string) $stock->isin))];
        Setting::query()->create(['setting_key' => 'universe_price_sync_bulk_receipts_v1', 'setting_value' => json_encode([
            'entries' => ['NSE:2026-11-27' => ['exchange' => 'NSE', 'date' => '2026-11-27', 'status' => 'applied',
                'source_revision_sha256' => $newSha, 'validated_identity_evidence' => [(string) $stock->id => $canonical]]],
        ], JSON_THROW_ON_ERROR)]);

        $this->actingAs($admin)->getJson('/api/admin/identity-conflict-quarantines')->assertOk()
            ->assertJsonPath('data.quarantines.0.stock_id', $stock->id);
        $this->assertArrayHasKey($stock->id, app(\App\Services\DataQualityGuardService::class)->blockedStockIdMap([$stock->id]));
        $this->actingAs($admin)->postJson("/api/admin/identity-conflict-quarantines/{$row->id}/resolve", [
            'resolution_type' => 'corrected_source', 'corrected_source_sha256' => $newSha,
            'review_note' => 'Reviewed exact corrected exchange source identity.',
        ])->assertOk()->assertJsonPath('data.resolution_type', 'corrected_source');
        $this->assertSame($admin->id, $row->fresh()->resolved_by);
        $this->assertArrayNotHasKey($stock->id, app(\App\Services\DataQualityGuardService::class)->blockedStockIdMap([$stock->id]));
    }

    public function test_identity_quarantine_routes_inherit_admin_session_role_and_stateful_api_contracts(): void
    {
        $routes = [
            ['GET', '/api/admin/identity-conflict-quarantines'],
            ['POST', '/api/admin/identity-conflict-quarantines/1/legacy-evidence'],
            ['POST', '/api/admin/identity-conflict-quarantines/1/resolve'],
        ];

        foreach ($routes as [$method, $uri]) {
            $route = app('router')->getRoutes()->match(Request::create($uri, $method));
            $middleware = app('router')->gatherRouteMiddleware($route);

            $this->assertContains(\Illuminate\Auth\Middleware\Authenticate::class.':sanctum', $middleware, "{$method} {$uri} must require Sanctum authentication.");
            $this->assertContains(EnsureAuthSessionRole::class, $middleware, "{$method} {$uri} must enforce selected session role and stale-tab identity.");
            $this->assertContains(\App\Http\Middleware\ResolveActivePortfolio::class, $middleware, "{$method} {$uri} must remain in the authenticated API route group.");
            $this->assertContains(\App\Http\Middleware\EnsureUserIsAdmin::class, $middleware, "{$method} {$uri} must require Admin authorization.");
            $this->assertContains(\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class, $middleware, "{$method} {$uri} must retain Sanctum's stateful browser/CSRF middleware.");
        }

        $this->assertSame(\App\Http\Middleware\RequireSessionCsrfToken::class, config('sanctum.middleware.validate_csrf_token'));
    }

    public function test_identity_quarantine_openapi_contract_documents_browser_role_identity_and_csrf_headers(): void
    {
        $spec = json_decode(
            file_get_contents(base_path('openapi/identity-conflict-quarantine.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $paths = $spec['paths'];
        $this->assertCount(3, $paths);

        foreach ($paths as $path => $operations) {
            foreach ($operations as $operation) {
                $references = array_column($operation['parameters'] ?? [], '$ref');
                $this->assertContains('#/components/parameters/AdminBrowserContext', $references, "{$path} must document selected Admin browser context.");
                $this->assertContains('#/components/parameters/RenderedBrowserIdentity', $references, "{$path} must document stale-tab identity binding.");
                if (strtoupper((string) array_key_first($operations)) !== 'GET') {
                    $this->assertContains('#/components/parameters/BrowserCsrfToken', $references, "{$path} mutation must document its stateful browser CSRF token.");
                    $this->assertContains('#/components/parameters/BrowserXsrfToken', $references, "{$path} mutation must document Sanctum's compatibility CSRF header.");
                }
            }
        }

        $parameters = $spec['components']['parameters'];
        $this->assertSame(['admin'], $parameters['AdminBrowserContext']['schema']['enum']);
        $this->assertSame('X-Stox-Auth-User', $parameters['RenderedBrowserIdentity']['name']);
        $this->assertSame('X-CSRF-TOKEN', $parameters['BrowserCsrfToken']['name']);
        $this->assertSame('X-XSRF-TOKEN', $parameters['BrowserXsrfToken']['name']);
    }

    public function test_identity_quarantine_routes_reject_wrong_browser_context_and_stale_admin_tab_before_mutation(): void
    {
        $stock = $this->createDataQualityStock('AUTHIDQ');
        app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', '2026-11-27', str_repeat('d', 64), [
            $stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => []],
        ]);
        $quarantine = IdentityConflictQuarantine::query()->firstOrFail();
        $admin = $this->createAdminUser();
        $replacementAdmin = $this->createAdminUser();

        $this->actingAs($admin)
            ->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/admin/identity-conflict-quarantines')
            ->assertUnauthorized();

        $this->actingAs($admin)
            ->withHeader('X-Stox-Auth-User', (string) $replacementAdmin->id)
            ->postJson("/api/admin/identity-conflict-quarantines/{$quarantine->id}/resolve", [
                'resolution_type' => 'corrected_source',
                'corrected_source_sha256' => str_repeat('e', 64),
                'review_note' => 'Stale browser identity must be rejected before any resolution.',
            ])
            ->assertUnauthorized();

        $this->assertNull($quarantine->fresh()->resolved_at);
        $this->assertDatabaseCount('portfolio_identity_conflict_resolution_events', 0);
    }

    public function test_explicit_admin_api_token_keeps_its_existing_nonbrowser_context_contract(): void
    {
        $admin = $this->createAdminUser();
        $token = $admin->createToken('identity-quarantine-test', ['*'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('X-Stox-Auth-Context', 'investor')
            ->getJson('/api/admin/identity-conflict-quarantines')
            ->assertOk();
    }

    public function test_identity_quarantine_resolution_rejects_same_digest_and_is_admin_only(): void
    {
        $stock = $this->createDataQualityStock('IDQ2');
        app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', '2026-11-27', str_repeat('c', 64), [
            $stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => []],
        ]);
        $row = IdentityConflictQuarantine::query()->firstOrFail();
        $this->postJson("/api/admin/identity-conflict-quarantines/{$row->id}/resolve", [
            'resolution_type' => 'corrected_source', 'corrected_source_sha256' => str_repeat('c', 64),
            'review_note' => 'Should remain unresolved until corrected source.',
        ])->assertUnauthorized();
        $admin = $this->createAdminUser();
        $this->actingAs($admin)->postJson("/api/admin/identity-conflict-quarantines/{$row->id}/resolve", [
            'resolution_type' => 'corrected_source', 'corrected_source_sha256' => str_repeat('c', 64),
            'review_note' => 'Same source cannot prove correction.',
        ])->assertUnprocessable();
        $this->assertNull($row->fresh()->resolved_at);
    }

    public function test_corporate_action_resolution_accepts_ex_date_only_for_exact_approved_pair_and_complete_active_repair(): void
    {
        $stock = $this->createDataQualityStock('LIFECYCLE');
        $oldIsin = 'INE111A01010';
        $newIsin = 'INE111A01028';
        $stock->update(['isin' => $newIsin]);
        $price = StockPrice::query()->create(['stock_id' => $stock->id, 'price_date' => '2026-11-26',
            'open_price' => 100, 'high_price' => 110, 'low_price' => 90, 'close_price' => 100,
            'adjusted_close_price' => 100, 'volume' => 1000, 'data_source' => 'test', 'created_at' => now()]);
        $issue = $this->createPendingExchangeIssue($stock, ['ex_date' => '2026-11-27', 'corporate_action_type' => 'split']);
        $admin = $this->createAdminUser();
        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", [
            'applied_ratio' => 2, 'manual_evidence_override' => true, 'confirm_manual_evidence_override' => true,
            'historical_isin' => $oldIsin, 'historical_valid_from' => '2026-11-20',
        ])->assertOk();
        $factor = PriceAdjustmentFactor::query()->where('issue_id', $issue->id)->firstOrFail();
        app(CorporateActionPriceRepairService::class)->repairPendingFactors(factorId: $factor->id, dryRun: false);
        app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', '2026-11-27', str_repeat('f', 64), [
            $stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => [[
                'canonical' => ['symbol' => $stock->symbol, 'series' => $stock->series, 'isin' => $oldIsin],
                'observed' => ['symbol' => $stock->symbol, 'series' => $stock->series, 'isin' => $newIsin],
            ]]],
        ]);
        $quarantine = IdentityConflictQuarantine::query()->firstOrFail();
        $url = "/api/admin/identity-conflict-quarantines/{$quarantine->id}/resolve";
        $request = ['resolution_type' => 'corporate_action', 'corporate_action_issue_id' => $issue->id,
            'factor_id' => $factor->id, 'review_note' => 'Reviewed approved exact transition and completed repair proof.'];

        $factor->update(['is_active' => false]);
        $this->actingAs($admin)->postJson($url, $request)->assertUnprocessable();
        $this->assertNull($quarantine->fresh()->resolved_at);
        $factor->update(['is_active' => true]);
        $extra = StockPrice::query()->create(['stock_id' => $stock->id, 'price_date' => '2026-11-25',
            'open_price' => 80, 'high_price' => 90, 'low_price' => 70, 'close_price' => 80,
            'adjusted_close_price' => 80, 'volume' => 500, 'data_source' => 'test', 'created_at' => now()]);
        $this->actingAs($admin)->postJson($url, $request)->assertUnprocessable();
        $this->assertNull($quarantine->fresh()->resolved_at);
        $extra->delete();
        $this->actingAs($admin)->postJson($url, $request)->assertOk()
            ->assertJsonPath('data.resolution_type', 'corporate_action');
        $this->assertNotNull($quarantine->fresh()->resolved_at);
        $this->assertSame(1, DB::table('portfolio_price_adjustment_repair_snapshots')->where('factor_id', $factor->id)->count());

        foreach (['2026-11-25', '2026-11-30'] as $session) {
            app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', $session, hash('sha256', $session), [
                $stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => [[
                    'canonical' => ['symbol' => $stock->symbol, 'series' => $stock->series, 'isin' => $oldIsin],
                    'observed' => ['symbol' => $stock->symbol, 'series' => $stock->series, 'isin' => $newIsin],
                ]]],
            ]);
            $sessionRow = IdentityConflictQuarantine::query()->whereDate('session_date', $session)->firstOrFail();
            $this->actingAs($admin)->postJson("/api/admin/identity-conflict-quarantines/{$sessionRow->id}/resolve", $request)
                ->assertOk()->assertJsonPath('data.resolution_type', 'corporate_action');
        }
    }

    public function test_legacy_migration_backfills_exact_samples_and_persists_incomplete_scope_marker(): void
    {
        $first = $this->createDataQualityStock('LEGACY_EXACT');
        $other = $this->createDataQualityStock('LEGACY_OTHER');
        Setting::query()->create(['setting_key' => 'universe_price_sync_bulk_receipts_v1', 'setting_value' => json_encode([
            'entries' => ['NSE:2026-11-27' => ['exchange' => 'NSE', 'date' => '2026-11-27', 'status' => 'identity_conflict',
                'identity_conflicts' => 2, 'identity_conflict_samples' => [['stock_id' => $first->id]],
                'identity_conflict_samples_truncated' => true, 'source_revision_sha256' => str_repeat('9', 64)]],
        ], JSON_THROW_ON_ERROR)]);
        $migration = require database_path('migrations/2026_11_29_120001_create_identity_conflict_quarantines.php');
        $migration->up();
        $this->assertDatabaseHas('portfolio_identity_conflict_quarantines', ['stock_id' => $first->id]);
        $this->assertDatabaseHas('portfolio_identity_conflict_scopes', ['exchange' => 'NSE', 'session_date' => '2026-11-27',
            'source_sha256' => str_repeat('9', 64), 'state' => 'identity_inventory_incomplete']);
        $blocked = app(\App\Services\DataQualityGuardService::class)->blockedStockIdMap([$first->id, $other->id]);
        $this->assertArrayHasKey($first->id, $blocked);
        $this->assertArrayNotHasKey($other->id, $blocked);
        $this->assertSame(1, DB::table('portfolio_identity_conflict_scopes')->count(), 'Migration recovery is idempotent.');
    }

    public function test_identity_quarantine_migration_refuses_destructive_rollback_with_evidence(): void
    {
        $stock = $this->createDataQualityStock('IDQ3');
        app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', '2026-11-27', str_repeat('e', 64), [
            $stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => []],
        ]);
        $migration = require database_path('migrations/2026_11_29_120001_create_identity_conflict_quarantines.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve durable quarantine evidence.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('contains durable evidence', $exception->getMessage());
        }
        $this->assertDatabaseHas('portfolio_identity_conflict_quarantines', ['stock_id' => $stock->id]);
    }

    public function test_authenticated_admin_can_explicitly_accept_corporate_action_without_collected_evidence(): void
    {
        [$stock, $issue] = $this->createBnagrochemIssue();
        $admin = $this->createAdminUser();

        $this->assertSame(0, $issue->evidences()->count());
        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", [
            'applied_ratio' => 10,
            'manual_evidence_override' => true,
            'confirm_manual_evidence_override' => true,
            'manual_source_reference' => 'Owner-verified off-platform circular',
            'manual_justification' => 'Independent review confirmed the split terms.',
        ])->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_ACCEPTED);

        $resolution = $issue->fresh()->resolutions()->latest('id')->firstOrFail();
        $this->assertSame('admin_verified_manual_override', $resolution->metadata['provenance']);
        $this->assertSame($admin->id, $resolution->resolved_by);
        $this->assertSame('Owner-verified off-platform circular', $resolution->metadata['manual_override_context']['source_reference']);
        $this->assertSame(1, PriceAdjustmentFactor::query()->where('issue_id', $issue->id)->where('is_active', true)->count());
        $this->assertSame(PriceAdjustmentFactor::REPAIR_STATUS_PENDING, PriceAdjustmentFactor::query()->where('issue_id', $issue->id)->firstOrFail()->metadata['ohlcv_repair_status']);
        $this->assertSame(0, StockPrice::query()->where('stock_id', $stock->id)->count(), 'Approval must stage F042 only; it must not directly rewrite prices.');
    }

    public function test_admin_can_preview_and_create_manual_corporate_action_without_stox_evidence(): void
    {
        $stock = $this->createDataQualityStock('MANUALCA');
        StockPrice::query()->create(['stock_id' => $stock->id, 'price_date' => '2026-01-01', 'open_price' => 100, 'high_price' => 110, 'low_price' => 90, 'close_price' => 100, 'volume' => 1000, 'data_source' => 'test']);
        $admin = $this->createAdminUser();
        $request = ['stock_id' => $stock->id, 'corporate_action_type' => 'split', 'ex_date' => '2026-02-01', 'applied_ratio' => 2];

        $preview = $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions/preview', $request)
            ->assertOk()->assertJsonPath('data.affected_price_rows', 1)
            ->assertJsonPath('data.sample_rows.0.close_after', 50)
            ->assertJsonPath('data.writes_prices', false);
        $this->assertDatabaseHas('portfolio_stock_prices', ['stock_id' => $stock->id, 'close_price' => 100]);

        $createPayload = $request + ['preview_confirmed' => true, 'preview_token' => $preview->json('data.preview_token'), 'source_reference' => 'External circular'];
        $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions', $createPayload)
            ->assertCreated()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_PENDING_REVIEW)
            ->assertJsonPath('data.detection_source', 'admin_manual_entry');
        $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions', $createPayload)->assertStatus(409);
        $newPreview = $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions/preview', $request)->assertOk();
        $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions', $request + [
            'preview_confirmed' => true, 'preview_token' => $newPreview->json('data.preview_token'),
        ])->assertStatus(409);
        $issue = DataQualityIssue::query()->where('stock_id', $stock->id)->firstOrFail();
        $this->assertSame(0, $issue->evidences()->count());
        $this->assertSame('External circular', $issue->detection_payload['source_reference']);
        $this->assertSame($admin->id, $issue->detection_payload['entered_by']);
        $this->assertDatabaseMissing('portfolio_price_adjustment_factors', ['issue_id' => $issue->id]);
    }

    public function test_manual_corporate_action_ratio_must_fit_factor_precision(): void
    {
        $stock = $this->createDataQualityStock('MANUALPRECISION');
        $admin = $this->createAdminUser();
        $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions/preview', [
            'stock_id' => $stock->id, 'corporate_action_type' => 'split',
            'ex_date' => '2026-02-01', 'applied_ratio' => '0.0000001',
        ])->assertUnprocessable()->assertJsonValidationErrors(['applied_ratio']);
    }

    public function test_manual_corporate_action_requires_preview_confirmation_and_admin(): void
    {
        $stock = $this->createDataQualityStock('MANUALCA');
        $this->actingAs($this->createAdminUser())->postJson('/api/data-quality/manual-corporate-actions', [
            'stock_id' => $stock->id, 'corporate_action_type' => 'bonus', 'ex_date' => '2026-02-01', 'applied_ratio' => 0.5,
        ])->assertUnprocessable()->assertJsonValidationErrors(['preview_confirmed']);
        $this->assertSame(0, DataQualityIssue::query()->count());
        $this->assertSame(0, DataQualityIssue::query()->count());
    }

    public function test_manual_corporate_action_rejects_a_preview_for_different_action_inputs(): void
    {
        $stock = $this->createDataQualityStock('MANUALCA');
        $admin = $this->createAdminUser();
        $preview = $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions/preview', [
            'stock_id' => $stock->id, 'corporate_action_type' => 'split', 'ex_date' => '2026-02-01', 'applied_ratio' => 2,
        ])->assertOk();
        $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions', [
            'stock_id' => $stock->id, 'corporate_action_type' => 'bonus', 'ex_date' => '2026-02-01', 'applied_ratio' => 2,
            'preview_confirmed' => true, 'preview_token' => $preview->json('data.preview_token'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['preview_token']);
        $this->assertSame(0, DataQualityIssue::query()->count());
    }

    public function test_manual_corporate_action_rejects_preview_after_price_rows_change(): void
    {
        $stock = $this->createDataQualityStock('MANUALCA');
        $price = StockPrice::query()->create(['stock_id' => $stock->id, 'price_date' => '2026-01-01', 'open_price' => 100, 'high_price' => 110, 'low_price' => 90, 'close_price' => 100, 'volume' => 1000, 'data_source' => 'test']);
        $admin = $this->createAdminUser();
        $request = ['stock_id' => $stock->id, 'corporate_action_type' => 'split', 'ex_date' => '2026-02-01', 'applied_ratio' => 2];
        $preview = $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions/preview', $request)->assertOk();
        $price->update(['close_price' => 99]);
        $this->actingAs($admin)->postJson('/api/data-quality/manual-corporate-actions', $request + [
            'preview_confirmed' => true, 'preview_token' => $preview->json('data.preview_token'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['preview_token']);
        $this->assertSame(0, DataQualityIssue::query()->count());
    }

    public function test_approved_admin_transition_matches_only_its_historical_isin_interval_against_vgl_receipt(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/vgl-nse-bhavcopy-2026-11-27.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2c2af4f26d7e76098e5e9ddcb6654fafdf6eb418b64a5f3cd8c80aed21a5685e', $fixture['provenance']['source_csv_sha256']);
        $this->assertSame('INE273D01035', $fixture['row']['isin']);

        $stock = $this->createDataQualityStock('VGL');
        $stock->update(['isin' => 'INE273D01035']);
        $issue = $this->createPendingExchangeIssue($stock, [
            'ex_date' => '2026-11-26', 'suggested_ratio' => 2.5, 'latest_suggested_ratio' => 2.5,
            'raw_payload' => ['source' => 'official_historical_transition_review'],
        ]);
        $resolver = app(NsePriceIdentityEvidence::class);
        self::assertNull($resolver->canonicalIsin(['symbol' => 'VGL', 'isin' => 'INE273D01027'], '2026-11-25'));

        $admin = $this->createAdminUser();
        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", [
            'applied_ratio' => 2.5,
            'manual_evidence_override' => true,
            'confirm_manual_evidence_override' => true,
            'historical_isin' => 'INE273D01027',
            'historical_valid_from' => '2026-11-20',
        ])->assertOk();

        self::assertSame('INE273D01035', $resolver->canonicalIsin(['symbol' => 'VGL', 'isin' => 'INE273D01027'], '2026-11-25'));
        self::assertNull($resolver->canonicalIsin(['symbol' => 'VGL', 'isin' => 'INE273D01027'], '2026-11-19'));
        self::assertNull($resolver->canonicalIsin(['symbol' => 'VGL', 'isin' => 'INE273D01027'], '2026-11-26'));
        self::assertNull($resolver->canonicalIsin(['symbol' => 'OTHER', 'isin' => 'INE273D01027'], '2026-11-25'));
        $matched = app(BhavcopyStockMatcher::class)->match(collect([$stock]), [[
            'symbol' => $fixture['row']['symbol'], 'series' => $fixture['row']['series'],
            'isin' => $fixture['row']['isin'], 'price_date' => $fixture['row']['trade_date'],
            'scrip_code' => $fixture['row']['instrument_id'], 'close' => (float) $fixture['row']['close'],
        ]], 'NSE');
        self::assertSame([$stock->id], array_keys($matched['rows_by_stock_id']));
        self::assertSame([], $matched['historical_stock_ids'], 'The official current ISIN row is ordinary membership, not retroactive historical authorization.');
    }

    public function test_multiple_accepted_historical_isin_intervals_resolve_the_matching_transition(): void
    {
        $stock = $this->createDataQualityStock('CHAINX');
        $stock->update(['isin' => 'INE000A01003']);
        $admin = $this->createAdminUser();

        foreach ([
            ['ex_date' => '2026-03-02', 'valid_from' => '2025-10-13', 'isin' => 'INE000A01001'],
            ['ex_date' => '2026-11-27', 'valid_from' => '2026-03-02', 'isin' => 'INE000A01002'],
        ] as $transition) {
            $this->createAcceptedHistoricalTransition($stock, $admin->id, $transition['ex_date'], $transition['valid_from'], $transition['isin']);
        }

        $resolver = app(NsePriceIdentityEvidence::class);
        self::assertSame('INE000A01003', $resolver->canonicalIsin([
            'symbol' => 'CHAINX', 'isin' => 'INE000A01001',
        ], '2025-11-01'));
        self::assertSame('INE000A01003', $resolver->canonicalIsin([
            'symbol' => 'CHAINX', 'isin' => 'INE000A01002',
        ], '2026-06-01'));
        self::assertNull($resolver->canonicalIsin([
            'symbol' => 'CHAINX', 'isin' => 'INE000A01001',
        ], '2026-03-02'));
    }

    public function test_invalid_or_duplicate_historical_intervals_fail_closed(): void
    {
        $stock = $this->createDataQualityStock('CHAINNEG');
        $stock->update(['isin' => 'INE000A01003']);
        $admin = $this->createAdminUser();
        $resolver = app(NsePriceIdentityEvidence::class);

        // The acceptance API rejects impossible dates; persisted malformed evidence must also fail closed.
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-03-02', '2025-02-31', 'INE000A01001');
        self::assertNull($resolver->canonicalIsin([
            'symbol' => 'CHAINNEG', 'isin' => 'INE000A01001',
        ], '2025-03-01'));

        // Two accepted records authorizing the same observed identity/date are ambiguous.
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-03-02', '2025-10-13', 'INE000A01002');
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-02-15', '2025-10-13', 'INE000A01002');
        self::assertNull($resolver->canonicalIsin([
            'symbol' => 'CHAINNEG', 'isin' => 'INE000A01002',
        ], '2025-11-01'));
    }

    public function test_overlapping_intervals_for_different_historical_isins_fail_closed(): void
    {
        $stock = $this->createDataQualityStock('CROSSX');
        $stock->update(['isin' => 'INE000A01003']);
        $admin = $this->createAdminUser();
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-03-02', '2025-10-13', 'INE000A01001');
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-11-27', '2026-02-15', 'INE000A01002');
        $resolver = app(NsePriceIdentityEvidence::class);
        self::assertNull($resolver->canonicalIsin(['symbol' => 'CROSSX', 'isin' => 'INE000A01001'], '2025-11-01'));
        self::assertNull($resolver->canonicalIsin(['symbol' => 'CROSSX', 'isin' => 'INE000A01002'], '2026-06-01'));
    }

    public function test_duplicate_current_stock_identity_and_static_fallback_conflict_fail_closed(): void
    {
        $duplicate = $this->createDataQualityStock('DUPX');
        $duplicate->update(['isin' => 'INE000A01003']);
        $resolver = app(NsePriceIdentityEvidence::class);
        $sameIsinOtherSymbol = $this->createDataQualityStock('DUPY');
        $sameIsinOtherSymbol->update(['isin' => 'INE000A01003']);
        $ambiguous = app(BhavcopyStockMatcher::class)->match(collect([$duplicate, $sameIsinOtherSymbol]), [[
            'symbol' => 'DUPX', 'series' => 'EQ', 'isin' => 'INE000A01003', 'price_date' => '2026-01-01',
            'scrip_code' => '1',
        ]], 'NSE');
        self::assertSame([], $ambiguous['rows_by_stock_id'], 'A repeated current ISIN must not select one stock by symbol order.');
        self::assertCount(2, $ambiguous['conflicts']);

        // The static catalogue independently authorizes BNAGROCHEM's old ISIN
        // for Nov. 13, but any accepted database transition evidence owns the
        // decision, including an uncovered conflicting interval.
        $stock = $this->createDataQualityStock('BNAGROCHEM');
        $stock->update(['isin' => 'INE00HZ01029']);
        $admin = $this->createAdminUser();
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-11-27', '2026-11-20', 'INE000A01001');

        self::assertNull($resolver->canonicalIsin([
            'symbol' => 'BNAGROCHEM', 'isin' => 'INE00HZ01011',
        ], '2026-11-13'));
    }

    public function test_unrelated_accepted_corporate_action_does_not_shadow_static_identity_catalogue(): void
    {
        $stock = $this->createDataQualityStock('BNAGROCHEM');
        $stock->update(['isin' => 'INE00HZ01029']);
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($stock, [
            'issue_status' => DataQualityIssue::STATUS_ACCEPTED,
            'ex_date' => '2026-10-01',
            'resolved_at' => now(),
            'resolved_by' => $admin->id,
        ]);
        $resolution = DataQualityIssueResolution::query()->create([
            'issue_id' => $issue->id,
            'resolution_type' => DataQualityIssueResolution::TYPE_ACCEPTED,
            'resolution_status' => DataQualityIssue::STATUS_ACCEPTED,
            'applied_ratio' => 2.0,
            'resolved_by' => $admin->id,
            'resolved_at' => now(),
            'metadata' => ['human_approval_required' => true, 'auto_resolved' => false],
        ]);
        $issue->update(['latest_resolution_id' => $resolution->id]);

        self::assertSame('INE00HZ01029', app(NsePriceIdentityEvidence::class)->canonicalIsin([
            'symbol' => 'BNAGROCHEM', 'isin' => 'INE00HZ01011',
        ], '2026-11-13'));
    }

    public function test_legitimate_nonoverlapping_different_isin_intervals_resolve_independently(): void
    {
        $stock = $this->createDataQualityStock('CHAINOK');
        $stock->update(['isin' => 'INE000A01003']);
        $admin = $this->createAdminUser();
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-03-02', '2025-10-13', 'INE000A01001');
        $this->createAcceptedHistoricalTransition($stock, $admin->id, '2026-11-27', '2026-03-02', 'INE000A01002');

        $resolver = app(NsePriceIdentityEvidence::class);
        self::assertSame('INE000A01003', $resolver->canonicalIsin(['symbol' => 'CHAINOK', 'isin' => 'INE000A01001'], '2025-11-01'));
        self::assertSame('INE000A01003', $resolver->canonicalIsin(['symbol' => 'CHAINOK', 'isin' => 'INE000A01002'], '2026-06-01'));
    }

    private function createAcceptedHistoricalTransition(Stock $stock, int $adminId, string $exDate, string $validFrom, string $historicalIsin): DataQualityIssue
    {
        $issue = $this->createPendingExchangeIssue($stock, [
            'issue_status' => DataQualityIssue::STATUS_ACCEPTED,
            'ex_date' => $exDate,
            'resolved_at' => now(),
            'resolved_by' => $adminId,
        ]);
        $resolution = DataQualityIssueResolution::query()->create([
            'issue_id' => $issue->id,
            'resolution_type' => DataQualityIssueResolution::TYPE_ACCEPTED,
            'resolution_status' => DataQualityIssue::STATUS_ACCEPTED,
            'applied_ratio' => 2.0,
            'resolved_by' => $adminId,
            'resolved_at' => now(),
            'metadata' => [
                'human_approval_required' => true,
                'auto_resolved' => false,
                'manual_override_context' => [
                    'historical_isin' => $historicalIsin,
                    'historical_valid_from' => $validFrom,
                ],
            ],
        ]);
        $issue->update(['latest_resolution_id' => $resolution->id]);

        return $issue;
    }

    public function test_historical_isin_transition_inputs_are_rejected_as_validation_errors_before_resolution(): void
    {
        [, $issue] = $this->createBnagrochemIssue();
        $admin = $this->createAdminUser();
        $base = [
            'manual_evidence_override' => true,
            'confirm_manual_evidence_override' => true,
        ];

        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", $base + [
            'historical_isin' => 'INE273D01027',
            'historical_valid_from' => $issue->ex_date->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['historical_valid_from']);

        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", $base + [
            'historical_valid_from' => $issue->ex_date->copy()->subDay()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['historical_isin']);

        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", $base + [
            'historical_isin' => 'INE273D01027',
        ])->assertUnprocessable()->assertJsonValidationErrors(['historical_valid_from']);

        $this->assertSame(DataQualityIssue::STATUS_PENDING_REVIEW, $issue->fresh()->issue_status);
        $this->assertDatabaseMissing('portfolio_price_adjustment_factors', ['issue_id' => $issue->id]);
        $this->assertSame(0, $issue->fresh()->resolutions()->count());

        $nonCorporateIssue = $this->createPendingExchangeIssue($this->createDataQualityStock('DQGAP1'), ['issue_type' => 'price_gap']);
        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$nonCorporateIssue->id}/accept", $base + [
            'historical_isin' => 'INE273D01027',
            'historical_valid_from' => '2026-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['manual_evidence_override', 'historical_isin', 'historical_valid_from']);
        $this->assertSame(DataQualityIssue::STATUS_PENDING_REVIEW, $nonCorporateIssue->fresh()->issue_status);

        $ordinaryIssue = $this->createPendingExchangeIssue($this->createDataQualityStock('DQGAP2'), ['issue_type' => 'price_gap']);
        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$ordinaryIssue->id}/accept", [
            'manual_evidence_override' => false,
        ])->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_ACCEPTED);
    }

    public function test_manual_evidence_override_requires_explicit_confirmation_and_bounded_ratio(): void
    {
        [, $issue] = $this->createBnagrochemIssue();
        $admin = $this->createAdminUser();

        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", [
            'manual_evidence_override' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['confirm_manual_evidence_override']);

        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/accept", [
            'applied_ratio' => 10001,
            'manual_evidence_override' => true,
            'confirm_manual_evidence_override' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['applied_ratio']);

        $this->assertSame(DataQualityIssue::STATUS_PENDING_REVIEW, $issue->fresh()->issue_status);
        $this->assertDatabaseMissing('portfolio_price_adjustment_factors', ['issue_id' => $issue->id]);
    }

    public function test_admin_can_reject_pending_issue(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/reject", ['notes' => 'False positive'])
            ->assertOk()
            ->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_REJECTED);
    }

    public function test_non_admin_receives_forbidden(): void
    {
        $user = $this->createRegularUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());

        $this->actingAs($user)
            ->getJson('/api/data-quality/dashboard')
            ->assertForbidden();
        $this->actingAs($user)
            ->postJson("/api/data-quality/issues/{$issue->id}/accept")
            ->assertForbidden();
        $this->actingAs($user)
            ->post("/api/data-quality/issues/{$issue->id}/stage-bnagrochem-f042-evidence", $this->officialBnagrochemEvidenceFiles())
            ->assertForbidden();
        $this->actingAs($user)
            ->post('/api/data-quality/discover-bnagrochem-historical-action', $this->officialBnagrochemEvidenceFiles())
            ->assertForbidden();
        $this->actingAs($user)->postJson('/api/data-quality/manual-corporate-actions', [
            'stock_id' => $issue->stock_id, 'corporate_action_type' => 'split', 'ex_date' => '2026-02-01', 'applied_ratio' => 2, 'preview_confirmed' => true, 'preview_token' => str_repeat('a', 64),
        ])->assertForbidden();
    }

    public function test_unauthenticated_access_is_rejected(): void
    {
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());

        $this->getJson('/api/data-quality/dashboard')->assertUnauthorized();
        $this->postJson("/api/data-quality/issues/{$issue->id}/accept")->assertUnauthorized();
        $this->post('/api/data-quality/discover-bnagrochem-historical-action', $this->officialBnagrochemEvidenceFiles())->assertUnauthorized();
    }

    public function test_completed_repair_rollback_api_requires_admin_and_audit_note(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());
        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/rollback-completed-repair", ['notes' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['notes']);
    }

    public function test_non_admin_cannot_call_completed_repair_rollback(): void
    {
        $regular = $this->createRegularUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());
        $this->actingAs($regular)->postJson("/api/data-quality/issues/{$issue->id}/rollback-completed-repair", ['notes' => 'x'])->assertForbidden();
    }

    public function test_stale_accept_on_already_accepted_issue_returns_conflict(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());
        app(DataQualityResolutionService::class)->accept($issue, null, 'first', $admin->id);

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/accept", ['notes' => 'stale'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'DATA_QUALITY_STALE_RESOLUTION');
    }

    public function test_stale_reject_on_already_rejected_issue_returns_conflict(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());
        app(DataQualityResolutionService::class)->reject($issue, 'first', $admin->id);

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/reject", ['notes' => 'stale'])
            ->assertStatus(409);
    }

    public function test_history_re_resolution_is_allowed_with_flag(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());
        app(DataQualityResolutionService::class)->accept($issue, null, 'initial', $admin->id);

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/reject", [
                'notes' => 'History reversal',
                're_resolve' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_REJECTED);
    }

    public function test_history_re_resolution_without_notes_is_rejected(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());
        app(DataQualityResolutionService::class)->accept($issue, null, 'initial', $admin->id);

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/reject", [
                're_resolve' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notes']);
    }

    public function test_history_re_resolution_with_blank_notes_is_rejected(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());
        app(DataQualityResolutionService::class)->accept($issue, null, 'initial', $admin->id);

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/accept", [
                'notes' => '   ',
                're_resolve' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notes']);
    }

    public function test_pending_accept_does_not_require_notes(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/accept", [])
            ->assertOk()
            ->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_ACCEPTED);
    }

    public function test_pending_reject_does_not_require_notes(): void
    {
        $admin = $this->createAdminUser();
        $issue = $this->createPendingExchangeIssue($this->createDataQualityStock());

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/reject", [])
            ->assertOk()
            ->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_REJECTED);
    }

    public function test_accept_persists_repair_pending_factor_without_invoking_f043(): void
    {
        $admin = $this->createAdminUser();
        $stock = $this->createDataQualityStock();
        $this->seedGapPrices($stock, 200.0, 100.0);
        $issue = $this->createPendingExchangeIssue($stock);

        $this->actingAs($admin)
            ->postJson("/api/data-quality/issues/{$issue->id}/accept")
            ->assertOk();

        $factor = PriceAdjustmentFactor::query()->pendingOhlcvRepair()->where('issue_id', $issue->id)->first();
        $this->assertNotNull($factor);
        $this->assertSame('100.0000', number_format((float) $stock->prices()->orderByDesc('price_date')->value('open_price'), 4, '.', ''));
    }

    public function test_bn_agrochem_staging_rejects_out_of_scope_issue_with_genuine_source_bundle(): void
    {
        [$stock, $issue] = $this->createBnagrochemIssue(9.0);
        $admin = $this->createAdminUser();
        $files = $this->officialBnagrochemEvidenceFiles();

        $this->actingAs($admin)
            ->post("/api/data-quality/issues/{$issue->id}/stage-bnagrochem-f042-evidence", $files)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'DATA_QUALITY_SOURCE_EVIDENCE_REQUIRED');

        $this->assertSame(DataQualityIssue::STATUS_PENDING_REVIEW, $issue->fresh()->issue_status);
        $this->assertDatabaseMissing('portfolio_data_quality_issue_evidence', ['issue_id' => $issue->id, 'evidence_key' => 'bnagrochem_listing_circular']);
        $this->assertDatabaseMissing('portfolio_price_adjustment_factors', ['issue_id' => $issue->id]);
        $this->assertSame(0, StockPrice::query()->where('stock_id', $stock->id)->count());
    }

    public function test_f042_staging_rejects_mismatched_genuine_official_artifact_without_mutation(): void
    {
        [, $issue] = $this->createBnagrochemIssue();
        $admin = $this->createAdminUser();
        $files = $this->officialBnagrochemEvidenceFiles();
        $files['listing_circular'] = new \Illuminate\Http\UploadedFile(
            base_path('tests/Fixtures/bnagrochem-f042-official/CMPT77438.pdf'), 'CMPT77438.pdf', 'application/pdf', null, true,
        );

        $this->actingAs($admin)
            ->post("/api/data-quality/issues/{$issue->id}/stage-bnagrochem-f042-evidence", $files)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'DATA_QUALITY_SOURCE_EVIDENCE_INVALID');

        $this->assertSame(0, $issue->evidences()->whereIn('evidence_key', [
            'bnagrochem_listing_circular', 'bnagrochem_clearing_circular', 'bnagrochem_bhavcopy',
        ])->count());
        $this->assertDatabaseMissing('portfolio_price_adjustment_factors', ['issue_id' => $issue->id]);
    }

    public function test_genuine_f042_bundle_stages_idempotently_then_human_acceptance_only_stages_factor(): void
    {
        [$stock, $issue, $sync] = $this->syncBnagrochemIssueFromFeed();
        $this->assertSame(1, $sync['created']);
        $this->assertSame(1, $sync['synced']);
        $this->assertSame(DataQualityIssue::DETECTION_METHOD_EXCHANGE_FEED, $issue->detection_method);
        $this->assertSame('1:10', $issue->evidences()->where('evidence_key', 'exchange_ratio')->value('evidence_value'));
        $price = StockPrice::query()->create([
            'stock_id' => $stock->id, 'price_date' => '2026-11-13',
            'open_price' => 159.0, 'high_price' => 162.66, 'low_price' => 158.68,
            'close_price' => 162.66, 'adjusted_close_price' => 162.66, 'volume' => 101471,
            'data_source' => 'official_bhavcopy', 'created_at' => now(),
        ]);
        $admin = $this->createAdminUser();
        $stageUrl = "/api/data-quality/issues/{$issue->id}/stage-bnagrochem-f042-evidence";

        $this->actingAs($admin)->post($stageUrl, $this->officialBnagrochemEvidenceFiles())
            ->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_PENDING_REVIEW);
        $this->actingAs($admin)->post($stageUrl, $this->officialBnagrochemEvidenceFiles())
            ->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_PENDING_REVIEW);
        $this->assertSame(3, $issue->evidences()->whereIn('evidence_key', [
            'bnagrochem_listing_circular', 'bnagrochem_clearing_circular', 'bnagrochem_bhavcopy',
        ])->count());
        $this->assertSame(1, $issue->evidences()->where('evidence_key', 'exchange_ratio')->count());
        $listingEvidence = $issue->evidences()->where('evidence_key', 'bnagrochem_listing_circular')->firstOrFail()->evidence_payload;
        $bhavcopyEvidence = $issue->evidences()->where('evidence_key', 'bnagrochem_bhavcopy')->firstOrFail()->evidence_payload;
        $this->assertSame('c0faa54145565b1650c98748562c81b5444dc63d53b57c39f5e28e07aa8b4532', $listingEvidence['sha256']);
        $this->assertSame('758ec3b60fd492a29ff3ebc6c069269bc326dc5ca662cfba8892f16939841b7b', $bhavcopyEvidence['source_archive_sha256']);
        $this->assertDatabaseMissing('portfolio_price_adjustment_factors', ['issue_id' => $issue->id]);

        $accepted = $this->postJson("/api/data-quality/issues/{$issue->id}/accept", [
            'applied_ratio' => 10, 'notes' => 'Human reviewed the exact official CML77412, CMPT77438 and NSE archive evidence.',
        ])->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_ACCEPTED);
        $humanResolution = $issue->resolutions()->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $humanResolution->resolved_by);
        $this->assertFalse((bool) $humanResolution->is_auto);
        $factor = PriceAdjustmentFactor::query()->where('issue_id', $issue->id)->where('is_active', true)->firstOrFail();
        $this->assertSame(PriceAdjustmentFactor::REPAIR_STATUS_PENDING, $factor->metadata['ohlcv_repair_status']);
        $this->assertSame('162.6600', number_format((float) $price->fresh()->close_price, 4, '.', ''));

        $repair = app(CorporateActionPriceRepairService::class)->repairPendingFactors(factorId: (int) $factor->id, dryRun: false);
        $this->assertSame(1, $repair['repaired']);
        $this->assertSame('16.2660', number_format((float) $price->fresh()->close_price, 4, '.', ''));
        $this->assertSame(PriceAdjustmentFactor::REPAIR_STATUS_COMPLETED, $factor->fresh()->metadata['ohlcv_repair_status']);

        $this->actingAs($admin)->postJson("/api/data-quality/issues/{$issue->id}/rollback-completed-repair", [
            'notes' => 'Restore the exact captured official-fixture before-image.',
        ])->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_REJECTED);
        $this->assertSame('162.6600', number_format((float) $price->fresh()->close_price, 4, '.', ''));
        $this->assertSame(101471, (int) $price->fresh()->volume);
        $this->assertSame(PriceAdjustmentFactor::REPAIR_STATUS_ROLLED_BACK, $factor->fresh()->metadata['ohlcv_repair_status']);

        $this->postJson("/api/data-quality/issues/{$issue->id}/accept", ['notes' => 'stale admin acceptance'])
            ->assertStatus(409)->assertJsonPath('error.code', 'DATA_QUALITY_STALE_RESOLUTION');
    }

    public function test_admin_can_discover_missing_historical_issue_from_exact_bundle_idempotently_and_pending_only(): void
    {
        Stock::query()->forceCreate([
            'id' => 7096, 'symbol' => 'BNAGROCHEM', 'exchange' => 'NSE', 'series' => 'EQ',
            'name' => 'BNAGROCHEM fixture', 'isin' => 'INE00HZ01029', 'is_active' => true,
        ]);
        $admin = $this->createAdminUser();
        $url = '/api/data-quality/discover-bnagrochem-historical-action';

        $this->actingAs($admin)->post($url, $this->officialBnagrochemEvidenceFiles())
            ->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_PENDING_REVIEW)
            ->assertJsonPath('data.suggested_ratio', '10.000000');
        $this->actingAs($admin)->post($url, $this->officialBnagrochemEvidenceFiles())
            ->assertOk()->assertJsonPath('data.issue_status', DataQualityIssue::STATUS_PENDING_REVIEW);

        $issue = DataQualityIssue::query()->where('stock_id', 7096)->firstOrFail();
        $this->assertSame(1, DataQualityIssue::query()->where('stock_id', 7096)->count());
        $this->assertSame(1, $issue->evidences()->where('evidence_key', 'exchange_ratio')->count());
        $this->assertSame(3, $issue->evidences()->whereIn('evidence_key', [
            'bnagrochem_listing_circular', 'bnagrochem_clearing_circular', 'bnagrochem_bhavcopy',
        ])->count());
        $this->assertDatabaseMissing('portfolio_price_adjustment_factors', ['issue_id' => $issue->id]);
        $this->assertDatabaseCount('portfolio_price_adjustment_factors', 0);
        $this->assertDatabaseCount('portfolio_stock_prices', 0);
        $auditPayload = $issue->evidences()->where('evidence_key', 'exchange_ratio')->firstOrFail()->evidence_payload;
        $this->assertSame('official_historical_discovery', $auditPayload['source']);
        $this->assertNotEmpty($auditPayload['detection_run_id']);
    }

    public function test_historical_discovery_requires_admin_and_rejects_tampered_bytes_before_issue_creation(): void
    {
        Stock::query()->forceCreate([
            'id' => 7096, 'symbol' => 'BNAGROCHEM', 'exchange' => 'NSE', 'series' => 'EQ',
            'name' => 'BNAGROCHEM fixture', 'isin' => 'INE00HZ01029', 'is_active' => true,
        ]);
        $url = '/api/data-quality/discover-bnagrochem-historical-action';
        $files = $this->officialBnagrochemEvidenceFiles();
        $bytes = file_get_contents(base_path('tests/Fixtures/bnagrochem-f042-official/bhavcopy.zip'));
        $bytes[100] = chr(ord($bytes[100]) ^ 1);
        $files['bhavcopy_archive'] = \Illuminate\Http\UploadedFile::fake()->createWithContent('bhavcopy.zip', $bytes);
        $this->actingAs($this->createAdminUser())->post($url, $files)
            ->assertUnprocessable()->assertJsonPath('error.code', 'DATA_QUALITY_SOURCE_EVIDENCE_INVALID');
        $this->assertDatabaseCount('portfolio_data_quality_issues', 0);
        $this->assertDatabaseCount('portfolio_price_adjustment_factors', 0);
    }

    public function test_historical_discovery_fails_closed_when_duplicate_event_records_exist(): void
    {
        Stock::query()->forceCreate([
            'id' => 7096, 'symbol' => 'BNAGROCHEM', 'exchange' => 'NSE', 'series' => 'EQ',
            'name' => 'BNAGROCHEM fixture', 'isin' => 'INE00HZ01029', 'is_active' => true,
        ]);
        foreach ([DataQualityIssue::DETECTION_METHOD_EXCHANGE_FEED, DataQualityIssue::DETECTION_METHOD_HEURISTIC_GAP] as $method) {
            DataQualityIssue::query()->create([
                'stock_id' => 7096, 'symbol' => 'BNAGROCHEM', 'issue_type' => DataQualityIssue::TYPE_CORPORATE_ACTION,
                'issue_status' => DataQualityIssue::STATUS_PENDING_REVIEW, 'detection_method' => $method,
                'detection_source' => 'test', 'suggested_ratio' => 10, 'latest_suggested_ratio' => 10,
                'corporate_action_type' => 'split', 'ex_date' => '2026-11-16', 'exchange_match' => true, 'detected_at' => now(),
            ]);
        }

        $this->actingAs($this->createAdminUser())
            ->post('/api/data-quality/discover-bnagrochem-historical-action', $this->officialBnagrochemEvidenceFiles())
            ->assertStatus(409)->assertJsonPath('error.code', 'DATA_QUALITY_SOURCE_EVIDENCE_CONFLICT');
        $this->assertSame(2, DataQualityIssue::query()->where('stock_id', 7096)->count());
        $this->assertDatabaseCount('portfolio_price_adjustment_factors', 0);
    }

    public function test_historical_discovery_does_not_reopen_resolved_event(): void
    {
        Stock::query()->forceCreate([
            'id' => 7096, 'symbol' => 'BNAGROCHEM', 'exchange' => 'NSE', 'series' => 'EQ',
            'name' => 'BNAGROCHEM fixture', 'isin' => 'INE00HZ01029', 'is_active' => true,
        ]);
        DataQualityIssue::query()->create([
            'stock_id' => 7096, 'symbol' => 'BNAGROCHEM', 'issue_type' => DataQualityIssue::TYPE_CORPORATE_ACTION,
            'issue_status' => DataQualityIssue::STATUS_REJECTED, 'detection_method' => DataQualityIssue::DETECTION_METHOD_EXCHANGE_FEED,
            'detection_source' => 'test', 'suggested_ratio' => 10, 'latest_suggested_ratio' => 10,
            'corporate_action_type' => 'split', 'ex_date' => '2026-11-16', 'exchange_match' => true, 'detected_at' => now(),
        ]);

        $this->actingAs($this->createAdminUser())
            ->post('/api/data-quality/discover-bnagrochem-historical-action', $this->officialBnagrochemEvidenceFiles())
            ->assertStatus(409)->assertJsonPath('error.code', 'DATA_QUALITY_STALE_RESOLUTION');
        $this->assertSame(1, DataQualityIssue::query()->where('stock_id', 7096)->count());
        $this->assertDatabaseCount('portfolio_price_adjustment_factors', 0);
    }

    public function test_legacy_corporate_action_migration_dry_run_counts_without_writes(): void
    {
        $admin = $this->createAdminUser();
        $stock = $this->createDataQualityStock();
        $profile = PortfolioProfile::query()->where('user_id', $admin->id)->first();
        CorporateAction::query()->create([
            'profile_id' => $profile->id,
            'stock_id' => $stock->id,
            'action_type' => 'split',
            'ratio_from' => 1,
            'ratio_to' => 2,
            'ex_date' => '2026-01-10',
            'applied_at' => now(),
            'created_by' => $admin->id,
        ]);

        $result = app(DataQualityLegacyCorporateActionMigrationService::class)->migrateAppliedActions(true);

        $this->assertSame(1, $result['migrated']);
        $this->assertTrue($result['dry_run']);
        $this->assertSame(0, DataQualityIssue::query()->count());
    }

    /** @return array{0:Stock,1:DataQualityIssue} */
    private function createBnagrochemIssue(float $ratio = 10.0): array
    {
        $stock = Stock::query()->forceCreate([
            'id' => 7096, 'symbol' => 'BNAGROCHEM', 'exchange' => 'NSE', 'series' => 'EQ',
            'name' => 'BNAGROCHEM fixture', 'isin' => 'INE00HZ01029', 'is_active' => true,
        ]);
        $issue = DataQualityIssue::query()->create([
            'stock_id' => $stock->id, 'symbol' => 'BNAGROCHEM',
            'issue_type' => DataQualityIssue::TYPE_CORPORATE_ACTION,
            'issue_status' => DataQualityIssue::STATUS_PENDING_REVIEW,
            'detection_method' => DataQualityIssue::DETECTION_METHOD_EXCHANGE_FEED,
            'detection_source' => 'exchange_feed', 'suggested_ratio' => $ratio,
            'corporate_action_type' => 'face_value_split', 'ex_date' => '2026-11-16',
            'exchange_match' => true, 'detected_at' => now(),
        ]);
        return [$stock, $issue];
    }

    public function test_ai_source_discovery_is_queued_as_supplementary_work(): void
    {
        Bus::fake();
        config(['queue.default' => 'database']);
        [$stock, , $sync] = $this->syncBnagrochemIssueFromFeed();

        $this->assertSame('queued', $sync['ai_evidence_discovery']['status']);
        Bus::assertDispatched(DiscoverCorporateActionSources::class, fn ($job) =>
            $job->events === [[
                'symbol' => 'BNAGROCHEM', 'ex_date' => '2026-11-16', 'action_type' => 'face_value_split',
            ]]
        );
        $this->assertDatabaseHas('portfolio_data_quality_issues', [
            'stock_id' => $stock->id, 'issue_status' => DataQualityIssue::STATUS_PENDING_REVIEW,
        ]);
    }

    /** @return array{0:Stock,1:DataQualityIssue,2:array<string,mixed>} */
    private function syncBnagrochemIssueFromFeed(): array
    {
        $stock = Stock::query()->forceCreate([
            'id' => 7096, 'symbol' => 'BNAGROCHEM', 'exchange' => 'NSE', 'series' => 'EQ',
            'name' => 'BNAGROCHEM fixture', 'isin' => 'INE00HZ01029', 'is_active' => true,
        ]);
        config(['services.data_quality.corporate_actions_feed_url' => 'https://fixture.invalid/ca.json']);
        Http::fake([
            'https://fixture.invalid/ca.json' => Http::response([[
                'symbol' => 'BNAGROCHEM', 'action_type' => 'face_value_split',
                'ratio' => '1:10', 'ex_date' => '2026-11-16', 'source' => 'test-feed-contract',
            ]], 200),
        ]);
        $sync = app(DataQualityCorporateActionSyncService::class)->syncFromExchangeFeed();
        $issue = DataQualityIssue::query()->where('stock_id', $stock->id)->firstOrFail();
        return [$stock, $issue, $sync];
    }

    /** @return array<string,\Symfony\Component\HttpFoundation\File\UploadedFile> */
    private function officialBnagrochemEvidenceFiles(): array
    {
        $directory = base_path('tests/Fixtures/bnagrochem-f042-official');
        return [
            'listing_circular' => new \Illuminate\Http\UploadedFile($directory.'/CML77412.pdf', 'CML77412.pdf', 'application/pdf', null, true),
            'clearing_circular' => new \Illuminate\Http\UploadedFile($directory.'/CMPT77438.pdf', 'CMPT77438.pdf', 'application/pdf', null, true),
            'bhavcopy_archive' => new \Illuminate\Http\UploadedFile($directory.'/bhavcopy.zip', 'bhavcopy.zip', 'application/zip', null, true),
        ];
    }

}
