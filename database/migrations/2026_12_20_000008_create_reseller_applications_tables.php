<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Applications to become a reseller, with their review state.
        Schema::create('reseller_applications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->string('status', 16)->default('pending');
            $table->json('answers')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->timestamp('reapply_after')->nullable();
            $table->boolean('permanent')->default(false);
            $table->unsignedSmallInteger('trial_days')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();

            $table->index('reseller_id');
            $table->index(['tenant_id', 'bot_user_id']);
            $table->index(['tenant_id', 'status']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Questions on the reseller application form.
        Schema::create('reseller_application_questions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('key', 24)->nullable();
            $table->string('label', 200);
            $table->string('type', 12);
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'sort_order']);

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_application_questions');
        Schema::dropIfExists('reseller_applications');
    }
};
