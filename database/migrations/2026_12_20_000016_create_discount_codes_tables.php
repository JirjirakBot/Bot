<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Discount codes.
        Schema::create('discount_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('code');
            $table->string('campaign_name')->nullable();
            $table->string('auto_source', 16)->nullable();
            $table->timestamp('archived_at')->nullable();
            $this->enumColumn($table, 'type', ['percent', 'fixed']);
            $table->unsignedBigInteger('value');
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->boolean('first_purchase_only')->default(false);
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('per_user_limit')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->unsignedBigInteger('min_amount')->nullable();
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->json('panel_ids')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->text('campaign_message')->nullable();
            $table->timestamp('announced_at')->nullable();
            $table->unsignedSmallInteger('repeat_days')->nullable();
            $table->unsignedBigInteger('repeat_parent_id')->nullable();
            $table->string('applies_to', 16)->nullable();
            $table->string('product_kind', 16)->nullable();
            $table->unsignedBigInteger('group_id')->nullable();
            $table->unsignedBigInteger('owner_telegram_id')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('plan_id');
            $table->index(['tenant_id', 'auto_source', 'archived_at']);
            $table->unique(['tenant_id', 'code']);

            $table->foreign('group_id')->references('id')->on('user_groups')->nullOnDelete();
            $table->foreign('repeat_parent_id')->references('id')->on('discount_codes')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Redemptions of discount codes.
        Schema::create('discount_code_redemptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('discount_code_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->timestamps();

            $table->unique(['discount_code_id', 'order_id']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('discount_code_id')->references('id')->on('discount_codes')->cascadeOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
        });

        // Once-per-customer ledger of the membership gift.
        Schema::create('join_gift_claims', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->string('type', 16);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('discount_code_id')->nullable();
            $table->string('code', 64)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'bot_user_id']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('discount_code_id')->references('id')->on('discount_codes')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    /**
     * MySQL enforces the value set with an enum; sqlite (tests) keeps a plain string, so a value
     * outside the set can be stored there to exercise the app's own recovery paths.
     */
    private function enumColumn(Blueprint $table, string $name, array $values)
    {
        return Schema::getConnection()->getDriverName() === 'sqlite'
            ? $table->string($name)
            : $table->enum($name, $values);
    }

    public function down(): void
    {
        Schema::dropIfExists('join_gift_claims');
        Schema::dropIfExists('discount_code_redemptions');
        Schema::dropIfExists('discount_codes');
    }
};
