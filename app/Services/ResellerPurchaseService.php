<?php

namespace App\Services;

use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Support\FixedTerms;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Spending a reseller's credit line — the one implementation of it.
 *
 * This was inline in BotHandlers::rbuyExecute, which was fine while the bot was the only way in.
 * The reseller API is a second way in, and a second copy of "debit the credit, respecting the
 * floor, then provision" is the kind of duplication that drifts silently until the two disagree
 * about money. Extracted for the same reason PaymentReviewService was: the API takes exactly the
 * path an admin's tap takes, so there is nothing to keep in step.
 *
 * The debit is the part that must not be reimplemented. It re-reads the reseller FOR UPDATE and
 * re-checks the floor inside the transaction, because the balance a caller validated against is
 * already stale by the time it acts on it — two concurrent purchases that each passed a check
 * outside the lock would both go through and take the reseller past their ceiling.
 */
class ResellerPurchaseService
{
    public function __construct(private readonly PricingService $pricing) {}

    /** What this reseller pays for this plan at this location. */
    public function priceFor(Reseller $reseller, Plan $plan, ?Location $location = null): int
    {
        return $this->pricing->planPrice($plan, $location, $reseller);
    }

    /** Credit the reseller can still spend before hitting their floor (0 for N, −ceiling for N2). */
    public function spendable(Reseller $reseller): int
    {
        return (int) $reseller->credit - $reseller->creditFloor();
    }

    /** Whether the reseller may transact at all right now. */
    public function isSellable(Reseller $reseller): bool
    {
        return $reseller->isTrading();
    }

    /**
     * Buy a new service against the reseller's credit.
     *
     * @param  Tenant  $tenant  the tenant the order belongs to — the reseller's own sub-tenant when
     *                          they have one, so they keep ownership of their customer
     * @param  BotUser  $buyer  who the service is provisioned to
     *
     * @throws RuntimeException on an inactive reseller or insufficient credit
     */
    public function buy(Reseller $reseller, Tenant $tenant, BotUser $buyer, Plan $plan, Location $location, array $meta = []): Order
    {
        if (! $this->isSellable($reseller)) {
            throw new RuntimeException('reseller_inactive');
        }

        $cost = $this->priceFor($reseller, $plan, $location);
        $order = $this->charge($reseller, $tenant, $buyer, $plan, $cost, 'new', array_merge([
            'location_id' => $location->id,
        ], $meta));

        ProvisionAccountJob::dispatch($order->id);

        return $order;
    }

    /**
     * The same stock purchase with NO debit — for a reseller the parent shop exempted from paying.
     *
     * Written as a free delivery: a paid, zero-amount order and the provisioning
     * job, with the wholesale price it would have cost stamped in `meta.exempt.list_price`. No
     * payment row and no ledger entry, because no credit moved — and `exempt_free` keeps
     * OrderService from billing the wholesale cost behind it (see chargeResellerCredit).
     *
     * The caller asks the exemption; this re-asks nothing but that the reseller may trade at all.
     *
     * @throws RuntimeException on an inactive reseller
     */
    public function buyExempt(Reseller $reseller, Tenant $tenant, BotUser $buyer, Plan $plan, Location $location): Order
    {
        if (! $this->isSellable($reseller)) {
            throw new RuntimeException('reseller_inactive');
        }

        $list = $this->priceFor($reseller, $plan, $location);
        $order = Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $buyer->id,
            'plan_id' => $plan->id,
            'reseller_id' => $reseller->id,
            'type' => 'new',
            'status' => 'paid',
            'amount' => 0,
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => [
                'location_id' => $location->id,
                'reseller_buy' => true,
                'exempt_free' => true,
                'exempt' => [
                    'by' => (int) $buyer->telegram_id,
                    'role' => 'reseller',
                    'kind' => 'purchase',
                    'list_price' => $list,
                    'at' => now()->toDateTimeString(),
                ],
            ],
        ]);

        AuditLog::record($tenant->id, 'order.exempt', (int) $buyer->telegram_id, $order, [
            'role' => 'reseller',
            'kind' => 'purchase',
            'list_price' => $list,
            'tracking' => (string) $order->tracking_number,
            'reseller_id' => $reseller->id,
        ]);

        ProvisionAccountJob::dispatch($order->id);

        return $order;
    }

    /**
     * Renew an existing service against the reseller's credit.
     *
     * @throws RuntimeException on an inactive reseller, a service with no plan, or insufficient credit
     */
    public function renew(Reseller $reseller, Account $account): Order
    {
        if (! $this->isSellable($reseller)) {
            throw new RuntimeException('reseller_inactive');
        }

        $plan = $account->currentPlan();
        if (! $plan) {
            // A manual-pool or custom-built service has no plan to price a renewal from.
            throw new RuntimeException('not_renewable');
        }

        // Charged before the panel is asked, so a panel that cannot renew (IBSng) is refused here, not after.
        // The rest are the shop's own closings the bot asks too: a switched-off panel, «تمدید» off, writes held.
        if (($account->panel !== null && (! $account->panel->controlsRunningAccounts() || ! $account->panel->renewable())) || FixedTerms::renewalRefusal($account, $plan) !== null) {
            throw new RuntimeException('not_renewable');
        }

        $location = $account->location_id ? Location::find($account->location_id) : null;
        $cost = $this->priceFor($reseller, $plan, $location);

        $order = $this->charge($reseller, $account->tenant, $account->botUser, $plan, $cost, 'renew', [
            'account_id' => $account->id,
            'location_id' => $account->location_id,
        ]);

        ProvisionAccountJob::dispatch($order->id);

        return $order;
    }

    /**
     * The atomic part: debit inside a lock, write the order, log the ledger entry.
     *
     * @throws RuntimeException
     */
    private function charge(
        Reseller $reseller,
        Tenant $tenant,
        ?BotUser $buyer,
        Plan $plan,
        int $cost,
        string $type,
        array $meta,
    ): Order {
        if ($buyer === null) {
            throw new RuntimeException('no_buyer');
        }

        $order = DB::transaction(function () use ($reseller, $tenant, $buyer, $plan, $cost, $type, $meta) {
            $locked = Reseller::whereKey($reseller->id)->lockForUpdate()->first();
            if (! $locked || ((int) $locked->credit - $cost) < $locked->creditFloor()) {
                throw new RuntimeException('insufficient_credit');
            }
            $locked->decrement('credit', $cost);

            $order = Order::create([
                'tenant_id' => $tenant->id,
                'bot_user_id' => $buyer->id,
                'plan_id' => $plan->id,
                'reseller_id' => $reseller->id,
                'type' => $type,
                'status' => 'paid',
                'amount' => $cost,
                'currency' => $tenant->currency ?? 'IRT',
                // reseller_charged: the credit is already gone, so OrderService's auto-charge path
                // must not debit it a second time. No reseller_cost: the customer-facing refund
                // restores `amount` via the rcredit payment below, and SaleReversal would restore
                // reseller_cost ON TOP of that — a double credit.
                'meta' => array_merge(['reseller_charged' => true, 'reseller_buy' => true], $meta),
            ]);

            // Without a confirmed rcredit row, every refund path treated this as a wallet sale:
            // failed provision returned NOTHING_TO_REFUND, and an admin refund paid the reseller's
            // own customer-wallet — a balance their shop cannot spend against the floor.
            Payment::create([
                'order_id' => $order->id,
                'tenant_id' => $tenant->id,
                'rail' => 'rcredit',
                'amount' => $cost,
                'currency' => $tenant->currency ?? 'IRT',
                'status' => 'confirmed',
                'confirmed_at' => now(),
            ]);

            ResellerTransaction::log(
                $locked->fresh(),
                -$cost,
                'purchase',
                ($type === 'renew' ? 'تمدید از اعتبار — سفارش ' : 'خرید از اعتبار — سفارش ').$order->tracking_number,
                $order,
            );

            return $order;
        });

        return $order;
    }
}
