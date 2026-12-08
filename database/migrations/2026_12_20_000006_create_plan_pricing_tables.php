<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Questions a plan asks the buyer at checkout.
        Schema::create('plan_fields', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('key', 40);
            $table->string('label', 120);
            $table->string('type', 16)->default('text');
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(true);
            $table->string('help', 200)->nullable();
            $table->integer('min_value')->nullable();
            $table->integer('max_value')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['plan_id', 'key']);
            $table->index(['tenant_id', 'plan_id', 'sort_order']);

            $table->foreign('plan_id')->references('id')->on('plans')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Per-customer-group price of a plan.
        Schema::create('plan_group_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('user_group_id');
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('price');
            $table->timestamps();

            $table->index(['tenant_id', 'plan_id']);
            $table->unique(['user_group_id', 'plan_id']);

            $table->foreign('plan_id')->references('id')->on('plans')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('user_group_id')->references('id')->on('user_groups')->cascadeOnDelete();
        });

        // Volume and duration price brackets per customer group.
        Schema::create('price_tiers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('group_id')->nullable();
            $table->string('panel_type', 32)->nullable();
            $table->unsignedInteger('min_gb')->default(0);
            $table->unsignedBigInteger('price_per_gb');
            $table->unsignedBigInteger('price_per_day');
            $table->timestamps();

            $table->index(['tenant_id', 'group_id', 'panel_type', 'min_gb']);

            $table->foreign('group_id')->references('id')->on('user_groups')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Volume and duration price brackets for service top-ups.
        Schema::create('topup_tiers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('kind', 8);
            $table->unsignedInteger('min_qty');
            $table->unsignedBigInteger('unit_price');
            $table->timestamps();

            $table->unique(['tenant_id', 'kind', 'min_qty']);

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Informational blocks shown on a category or plan.
        Schema::create('info_blocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('type', 12);
            $table->text('title');
            $table->text('body');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['category_id', 'sort_order']);
            $table->index(['plan_id', 'sort_order']);

            $table->foreign('category_id')->references('id')->on('categories')->cascadeOnDelete();
            $table->foreign('plan_id')->references('id')->on('plans')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('info_blocks');
        Schema::dropIfExists('topup_tiers');
        Schema::dropIfExists('price_tiers');
        Schema::dropIfExists('plan_group_prices');
        Schema::dropIfExists('plan_fields');
    }
};
