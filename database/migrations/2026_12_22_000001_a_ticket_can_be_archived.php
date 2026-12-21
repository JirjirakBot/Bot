<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «🗄 آرشیو» — a ticket the shop is done looking at leaves the queue without being closed or deleted.
 *
 * Its own column and not a fourth status: the status says who spoke last, and an archived ticket still
 * knows that. The customer's next message clears it (Ticket::post), so nothing written is ever hidden.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropColumn('archived_at');
        });
    }
};
