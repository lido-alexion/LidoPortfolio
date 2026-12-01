<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockClassificationObservation;
use App\Models\StockClassificationOverrideRevision;
use App\Models\StockClassificationRefreshState;
use App\Models\User;
use App\Models\V8\MlUniverseMembership;
use App\Services\StockClassificationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StockClassificationAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_classification_controls_are_admin_only(): void
    {
        $this->getJson('/api/admin/stock-classifications')->assertUnauthorized();

        $user = User::factory()->create(['is_admin' => false]);
        $this->actingAs($user)->getJson('/api/admin/stock-classifications')->assertForbidden();
    }

    public function test_observations_preserve_source_hash_and_first_observed_timestamp(): void
    {
        $stock = $this->stock('ALPHA');
        $observedAt = Carbon::parse('2026-10-02 10:00:00', 'UTC');
        $payload = $this->payload('Technology', 'Software');

        $classification = app(StockClassificationService::class)->recordObservation($stock, $payload, $observedAt);

        $observation = StockClassificationObservation::query()->firstOrFail();
        $this->assertSame('automatic_observation', $classification['source_type']);
        $this->assertSame(StockClassificationService::PROVIDER, $observation->provider);
        $this->assertSame(StockClassificationService::TAXONOMY, $observation->taxonomy_version);
        $this->assertSame('Technology', $observation->provider_sector);
        $this->assertSame('Software', $observation->provider_industry);
        $this->assertSame('Information Technology', $observation->sector);
        $this->assertSame('IT Services', $observation->industry);
        $this->assertSame(hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $observation->raw_evidence_sha256);
        $this->assertSame($observedAt->utc()->toIso8601String(), $observation->first_observed_at->utc()->toIso8601String());

        app(StockClassificationService::class)->recordObservation($stock, $payload, $observedAt->copy()->addDay());
        $this->assertSame(1, StockClassificationObservation::query()->count());
        $stored = StockClassificationObservation::query()->firstOrFail();
        $this->assertSame($observedAt->utc()->toIso8601String(), $stored->first_observed_at->utc()->toIso8601String());
        $this->assertSame($observedAt->copy()->addDay()->utc()->toIso8601String(), $stored->observed_at->utc()->toIso8601String());
    }

    public function test_current_classification_uses_only_its_provider_and_taxonomy(): void
    {
        $stock = $this->stock('OTHERPROVIDER');
        $service = app(StockClassificationService::class);
        $service->recordObservation($stock, $this->payload('Technology', 'Software'));

        foreach ([
            ['provider' => 'unreviewed_provider', 'taxonomy' => StockClassificationService::TAXONOMY],
            ['provider' => StockClassificationService::PROVIDER, 'taxonomy' => 'unreviewed-taxonomy-v9'],
        ] as $index => $identity) {
            StockClassificationObservation::query()->create([
                'stock_id' => $stock->id,
                'provider' => $identity['provider'],
                'taxonomy_version' => $identity['taxonomy'],
                'provider_sector' => 'Unknown Sector',
                'provider_industry' => 'Unknown Industry',
                'sector' => 'Unknown Sector',
                'industry' => 'Unknown Industry',
                'source_url' => 'fixture://unreviewed/'.$index,
                'raw_evidence_sha256' => hash('sha256', 'unreviewed fixture '.$index),
                'raw_evidence' => ['fixture' => true],
                'first_observed_at' => now()->addMinutes($index + 1),
                'observed_at' => now()->addMinutes($index + 1),
            ]);
        }

        $classification = $service->classificationFor($stock);

        $this->assertSame('automatic_observation', $classification['source_type']);
        $this->assertSame(StockClassificationService::PROVIDER, $classification['source']);
        $this->assertSame(StockClassificationService::TAXONOMY, $classification['taxonomy_version']);
        $this->assertSame('Information Technology', $classification['sector']);
        $this->assertSame('IT Services', $classification['industry']);
    }

    public function test_admin_override_validates_relationship_takes_precedence_and_can_be_removed(): void
    {
        $admin = User::factory()->admin()->create();
        $stock = $this->stock('ALPHA');
        $peer = $this->stock('BETA');
        $service = app(StockClassificationService::class);
        $service->recordObservation($stock, $this->payload('Technology', 'Software'));
        $service->recordObservation($peer, $this->payload('Financials', 'Banks'));

        $this->actingAs($admin)->putJson('/api/admin/stocks/'.$stock->id.'/classification/override', [
            'sector' => 'Information Technology', 'industry' => 'Banks', 'reason' => 'invalid pair',
        ])->assertUnprocessable();

        $this->actingAs($admin)->putJson('/api/admin/stocks/'.$stock->id.'/classification/override', [
            'sector' => 'Financial Services', 'industry' => 'Banks', 'reason' => 'PO-approved fallback',
        ])->assertOk()->assertJsonPath('data.source_type', 'manual_override');

        $this->assertDatabaseHas('stox_stock_classification_override_revisions', ['action' => 'created', 'actor_id' => $admin->id]);
        $this->actingAs($admin)->deleteJson('/api/admin/stocks/'.$stock->id.'/classification/override')
            ->assertOk()->assertJsonPath('data.source_type', 'automatic_observation')
            ->assertJsonPath('data.sector', 'Information Technology');
        $this->assertDatabaseHas('stox_stock_classification_override_revisions', ['action' => 'removed', 'actor_id' => $admin->id]);
    }

    public function test_current_classification_never_mutates_historical_membership(): void
    {
        $admin = User::factory()->admin()->create();
        $stock = $this->stock('HISTORY', ['sector' => null]);
        $membership = MlUniverseMembership::query()->create([
            'stock_id' => $stock->id, 'universe_key' => 'official_nse', 'effective_from' => '2026-10-01',
            'sector_snapshot' => null, 'source' => 'nse_cash_bhavcopy',
        ]);
        $service = app(StockClassificationService::class);
        $service->recordObservation($stock, $this->payload('Technology', 'Software'));
        $service->saveOverride($stock, $admin->id, 'Information Technology', 'IT Services', 'manual');

        $this->assertDatabaseHas('stox_ml_universe_memberships', ['id' => $membership->id, 'sector_snapshot' => null]);
        $this->assertNull($stock->fresh()->sector);
    }

    public function test_approved_taxonomy_is_available_without_provider_observations(): void
    {
        $admin = User::factory()->admin()->create();
        $stock = $this->stock('OUTAGE');

        $this->actingAs($admin)->getJson('/api/admin/stock-classifications/options')
            ->assertOk()
            ->assertJsonPath('data.taxonomy_version', StockClassificationService::TAXONOMY)
            ->assertJsonFragment(['Information Technology'])
            ->assertJsonFragment(['IT Services']);

        $this->actingAs($admin)->putJson('/api/admin/stocks/'.$stock->id.'/classification/override', [
            'sector' => 'Information Technology', 'industry' => 'IT Services', 'reason' => 'provider outage fallback',
        ])->assertOk()->assertJsonPath('data.source_type', 'manual_override');
    }

    public function test_captured_nse_pairs_map_only_to_approved_canonical_pairs(): void
    {
        $pairs = [
            ['Capital Goods', 'Electrical Equipment', 'Industrials', 'Electrical Equipment'],
            ['Capital Goods', 'Industrial Products', 'Industrials', 'Industrial Products'],
            ['Capital Goods', 'Agricultural Commercial & Construction Vehicles', 'Automobile & Auto Components', 'Commercial Vehicles'],
            ['Information Technology', 'IT - Services', 'Information Technology', 'IT Services'],
            ['Consumer Services', 'Retailing', 'Consumer Discretionary', 'Retailing'],
            ['Consumer Durables', 'Consumer Durables', 'Consumer Discretionary', 'Consumer Durables'],
            ['Construction', 'Construction', 'Industrials', 'Construction'],
            ['Fast Moving Consumer Goods', 'Food Products', 'Fast Moving Consumer Goods', 'Food Products'],
            ['Fast Moving Consumer Goods', 'Beverages', 'Fast Moving Consumer Goods', 'Beverages'],
            ['Metals & Mining', 'Minerals & Mining', 'Metals & Mining', 'Minerals & Mining'],
            ['Textiles', 'Textiles & Apparels', 'Consumer Discretionary', 'Textiles'],
            ['Power', 'Power', 'Energy', 'Power'],
            ['Oil Gas & Consumable Fuels', 'Oil', 'Energy', 'Oil & Gas'],
            ['Oil Gas & Consumable Fuels', 'Gas', 'Energy', 'Oil & Gas'],
        ];

        foreach ($pairs as $index => [$sourceSector, $sourceIndustry, $sector, $industry]) {
            $stock = $this->stock('PAIR'.str_pad((string) $index, 2, '0', STR_PAD_LEFT));
            app(StockClassificationService::class)->recordObservation($stock, $this->payload($sourceSector, $sourceIndustry));
            $observation = StockClassificationObservation::query()->where('stock_id', $stock->id)->firstOrFail();
            $this->assertSame($sourceSector, $observation->provider_sector);
            $this->assertSame($sourceIndustry, $observation->provider_industry);
            $this->assertSame($sector, $observation->sector);
            $this->assertSame($industry, $observation->industry);
        }
    }

    public function test_all_remaining_captured_taxonomy_pairs_remain_fail_closed(): void
    {
        $pairs = [
            ['Healthcare', 'Pharmaceuticals & Biotechnology'],
            ['Chemicals', 'Chemicals & Petrochemicals'],
            ['Services', 'Commercial Services & Supplies'],
            ['Construction Materials', 'Cement & Cement Products'],
            ['Consumer Services', 'Leisure Services'],
            ['Fast Moving Consumer Goods', 'Agricultural Food & other Products'],
            ['Diversified', 'Diversified'],
            ['Capital Goods', 'Industrial Manufacturing'],
            ['Realty', 'Realty'],
            ['Services', 'Transport Services'],
            ['Metals & Mining', 'Metals & Minerals Trading'],
            ['Services', 'Transport Infrastructure'],
            ['Capital Goods', 'Aerospace & Defense'],
            ['Chemicals', 'Fertilizers & Agrochemicals'],
        ];

        foreach ($pairs as $index => [$sector, $industry]) {
            $stock = $this->stock('UNMAPPED'.str_pad((string) $index, 2, '0', STR_PAD_LEFT));
            try {
                app(StockClassificationService::class)->recordObservation($stock, $this->payload($sector, $industry));
                $this->fail("Source pair {$sector} / {$industry} must remain unmapped without an approved canonical equivalent.");
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('"sector":"'.$sector.'"', $error->getMessage());
                $this->assertStringContainsString('"industry":"'.$industry.'"', $error->getMessage());
                $this->assertDatabaseCount('stox_stock_classification_observations', 0);
            }
        }
    }

    public function test_provider_403_is_a_bounded_retry_and_does_not_create_an_observation(): void
    {
        $stock = $this->stock('TCS');
        Http::fake(fn ($request) => str_contains($request->url(), 'GetQuoteApi')
            ? Http::response('<html>Access Denied</html>', 403)
            : Http::response([], 200));

        $this->expectException(\RuntimeException::class);
        try {
            app(StockClassificationService::class)->refresh($stock);
        } finally {
            $this->assertDatabaseCount('stox_stock_classification_observations', 0);
            $this->assertDatabaseHas('stox_stock_classification_refresh_states', [
                'stock_id' => $stock->id, 'attempts' => 1,
            ]);
            $this->assertNotNull(StockClassificationRefreshState::query()->firstOrFail()->next_attempt_at);
        }
    }

    public function test_refresh_command_retries_unknown_ipo_and_refreshes_old_observations(): void
    {
        $ipo = $this->stock('IPOONE', ['created_at' => Carbon::parse('2026-10-02 09:00:00')]);
        $old = $this->stock('OLDONE', ['created_at' => Carbon::parse('2026-09-01 09:00:00')]);
        app(StockClassificationService::class)->recordObservation($old, $this->payload('Technology', 'Software'), Carbon::parse('2026-09-01'));
        Http::fake(function ($request) {
            if (! str_contains($request->url(), 'GetQuoteApi')) {
                return Http::response([], 200);
            }
            if ($request['functionName'] === 'getMetaData') {
                return Http::response([
                    'symbol' => $request['symbol'], 'isin' => 'INE009A01021',
                    'activeSeries' => ['EQ'], 'marketType' => 'N',
                ], 200);
            }

            return Http::response(['equityResponse' => [[
                'metaData' => ['symbol' => $request['symbol'], 'isinCode' => 'INE009A01021', 'series' => 'EQ', 'marketType' => 'N'],
                'secInfo' => ['sector' => 'Information Technology', 'industryInfo' => 'IT - Software'],
            ]]], 200);
        });

        $this->artisan('stox:refresh-stock-classifications', ['--batch' => 2])->assertExitCode(0);
        $this->assertDatabaseHas('stox_stock_classification_observations', ['stock_id' => $ipo->id, 'provider' => StockClassificationService::PROVIDER]);
        $this->assertDatabaseHas('stox_stock_classification_observations', ['stock_id' => $old->id, 'provider' => StockClassificationService::PROVIDER]);
    }

    private function stock(string $symbol, array $extra = []): Stock
    {
        return Stock::query()->create(array_merge([
            'symbol' => $symbol, 'exchange' => 'NSE', 'name' => $symbol.' Limited', 'is_active' => true, 'is_benchmark' => false,
        ], $extra));
    }

    /** @return array<string,mixed> */
    private function payload(string $sector, string $industry): array
    {
        return ['industryInfo' => ['macro' => 'Macro', 'sector' => $sector, 'industry' => $industry, 'basicIndustry' => $industry.' Basic']];
    }
}
