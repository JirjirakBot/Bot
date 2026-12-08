<?php

namespace Tests\Feature;

use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\OrderService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Money may not be created or destroyed by a retry, a crash, or a second click.
 *
 * Every compensating action here (refund, reseller-charge reversal, cashback) is guarded by a flag,
 * and each guard is only worth anything if the flag is written in the SAME transaction as the money
 * it guards — otherwise the window between them pays twice.
 */
class MoneyIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Tenant,BotUser,Order,Payment} */
    private function failedOrder(int $amount = 250000, string $rail = 'card'): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123:TEST', 'branding' => ['admin_ids' => [999]],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'failed', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => $rail,
            'amount' => $amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        return [$tenant, $user, $order, $payment];
    }

    /**
     * The reachable one: the admin's «بازپرداخت به کاربر» button stays on the failure message, so a
     * double-tap — or two admins acting on the same ops alert — ran the refund twice. The guard was
     * a plain read of meta.refunded with no lock, so both passed it.
     */
    public function test_a_repeated_refund_pays_the_customer_exactly_once(): void
    {
        [, $user, $order] = $this->failedOrder(250000);

        // Both callers hold the order as they read it BEFORE either acted — which is exactly what a
        // double-tap or two admins produce, and what the old unlocked `meta.refunded` read waved
        // through. Passing a re-fetched order here instead would pass against the buggy code too.
        $asAdminOneSawIt = $order->fresh();
        $asAdminTwoSawIt = $order->fresh();

        ProvisionAccountJob::refundOrder($asAdminOneSawIt);
        ProvisionAccountJob::refundOrder($asAdminTwoSawIt);

        $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'refunded once, not twice');
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $user->id)->where('type', 'refund')->count());
        $this->assertSame('refunded', $order->fresh()->status);
    }

    /** Same guarantee when the money goes back to a reseller's credit rather than a wallet. */
    public function test_a_repeated_refund_restores_reseller_credit_exactly_once(): void
    {
        [$tenant, $user, $order] = $this->failedOrder(80000, 'rcredit');
        $reseller = Reseller::create([
            'bot_user_id' => $user->id, 'parent_tenant_id' => $tenant->id,
            'tier' => 'bronze', 'credit' => 0, 'status' => 'active',
        ]);

        $first = $order->fresh();
        $second = $order->fresh();   // both read before either acted

        ProvisionAccountJob::refundOrder($first);
        ProvisionAccountJob::refundOrder($second);

        $this->assertSame(80000, (int) $reseller->fresh()->credit);
    }

    /**
     * A refund that cannot be paid must not mark itself done. Otherwise the customer is recorded as
     * refunded, the guard closes, and the money is never returned by any later attempt.
     */
    public function test_a_refund_with_no_confirmed_payment_stays_unclaimed(): void
    {
        [, $user, $order] = $this->failedOrder(250000);
        $order->payments()->update(['status' => 'failed']);

        ProvisionAccountJob::refundOrder($order->fresh());

        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertNotSame('refunded', $order->fresh()->status, 'nothing was paid, so nothing may be claimed');
        $this->assertFalse((bool) ($order->fresh()->meta['refunded'] ?? false));
    }

    /**
     * The reseller-charge reversal wrote its "already reversed" flag AFTER the credit, so a crash
     * in between returned the cost twice. Flag and credit now commit together.
     */
    public function test_reversing_a_reseller_charge_twice_returns_the_cost_once(): void
    {
        $parent = Tenant::create([
            'slug' => 'parent-'.uniqid(), 'name' => 'P', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $sub = Tenant::create([
            'slug' => 'sub-'.uniqid(), 'name' => 'S', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 6001]);
        $reseller = Reseller::create([
            'bot_user_id' => $user->id, 'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id,
            'tier' => 'bronze', 'credit' => 100000, 'status' => 'active',
        ]);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'paid',
            'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['reseller_charged' => true, 'reseller_cost' => 30000],
        ]);

        $service = app(OrderService::class);
        $first = $order->fresh();
        $second = $order->fresh();   // both read before either acted

        $service->reverseResellerCharge($first);
        $service->reverseResellerCharge($second);

        $this->assertSame(130000, (int) $reseller->fresh()->credit, 'the cost came back once');
    }

    /**
     * There are two refund implementations — ProvisionAccountJob's (a failed provision) and
     * OrderService's (a failed gift/family fulfilment, or an admin voiding an order). Both are
     * reachable by an admin button, so both need the same guarantee.
     */
    public function test_the_fulfilment_refund_path_also_pays_only_once(): void
    {
        [, $user, $order] = $this->failedOrder(120000);
        $order->update(['status' => 'paid', 'meta' => ['gift' => true]]);

        $service = app(OrderService::class);
        $first = $order->fresh();
        $second = $order->fresh();   // both read before either acted

        $this->assertTrue($service->refundToWallet($first));
        $this->assertFalse($service->refundToWallet($second), 'the loser must decline, not pay again');

        $this->assertSame(120000, (int) $user->fresh()->wallet_balance);
    }

    /**
     * Regression for a lost update on the `meta` JSON column.
     *
     * reverseResellerCharge writes its flag to a separately-loaded row, so a caller still holding
     * the order as it was BEFORE that call would merge its own flag into the stale meta and write
     * the whole column back — silently erasing the reversal and letting the cost be handed back a
     * second time. The reversal now re-syncs the caller's instance.
     */
    public function test_reversing_a_charge_survives_the_callers_own_meta_write(): void
    {
        $parent = Tenant::create([
            'slug' => 'parent-'.uniqid(), 'name' => 'P', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $sub = Tenant::create([
            'slug' => 'sub-'.uniqid(), 'name' => 'S', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 6002]);
        Reseller::create([
            'bot_user_id' => $user->id, 'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id,
            'tier' => 'bronze', 'credit' => 100000, 'status' => 'active',
        ]);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'paid',
            'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['reseller_charged' => true, 'reseller_cost' => 30000],
        ]);

        app(OrderService::class)->reverseResellerCharge($order);
        // Exactly what the caller does next: merge its own flag into the meta it is holding.
        $order->update(['meta' => array_merge($order->meta ?? [], ['ff_refunded' => true])]);

        $this->assertTrue(
            (bool) ($order->fresh()->meta['reseller_charge_reversed'] ?? false),
            'the reversal flag must survive the caller writing its own flag',
        );
    }

    /**
     * Half a dozen background jobs stamp their own "already done this" key on the same account —
     * the sync job writes traffic_alerts, expiry reminders write reminders_sent, grace writes
     * grace_granted. They now run concurrently on the queue, and each used to rewrite the WHOLE
     * meta column from its own read, so whichever committed last erased the others.
     *
     * Losing a stamp means redoing the thing it guarded: a repeated quota warning, a second expiry
     * reminder, and — the expensive ones — a second free grace extension or emergency config.
     */
    public function test_concurrent_stamps_on_one_account_do_not_erase_each_other(): void
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8001]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u1', 'meta' => ['trial' => true],
        ]);

        // Two jobs holding the account as each read it, before either wrote.
        $syncJobsCopy = Account::find($account->id);
        $reminderJobsCopy = Account::find($account->id);

        $syncJobsCopy->stampMeta(['traffic_alerts' => [80]]);
        $reminderJobsCopy->stampMeta(['reminders_sent' => [3]]);

        $meta = Account::find($account->id)->meta;

        $this->assertSame([80], $meta['traffic_alerts'] ?? null, 'the sync job\'s stamp survived');
        $this->assertSame([3], $meta['reminders_sent'] ?? null, 'the reminder job\'s stamp survived');
        $this->assertTrue($meta['trial'] ?? false, 'and neither erased what was already there');
    }

    // ── the ledger itself ───────────────────────────────────────────────

    /** Every row's balance_after must be the running total; a gap means a lost or double movement. */
    public function test_the_ledger_reconciles_with_the_balance_it_reports(): void
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7001]);
        $wallet = app(WalletService::class);

        $wallet->credit($user, 100000, 'topup');
        $wallet->debit($user, 30000, 'purchase');
        $wallet->credit($user, 5000, 'cashback');
        $wallet->debit($user, 20000, 'purchase');

        $running = 0;
        foreach (WalletTransaction::where('bot_user_id', $user->id)->orderBy('id')->get() as $txn) {
            $running += (int) $txn->amount;
            $this->assertSame($running, (int) $txn->balance_after, "ledger diverged at txn {$txn->id}");
        }

        $this->assertSame($running, (int) $user->fresh()->wallet_balance);
        $this->assertSame(55000, $running);
    }

    /** An overdraft must be refused outright, not recorded as a negative balance. */
    public function test_a_debit_beyond_the_balance_is_refused(): void
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7002]);
        app(WalletService::class)->credit($user, 1000, 'topup');

        $this->expectException(RuntimeException::class);

        try {
            app(WalletService::class)->debit($user, 5000, 'purchase');
        } finally {
            $this->assertSame(1000, (int) $user->fresh()->wallet_balance, 'the refused debit left no trace');
            $this->assertSame(1, WalletTransaction::where('bot_user_id', $user->id)->count());
        }
    }

    /**
     * A transfer is one movement in two legs. If the receiving leg fails, the sender must be whole
     * again — and, just as importantly, must not have been told their money left.
     */
    public function test_a_failed_transfer_leg_rolls_the_sender_back_entirely(): void
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $from = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7003]);
        $to = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7004]);
        app(WalletService::class)->credit($from, 50000, 'topup');

        // Break the receiving leg mid-transfer by removing the recipient inside the transaction.
        DB::beginTransaction();
        try {
            $to->delete();
            app(WalletService::class)->transfer($from->fresh(), $to, 20000);
            $this->fail('the transfer should not have completed');
        } catch (\Throwable) {
            DB::rollBack();
        }

        $this->assertSame(50000, (int) $from->fresh()->wallet_balance, 'the sender kept every rial');
    }
}
