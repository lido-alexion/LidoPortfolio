<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('portfolio_users')->cascadeOnDelete();
            $table->string('issuer', 64);
            $table->string('subject', 255);
            $table->string('email_at_link', 255);
            $table->timestamps();
            $table->unique(['issuer', 'subject'], 'google_identity_provider_subject_unique');
            $table->unique('user_id', 'google_identity_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_identities');
    }
};
