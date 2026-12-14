<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The plan a service is on NOW, stored on the service when a renewal or move is applied.
 *
 * It used to be inferred from the order history — the newest completed renewal or move by id, else
 * the sale — and that inference was wrong in exactly the cases that cost money: an older invoice paid
 * last wrote its cap while the plan still read the newer one, and a plan the seller deleted blanked
 * its renewals' plan_id (nullOnDelete), so the service read its SALE plan again and renewed at that
 * price and cap. The cap and the plan are now written together, at the moment the order is applied.
 *
 * No foreign key on purpose: a deleted plan keeps its id here, so «on a plan that no longer exists»
 * stays distinguishable from «never recorded». NULL means never recorded — a service still on the plan
 * it was sold on, or one renewed before this column existed — and those keep the inferred answer
 * (Account::currentPlan), so nothing reads differently at deploy and no backfill is needed. A nullable
 * column with no default is an INSTANT add on MySQL 8+.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('plan_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('plan_id');
        });
    }
};
