<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('portfolio_universe_price_session_outcomes')
            && ! Schema::hasColumn('portfolio_universe_price_session_outcomes', 'price_row_sha256')) {
            Schema::table('portfolio_universe_price_session_outcomes', function (Blueprint $table): void {
                $table->char('price_row_sha256', 64)->nullable();
            });
        }
        if (Schema::hasTable('portfolio_universe_price_session_outcomes')
            && ! Schema::hasColumn('portfolio_universe_price_session_outcomes', 'price_source_revision_sha256')) {
            Schema::table('portfolio_universe_price_session_outcomes', function (Blueprint $table): void {
                $table->char('price_source_revision_sha256', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('portfolio_universe_price_session_outcomes')
            && (Schema::hasColumn('portfolio_universe_price_session_outcomes', 'price_row_sha256')
                || Schema::hasColumn('portfolio_universe_price_session_outcomes', 'price_source_revision_sha256'))) {
            Schema::table('portfolio_universe_price_session_outcomes', function (Blueprint $table): void {
                $columns = [];
                if (Schema::hasColumn('portfolio_universe_price_session_outcomes', 'price_row_sha256')) {
                    $columns[] = 'price_row_sha256';
                }
                if (Schema::hasColumn('portfolio_universe_price_session_outcomes', 'price_source_revision_sha256')) {
                    $columns[] = 'price_source_revision_sha256';
                }
                $table->dropColumn($columns);
            });
        }
    }
};
