<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('chatgpt_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('portfolio_users');
            $table->string('name', 100);
            $table->string('chat_url', 200);
            $table->longText('message_cipher');
            $table->unsignedInteger('interval_seconds');
            $table->boolean('enabled')->default(false);
            $table->boolean('manual_due')->default(false);
            $table->boolean('uncertain')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 32)->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();
            $table->unique(['owner_id', 'name'], 'chatgpt_schedule_owner_name_unique');
            $table->index(['enabled', 'next_run_at'], 'chatgpt_schedule_due_index');
        });
        Schema::create('chatgpt_schedule_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('chatgpt_schedules')->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('portfolio_users');
            $table->unsignedInteger('revision');
            $table->string('trigger', 16);
            $table->string('status', 32);
            $table->string('detail', 255)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['owner_id', 'started_at'], 'chatgpt_run_owner_started_index');
        });
        Schema::create('chatgpt_control_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('portfolio_users');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['owner_id', 'expires_at'], 'chatgpt_control_owner_expiry_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatgpt_control_sessions');
        Schema::dropIfExists('chatgpt_schedule_runs');
        Schema::dropIfExists('chatgpt_schedules');
    }
};
