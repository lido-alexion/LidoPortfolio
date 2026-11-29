<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portfolio_identity_conflict_quarantines')) {
            Schema::create('portfolio_identity_conflict_quarantines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_id');
            $table->string('exchange', 8);
            $table->date('session_date');
            $table->char('source_sha256', 64)->nullable();
            $table->string('source_digest_status', 24)->default('validated');
            $table->string('conflict_reason', 80);
            $table->json('identity_evidence');
            $table->timestamp('first_observed_at');
            $table->timestamp('last_observed_at');
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->string('resolution_type', 32)->nullable();
            $table->json('resolution_evidence')->nullable();
            $table->timestamps();
            $table->unique(['stock_id', 'exchange', 'session_date', 'source_sha256'], 'picq_identity_scope_uq');
            $table->index(['stock_id', 'last_observed_at'], 'picq_stock_observed_idx');
            $table->foreign('resolved_by', 'picq_resolved_by_fk')->references('id')->on('portfolio_users')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('portfolio_identity_conflict_scopes')) {
            Schema::create('portfolio_identity_conflict_scopes', function (Blueprint $table) {
                $table->id();
                $table->string('exchange', 8)->nullable();
                $table->date('session_date')->nullable();
                $table->char('source_sha256', 64)->nullable();
                $table->string('state', 32);
                $table->json('evidence');
                $table->timestamps();
                $table->index(['exchange', 'session_date'], 'pics_exchange_session_idx');
            });
        }

        // One-time idempotent recovery of receipt-only conflicts during schema
        // deployment. No source hash or stock identity is synthesized. An
        // incomplete inventory is retained as a visible unresolved scope marker.
        $raw = DB::table('portfolio_settings')->where('setting_key', 'universe_price_sync_bulk_receipts_v1')->value('setting_value');
        $document = is_string($raw) ? json_decode($raw, true) : null;
        if (is_string($raw) && trim($raw) !== '' && (! is_array($document) || ! is_array($document['entries'] ?? null))) {
            $exists = DB::table('portfolio_identity_conflict_scopes')->where('state', 'legacy_receipt_document_unreadable')->exists();
            if (! $exists) DB::table('portfolio_identity_conflict_scopes')->insert([
                'exchange' => null, 'session_date' => null, 'source_sha256' => null,
                'state' => 'legacy_receipt_document_unreadable',
                'evidence' => json_encode(['migration' => 'receipt_recovery', 'document_bytes' => strlen($raw),
                    'note' => 'No source hash or stock identity can be recovered from this malformed document.'], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $exactStockId = static function ($value): ?int {
            if (is_int($value)) return $value > 0 ? $value : null;
            if (! is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) return null;
            $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $validated === false ? null : $validated;
        };
        foreach ((array) ($document['entries'] ?? []) as $receiptKey => $entry) {
            if (! is_array($entry) || ! is_numeric($entry['identity_conflicts'] ?? null)
                || (int) $entry['identity_conflicts'] < 1
                || (($entry['status'] ?? null) !== 'identity_conflict' && ($entry['failure_stage'] ?? null) !== 'identity_validation')) continue;
            $exchange = (string) ($entry['exchange'] ?? '');
            $session = (string) ($entry['date'] ?? '');
            $sha = (string) ($entry['source_revision_sha256'] ?? '');
            $validSha = preg_match('/\A[a-f0-9]{64}\z/', $sha) === 1;
            $validExchange = in_array($exchange, ['NSE', 'BSE'], true);
            $validSession = preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $session, $dateParts) === 1
                && checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1]);
            if (! $validExchange || ! $validSession) {
                // Keep malformed identity-conflict receipts visible even when
                // their scope cannot safely be keyed to a stock row.
                $scopeQuery = DB::table('portfolio_identity_conflict_scopes')->where('state', 'legacy_receipt_conflict_unscoped');
                $validExchange ? $scopeQuery->where('exchange', $exchange) : $scopeQuery->whereNull('exchange');
                $validSession ? $scopeQuery->where('session_date', $session) : $scopeQuery->whereNull('session_date');
                $validSha ? $scopeQuery->where('source_sha256', $sha) : $scopeQuery->whereNull('source_sha256');
                if (! $scopeQuery->exists()) {
                    DB::table('portfolio_identity_conflict_scopes')->insert([
                        'exchange' => $validExchange ? $exchange : null,
                        'session_date' => $validSession ? $session : null,
                        'source_sha256' => $validSha ? $sha : null,
                        'state' => 'legacy_receipt_conflict_unscoped',
                        'evidence' => json_encode(['migration' => 'receipt_recovery', 'receipt_entry_key' => (string) $receiptKey,
                            'declared_exchange' => $exchange, 'declared_session' => $session,
                            'declared_source_sha256' => $sha, 'declared_conflict_count' => (int) $entry['identity_conflicts'],
                            'source_digest_status' => $validSha ? 'validated' : 'missing_or_invalid',
                            'note' => 'Identity conflict was explicit, but malformed exchange/session prevents stock-level recovery.'], JSON_THROW_ON_ERROR),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                continue;
            }
            $samples = $entry['identity_conflict_samples'] ?? null;
            $conservative = ! is_array($samples) || $samples === []
                || ($entry['identity_conflict_samples_truncated'] ?? false) === true;
            if (! is_array($samples)) $samples = [];
            $candidateIds = [];
            foreach ($samples as $sample) {
                $stockId = is_array($sample) ? $exactStockId($sample['stock_id'] ?? null) : null;
                if ($stockId !== null) $candidateIds[] = $stockId;
            }
            $knownIds = DB::table('portfolio_stocks')->whereIn('id', array_values(array_unique($candidateIds)))
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $knownIdSet = array_fill_keys($knownIds, true);
            $validSamples = array_values(array_filter($samples, function ($sample) use ($knownIdSet, $exactStockId): bool {
                if (! is_array($sample)) return false;
                $stockId = $exactStockId($sample['stock_id'] ?? null);
                return $stockId !== null && isset($knownIdSet[$stockId]);
            }));
            if (count($validSamples) !== count($samples)) $conservative = true;
            if ($conservative) {
                $scopeQuery = DB::table('portfolio_identity_conflict_scopes')->where('exchange', $exchange)->where('session_date', $session);
                $validSha ? $scopeQuery->where('source_sha256', $sha) : $scopeQuery->whereNull('source_sha256');
                if (! $scopeQuery->exists()) {
                    DB::table('portfolio_identity_conflict_scopes')->insert([
                        'exchange' => $exchange, 'session_date' => $session, 'source_sha256' => $validSha ? $sha : null,
                        'state' => 'identity_inventory_incomplete',
                        'evidence' => json_encode(['migration' => 'receipt_recovery', 'receipt_status' => $entry['status'] ?? null,
                            'declared_conflict_count' => (int) $entry['identity_conflicts'], 'samples_present' => is_array($samples),
                            'samples_truncated' => (bool) ($entry['identity_conflict_samples_truncated'] ?? false),
                            'source_digest_status' => $validSha ? 'validated' : 'missing_or_invalid'], JSON_THROW_ON_ERROR),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            foreach ($validSamples as $sample) {
                $existing = DB::table('portfolio_identity_conflict_quarantines')
                    ->where('stock_id', (int) $sample['stock_id'])->where('exchange', $exchange)->where('session_date', $session);
                $validSha ? $existing->where('source_sha256', $sha) : $existing->whereNull('source_sha256');
                if ($existing->exists()) continue;
                $now = now();
                DB::table('portfolio_identity_conflict_quarantines')->insertOrIgnore([
                    'stock_id' => (int) $sample['stock_id'], 'exchange' => $exchange, 'session_date' => $session,
                    'source_sha256' => $validSha ? $sha : null,
                    'source_digest_status' => $validSha ? 'validated' : 'missing_or_invalid',
                    'conflict_reason' => (string) ($sample['reason'] ?? 'legacy_identity_conflict'),
                    'identity_evidence' => json_encode(['migration' => 'receipt_recovery', 'sample' => $sample,
                        'inventory_incomplete' => $conservative,
                        'source_digest_status' => $validSha ? 'validated' : 'missing_or_invalid'], JSON_THROW_ON_ERROR),
                    'first_observed_at' => $now, 'last_observed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // Prior outcome rows used a file-level reason for every stock in an
        // exchange. Preserve their possible conflict scope for review without
        // turning these ambiguous rows into stock-level blocks.
        if (Schema::hasTable('portfolio_universe_price_session_outcomes')) {
            $legacyOutcomes = DB::table('portfolio_universe_price_session_outcomes')->where('reason', 'identity_conflict')
                ->select('exchange', 'session_date', 'source_revision_sha256')->distinct()->get();
            foreach ($legacyOutcomes as $outcome) {
                $sha = (string) ($outcome->source_revision_sha256 ?? '');
                $validSha = preg_match('/\A[a-f0-9]{64}\z/', $sha) === 1;
                $query = DB::table('portfolio_identity_conflict_scopes')->where('exchange', $outcome->exchange)
                    ->where('session_date', $outcome->session_date)->where('state', 'legacy_outcome_unattributed');
                $validSha ? $query->where('source_sha256', $sha) : $query->whereNull('source_sha256');
                if ($query->exists()) continue;
                DB::table('portfolio_identity_conflict_scopes')->insert([
                    'exchange' => $outcome->exchange, 'session_date' => $outcome->session_date,
                    'source_sha256' => $validSha ? $sha : null, 'state' => 'legacy_outcome_unattributed',
                    'evidence' => json_encode(['migration' => 'outcome_recovery', 'source_digest_status' => $validSha ? 'validated' : 'missing_or_invalid'], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        if ((Schema::hasTable('portfolio_identity_conflict_quarantines')
            && DB::table('portfolio_identity_conflict_quarantines')->exists())
            || (Schema::hasTable('portfolio_identity_conflict_scopes') && DB::table('portfolio_identity_conflict_scopes')->exists())) {
            throw new RuntimeException('Identity quarantine contains durable evidence; export and obtain explicit recovery approval before rollback.');
        }
        Schema::dropIfExists('portfolio_identity_conflict_scopes');
        Schema::dropIfExists('portfolio_identity_conflict_quarantines');
    }
};
