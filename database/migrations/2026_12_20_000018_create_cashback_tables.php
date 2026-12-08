<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cashback rules per payment rail.
        Schema::create('payment_cashback_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 80);
            $table->string('rail', 24);
            $table->string('applies_to', 16)->default('both');
            $table->unsignedBigInteger('min_amount')->default(0);
            $table->string('reward_type', 16);
            $table->decimal('reward_value', 12, 2);
            $table->unsignedBigInteger('max_reward')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'rail', 'is_active'], 'cashback_rule_lookup');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Cashback paid out under those rules.
        Schema::create('payment_cashback_redemptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('rule_id')->nullable();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('reward_amount');
            $table->timestamps();

            $table->unique('payment_id');
            $table->index(['tenant_id', 'created_at']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->cascadeOnDelete();
            $table->foreign('rule_id')->references('id')->on('payment_cashback_rules')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_cashback_redemptions');
        Schema::dropIfExists('payment_cashback_rules');
    }
};
