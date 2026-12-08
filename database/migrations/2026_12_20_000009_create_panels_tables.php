<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // VPN panels a shop sells from.
        Schema::create('panels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('type', 20);
            $this->enumColumn($table, 'audience', ['all', 'reseller', 'customer'])->default('all');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('price_per_gb')->nullable();
            $table->unsignedInteger('price_per_day')->nullable();
            $table->decimal('sale_quota_gb', 14, 3)->nullable();
            $table->decimal('sold_gb', 14, 3)->default(0);
            $table->unsignedBigInteger('monthly_cost')->nullable();
            $table->decimal('cost_per_gb', 14, 2)->nullable();
            $table->string('name');
            $table->string('base_url');
            $table->string('username')->nullable();
            $table->text('password')->nullable();
            $table->text('token')->nullable();
            $table->string('sub_url_base')->nullable();
            $this->enumColumn($table, 'status', ['active', 'disabled', 'unreachable'])->default('active');
            $table->json('health')->nullable();
            $table->timestamp('last_health_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'type']);
            $table->index(['tenant_id', 'sort_order'], 'panels_tenant_sort_idx');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Sellable inbounds or groups discovered on a panel.
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('panel_id');
            $table->string('name');
            $table->string('remote_name')->nullable();
            $table->string('flag', 16)->nullable();
            $table->string('external_ref')->nullable();
            $table->string('remote_kind', 32)->nullable();
            $table->string('protocol', 24)->nullable();
            $table->unsignedSmallInteger('port')->nullable();
            $table->boolean('remote_enabled')->nullable();
            $table->string('sync_status', 16)->default('manual');
            $table->boolean('is_manual')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->json('protocol_defaults')->nullable();
            $table->string('vision', 8)->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->boolean('sale_enabled')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['panel_id', 'sync_status']);
            $table->unique(['panel_id', 'external_ref'], 'locations_panel_ref_unique');
            $table->index(['tenant_id', 'sale_enabled']);

            $table->foreign('panel_id')->references('id')->on('panels')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Which locations a plan can be delivered on.
        Schema::create('plan_location', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('location_id');
            $table->bigInteger('price_delta')->default(0);

            $table->unique(['plan_id', 'location_id']);

            $table->foreign('location_id')->references('id')->on('locations')->cascadeOnDelete();
            $table->foreign('plan_id')->references('id')->on('plans')->cascadeOnDelete();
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
        Schema::dropIfExists('plan_location');
        Schema::dropIfExists('locations');
        Schema::dropIfExists('panels');
    }
};
