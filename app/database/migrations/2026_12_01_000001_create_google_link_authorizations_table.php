<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_link_authorizations', function (Blueprint $table) {
            $table->string('authorization_hash', 64)->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('password_hash', 255);
            $table->string('session_hash', 64);
            $table->string('role_context', 16);
            $table->string('challenge_hash', 64)->nullable();
            $table->string('nonce_hash', 64)->nullable();
            $table->timestamp('expires_at');
            $table->index('expires_at', 'google_link_authorizations_expiry_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_link_authorizations');
    }
};
