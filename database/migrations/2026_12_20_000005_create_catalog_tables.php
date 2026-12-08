<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Shelves of the catalogue; a category may sit inside another.
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name');
            $table->string('subtitle', 60)->nullable();
            $table->text('intro')->nullable();
            $table->string('kind', 16)->default('vpn');
            $table->string('icon', 16)->nullable();
            $table->unsignedSmallInteger('default_duration_days')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->timestamps();
            $table->string('button_style', 12)->nullable();

            $table->index('tenant_id');
            $table->index(['tenant_id', 'parent_id']);

            $table->foreign('parent_id')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Products and plans a shop sells.
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('category_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('duration_days');
            $table->unsignedTinyInteger('duration_hours')->nullable();
            $table->boolean('start_on_first_use')->default(false);
            $table->decimal('data_limit_gb', 12, 3)->unsigned()->nullable();
            $table->string('data_reset', 8)->nullable();
            $table->unsignedTinyInteger('ip_limit')->nullable();
            $table->json('protocols')->nullable();
            $table->unsignedBigInteger('price_retail');
            $table->string('price_currency', 8)->default('IRT');
            $table->decimal('price_foreign', 12, 2)->nullable();
            $table->unsignedBigInteger('price_per_gb')->nullable();
            $table->unsignedBigInteger('price_reseller')->nullable();
            $this->enumColumn($table, 'visibility', ['public', 'hidden', 'reseller_only'])->default('public');
            $table->unsignedInteger('stock')->nullable();
            $table->json('badges')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_manual')->default(false);
            $table->string('recipient_mode', 16)->default('self');
            $table->string('pricing_mode', 8)->default('fixed');
            $table->string('pricing_rule', 24)->default('manual');
            $table->string('unit_label', 24)->nullable();
            $table->unsignedBigInteger('unit_price')->nullable();
            $table->unsignedInteger('unit_min')->nullable();
            $table->unsignedInteger('unit_max')->nullable();
            $table->unsignedInteger('unit_step')->nullable();
            $table->json('quantity_presets')->nullable();
            $table->boolean('allow_custom_quantity')->default(true);
            $table->boolean('requires_approval')->default(false);
            $table->unsignedSmallInteger('daily_cap')->default(0);
            $table->unsignedSmallInteger('delivery_hours')->nullable();
            $table->text('delivery_note')->nullable();
            $table->text('activation_text')->nullable();
            $table->string('kind', 16)->default('vpn');
            $table->unsignedSmallInteger('warranty_days')->default(0);
            $table->string('billing', 16)->default('fixed');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->string('button_style', 12)->nullable();
            $table->boolean('fair_use')->default(false);

            $table->index('kind');
            $table->index(['tenant_id', 'category_id']);

            $table->foreign('category_id')->references('id')->on('categories')->cascadeOnDelete();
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
        Schema::dropIfExists('plans');
        Schema::dropIfExists('categories');
    }
};
