<?php

namespace Tests\Feature;

use App\Models\IdentityConflictQuarantine;
use App\Models\Setting;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\Bhavcopy\UdiffBhavcopyParser;
use App\Services\CorporateActionPriceRepairService;
use App\Services\DataQualityGuardService;
use App\Services\LegacyIdentityEvidenceRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesDataQualityFixtures;
use Tests\TestCase;

class IdentityConflictLegacyEvidenceAttachmentTest extends TestCase
{
    use CreatesDataQualityFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    }

    public function test_admin_attaches_byte_verified_legacy_source_and_official_pdf_without_releasing_or_dismissing_scope(): void
    {
        $stock = $this->vglStock();
        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv, true);
        $admin = $this->createAdminUser();
        $payload = $this->attachmentPayload($csv, $rowSha);

        $this->actingAs($admin)->post($this->url($quarantine), $payload)
            ->assertCreated()
            ->assertJsonPath('data.evidence_package.source_record.isin', 'INE273D01035')
            ->assertJsonPath('data.evidence_package.scope.stock_id', $stock->id);

        $this->assertDatabaseCount('portfolio_identity_conflict_evidence_reviews', 1);
        $review = DB::table('portfolio_identity_conflict_evidence_reviews')->first();
        $this->assertSame($admin->id, (int) $review->reviewed_by);
        $this->assertSame($quarantine->source_sha256, $review->source_sha256);
        $revision = DB::table('portfolio_identity_source_revisions')->where('id', $review->source_revision_id)->firstOrFail();
        $this->assertSame($csv, $revision->source_bytes, 'Exact original source revision bytes are retained once for re-extraction.');
        $this->assertSame(hash('sha256', $csv), $revision->source_sha256);
        $document = DB::table('portfolio_identity_official_evidence_documents')->firstOrFail();
        $this->assertSame(hash('sha256', base64_decode((string) $document->document_bytes_base64, true)), $document->sha256);
        $this->assertDatabaseHas('portfolio_identity_evidence_review_documents', [
            'review_id' => $review->id, 'document_id' => $document->id,
        ]);
        $this->assertNull($quarantine->fresh()->resolved_at);
        $this->assertArrayHasKey($stock->id, app(DataQualityGuardService::class)->blockedStockIdMap([$stock->id]));
        $otherStock = $this->createDataQualityStock('UNRELATED');
        $this->assertArrayNotHasKey($otherStock->id, app(DataQualityGuardService::class)->blockedStockIdMap([$otherStock->id]));
        $this->assertDatabaseHas('portfolio_identity_conflict_scopes', [
            'exchange' => 'NSE', 'session_date' => '2026-11-27', 'state' => 'identity_inventory_incomplete',
        ]);

        $this->actingAs($admin)->post($this->url($quarantine), $this->attachmentPayload($csv, $rowSha))
            ->assertStatus(409);
        $this->assertSame(1, DB::table('portfolio_identity_conflict_evidence_reviews')->count(), 'Exact package replay must not append a duplicate review.');
        try {
            (require database_path('migrations/2026_11_29_120002_create_identity_conflict_evidence_reviews.php'))->down();
            $this->fail('Append-only evidence reviews must prevent destructive migration rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }
        $this->assertDatabaseCount('portfolio_identity_conflict_evidence_reviews', 1);
    }

    public function test_attachment_rejects_wrong_source_digest_row_extraction_official_host_and_nonadmin(): void
    {
        $stock = $this->vglStock();
        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv);
        $admin = $this->createAdminUser();
        $url = $this->url($quarantine);

        $payload = $this->attachmentPayload($csv, $rowSha);
        $payload['source_sha256'] = str_repeat('0', 64);
        $this->actingAs($admin)->post($url, $payload)->assertUnprocessable();

        $wrongDateCsv = str_replace('2026-11-27,2026-11-27', '2026-11-26,2026-11-26', $csv);
        $wrongDateQuarantine = $this->legacyQuarantine($stock, $wrongDateCsv);
        $wrongDateRow = app(UdiffBhavcopyParser::class)->parseForIdentityEvidence($wrongDateCsv,
            \Carbon\Carbon::parse('2026-11-26'), 'NSE')['source_evidence_rows'][0];
        $this->actingAs($admin)->post($this->url($wrongDateQuarantine), $this->attachmentPayload($wrongDateCsv, $wrongDateRow['_source_record_sha256']))
            ->assertUnprocessable();

        $payload = $this->attachmentPayload($csv, str_repeat('1', 64));
        $this->actingAs($admin)->post($url, $payload)->assertUnprocessable();

        $payload = $this->attachmentPayload($csv, $rowSha);
        $payload['source_record_number'] = 999;
        $this->actingAs($admin)->post($url, $payload)->assertUnprocessable();

        $payload = $this->attachmentPayload($csv, $rowSha);
        $payload['official_evidence'][0]['sha256'] = str_repeat('2', 64);
        $this->actingAs($admin)->post($url, $payload)->assertUnprocessable();

        $payload = $this->attachmentPayload($csv, $rowSha);
        $payload['official_evidence'][0]['url'] = 'https://nsearchives.nseindia.com.attacker.invalid/circular.pdf';
        $this->actingAs($admin)->post($url, $payload)->assertUnprocessable();

        $this->actingAs($this->createRegularUser())->post($url, $this->attachmentPayload($csv, $rowSha))
            ->assertForbidden();
        $this->assertDatabaseCount('portfolio_identity_conflict_evidence_reviews', 0);
        $this->assertNull($quarantine->fresh()->resolved_at);
    }

    public function test_attachment_requires_authentication(): void
    {
        $stock = $this->vglStock();
        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv);
        $this->post($this->url($quarantine), $this->attachmentPayload($csv, $rowSha))->assertUnauthorized();
        $this->assertDatabaseCount('portfolio_identity_conflict_evidence_reviews', 0);
    }

    public function test_attachment_rejects_one_byte_over_cap_without_any_evidence_writes(): void
    {
        $stock = $this->vglStock();
        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv);
        $admin = $this->createAdminUser();
        $targetBytes = 1_500_001;
        $remaining = $targetBytes - strlen($csv);
        $baseSize = intdiv($remaining, 4);
        $sizes = [$baseSize, $baseSize, $baseSize, $remaining - (3 * $baseSize)];
        $documents = [];
        foreach ($sizes as $index => $size) {
            $prefix = "%PDF-1.7\none-byte-over-{$index}\n";
            $bytes = $prefix.str_repeat(chr(90 - $index), $size - strlen($prefix));
            $this->assertLessThanOrEqual(512 * 1024, strlen($bytes));
            $documents[] = [
                'url' => "https://nsearchives.nseindia.com/content/circulars/over-{$index}.pdf",
                'sha256' => hash('sha256', $bytes),
                'bytes' => $bytes,
                'file' => UploadedFile::fake()->createWithContent("over-{$index}.pdf", $bytes),
            ];
        }
        $this->assertSame($targetBytes, strlen($csv) + array_sum(array_map(fn (array $doc) => strlen($doc['bytes']), $documents)));
        $payload = [
            'source_file' => UploadedFile::fake()->createWithContent('original.csv', $csv),
            'source_sha256' => hash('sha256', $csv),
            'source_record_number' => 2,
            'source_record_sha256' => $rowSha,
            'official_evidence_reviewed' => '1',
            'official_evidence' => array_map(fn (array $doc) => [
                'url' => $doc['url'], 'sha256' => $doc['sha256'], 'file' => $doc['file'],
            ], $documents),
            'review_note' => 'Synthetic one-byte-over fixture proves rejection without writes.',
        ];

        $this->actingAs($admin)->post($this->url($quarantine), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('source_file');
        $this->assertDatabaseCount('portfolio_identity_source_revisions', 0);
        $this->assertDatabaseCount('portfolio_identity_conflict_evidence_reviews', 0);
        $this->assertDatabaseCount('portfolio_identity_official_evidence_documents', 0);
        $this->assertDatabaseCount('portfolio_identity_evidence_review_documents', 0);
        $this->assertNull($quarantine->fresh()->resolved_at);
    }

    public function test_attachment_accepts_four_document_package_within_narrowly_raised_raw_cap_and_preserves_bytes(): void
    {
        $stock = $this->vglStock();
        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv, true);
        $admin = $this->createAdminUser();

        // Fabricated PDFs only. Match the owner-ledger package total without
        // reading or substituting any supplied original bytes.
        $targetBytes = 1_428_597;
        $remaining = $targetBytes - strlen($csv);
        $baseSize = intdiv($remaining, 4);
        $sizes = [$baseSize, $baseSize, $baseSize, $remaining - (3 * $baseSize)];
        $documents = [];
        foreach ($sizes as $index => $size) {
            $prefix = "%PDF-1.7\nsynthetic-{$index}\n";
            $bytes = $prefix.str_repeat(chr(65 + $index), $size - strlen($prefix));
            $documents[] = [
                'url' => "https://nsearchives.nseindia.com/content/circulars/synthetic-{$index}.pdf",
                'sha256' => hash('sha256', $bytes),
                'bytes' => $bytes,
                'file' => UploadedFile::fake()->createWithContent("synthetic-{$index}.pdf", $bytes),
            ];
        }
        $this->assertSame($targetBytes, strlen($csv) + array_sum(array_map(fn (array $doc) => strlen($doc['bytes']), $documents)));
        $this->assertLessThanOrEqual(512 * 1024, max(array_map(fn (array $doc) => strlen($doc['bytes']), $documents)));

        $payload = [
            'source_file' => UploadedFile::fake()->createWithContent('original.csv', $csv),
            'source_sha256' => hash('sha256', $csv),
            'source_record_number' => 2,
            'source_record_sha256' => $rowSha,
            'official_evidence_reviewed' => '1',
            'official_evidence' => array_map(fn (array $doc) => [
                'url' => $doc['url'], 'sha256' => $doc['sha256'], 'file' => $doc['file'],
            ], $documents),
            'review_note' => 'Synthetic four-document package exercises bounded attachment sizing.',
        ];

        $this->actingAs($admin)->post($this->url($quarantine), $payload)->assertCreated();
        $review = DB::table('portfolio_identity_conflict_evidence_reviews')->firstOrFail();
        $this->assertSame($admin->id, (int) $review->reviewed_by);
        $this->assertSame(4, DB::table('portfolio_identity_evidence_review_documents')->where('review_id', $review->id)->count());
        $source = DB::table('portfolio_identity_source_revisions')->where('id', $review->source_revision_id)->firstOrFail();
        $this->assertSame($csv, $source->source_bytes);
        foreach ($documents as $expected) {
            $stored = DB::table('portfolio_identity_official_evidence_documents')->where('sha256', $expected['sha256'])->firstOrFail();
            $this->assertSame($expected['bytes'], base64_decode((string) $stored->document_bytes_base64, true));
        }
        $this->assertNull($quarantine->fresh()->resolved_at);
        $this->assertArrayHasKey($stock->id, app(DataQualityGuardService::class)->blockedStockIdMap([$stock->id]));
    }

    public function test_attachment_accepts_exact_1500000_byte_boundary(): void
    {
        $stock = $this->vglStock();
        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv, true);
        $admin = $this->createAdminUser();
        $targetBytes = 1_500_000;
        $remaining = $targetBytes - strlen($csv);
        $baseSize = intdiv($remaining, 4);
        $sizes = [$baseSize, $baseSize, $baseSize, $remaining - (3 * $baseSize)];
        $documents = [];
        foreach ($sizes as $index => $size) {
            $prefix = "%PDF-1.7\nexact-boundary-{$index}\n";
            $bytes = $prefix.str_repeat(chr(75 + $index), $size - strlen($prefix));
            $this->assertLessThanOrEqual(512 * 1024, strlen($bytes));
            $documents[] = [
                'url' => "https://nsearchives.nseindia.com/content/circulars/boundary-{$index}.pdf",
                'sha256' => hash('sha256', $bytes),
                'bytes' => $bytes,
                'file' => UploadedFile::fake()->createWithContent("boundary-{$index}.pdf", $bytes),
            ];
        }
        $this->assertSame($targetBytes, strlen($csv) + array_sum(array_map(fn (array $doc) => strlen($doc['bytes']), $documents)));
        $payload = [
            'source_file' => UploadedFile::fake()->createWithContent('original.csv', $csv),
            'source_sha256' => hash('sha256', $csv),
            'source_record_number' => 2,
            'source_record_sha256' => $rowSha,
            'official_evidence_reviewed' => '1',
            'official_evidence' => array_map(fn (array $doc) => [
                'url' => $doc['url'], 'sha256' => $doc['sha256'], 'file' => $doc['file'],
            ], $documents),
            'review_note' => 'Synthetic exact-boundary package verifies the documented byte limit.',
        ];

        $this->actingAs($admin)->post($this->url($quarantine), $payload)->assertCreated();
        $review = DB::table('portfolio_identity_conflict_evidence_reviews')->firstOrFail();
        $this->assertSame($admin->id, (int) $review->reviewed_by);
        $this->assertSame(4, DB::table('portfolio_identity_evidence_review_documents')->where('review_id', $review->id)->count());
        foreach ($documents as $expected) {
            $stored = DB::table('portfolio_identity_official_evidence_documents')->where('sha256', $expected['sha256'])->firstOrFail();
            $this->assertSame($expected['bytes'], base64_decode((string) $stored->document_bytes_base64, true));
        }
        $this->assertNull($quarantine->fresh()->resolved_at);
        $this->assertArrayHasKey($stock->id, app(DataQualityGuardService::class)->blockedStockIdMap([$stock->id]));
    }

    public function test_attachment_fails_closed_for_wrong_stock_or_ambiguous_duplicate_source_rows(): void
    {
        $stock = $this->vglStock();
        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv);
        $admin = $this->createAdminUser();

        $wrongCsv = str_replace(',VGL,EQ,', ',OTHER,EQ,', $csv);
        $wrongSha = hash('sha256', $wrongCsv);
        $setting = Setting::query()->where('setting_key', 'universe_price_sync_bulk_receipts_v1')->firstOrFail();
        $receipt = json_decode((string) $setting->setting_value, true);
        $receipt['entries']['NSE:2026-11-27']['source_revision_sha256'] = $wrongSha;
        $setting->update(['setting_value' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
        $this->actingAs($admin)->post($this->url($quarantine), $this->attachmentPayload($wrongCsv, $rowSha))
            ->assertUnprocessable();

        $duplicateCsv = $csv.$this->sourceDataRow();
        $duplicateQuarantine = $this->legacyQuarantine($stock, $duplicateCsv);
        $duplicateRow = app(UdiffBhavcopyParser::class)->parseForIdentityEvidence($duplicateCsv,
            \Carbon\Carbon::parse('2026-11-27'), 'NSE')['source_evidence_rows'][0];
        $this->actingAs($admin)->post($this->url($duplicateQuarantine), $this->attachmentPayload($duplicateCsv, $duplicateRow['_source_record_sha256']))
            ->assertUnprocessable();
        $this->assertDatabaseCount('portfolio_identity_conflict_evidence_reviews', 0);
    }

    public function test_single_admin_can_complete_separate_audited_actions_only_with_independently_approved_completed_f042_repair(): void
    {
        $stock = $this->vglStock();
        $stock->update(['isin' => 'INE273D01035']);
        $price = StockPrice::query()->create(['stock_id' => $stock->id, 'price_date' => '2026-11-26',
            'open_price' => 50, 'high_price' => 55, 'low_price' => 45, 'close_price' => 52,
            'adjusted_close_price' => 52, 'volume' => 1000, 'data_source' => 'test', 'created_at' => now()]);
        $issue = $this->createPendingExchangeIssue($stock, ['ex_date' => '2026-11-27', 'suggested_ratio' => 2.5,
            'latest_suggested_ratio' => 2.5, 'corporate_action_type' => 'split']);
        $evidenceAdmin = $this->createAdminUser();
        $this->actingAs($evidenceAdmin)->postJson("/api/data-quality/issues/{$issue->id}/accept", [
            'applied_ratio' => 2.5, 'manual_evidence_override' => true, 'confirm_manual_evidence_override' => true,
            'historical_isin' => 'INE273D01027', 'historical_valid_from' => '2026-01-01',
        ])->assertOk();
        $factor = \App\Models\PriceAdjustmentFactor::query()->where('issue_id', $issue->id)->firstOrFail();
        app(CorporateActionPriceRepairService::class)->repairPendingFactors(factorId: $factor->id, dryRun: false);

        [$csv, $rowSha] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv);
        $attachmentResponse = $this->actingAs($evidenceAdmin)
            ->post($this->url($quarantine), $this->attachmentPayload($csv, $rowSha))->assertCreated();
        $evidenceReviewId = (int) $attachmentResponse->json('data.id');
        $resolveUrl = "/api/admin/identity-conflict-quarantines/{$quarantine->id}/resolve";
        $resolvePayload = ['resolution_type' => 'corporate_action', 'corporate_action_issue_id' => $issue->id,
            'factor_id' => $factor->id, 'review_note' => 'Independent review of approved identity transition and F042 repair.'];

        // Attachment is not itself approval or release. Even the authenticated reviewer cannot
        // resolve until the independent F042 and identity-transition proof is complete.
        $factor->update(['is_active' => false]);
        $this->actingAs($evidenceAdmin)->postJson($resolveUrl, $resolvePayload)->assertUnprocessable();
        $factor->update(['is_active' => true]);

        $sourceRevision = DB::table('portfolio_identity_source_revisions')->firstOrFail();
        $originalBytes = $sourceRevision->source_bytes;
        DB::table('portfolio_identity_source_revisions')->where('id', $sourceRevision->id)->update(['source_bytes' => $originalBytes.'tamper']);
        $this->actingAs($evidenceAdmin)->postJson($resolveUrl, $resolvePayload)->assertUnprocessable();
        DB::table('portfolio_identity_source_revisions')->where('id', $sourceRevision->id)->update(['source_bytes' => $originalBytes]);

        $stock->update(['symbol' => 'VGL_MASTER_DRIFT']);
        $this->actingAs($evidenceAdmin)->postJson($resolveUrl, $resolvePayload)->assertUnprocessable();
        $stock->update(['symbol' => 'VGL']);

        $factor->update(['effective_ex_date' => '2026-11-28']);
        $this->actingAs($evidenceAdmin)->postJson($resolveUrl, $resolvePayload)->assertUnprocessable();
        $factor->update(['effective_ex_date' => '2026-11-27']);
        $factor->update(['action_type' => 'bonus']);
        $this->actingAs($evidenceAdmin)->postJson($resolveUrl, $resolvePayload)->assertUnprocessable();
        $factor->update(['action_type' => 'split']);

        $snapshot = DB::table('portfolio_price_adjustment_repair_snapshots')->where('factor_id', $factor->id)->firstOrFail();
        DB::table('portfolio_price_adjustment_repair_snapshots')->where('id', $snapshot->id)->update(['after_row' => null]);
        $this->actingAs($evidenceAdmin)->postJson($resolveUrl, $resolvePayload)->assertUnprocessable();
        DB::table('portfolio_price_adjustment_repair_snapshots')->where('id', $snapshot->id)->update(['after_row' => $snapshot->after_row]);

        $this->actingAs($evidenceAdmin)->postJson($resolveUrl, $resolvePayload)->assertOk()
            ->assertJsonPath('data.resolution_type', 'corporate_action');
        $this->assertNotNull($quarantine->fresh()->resolved_at);
        $this->assertSame($evidenceAdmin->id, (int) $quarantine->fresh()->resolved_by,
            'The existing single-Admin policy is supported while the separate resolution action remains attributable.');
        $proof = $quarantine->fresh()->resolution_evidence['proof'];
        $this->assertSame(1, $proof['completed_rows']);
        $evidenceReview = DB::table('portfolio_identity_conflict_evidence_reviews')
            ->where('id', $evidenceReviewId)->where('quarantine_id', $quarantine->id)->firstOrFail();
        $this->assertSame((int) $evidenceReview->id, (int) $proof['legacy_evidence_review_id'],
            'Resolution proof must point to this quarantine’s actual persisted Admin evidence review.');
        $this->assertSame($evidenceReview->package_sha256, $proof['legacy_evidence_package_sha256'],
            'Resolution proof must bind the exact reviewed evidence package.');
        $this->assertSame($quarantine->source_sha256, $evidenceReview->source_sha256,
            'The retained evidence review must be bound to this quarantine source revision.');
        $this->assertSame($evidenceAdmin->id, (int) $evidenceReview->reviewed_by);
        $this->assertNotNull($price->fresh());
        app(\App\Services\DataQualityResolutionService::class)->rollbackCompletedRepair(
            $issue, 'Test-only exact rollback after validating quarantine reactivation.', (int) $evidenceAdmin->id,
        );
        $this->assertNull($quarantine->fresh()->resolved_at, 'F042 repair rollback must reactivate the linked identity quarantine.');
        $this->assertArrayHasKey($stock->id, app(DataQualityGuardService::class)->blockedStockIdMap([$stock->id]));
        $this->assertSame(1, DB::table('portfolio_identity_conflict_resolution_events')->count(),
            'The rollback reopens the quarantine without erasing its prior resolution event.');
    }

    public function test_corrected_source_resolution_binds_the_receipt_payload_and_stock_exchange_exactly(): void
    {
        $stock = $this->vglStock();
        [$csv] = $this->sourceCsv();
        $quarantine = $this->legacyQuarantine($stock, $csv);
        $admin = $this->createAdminUser();
        $correctedSha = str_repeat('d', 64);
        $identity = ['symbol' => $stock->symbol, 'series' => $stock->series, 'isin' => $stock->isin];
        $entry = ['exchange' => 'NSE', 'date' => '2026-11-27', 'status' => 'applied',
            'source_revision_sha256' => $correctedSha, 'validated_identity_evidence' => [(string) $stock->id => $identity]];
        $setting = Setting::query()->where('setting_key', 'universe_price_sync_bulk_receipts_v1')->firstOrFail();
        $saveReceipt = function (array $value) use ($setting): void {
            $setting->update(['setting_value' => json_encode(['entries' => ['NSE:2026-11-27' => $value]], JSON_THROW_ON_ERROR)]);
        };
        $url = "/api/admin/identity-conflict-quarantines/{$quarantine->id}/resolve";
        $payload = ['resolution_type' => 'corrected_source', 'corrected_source_sha256' => $correctedSha,
            'review_note' => 'Verified a distinct successful receipt for this stock and session.'];

        $saveReceipt(array_merge($entry, ['exchange' => 'BSE']));
        $this->actingAs($admin)->postJson($url, $payload)->assertUnprocessable();
        $saveReceipt(array_merge($entry, ['date' => '2026-11-28']));
        $this->actingAs($admin)->postJson($url, $payload)->assertUnprocessable();
        $saveReceipt($entry);
        $stock->update(['exchange' => 'BSE']);
        $this->actingAs($admin)->postJson($url, $payload)->assertUnprocessable();
        $stock->update(['exchange' => 'NSE']);
        $this->actingAs($admin)->postJson($url, $payload)->assertOk();
        $this->assertNotNull($quarantine->fresh()->resolved_at);
        try {
            (require database_path('migrations/2026_11_29_120003_create_identity_conflict_resolution_events.php'))->down();
            $this->fail('Append-only resolution events must prevent destructive rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }
        DB::table('portfolio_identity_conflict_resolution_events')->delete();
        (require database_path('migrations/2026_11_29_120003_create_identity_conflict_resolution_events.php'))->up();
        $this->assertSame(1, DB::table('portfolio_identity_conflict_resolution_events')->count(),
            'Upgrade migration backfills existing resolved quarantine records.');

        $conflict = [$stock->id => ['reason' => 'conflicting_identity_or_rows', 'evidence' => [['observed' => ['isin' => 'INE273D01027']]]]];
        app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', '2026-11-27', $quarantine->source_sha256, $conflict);
        $this->assertNull($quarantine->fresh()->resolved_at, 'A reobserved exact conflict must reactivate the guard.');
        $this->assertDatabaseCount('portfolio_identity_conflict_resolution_events', 1);
        $this->actingAs($admin)->postJson($url, $payload)->assertOk();
        $this->assertDatabaseCount('portfolio_identity_conflict_resolution_events', 2);
        $this->assertSame([1, 2], DB::table('portfolio_identity_conflict_resolution_events')->where('quarantine_id', $quarantine->id)
            ->orderBy('event_sequence')->pluck('event_sequence')->map(fn ($sequence) => (int) $sequence)->all());
        app(\App\Services\IdentityConflictQuarantineService::class)->record('NSE', '2026-11-27', $quarantine->source_sha256, $conflict);
        $this->assertNull($quarantine->fresh()->resolved_at);
        $this->assertSame(2, DB::table('portfolio_identity_conflict_resolution_events')->count(),
            'Reopening cannot overwrite or duplicate the immutable resolution history.');
        $this->actingAs($admin)->getJson('/api/admin/identity-conflict-quarantines')->assertOk()
            ->assertJsonCount(2, 'data.quarantines.0.resolution_events')
            ->assertJsonPath('data.quarantines.0.resolution_events.0.resolved_by.id', $admin->id);
    }

    public function test_resolution_audit_refuses_incomplete_state_instead_of_silently_skipping_event(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('incomplete identity quarantine resolution event');

        app(\App\Services\IdentityConflictResolutionAuditService::class)->append((object) [
            'id' => 1,
            'resolved_at' => now(),
            'resolved_by' => 1,
            'resolution_type' => 'corrected_source',
            'resolution_evidence' => null,
        ]);
    }

    public function test_legacy_recovery_marks_noninteger_sample_incomplete_without_inventing_stock_id(): void
    {
        $stock = $this->createDataQualityStock('MALFORMED_LEGACY_ID');
        $setting = Setting::query()->firstOrCreate(
            ['setting_key' => 'universe_price_sync_bulk_receipts_v1'], ['setting_value' => '{}'],
        );
        $setting->update(['setting_value' => json_encode(['entries' => [
            'NSE:2026-11-27' => ['exchange' => 'NSE', 'date' => '2026-11-27', 'status' => 'identity_conflict',
                'identity_conflicts' => 1, 'identity_conflict_samples' => [['stock_id' => (string) $stock->id.'.5']],
                'source_revision_sha256' => str_repeat('e', 64)],
        ]], JSON_THROW_ON_ERROR)]);

        (require database_path('migrations/2026_11_29_120001_create_identity_conflict_quarantines.php'))->up();

        $this->assertDatabaseMissing('portfolio_identity_conflict_quarantines', [
            'stock_id' => $stock->id, 'exchange' => 'NSE', 'session_date' => '2026-11-27',
        ]);
        $this->assertDatabaseHas('portfolio_identity_conflict_scopes', [
            'exchange' => 'NSE', 'session_date' => '2026-11-27', 'source_sha256' => str_repeat('e', 64),
            'state' => 'identity_inventory_incomplete',
        ]);
    }

    public function test_malformed_legacy_identity_conflict_scope_is_preserved_without_stock_mapping(): void
    {
        $stock = $this->createDataQualityStock('UNSCOPED_LEGACY_ID');
        $setting = Setting::query()->firstOrCreate(
            ['setting_key' => 'universe_price_sync_bulk_receipts_v1'], ['setting_value' => '{}'],
        );
        $setting->update(['setting_value' => json_encode(['entries' => [
            'NSE:bad-date' => ['exchange' => 'NSE', 'date' => 'not-a-date', 'status' => 'identity_conflict',
                'identity_conflicts' => 1, 'identity_conflict_samples' => [['stock_id' => $stock->id]],
                'source_revision_sha256' => str_repeat('f', 64)],
            'OTHER:2026-11-27' => ['exchange' => 'OTHER', 'date' => '2026-11-27', 'status' => 'identity_conflict',
                'identity_conflicts' => 1, 'identity_conflict_samples' => [['stock_id' => $stock->id]],
                'source_revision_sha256' => str_repeat('a', 64)],
        ]], JSON_THROW_ON_ERROR)]);

        (require database_path('migrations/2026_11_29_120001_create_identity_conflict_quarantines.php'))->up();

        $this->assertDatabaseMissing('portfolio_identity_conflict_quarantines', ['stock_id' => $stock->id]);
        $this->assertSame(2, DB::table('portfolio_identity_conflict_scopes')
            ->where('state', 'legacy_receipt_conflict_unscoped')->count());
    }

    private function vglStock(): Stock
    {
        $stock = $this->createDataQualityStock('VGL');
        $stock->update(['series' => 'EQ', 'isin' => 'INE273D01035']);
        return $stock;
    }

    private function sourceCsv(): array
    {
        $header = 'TradDt,BizDt,Sgmt,Src,FinInstrmTp,FinInstrmId,ISIN,TckrSymb,SctySrs,XpryDt,FininstrmActlXpryDt,StrkPric,OptnTp,FinInstrmNm,OpnPric,HghPric,LwPric,ClsPric,LastPric,PrvsClsgPric,UndrlygPric,SttlmPric,OpnIntrst,ChngInOpnIntrst,TtlTradgVol,TtlTrfVal,TtlNbOfTxsExctd,SsnId,NewBrdLotQty,Rmks,Rsvd1,Rsvd2,Rsvd3,Rsvd4'."\n";
        $csv = $header.$this->sourceDataRow();
        $row = app(UdiffBhavcopyParser::class)->parseForIdentityEvidence($csv, \Carbon\Carbon::parse('2026-11-27'), 'NSE')['source_evidence_rows'][0];
        return [$csv, $row['_source_record_sha256']];
    }

    private function sourceDataRow(): string
    {
        return "2026-11-27,2026-11-27,CM,NSE,STK,13771,INE273D01035,VGL,EQ,,,,,VARVEE GLOBAL LIMITED,21.99,22.29,20.30,21.07,21.10,52.81,,21.07,,,165825,3477127.78,2412,F1,1,,,,,\n";
    }

    private function legacyQuarantine(Stock $stock, string $csv, bool $truncated = false): IdentityConflictQuarantine
    {
        $sha = hash('sha256', $csv);
        Setting::query()->updateOrCreate(['setting_key' => 'universe_price_sync_bulk_receipts_v1'], ['setting_value' => json_encode([
            'entries' => ['NSE:2026-11-27' => ['exchange' => 'NSE', 'date' => '2026-11-27', 'status' => 'identity_conflict',
                'failure_stage' => 'identity_validation', 'identity_conflicts' => $truncated ? 2 : 1,
                'identity_conflict_samples' => [['stock_id' => $stock->id, 'reason' => 'conflicting_identity_or_rows']],
                'identity_conflict_samples_truncated' => $truncated, 'source_revision_sha256' => $sha]],
        ], JSON_THROW_ON_ERROR)]);
        $migration = require database_path('migrations/2026_11_29_120001_create_identity_conflict_quarantines.php');
        $migration->up();
        $row = IdentityConflictQuarantine::query()->where('stock_id', $stock->id)->where('source_sha256', $sha)->firstOrFail();
        $this->assertSame('receipt_recovery', $row->identity_evidence['migration']);
        return $row;
    }

    private function attachmentPayload(string $csv, string $rowSha): array
    {
        $pdf = "%PDF-1.7\nunit-test official circular bytes\n";
        return [
            'source_file' => UploadedFile::fake()->createWithContent('original.csv', $csv),
            'source_sha256' => hash('sha256', $csv),
            'source_record_number' => 2,
            'source_record_sha256' => $rowSha,
            'official_evidence_reviewed' => '1',
            'official_evidence' => [[
                'url' => 'https://nsearchives.nseindia.com/content/circulars/CMPT77582.pdf',
                'sha256' => hash('sha256', $pdf),
                'file' => UploadedFile::fake()->createWithContent('circular.pdf', $pdf),
            ]],
            'review_note' => 'Reviewed official action evidence and exact source receipt row.',
        ];
    }

    private function url(IdentityConflictQuarantine $quarantine): string
    {
        return "/api/admin/identity-conflict-quarantines/{$quarantine->id}/legacy-evidence";
    }
}
