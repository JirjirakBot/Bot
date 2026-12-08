<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per shop: the main shop and, for resellers, each child bot (parent_tenant_id).
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $this->enumColumn($table, 'type', ['seller', 'reseller'])->default('seller');
            $table->unsignedBigInteger('parent_tenant_id')->nullable();
            $table->string('name');
            $table->string('slug');
            $table->text('bot_token')->nullable();
            $table->string('bot_username')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->string('webhook_secret_hash', 64)->nullable();
            $this->enumColumn($table, 'status', ['active', 'suspended', 'expired'])->default('active');
            $table->string('currency', 8)->default('IRT');
            $table->string('locale', 8)->default('fa');
            $table->json('branding')->nullable();
            $table->json('switches')->nullable();
            $table->text('payment_config')->nullable();
            $table->json('feature_flags')->nullable();
            $table->timestamps();
            $table->string('suspended_by', 16)->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->timestamp('reseller_paused_at')->nullable();
            $table->timestamp('admin_disabled_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->unsignedBigInteger('username_seq')->default(0);

            $table->index('parent_tenant_id');
            $table->index('reseller_id');
            $table->unique('slug');
            $table->unique('webhook_secret_hash');

            $table->foreign('parent_tenant_id')->references('id')->on('tenants')->nullOnDelete();
        });

        // Install-wide key/value settings that belong to no single shop.
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->text('value')->nullable();
            $table->timestamps();

            $table->unique('key');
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
        Schema::dropIfExists('platform_settings');
        Schema::dropIfExists('tenants');
    }
};
