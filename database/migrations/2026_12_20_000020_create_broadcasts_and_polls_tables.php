<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Broadcasts and channel posts queued to be sent.
        Schema::create('scheduled_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('segment', 32);
            $table->json('channels')->nullable();
            $table->text('message');
            $table->string('parse_mode', 16)->nullable();
            $table->string('photo')->nullable();
            $table->string('media_type', 16)->nullable();
            $table->json('button')->nullable();
            $table->boolean('no_preview')->default(false);
            $table->boolean('pin')->default(false);
            $table->timestamp('send_at');
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('admin_chat_id')->nullable();
            $table->timestamps();

            $table->index(['sent_at', 'send_at']);

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Polls sent through the bot.
        Schema::create('polls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('poll_id', 64);
            $table->text('question');
            $table->text('description')->nullable();
            $table->json('options');
            $table->boolean('multiple')->default(false);
            $table->unsignedInteger('total_voters')->default(0);
            $table->bigInteger('source_chat_id');
            $table->unsignedBigInteger('source_message_id');
            $table->json('channels')->nullable();
            $table->string('segment', 64)->nullable();
            $table->string('broadcast_ref', 32)->nullable();
            $table->unsignedInteger('recipients')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'poll_id']);

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('polls');
        Schema::dropIfExists('scheduled_broadcasts');
    }
};
