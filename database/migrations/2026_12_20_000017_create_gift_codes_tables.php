<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gift codes that credit a wallet or hand over a product.
        Schema::create('gift_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('code');
            $table->string('kind', 16)->default('wallet');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);

            $table->foreign('plan_id')->references('id')->on('plans')->nullOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Redemptions of gift codes.
        Schema::create('gift_code_redemptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gift_code_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->timestamps();

            $table->unique(['gift_code_id', 'bot_user_id']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('gift_code_id')->references('id')->on('gift_codes')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_code_redemptions');
        Schema::dropIfExists('gift_codes');
    }
};
