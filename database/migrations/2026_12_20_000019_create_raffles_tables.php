<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Raffles a shop runs.
        Schema::create('raffles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('title', 100);
            $table->text('description')->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('repeat', 8)->default('none');
            $table->unsignedSmallInteger('repeat_minute')->nullable();
            $table->unsignedTinyInteger('repeat_weekday')->nullable();
            $table->unsignedBigInteger('series_id')->nullable();
            $table->unsignedInteger('round')->default(1);
            $table->unsignedBigInteger('next_round_id')->nullable();
            $table->json('prizes')->nullable();
            $table->json('conditions')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('drawn_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('drawn_by')->nullable();
            $table->timestamps();

            $table->unique('next_round_id');
            $table->index('series_id');
            $table->index(['status', 'ends_at']);
            $table->index(['tenant_id', 'status']);

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Entries of a raffle.
        Schema::create('raffle_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('raffle_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->timestamps();

            $table->unique(['raffle_id', 'bot_user_id']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('raffle_id')->references('id')->on('raffles')->cascadeOnDelete();
        });

        // Winners of a raffle.
        Schema::create('raffle_winners', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('raffle_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedTinyInteger('rank');
            $table->string('status', 16)->default('pending');
            $table->json('delivery')->nullable();
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();

            $table->index(['raffle_id', 'rank']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('raffle_id')->references('id')->on('raffles')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('raffle_winners');
        Schema::dropIfExists('raffle_entries');
        Schema::dropIfExists('raffles');
    }
};
