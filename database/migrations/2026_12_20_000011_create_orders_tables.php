<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Customer orders.
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('tracking_number', 24)->nullable();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->enum('type', ['new', 'renew', 'topup', 'migrate'])->default('new');
            $table->enum('status', ['pending', 'paid', 'provisioning', 'active', 'failed', 'canceled', 'refunded'])->default('pending');
            $table->timestamp('refunded_at')->nullable();
            $table->unsignedBigInteger('amount');
            $table->string('currency', 8)->default('IRT');
            $table->decimal('vat_percent', 5, 2)->nullable();
            $table->unsignedBigInteger('vat_amount')->nullable();
            $table->string('discount_code')->nullable();
            $table->string('source', 24)->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['bot_user_id', 'status'], 'orders_bot_user_status_idx');
            $table->index(['status', 'updated_at'], 'orders_status_updated_idx');
            $table->index(['tenant_id', 'created_at'], 'orders_tenant_created_idx');
            $table->index(['tenant_id', 'refunded_at']);
            $table->index(['tenant_id', 'source']);
            $table->index(['tenant_id', 'status']);
            $table->unique('tracking_number');

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('plan_id')->references('id')->on('plans')->nullOnDelete();
            $table->foreign('reseller_id')->references('id')->on('resellers')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Stock of hand-loaded configs sold as manual products.
        Schema::create('manual_configs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->text('config');
            $table->string('title')->nullable();
            $table->text('note')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('file_id')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();

            $table->index(['plan_id', 'sold_at']);

            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->foreign('plan_id')->references('id')->on('plans')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_configs');
        Schema::dropIfExists('orders');
    }
};
