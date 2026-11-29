<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_transition_generations', function (Blueprint $table) {
            $table->string('context_hash', 64);
            $table->string('role_context', 16);
            $table->unsignedBigInteger('generation');
            $table->unsignedBigInteger('active_generation');
            $table->timestamp('expires_at')->index('auth_transition_generation_expiry_idx');
            $table->timestamp('updated_at');
            $table->primary(['context_hash', 'role_context'], 'auth_transition_generation_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_transition_generations');
    }
};
