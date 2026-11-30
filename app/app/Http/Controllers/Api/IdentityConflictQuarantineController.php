<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DataQualityIssue;
use App\Models\IdentityConflictQuarantine;
use App\Models\IdentityConflictEvidenceReview;
use App\Models\PriceAdjustmentFactor;
use App\Models\Stock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IdentityConflictQuarantineController extends Controller
{
    /** Raw evidence cap leaves ample room under the verified 8 MiB request body limit. */
    private const MAX_LEGACY_EVIDENCE_BYTES = 1_500_000;

    public function index(): JsonResponse
    {
        $rows = IdentityConflictQuarantine::query()->with(['stock', 'evidenceReviews.reviewer:id,name,email', 'resolutionEvents'])
            ->orderByDesc('last_observed_at')->limit(500)->get();
        $raw = DB::table('portfolio_settings')->where('setting_key', 'universe_price_sync_bulk_receipts_v1')->value('setting_value');
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        $receiptDocumentUnreadable = is_string($raw) && trim($raw) !== ''
            && (! is_array($doc) || ! is_array($doc['entries'] ?? null));
        $legacy = [];
        foreach ((array) ($doc['entries'] ?? []) as $entry) {
            if (! is_array($entry) || ! is_numeric($entry['identity_conflicts'] ?? null)
                || (int) $entry['identity_conflicts'] < 1
                || ! in_array(($entry['failure_stage'] ?? null), ['identity_validation', null], true)
                || (($entry['status'] ?? null) !== 'identity_conflict' && ($entry['failure_stage'] ?? null) !== 'identity_validation')) continue;
            $legacy[] = [
                'exchange' => $entry['exchange'] ?? null, 'session_date' => $entry['date'] ?? null,
                'source_sha256' => $entry['source_revision_sha256'] ?? null,
                'samples' => $entry['identity_conflict_samples'] ?? null,
                'samples_truncated' => $entry['identity_conflict_samples_truncated'] ?? null,
                'requires_conservative_review' => ! is_array($entry['identity_conflict_samples'] ?? null)
                    || ($entry['identity_conflict_samples'] ?? []) === []
                    || ($entry['identity_conflict_samples_truncated'] ?? false) === true
                    || collect($entry['identity_conflict_samples'] ?? [])->contains(fn ($sample) => ! is_array($sample)
                        || $this->exactStockId($sample['stock_id'] ?? null) === null),
            ];
        }
        $legacyScopes = DB::table('portfolio_identity_conflict_scopes')->orderByDesc('created_at')->limit(500)->get();

        return response()->json(['data' => ['quarantines' => $rows, 'legacy_receipts' => $legacy,
            'legacy_incomplete_scopes' => $legacyScopes,
            'legacy_receipt_document_unreadable' => $receiptDocumentUnreadable]]);
    }

    public function attachLegacyEvidence(Request $request, IdentityConflictQuarantine $quarantine, \App\Services\LegacyIdentityEvidenceRecoveryService $recovery): JsonResponse
    {
        $payload = $request->validate([
            'source_file' => ['required', 'file', 'max:1536'],
            'source_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'source_record_number' => ['required', 'integer', 'min:2'],
            'source_record_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'official_evidence' => ['required', 'array', 'min:1', 'max:5'],
            'official_evidence_reviewed' => ['required', 'accepted'],
            'official_evidence.*.url' => ['required', 'url', 'max:500'],
            'official_evidence.*.sha256' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'official_evidence.*.file' => ['required', 'file', 'max:512'],
            'review_note' => ['required', 'string', 'min:12', 'max:2000'],
        ]);
        $upload = $request->file('source_file');
        if (! $upload || strtolower((string) $upload->getClientOriginalExtension()) !== 'csv') {
            throw ValidationException::withMessages(['source_file' => ['Upload the original session CSV source.']]);
        }
        $sourceBytes = $upload->get();
        if (! is_string($sourceBytes)) throw ValidationException::withMessages(['source_file' => ['Original source file could not be read.']]);
        $officialEvidence = [];
        foreach ($payload['official_evidence'] as $document) {
            $officialEvidence[] = ['url' => $document['url'], 'sha256' => $document['sha256'], 'file' => $document['file']];
        }

        $review = DB::transaction(function () use ($quarantine, $recovery, $sourceBytes, $payload, $officialEvidence): IdentityConflictEvidenceReview {
            $initial = IdentityConflictQuarantine::query()->whereKey($quarantine->id)->firstOrFail();
            Stock::query()->whereKey($initial->stock_id)->lockForUpdate()->firstOrFail();
            $row = IdentityConflictQuarantine::query()->whereKey($quarantine->id)->lockForUpdate()->firstOrFail();
            if ($row->resolved_at !== null) {
                throw ValidationException::withMessages(['quarantine' => ['Resolved evidence cannot be rewritten; create a new observation if a conflict recurs.']]);
            }
            $builtEvidence = $recovery->buildPackage($row, $sourceBytes, (string) $payload['source_sha256'],
                (int) $payload['source_record_number'], (string) $payload['source_record_sha256'], $officialEvidence);
            $package = $builtEvidence['package'];
            $totalEvidenceBytes = strlen($sourceBytes) + array_sum(array_map(fn ($document) => strlen($document['bytes']), $builtEvidence['documents']));
            if ($totalEvidenceBytes > self::MAX_LEGACY_EVIDENCE_BYTES) {
                throw ValidationException::withMessages(['source_file' => ['Combined original source and circular evidence exceeds the 1,500,000-byte upload limit.']]);
            }
            $package['admin_attested_official_evidence_reviewed'] = true;
            $packageSha = \App\Services\LegacyIdentityEvidenceRecoveryService::packageDigest($package);
            if (IdentityConflictEvidenceReview::query()->where('quarantine_id', $row->id)->where('package_sha256', $packageSha)->exists()) {
                abort(409, 'This exact evidence package has already been reviewed and attached.');
            }
            $sourceRevision = DB::table('portfolio_identity_source_revisions')->where('exchange', $row->exchange)
                ->where('session_date', $row->session_date->toDateString())->where('source_sha256', $package['source_file']['sha256'])
                ->lockForUpdate()->first();
            if ($sourceRevision === null) {
                DB::table('portfolio_identity_source_revisions')->insertOrIgnore([
                    'exchange' => $row->exchange, 'session_date' => $row->session_date->toDateString(),
                    'source_sha256' => $package['source_file']['sha256'], 'byte_count' => strlen($sourceBytes),
                    'source_bytes' => $sourceBytes, 'created_at' => now(),
                ]);
                $sourceRevision = DB::table('portfolio_identity_source_revisions')->where('exchange', $row->exchange)
                    ->where('session_date', $row->session_date->toDateString())->where('source_sha256', $package['source_file']['sha256'])
                    ->lockForUpdate()->first();
            }
            if ($sourceRevision === null || (int) $sourceRevision->byte_count !== strlen($sourceBytes)
                || ! hash_equals((string) $sourceRevision->source_sha256, hash('sha256', (string) $sourceRevision->source_bytes))
                || (string) $sourceRevision->source_bytes !== $sourceBytes) {
                throw ValidationException::withMessages(['source_file' => ['Immutable source revision conflicts with previously retained bytes.']]);
            }
            $documentIds = [];
            foreach ($builtEvidence['documents'] as $document) {
                $storedDocument = DB::table('portfolio_identity_official_evidence_documents')->where('sha256', $document['sha256'])
                    ->lockForUpdate()->first();
                if ($storedDocument === null) {
                    DB::table('portfolio_identity_official_evidence_documents')->insertOrIgnore([
                        'sha256' => $document['sha256'], 'official_url' => $document['url'],
                        'byte_count' => strlen($document['bytes']), 'document_bytes_base64' => base64_encode($document['bytes']), 'created_at' => now(),
                    ]);
                    $storedDocument = DB::table('portfolio_identity_official_evidence_documents')->where('sha256', $document['sha256'])
                        ->lockForUpdate()->first();
                }
                $storedBytes = $storedDocument === null ? false : base64_decode((string) $storedDocument->document_bytes_base64, true);
                if ($storedDocument === null || ! is_string($storedBytes) || (int) $storedDocument->byte_count !== strlen($document['bytes'])
                    || ! hash_equals((string) $storedDocument->sha256, hash('sha256', $storedBytes)) || $storedBytes !== $document['bytes']) {
                    throw ValidationException::withMessages(['official_evidence' => ['Immutable official document conflicts with previously retained bytes.']]);
                }
                $documentIds[] = (int) $storedDocument->id;
            }
            $adminId = (int) auth()->id();
            $review = IdentityConflictEvidenceReview::query()->create([
                'quarantine_id' => $row->id,
                'source_revision_id' => $sourceRevision->id,
                'reviewed_by' => $adminId,
                'source_sha256' => $package['source_file']['sha256'],
                'source_record_sha256' => $package['source_record']['record_sha256'],
                'package_sha256' => $packageSha,
                'evidence_package' => $package,
                'review_note' => trim((string) $payload['review_note']),
                'reviewed_at' => now(),
            ]);
            foreach ($documentIds as $documentId) {
                DB::table('portfolio_identity_evidence_review_documents')->insertOrIgnore([
                    'review_id' => $review->id, 'document_id' => $documentId,
                ]);
            }
            return $review;
        }, 3);

        return response()->json(['data' => $review->load('reviewer:id,name,email')], 201);
    }

    public function resolve(Request $request, IdentityConflictQuarantine $quarantine, \App\Services\LegacyIdentityEvidenceRecoveryService $recovery): JsonResponse
    {
        $payload = $request->validate([
            'resolution_type' => ['required', 'in:corrected_source,corporate_action'],
            'corrected_source_sha256' => ['required_if:resolution_type,corrected_source', 'nullable', 'regex:/^[a-f0-9]{64}$/'],
            'corporate_action_issue_id' => ['required_if:resolution_type,corporate_action', 'nullable', 'integer'],
            'factor_id' => ['required_if:resolution_type,corporate_action', 'nullable', 'integer'],
            'review_note' => ['required', 'string', 'min:12', 'max:2000'],
        ]);

        // Match the ingestion and F042 lock order: stock first, then quarantine,
        // then issue/factor/prices. This avoids inversions with concurrent runs.
        $resolved = DB::transaction(function () use ($quarantine, $payload, $recovery): IdentityConflictQuarantine {
            $initial = IdentityConflictQuarantine::query()->whereKey($quarantine->id)->firstOrFail();
            Stock::query()->whereKey($initial->stock_id)->lockForUpdate()->firstOrFail();
            $row = IdentityConflictQuarantine::query()->whereKey($quarantine->id)->lockForUpdate()->firstOrFail();
            if ($row->resolved_at !== null) throw ValidationException::withMessages(['quarantine' => ['This evidence is already resolved.']]);
            $proof = $payload['resolution_type'] === 'corrected_source'
                ? $this->correctedSourceProof($row, (string) $payload['corrected_source_sha256'])
                : $this->corporateActionProof($row, (int) $payload['corporate_action_issue_id'], (int) $payload['factor_id'], (int) auth()->id(), $recovery);

            $adminId = (int) auth()->id();
            $row->forceFill([
                'resolved_at' => now(), 'resolved_by' => $adminId,
                'resolution_type' => $payload['resolution_type'],
                'resolution_evidence' => ['review_note' => trim($payload['review_note']), 'proof' => $proof,
                    'admin_id' => $adminId, 'reviewed_at' => now()->toIso8601String()],
            ])->save();
            app(\App\Services\IdentityConflictResolutionAuditService::class)->append($row);

            return $row->fresh('stock');
        }, 3);

        return response()->json(['data' => $resolved]);
    }

    private function correctedSourceProof(IdentityConflictQuarantine $row, string $sha): array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $sha)
            || ! preg_match('/\A[a-f0-9]{64}\z/', (string) $row->source_sha256)
            || hash_equals((string) $row->source_sha256, $sha)) {
            throw ValidationException::withMessages(['corrected_source_sha256' => ['Corrected-source proof must identify a distinct source revision.']]);
        }
        $stock = Stock::query()->whereKey($row->stock_id)->firstOrFail();
        $setting = DB::table('portfolio_settings')->where('setting_key', 'universe_price_sync_bulk_receipts_v1')->lockForUpdate()->value('setting_value');
        $doc = is_string($setting) ? json_decode($setting, true) : null;
        $entry = $doc['entries'][$row->exchange.':'.$row->session_date->toDateString()] ?? null;
        $identity = is_array($entry) ? ($entry['validated_identity_evidence'][(string) $row->stock_id]
            ?? $entry['validated_identity_evidence'][$row->stock_id] ?? null) : null;
        if (! is_array($entry) || ($entry['exchange'] ?? null) !== $row->exchange
            || ($entry['date'] ?? null) !== $row->session_date->toDateString()
            || strtoupper((string) $stock->exchange) !== strtoupper((string) $row->exchange)
            || ! in_array(($entry['status'] ?? null), ['applied', 'receipt_cached'], true)
            || ! hash_equals($sha, (string) ($entry['source_revision_sha256'] ?? '')) || ! is_array($identity)) {
            throw ValidationException::withMessages(['corrected_source_sha256' => ['No exact successful receipt proves this stock/session and source revision.']]);
        }
        $canonical = ['symbol' => (string) $stock->symbol, 'series' => (string) $stock->series, 'isin' => strtoupper(trim((string) $stock->isin))];
        if ($identity !== $canonical) throw ValidationException::withMessages(['corrected_source_sha256' => ['Validated receipt identity does not match the current canonical identity.']]);

        return ['source_sha256' => $sha, 'exchange' => $row->exchange, 'session_date' => $row->session_date->toDateString(),
            'stock_id' => (int) $row->stock_id, 'validated_identity' => $identity];
    }

    private function exactStockId(mixed $value): ?int
    {
        if (is_int($value)) return $value > 0 ? $value : null;
        if (! is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) return null;
        $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $validated === false ? null : $validated;
    }

    private function corporateActionProof(IdentityConflictQuarantine $row, int $issueId, int $factorId, int $reviewingAdminId, \App\Services\LegacyIdentityEvidenceRecoveryService $recovery): array
    {
        $stock = Stock::query()->whereKey($row->stock_id)->lockForUpdate()->firstOrFail();
        $issue = DataQualityIssue::query()->whereKey($issueId)->lockForUpdate()->with('linkedResolution')->first();
        $factor = PriceAdjustmentFactor::query()->whereKey($factorId)->lockForUpdate()->first();
        $resolution = $issue?->linkedResolution;
        $manual = $resolution?->metadata['manual_override_context'] ?? [];
        $meta = $factor?->metadata ?? [];
        $repair = $meta['ohlcv_repair'] ?? [];
        if ($issue === null || $factor === null || (int) $issue->stock_id !== (int) $row->stock_id
            || (int) $factor->stock_id !== (int) $stock->id || (int) $factor->issue_id !== (int) $issue->id
            || ! (bool) $factor->is_active
            || $issue->issue_type !== DataQualityIssue::TYPE_CORPORATE_ACTION
            || $issue->issue_status !== DataQualityIssue::STATUS_ACCEPTED
            || $resolution === null || $resolution->resolved_by === null
            || ! (bool) ($resolution->metadata['human_approval_required'] ?? false)
            || (bool) ($resolution->metadata['auto_resolved'] ?? true)
            || empty($manual['historical_isin']) || empty($manual['historical_valid_from'])
            || $issue->ex_date === null
            || $factor->effective_ex_date?->toDateString() !== $issue->ex_date->toDateString()
            || ! in_array(strtolower((string) $factor->action_type), PriceAdjustmentFactor::factorActionTypesMatchingCorporateAction((string) $issue->corporate_action_type), true)
            || $row->session_date->toDateString() < (string) $manual['historical_valid_from']
            || (string) $manual['historical_valid_from'] >= $issue->ex_date->toDateString()
            || ($meta['ohlcv_repair_status'] ?? null) !== PriceAdjustmentFactor::REPAIR_STATUS_COMPLETED
            || ($repair['resulting_status'] ?? null) !== PriceAdjustmentFactor::REPAIR_STATUS_COMPLETED
            || (int) ($repair['snapshot_version'] ?? 0) !== 1) {
            throw ValidationException::withMessages(['factor_id' => ['Approved identity transition and completed F042 repair proof are required.']]);
        }
        $evidence = (array) ($row->identity_evidence ?? []);
        $samples = $evidence['observed_conflict'] ?? [];
        $historicalIsin = strtoupper(trim((string) $manual['historical_isin']));
        $currentIsin = strtoupper(trim((string) $stock->isin));
        $identityPairMatches = false;
        $legacyEvidenceReview = null;
        foreach ($samples as $sample) {
            if (! is_array($sample)) continue;
            $observed = strtoupper(trim((string) ($sample['observed']['isin'] ?? '')));
            $canonical = strtoupper(trim((string) ($sample['canonical']['isin'] ?? '')));
            if (in_array($observed, [$historicalIsin, $currentIsin], true)
                && in_array($canonical, [$historicalIsin, $currentIsin], true)
                && $observed !== $canonical) $identityPairMatches = true;
        }
        if (! $identityPairMatches) {
            $legacyEvidenceReview = IdentityConflictEvidenceReview::query()->where('quarantine_id', $row->id)
                ->orderByDesc('id')->lockForUpdate()->first();
            if ($legacyEvidenceReview !== null) {
                $package = (array) $legacyEvidenceReview->evidence_package;
                $packageDigest = \App\Services\LegacyIdentityEvidenceRecoveryService::packageDigest($package);
                $sourceRecord = $package['source_record'] ?? [];
                $scope = $package['scope'] ?? [];
                $canonicalAtReview = $package['canonical_stock_at_review'] ?? [];
                $observed = strtoupper(trim((string) ($sourceRecord['isin'] ?? '')));
                $sourceRevision = DB::table('portfolio_identity_source_revisions')->where('id', $legacyEvidenceReview->source_revision_id)
                    ->lockForUpdate()->first();
                $reproducedSource = $sourceRevision !== null
                    && ($sourceRevision->exchange ?? null) === $row->exchange
                    && (string) $sourceRevision->session_date === $row->session_date->toDateString()
                    && hash_equals((string) $row->source_sha256, (string) ($sourceRevision->source_sha256 ?? ''))
                    && hash_equals((string) ($package['source_file']['sha256'] ?? ''), (string) ($sourceRevision->source_sha256 ?? ''))
                    && (int) ($sourceRevision->byte_count ?? -1) === strlen((string) ($sourceRevision->source_bytes ?? ''));
                if ($reproducedSource) $recovery->verifyPersistedSourceRecord($package, (string) $sourceRevision->source_bytes);
                $officialReferences = is_array($package['official_evidence'] ?? null) ? $package['official_evidence'] : [];
                $officialEvidenceVerified = $officialReferences !== [];
                foreach ($officialReferences as $documentReference) {
                    $document = DB::table('portfolio_identity_official_evidence_documents')
                        ->where('sha256', (string) ($documentReference['sha256'] ?? ''))->lockForUpdate()->first();
                    $attached = $document !== null && DB::table('portfolio_identity_evidence_review_documents')
                        ->where('review_id', $legacyEvidenceReview->id)->where('document_id', $document->id)->exists();
                    $storedDocumentBytes = $document === null ? false : base64_decode((string) $document->document_bytes_base64, true);
                    if (! $attached || ! is_string($storedDocumentBytes) || (int) $document->byte_count !== strlen($storedDocumentBytes)
                        || ! hash_equals((string) $document->sha256, hash('sha256', $storedDocumentBytes))) {
                        $officialEvidenceVerified = false;
                    }
                }
                $stockIdentityUnchanged = strtoupper((string) $stock->exchange) === (string) ($canonicalAtReview['exchange'] ?? '')
                    && strtoupper(trim((string) $stock->symbol)) === (string) ($canonicalAtReview['symbol'] ?? '')
                    && strtoupper(trim((string) $stock->series)) === (string) ($canonicalAtReview['series'] ?? '')
                    && strtoupper(trim((string) $stock->isin)) === (string) ($canonicalAtReview['isin'] ?? '')
                    && trim((string) $stock->bse_scrip_code) === (string) ($canonicalAtReview['bse_scrip_code'] ?? '');
                $sourceBindingMatches = hash_equals((string) $legacyEvidenceReview->package_sha256, $packageDigest)
                    && (int) ($scope['stock_id'] ?? 0) === (int) $row->stock_id
                    && ($scope['exchange'] ?? null) === $row->exchange
                    && ($scope['session_date'] ?? null) === $row->session_date->toDateString()
                    && hash_equals((string) $row->source_sha256, (string) $legacyEvidenceReview->source_sha256)
                    && hash_equals((string) $legacyEvidenceReview->source_record_sha256, (string) ($sourceRecord['record_sha256'] ?? ''))
                    && $reproducedSource && $stockIdentityUnchanged
                    && ($package['admin_attested_official_evidence_reviewed'] ?? false) === true
                    && $officialEvidenceVerified;
                if ($sourceBindingMatches && $historicalIsin !== $currentIsin && in_array($observed, [$historicalIsin, $currentIsin], true)) {
                    $identityPairMatches = true;
                }
            }
        }
        $preEx = $row->session_date->toDateString() < $issue->ex_date->toDateString();
        $atOrPostEx = $row->session_date->toDateString() >= $issue->ex_date->toDateString();
        if (! $identityPairMatches || ! ($preEx || $atOrPostEx)) {
            throw ValidationException::withMessages(['corporate_action_issue_id' => ['The approved historical identity does not match the observed conflict evidence.']]);
        }
        $snapshots = DB::table('portfolio_price_adjustment_repair_snapshots')->where('factor_id', $factor->id)
            ->orderBy('stock_price_id')->lockForUpdate()->get();
        if ($snapshots->isEmpty() || $snapshots->count() !== (int) ($repair['snapshot_rows'] ?? -1)) {
            throw ValidationException::withMessages(['factor_id' => ['Completed F042 repair snapshot is missing or incomplete.']]);
        }
        $beforeHashes = $afterHashes = [];
        $snapshotIds = [];
        foreach ($snapshots as $snapshot) {
            $snapshotIds[] = (int) $snapshot->stock_price_id;
            if ($snapshot->before_row === null || $snapshot->after_row === null
                || $snapshot->after_sha256 === null) throw ValidationException::withMessages(['factor_id' => ['Repair snapshot is incomplete.']]);
            $after = $this->decodeSnapshot($snapshot->after_row);
            ksort($after);
            $hash = hash('sha256', json_encode($after, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (! hash_equals((string) $snapshot->after_sha256, $hash)) throw ValidationException::withMessages(['factor_id' => ['Repair snapshot row integrity check failed.']]);
            $current = (array) DB::table('portfolio_stock_prices')->where('id', $snapshot->stock_price_id)->lockForUpdate()->first();
            if ($current === [] || (int) ($current['stock_id'] ?? 0) !== (int) $row->stock_id) throw ValidationException::withMessages(['factor_id' => ['A repaired OHLCV row is missing or changed.']]);
            ksort($current);
            if (! hash_equals($hash, hash('sha256', json_encode($current, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)))) throw ValidationException::withMessages(['factor_id' => ['A repaired OHLCV row no longer matches its verified proof.']]);
            $afterHashes[] = $hash;
            $before = $this->decodeSnapshot($snapshot->before_row);
            ksort($before);
            $beforeHashes[] = hash('sha256', json_encode($before, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
        $currentIds = DB::table('portfolio_stock_prices')->where('stock_id', $row->stock_id)
            ->where('price_date', '<', $factor->effective_ex_date->toDateString())->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($currentIds !== $snapshotIds) throw ValidationException::withMessages(['factor_id' => ['F042 snapshot does not cover the complete historical row set.']]);
        $digest = hash('sha256', implode('', $afterHashes));
        $beforeDigest = hash('sha256', implode('', $beforeHashes));
        if (! hash_equals((string) ($repair['snapshot_sha256'] ?? ''), $digest)
            || ! hash_equals((string) ($repair['snapshot_before_sha256'] ?? ''), $beforeDigest)) {
            throw ValidationException::withMessages(['factor_id' => ['F042 completed snapshot digest does not verify.']]);
        }

        return ['issue_id' => (int) $issue->id, 'factor_id' => (int) $factor->id,
            'approved_resolution_id' => (int) $resolution->id, 'completed_repair_snapshot_sha256' => $digest,
            'completed_repair_before_sha256' => $beforeDigest,
            'completed_rows' => count($afterHashes),
            'legacy_evidence_review_id' => $legacyEvidenceReview?->id,
            'legacy_evidence_package_sha256' => $legacyEvidenceReview?->package_sha256];
    }

    private function decodeSnapshot(string $json): array
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['factor_id' => ['F042 repair snapshot contains invalid JSON.']]);
        }
        if (! is_array($decoded)) throw ValidationException::withMessages(['factor_id' => ['F042 repair snapshot is not a complete row.']]);
        return $decoded;
    }
}
