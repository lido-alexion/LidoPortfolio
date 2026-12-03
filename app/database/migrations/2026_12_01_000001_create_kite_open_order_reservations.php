<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stox_kite_reservation_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('broker_account_id', 64)->unique('kite_resv_account_id_uq');
            $table->timestamps();
        });

        Schema::create('stox_kite_open_order_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_account_id')->constrained('stox_kite_reservation_accounts');
            // Snapshot identifiers only: disconnect/relink/deletion must never erase a claim.
            $table->unsignedBigInteger('broker_connection_id')->nullable();
            $table->unsignedBigInteger('principal_id');
            $table->string('submission_key', 128);
            $table->string('broker_order_id', 96)->nullable();
            $table->string('state', 24)->default('reserved');
            $table->decimal('reserved_amount', 20, 4);
            $table->decimal('filled_quantity', 20, 4)->default(0);
            $table->string('currency', 3)->default('INR');
            $table->json('metadata')->nullable();
            $table->timestamp('last_observed_at')->nullable();
            $table->timestamps();

            $table->unique(['reservation_account_id', 'submission_key'], 'kite_oor_account_submission_uq');
            $table->unique(['reservation_account_id', 'broker_order_id'], 'kite_oor_account_broker_order_uq');
            $table->index(['reservation_account_id', 'state'], 'kite_oor_account_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stox_kite_open_order_reservations');
        Schema::dropIfExists('stox_kite_reservation_accounts');
    }
};
