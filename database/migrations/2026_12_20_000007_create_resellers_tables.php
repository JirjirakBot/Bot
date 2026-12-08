<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Price levels a reseller can be placed on.
        Schema::create('reseller_levels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 60);
            $table->unsignedBigInteger('price_per_gb');
            $table->unsignedTinyInteger('min_score')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'price_per_gb']);

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Resellers of a shop, each with a child bot.
        Schema::create('resellers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bot_user_id');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('panel_token', 64)->nullable();
            $table->boolean('api_enabled')->default(false);
            $table->string('webhook_url')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->unsignedBigInteger('parent_tenant_id');
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('tier')->default('bronze');
            $table->bigInteger('credit')->default(0);
            $table->unsignedBigInteger('credit_ceiling')->default(0);
            $table->unsignedBigInteger('monthly_min')->default(0);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->unsignedBigInteger('price_level_id')->nullable();
            $table->json('limits')->nullable();
            $table->json('retail_prices')->nullable();
            $table->boolean('allow_sub_resellers')->default(false);
            $this->enumColumn($table, 'status', ['pending', 'active', 'suspended'])->default('pending');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->string('remember_token', 100)->nullable();
            $table->unsignedSmallInteger('max_bots')->default(1);
            $table->json('exemptions')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unsignedTinyInteger('trust_score')->nullable();
            $table->timestamp('trust_computed_at')->nullable();
            $table->boolean('level_locked')->default(false);
            $table->timestamp('level_below_since')->nullable();

            $table->unique('email');
            $table->unique('panel_token');

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('parent_tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('price_level_id')->references('id')->on('reseller_levels')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->nullOnDelete();
        });

        // Credit ledger of a reseller.
        Schema::create('reseller_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reseller_id');
            $table->bigInteger('amount');
            $table->string('type', 24);
            $table->bigInteger('balance_after');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();

            $table->index(['reference_type', 'reference_id']);
            $table->index(['reseller_id', 'created_at']);

            $table->foreign('reseller_id')->references('id')->on('resellers')->cascadeOnDelete();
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
        Schema::dropIfExists('reseller_transactions');
        Schema::dropIfExists('resellers');
        Schema::dropIfExists('reseller_levels');
    }
};
