<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Wallet ledger: every credit and debit of a customer balance.
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('tracking_number', 24)->nullable();
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('tenant_id');
            $table->bigInteger('amount');
            $table->enum('type', ['topup', 'purchase', 'refund', 'commission', 'adjustment', 'cashback', 'metered', 'late_payment']);
            $table->bigInteger('balance_after');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('description')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['bot_user_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
            $table->unique('tracking_number');
            $table->index(['bot_user_id', 'id'], 'wallet_tx_user_recent_idx');

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Suspicious referrals flagged for the shop owner to review.
        Schema::create('referral_alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('referrer_id');
            $table->string('kind', 16);
            $table->unsignedInteger('count');
            $table->unsignedInteger('window');
            $table->string('status', 12)->default('open');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['referrer_id', 'kind']);
            $table->index(['tenant_id', 'status']);

            $table->foreign('referrer_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Saved audience rules used to target broadcasts.
        Schema::create('customer_segments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 80);
            $table->string('description', 300)->nullable();
            $table->json('rules');
            $table->string('status', 12)->default('active');
            $table->unsignedInteger('last_count')->nullable();
            $table->timestamp('counted_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Purchase-funnel steps, one row per customer, step and day.
        Schema::create('journey_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->string('stage', 24);
            $table->date('day');
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'stage', 'day', 'bot_user_id'], 'journey_events_dedup');
            $table->index(['bot_user_id', 'stage'], 'journey_events_user_stage');

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_events');
        Schema::dropIfExists('customer_segments');
        Schema::dropIfExists('referral_alerts');
        Schema::dropIfExists('wallet_transactions');
    }
};
