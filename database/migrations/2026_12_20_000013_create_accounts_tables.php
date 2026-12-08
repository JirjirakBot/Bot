<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Provisioned VPN services of customers.
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('panel_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->json('location_refs')->nullable();
            $table->string('external_id');
            $table->string('sub_token', 48)->nullable();
            $table->text('subscription_url')->nullable();
            $table->json('configs')->nullable();
            $table->binary('configs_gz')->nullable();
            $table->decimal('data_limit_gb', 12, 3)->unsigned()->nullable();
            $table->unsignedSmallInteger('ip_limit')->nullable();
            $table->unsignedBigInteger('used_traffic_bytes')->default(0);
            $table->unsignedBigInteger('metered_billed_bytes')->default(0);
            $table->unsignedBigInteger('metered_ceiling_bytes')->nullable();
            $table->unsignedBigInteger('metered_spent')->default(0);
            $table->boolean('metered_suspended')->default(false);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('starts_on_first_use')->default(false);
            $table->unsignedSmallInteger('hold_days')->nullable();
            $this->enumColumn($table, 'status', ['active', 'limited', 'expired', 'disabled'])->default('active');
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('missing_since')->nullable();
            $table->unsignedSmallInteger('missing_strikes')->default(0);
            $table->timestamp('last_connect_at')->nullable();
            $table->timestamp('trial_nudged_at')->nullable();
            $table->char('usage_digest_month', 7)->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['bot_user_id', 'status'], 'accounts_bot_user_status_idx');
            $table->index('expires_at');
            $table->index(['starts_on_first_use', 'expires_at'], 'accounts_held_expires_idx');
            $table->index(['location_id', 'status'], 'accounts_location_status_idx');
            $table->index(['metered_suspended', 'tenant_id'], 'accounts_metered_suspended_idx');
            $table->index(['tenant_id', 'missing_strikes'], 'accounts_missing_idx');
            $table->index(['panel_id', 'last_sync_at'], 'accounts_panel_sync_idx');
            $table->index(['status', 'expires_at'], 'accounts_status_expires_idx');
            $table->index(['status', 'trial_nudged_at'], 'accounts_status_trial_nudge_idx');
            $table->unique('sub_token');
            $table->index(['tenant_id', 'status']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('location_id')->references('id')->on('locations')->nullOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('panel_id')->references('id')->on('panels')->cascadeOnDelete();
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
        Schema::dropIfExists('accounts');
    }
};
