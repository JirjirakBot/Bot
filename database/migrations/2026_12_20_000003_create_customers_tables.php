<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Customer groups, used for group pricing and rules.
        Schema::create('user_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->unsignedBigInteger('min_spend')->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'is_default']);
            $table->index(['tenant_id', 'min_spend'], 'user_groups_tenant_min_spend_idx');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Telegram customers and admins of a shop.
        Schema::create('bot_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('group_id')->nullable();
            $table->unsignedBigInteger('telegram_id');
            $table->string('username')->nullable();
            $table->string('phone', 32)->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('first_name')->nullable();
            $table->string('language', 8)->default('fa');
            $this->enumColumn($table, 'role', ['customer', 'reseller', 'agent'])->default('customer');
            $table->bigInteger('wallet_balance')->default(0);
            $table->timestamp('last_lottery_spin_at')->nullable();
            $table->unsignedBigInteger('referrer_id')->nullable();
            $table->timestamp('last_broadcast_at')->nullable();
            $table->timestamp('blocked_bot_at')->nullable();
            $table->timestamp('attributed_at')->nullable();
            $table->boolean('is_banned')->default(false);
            $table->boolean('is_trusted')->default(false);
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->unsignedInteger('rules_accepted_version')->nullable();
            $table->timestamp('rules_accepted_at')->nullable();

            $table->index(['tenant_id', 'blocked_bot_at'], 'bot_users_blocked_idx');
            $table->index(['tenant_id', 'created_at'], 'bot_users_tenant_created_idx');
            $table->index(['tenant_id', 'is_trusted']);
            $table->unique(['tenant_id', 'telegram_id']);
            $table->index(['tenant_id', 'username'], 'bot_users_tenant_username_idx');

            $table->foreign('group_id')->references('id')->on('user_groups')->nullOnDelete();
            $table->foreign('referrer_id')->references('id')->on('bot_users')->nullOnDelete();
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
        Schema::dropIfExists('bot_users');
        Schema::dropIfExists('user_groups');
    }
};
