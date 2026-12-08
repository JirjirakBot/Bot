<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Payments against orders, one row per attempt.
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('tracking_number', 24)->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('tenant_id');
            $table->string('rail', 16);
            $table->string('provider')->nullable();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('surcharge_amount')->nullable();
            $table->unsignedBigInteger('fee_amount')->nullable();
            $table->unsignedBigInteger('net_amount')->nullable();
            $table->unsignedBigInteger('expected_amount')->nullable();
            $table->string('currency', 8)->default('IRT');
            $table->decimal('foreign_amount', 20, 8)->nullable();
            $table->string('foreign_currency', 8)->nullable();
            $table->unsignedBigInteger('fx_rate')->nullable();
            $this->enumColumn($table, 'status', ['pending', 'confirmed', 'failed', 'expired', 'refunded'])->default('pending');
            $table->string('external_ref')->nullable();
            $table->string('receipt_path')->nullable();
            $table->string('txid', 100)->nullable();
            $table->string('receipt_hash', 64)->nullable();
            $table->timestamp('receipt_delivered_at')->nullable();
            $table->json('payload')->nullable();
            $table->unsignedTinyInteger('auto_score')->nullable();
            $table->string('auto_decision', 16)->nullable();
            $table->json('auto_signals')->nullable();
            $table->timestamp('auto_decided_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamp('receipt_retried_at')->nullable();

            $table->index('receipt_hash');
            $table->index(['status', 'confirmed_at'], 'payments_status_confirmed_idx');
            $table->index(['status', 'receipt_delivered_at'], 'payments_status_receipt_delivery_idx');
            $table->index(['status', 'last_verified_at'], 'payments_status_verified_idx');
            $table->index(['tenant_id', 'created_at'], 'payments_tenant_created_idx');
            $table->index(['tenant_id', 'expected_amount'], 'payments_tenant_expected_idx');
            $table->index(['tenant_id', 'status']);
            $table->unique('tracking_number');
            $table->unique('txid');

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Sent payment messages scheduled for deletion.
        Schema::create('bot_message_expiries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->bigInteger('chat_id');
            $table->bigInteger('message_id');
            $table->string('kind', 24)->default('invoice');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('done_at')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->timestamps();

            $table->index(['done_at', 'created_at']);
            $table->unique(['tenant_id', 'chat_id', 'message_id']);
            $table->index(['tenant_id', 'done_at', 'created_at']);

            $table->foreign('payment_id')->references('id')->on('payments')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Reminder state of unpaid invoices.
        Schema::create('abandoned_checkouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedTinyInteger('reminders_sent')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamp('recovered_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->unique('order_id');
            $table->index(['tenant_id', 'recovered_at', 'dismissed_at']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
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
        Schema::dropIfExists('abandoned_checkouts');
        Schema::dropIfExists('bot_message_expiries');
        Schema::dropIfExists('payments');
    }
};
