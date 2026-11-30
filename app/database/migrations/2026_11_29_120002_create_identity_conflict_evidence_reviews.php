<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portfolio_identity_source_revisions')) {
            Schema::create('portfolio_identity_source_revisions', function (Blueprint $table): void {
                $table->id();
                $table->string('exchange', 8);
                $table->date('session_date');
                $table->char('source_sha256', 64);
                $table->unsignedInteger('byte_count');
                $table->longText('source_bytes');
                $table->timestamp('created_at');
                $table->unique(['exchange', 'session_date', 'source_sha256'], 'pisr_exchange_session_sha_uq');
            });
        }
        if (! Schema::hasTable('portfolio_identity_conflict_evidence_reviews')) {
            Schema::create('portfolio_identity_conflict_evidence_reviews', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('quarantine_id');
                $table->unsignedBigInteger('source_revision_id');
                $table->unsignedBigInteger('reviewed_by');
                $table->char('source_sha256', 64);
                $table->char('source_record_sha256', 64);
                $table->char('package_sha256', 64);
                $table->json('evidence_package');
                $table->text('review_note');
                $table->timestamp('reviewed_at');
                $table->timestamps();
                $table->foreign('quarantine_id', 'picq_review_quarantine_fk')
                    ->references('id')->on('portfolio_identity_conflict_quarantines')->restrictOnDelete();
                $table->foreign('source_revision_id', 'picq_review_source_revision_fk')
                    ->references('id')->on('portfolio_identity_source_revisions')->restrictOnDelete();
                $table->foreign('reviewed_by', 'picq_review_user_fk')
                    ->references('id')->on('portfolio_users')->restrictOnDelete();
                $table->unique(['quarantine_id', 'package_sha256'], 'picq_review_quarantine_pkg_uq');
                $table->index(['quarantine_id', 'reviewed_at'], 'picq_review_quarantine_time_idx');
            });
        }
        if (! Schema::hasTable('portfolio_identity_official_evidence_documents')) {
            Schema::create('portfolio_identity_official_evidence_documents', function (Blueprint $table): void {
                $table->id();
                $table->char('sha256', 64)->unique('pioed_sha256_uq');
                $table->string('official_url', 500);
                $table->unsignedInteger('byte_count');
                $table->longText('document_bytes_base64');
                $table->timestamp('created_at');
            });
        }
        if (! Schema::hasTable('portfolio_identity_evidence_review_documents')) {
            Schema::create('portfolio_identity_evidence_review_documents', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('review_id');
                $table->unsignedBigInteger('document_id');
                $table->foreign('review_id', 'pierd_review_fk')->references('id')
                    ->on('portfolio_identity_conflict_evidence_reviews')->restrictOnDelete();
                $table->foreign('document_id', 'pierd_document_fk')->references('id')
                    ->on('portfolio_identity_official_evidence_documents')->restrictOnDelete();
                $table->unique(['review_id', 'document_id'], 'pierd_review_document_uq');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('portfolio_identity_conflict_evidence_reviews')
            && DB::table('portfolio_identity_conflict_evidence_reviews')->exists()) {
            throw new RuntimeException('Identity evidence review history is append-only; export and obtain explicit recovery approval before rollback.');
        }

        if (Schema::hasTable('portfolio_identity_source_revisions')
            && DB::table('portfolio_identity_source_revisions')->exists()) {
            throw new RuntimeException('Verified identity source revisions are append-only; export and obtain explicit recovery approval before rollback.');
        }
        if (Schema::hasTable('portfolio_identity_official_evidence_documents')
            && DB::table('portfolio_identity_official_evidence_documents')->exists()) {
            throw new RuntimeException('Official identity evidence documents are append-only; export and obtain explicit recovery approval before rollback.');
        }

        Schema::dropIfExists('portfolio_identity_evidence_review_documents');
        Schema::dropIfExists('portfolio_identity_conflict_evidence_reviews');
        Schema::dropIfExists('portfolio_identity_official_evidence_documents');
        Schema::dropIfExists('portfolio_identity_source_revisions');
    }
};
