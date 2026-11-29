<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_oidc_challenges', function (Blueprint $table) {
            $table->string('challenge_hash', 64)->primary();
            $table->string('session_hash', 64);
            $table->string('role_context', 16);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('purpose', 16);
            $table->string('transition_id', 64)->nullable();
            $table->unsignedBigInteger('transition_generation')->nullable();
            $table->text('nonce_ciphertext');
            $table->timestamp('expires_at');
            $table->index('expires_at', 'google_oidc_challenges_expiry_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_oidc_challenges');
    }
};
