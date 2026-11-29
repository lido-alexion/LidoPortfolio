<?php

namespace App\Services;

use App\Models\IdentityConflictQuarantine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class IdentityConflictQuarantineService
{
    /** Persist exact source observations without assigning any resolution semantics. */
    public function record(string $exchange, string $session, string $sha256, array $conflicts): void
    {
        DB::transaction(function () use ($exchange, $session, $sha256, $conflicts): void {
            foreach ($conflicts as $stockId => $item) {
                DB::table('portfolio_stocks')->where('id', (int) $stockId)->lockForUpdate()->first();
                $now = now();
                $validDigest = preg_match('/\A[a-f0-9]{64}\z/', $sha256) === 1;
                $scope = DB::table('portfolio_identity_conflict_quarantines')->where([
                    'stock_id' => (int) $stockId, 'exchange' => $exchange, 'session_date' => $session,
                ]);
                $validDigest ? $scope->where('source_sha256', $sha256) : $scope->whereNull('source_sha256');
                // Hashless evidence cannot prove it is the same observation as
                // a previously released one. Preserve that audit row and open
                // a fresh active record for every post-resolution observation.
                $query = ! $validDigest ? (clone $scope)->whereNull('resolved_at') : clone $scope;
                $prior = (clone $scope)->lockForUpdate()->first();
                if ($prior !== null && $prior->resolved_at !== null) {
                    $priorEvidence = json_decode((string) $prior->identity_evidence, true) ?: [];
                    $priorEvidence['reobserved_after_resolution_at'] = $now->toIso8601String();
                    $priorEvidence['reobserved_conflict'] = $item['evidence'] ?? [];
                    DB::table('portfolio_identity_conflict_quarantines')->where('id', $prior->id)->update([
                        'identity_evidence' => json_encode($priorEvidence, JSON_THROW_ON_ERROR),
                        'resolved_at' => null, 'resolved_by' => null, 'resolution_type' => null, 'resolution_evidence' => null,
                        'last_observed_at' => $now, 'updated_at' => $now,
                    ]);
                } elseif (! $query->exists()) {
                    DB::table('portfolio_identity_conflict_quarantines')->insertOrIgnore([
                        'stock_id' => (int) $stockId, 'exchange' => $exchange, 'session_date' => $session,
                        'source_sha256' => $validDigest ? $sha256 : null,
                        'source_digest_status' => $validDigest ? 'validated' : 'missing_or_invalid',
                        'conflict_reason' => (string) ($item['reason'] ?? 'identity_conflict'),
                        'identity_evidence' => json_encode(['observed_conflict' => $item['evidence'] ?? [],
                            'evidence_truncated' => (bool) ($item['evidence_truncated'] ?? false),
                            'source_digest_status' => $validDigest ? 'validated' : 'missing_or_invalid'], JSON_THROW_ON_ERROR),
                        'first_observed_at' => $now, 'last_observed_at' => $now,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $query->update([
                    'last_observed_at' => $now, 'updated_at' => $now,
                ]);
            }
        }, 3);
    }

    public function blockedStockIds(array $stockIds): array
    {
        $blocked = IdentityConflictQuarantine::query()->whereIn('stock_id', $stockIds)
            ->whereNull('resolved_at')->distinct()->pluck('stock_id')->map(fn ($id) => (int) $id)->all();

        // Legacy receipt fallback is deliberately read-only and bypasses the
        // Setting model cache. Only persisted exact stock IDs are actionable:
        // exchange-wide expansion would block unrelated and cross-listed stocks.
        $setting = DB::table('portfolio_settings')->where('setting_key', 'universe_price_sync_bulk_receipts_v1')->value('setting_value');
        $decoded = is_string($setting) ? json_decode($setting, true) : null;
        $entries = is_array($decoded) && is_array($decoded['entries'] ?? null) ? $decoded['entries'] : [];
        $ids = array_fill_keys(array_map('intval', $stockIds), true);
        foreach ($entries as $entry) {
            if (! $this->isIdentityConflictEvidence($entry)) continue;
            $samples = $entry['identity_conflict_samples'] ?? null;
            if (! is_array($samples)) continue;
            foreach ($samples as $sample) {
                if (! is_array($sample)) continue;
                $id = $this->exactStockId($sample['stock_id'] ?? null);
                if ($id === null) continue;
                if (isset($ids[$id]) && ! $this->hasReviewedReceiptResolution($entry, $id)) $blocked[] = $id;
            }
        }

        return array_values(array_unique($blocked));
    }

    /** Exclude unresolved stock identities in an existing universe query without adding an N+1 read. */
    public function excludeUnresolvedFromQuery(Builder $query, string $stockTable = 'portfolio_stocks'): Builder
    {
        return $query->whereNotExists(fn ($conflict): mixed => $conflict->selectRaw('1')
            ->from('portfolio_identity_conflict_quarantines as active_identity_conflict')
            ->whereColumn('active_identity_conflict.stock_id', $stockTable.'.id')
            ->whereNull('active_identity_conflict.resolved_at'));
    }

    private function isIdentityConflictEvidence(array $entry): bool
    {
        $count = $entry['identity_conflicts'] ?? null;
        $samples = $entry['identity_conflict_samples'] ?? null;
        return is_numeric($count) && (int) $count > 0
            && (($entry['failure_stage'] ?? null) === 'identity_validation'
                || ($entry['status'] ?? null) === 'identity_conflict')
            && is_array($samples);
    }

    private function hasReviewedReceiptResolution(array $entry, int $stockId): bool
    {
        $query = DB::table('portfolio_identity_conflict_quarantines')
            ->where('stock_id', $stockId)->where('exchange', (string) ($entry['exchange'] ?? ''))
            ->where('session_date', (string) ($entry['date'] ?? ''));
        $sha = (string) ($entry['source_revision_sha256'] ?? '');
        preg_match('/\A[a-f0-9]{64}\z/', $sha) === 1
            ? $query->where('source_sha256', $sha)
            : $query->whereNull('source_sha256');
        $scope = clone $query;
        return $query->whereNotNull('resolved_at')->exists()
            && ! $scope->whereNull('resolved_at')->exists();
    }

    private function exactStockId(mixed $value): ?int
    {
        if (is_int($value)) return $value > 0 ? $value : null;
        if (! is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) return null;
        $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $validated === false ? null : $validated;
    }
}
