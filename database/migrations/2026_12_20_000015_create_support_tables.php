<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Support tickets.
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('subject')->nullable();
            $table->string('category')->nullable();
            $this->enumColumn($table, 'status', ['open', 'pending', 'closed'])->default('open');
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->timestamp('survey_asked_at')->nullable();

            $table->index(['account_id', 'status'], 'tickets_account_status_idx');
            $table->index('assigned_to');
            $table->index(['tenant_id', 'status']);

            $table->foreign('account_id')->references('id')->on('accounts')->nullOnDelete();
            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Messages of a support ticket.
        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ticket_id');
            $this->enumColumn($table, 'sender', ['user', 'admin']);
            $table->boolean('is_internal')->default(false);
            $table->unsignedBigInteger('author_id')->nullable();
            $table->text('body');
            $table->string('attachment_type', 16)->nullable();
            $table->string('attachment_file_id')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name', 120)->nullable();
            $table->string('attachment_mime', 100)->nullable();
            $table->unsignedInteger('attachment_size')->nullable();
            $table->string('reaction', 16)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->unsignedBigInteger('delivered_message_id')->nullable();
            $table->timestamps();
            $table->string('staff_reaction', 16)->nullable();
            $table->timestamp('peer_read_at')->nullable();

            $table->index('ticket_id');
            $table->index(['ticket_id', 'updated_at'], 'ticket_messages_ticket_updated_index');

            $table->foreign('ticket_id')->references('id')->on('tickets')->cascadeOnDelete();
        });

        // Anchors of replies to messages an admin sent directly.
        Schema::create('direct_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('author_id')->nullable();
            $table->text('body');
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'bot_user_id']);

            $table->foreign('bot_user_id')->references('id')->on('bot_users')->cascadeOnDelete();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('ticket_id')->references('id')->on('tickets')->nullOnDelete();
        });

        // Customer feedback and scores.
        Schema::create('feedbacks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bot_user_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('account_ref')->nullable();
            $table->string('kind')->default('trial');
            $table->unsignedTinyInteger('score')->nullable();
            $table->timestamps();

            $table->index('bot_user_id');
            $table->index('order_id');
            $table->index('tenant_id');
            $table->index(['tenant_id', 'plan_id']);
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
        Schema::dropIfExists('feedbacks');
        Schema::dropIfExists('direct_messages');
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('tickets');
    }
};
