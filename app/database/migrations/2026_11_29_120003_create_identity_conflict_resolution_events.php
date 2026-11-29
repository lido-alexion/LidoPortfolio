<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portfolio_identity_conflict_resolution_events')) {
            Schema::create('portfolio_identity_conflict_resolution_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('quarantine_id');
                $table->unsignedInteger('event_sequence');
                $table->unsignedBigInteger('resolved_by');
                $table->string('resolution_type', 32);
                $table->timestamp('resolved_at');
                $table->json('resolution_evidence');
                $table->char('event_sha256', 64)->unique('picre_event_sha256_uq');
                $table->foreign('quarantine_id', 'picre_quarantine_fk')
                    ->references('id')->on('portfolio_identity_conflict_quarantines')->restrictOnDelete();
                $table->foreign('resolved_by', 'picre_user_fk')
                    ->references('id')->on('portfolio_users')->restrictOnDelete();
                $table->unique(['quarantine_id', 'event_sequence'], 'picre_quarantine_sequence_uq');
                $table->index(['quarantine_id', 'resolved_at'], 'picre_quarantine_time_idx');
            });
        }

        // Preserve any resolutions created before the immutable event ledger was deployed.
        foreach (DB::table('portfolio_identity_conflict_quarantines')->whereNotNull('resolved_at')
            ->whereNotNull('resolved_by')->whereNotNull('resolution_type')->whereNotNull('resolution_evidence')->orderBy('id')->get() as $row) {
            $evidence = is_array($row->resolution_evidence) ? $row->resolution_evidence
                : json_decode((string) $row->resolution_evidence, true);
            if (! is_array($evidence)) {
                continue;
            }
            $canonicalize = function (array $value) use (&$canonicalize): array {
                foreach ($value as &$item) {
                    if (is_array($item)) $item = $canonicalize($item);
                }
                unset($item);
                if (! array_is_list($value)) ksort($value, SORT_STRING);
                return $value;
            };
            $event = ['quarantine_id' => (int) $row->id, 'event_sequence' => 1, 'resolved_by' => (int) $row->resolved_by,
                'resolution_type' => (string) $row->resolution_type,
                'resolved_at' => substr((string) $row->resolved_at, 0, 19),
                'resolution_evidence' => $canonicalize($evidence)];
            DB::table('portfolio_identity_conflict_resolution_events')->insertOrIgnore([
                ...$event,
                'resolution_evidence' => json_encode($event['resolution_evidence'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'event_sha256' => hash('sha256', json_encode($canonicalize($event), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('portfolio_identity_conflict_resolution_events')
            && DB::table('portfolio_identity_conflict_resolution_events')->exists()) {
            throw new RuntimeException('Identity quarantine resolution history is append-only; export and obtain explicit recovery approval before rollback.');
        }
        Schema::dropIfExists('portfolio_identity_conflict_resolution_events');
    }
};
