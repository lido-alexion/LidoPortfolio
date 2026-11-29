<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_remember_credentials', function (Blueprint $table) {
            $table->string('selector', 64)->primary();
            $table->foreignId('user_id')->constrained('portfolio_users')->cascadeOnDelete();
            $table->string('role_context', 16);
            $table->string('secret_hash', 64);
            $table->string('session_hash', 64)->nullable()->index('auth_remember_session_idx');
            $table->timestamp('created_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->index('auth_remember_expiry_idx');
            $table->timestamp('revoked_at')->nullable()->index('auth_remember_revoked_idx');
            $table->timestamp('updated_at');
            $table->index(['user_id', 'role_context'], 'auth_remember_user_role_idx');
        });

        Schema::create('auth_retired_sessions', function (Blueprint $table) {
            $table->string('session_hash', 64);
            $table->string('role_context', 16);
            $table->timestamp('retired_at');
            $table->timestamp('expires_at')->index('auth_retired_session_expiry_idx');
            $table->primary(['session_hash', 'role_context'], 'auth_retired_session_pk');
        });

        Schema::create('auth_legacy_remember_retirements', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('portfolio_users')->cascadeOnDelete();
            $table->timestamp('retired_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_retired_sessions');
        Schema::dropIfExists('auth_legacy_remember_retirements');
        Schema::dropIfExists('auth_remember_credentials');
    }
};
