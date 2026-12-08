<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Panel users that could not be deleted yet, retried later.
        Schema::create('panel_leftovers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('panel_id');
            $table->string('external_id', 191);
            $table->string('label', 191)->nullable();
            $table->string('source', 32);
            $table->string('reason', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->timestamp('last_tried_at')->nullable();
            $table->timestamps();

            $table->unique(['panel_id', 'external_id']);
            $table->index(['tenant_id', 'panel_id']);

            $table->foreign('panel_id')->references('id')->on('panels')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Rules for moving services between panels.
        Schema::create('panel_transfer_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('from_panel_id');
            $table->unsignedBigInteger('to_panel_id');
            $table->boolean('allowed')->default(true);
            $table->decimal('volume_ratio', 6, 3)->nullable();
            $table->decimal('time_ratio', 6, 3)->nullable();
            $table->timestamps();

            $table->unique(['from_panel_id', 'to_panel_id']);
            $table->index(['tenant_id', 'from_panel_id']);

            $table->foreign('from_panel_id')->references('id')->on('panels')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('to_panel_id')->references('id')->on('panels')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panel_transfer_rules');
        Schema::dropIfExists('panel_leftovers');
    }
};
