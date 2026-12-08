<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Customer refund requests and their decisions.
        Schema::create('refund_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('status', 16)->default('pending');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('amount')->nullable();
            $table->boolean('partial')->default(false);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique('order_id');
            $table->index(['tenant_id', 'status']);

            $table->foreign('account_id')->references('id')->on('accounts')->nullOnDelete();
            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Customer requests to replace a delivered service.
        Schema::create('replacement_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('manual_config_id')->nullable();
            $table->string('status', 16)->default('pending');
            $table->text('reason')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'status']);
            $table->index(['tenant_id', 'status']);

            $table->foreign('account_id')->references('id')->on('accounts')->cascadeOnDelete();
            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('manual_config_id')->references('id')->on('manual_configs')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replacement_requests');
        Schema::dropIfExists('refund_requests');
    }
};
