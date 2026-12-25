<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\JsonFlag;
use App\Support\MoneyInFlight;
use App\Support\NextPlanRenewal;
use App\Support\Num;
use App\Support\PanelLeftovers;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Giving money back — the money and the service, without the screen.
 *
 * This was the middle of `RefundScreen::refund()`, and it moved because a second caller appeared:
 * deleting a product now offers to refund everyone who bought it. Copying the logic into that loop
 * was the alternative, and this is a path where a copy diverges expensively — one of the two would
 * eventually forget the atomic claim, or the reseller reversal, and the shop would discover it as
 * money that came from nowhere.
 *
 * What it deliberately does NOT do is talk to anybody. Telling the customer and the operator is the
 * caller's job, because the two callers say different things: one refund is an answer to «this order
 * went wrong», twenty are an answer to «this product is gone».
 *
 * What it DOES hand the caller is the truth about the service — `service` and `panel_problems` in
 * the outcome, worded by {@see serviceNote()} and {@see operatorNotes()}. Every screen used to print
 * «سرویس حذف شد» / «سرویس غیرفعال گردید» whatever had happened: over a panel that refused the call,
 * over an imported account the bot may not delete, and over an add-on refund that touched no service
 * at all. A refund is the one message where the operator must be able to believe every word.
 */
class RefundService
{
    /** Removed from the panel, and from the bot. */
    public const SERVICE_DELETED = 'deleted';

    /** Switched off on the panel; the row is kept, disabled. */
    public const SERVICE_DISABLED = 'disabled';

    /**
     * Asked to delete an account the bot did not build (Account::builtByBot): switched OFF on the
     * seller's panel instead, and removed from the bot.
     */
    public const SERVICE_ADOPTED = 'adopted';

    /** No panel behind it (a pool-sold config): only the bot's row changed. */
    public const SERVICE_LOCAL = 'local';

    /** The panel refused (or never answered) the delete; the row went anyway. */
    public const SERVICE_DELETE_FAILED = 'delete_failed';

    /** The panel refused (or never answered) the switch-off; the row is disabled anyway. */
    public const SERVICE_DISABLE_FAILED = 'disable_failed';

    /** The add-on's volume / days / users taken back off the service. */
    public const ADDON_REVOKED = 'addon_revoked';

    /** The add-on never reached the panel, and now never will (the job stops at «refunded»). */
    public const ADDON_UNAPPLIED = 'addon_unapplied';

    /** Nothing to take back: the service is gone, has no panel, or has no limit the add-on raised. */
    public const ADDON_NOTHING = 'addon_nothing';

    /** The panel refused the take-back; the add-on is still on the service. */
    public const ADDON_FAILED = 'addon_failed';

    /** The states the operator has to be told about — see operatorNotes(). */
    private const PROBLEMS = [self::SERVICE_ADOPTED, self::SERVICE_DELETE_FAILED, self::SERVICE_DISABLE_FAILED, self::ADDON_FAILED];

    /**
     * Refund one order, optionally deleting its service. Null when the order is not refundable.
     *
     * `$amount` refunds LESS than the order was worth — the unused share of a half-consumed service.
     * See {@see partialBlocked()} for the one case it is refused in, and why refusing is the only
     * safe answer there.
     *
     * `$request` is the customer's «درخواست بازگشت وجه» this refund answers. It is claimed under the
     * same lock as the order: an approval used to read «pending», move the money, and only then write
     * «approved», so a rejection landing in between told the customer «رد شد، سرویس شما بدون تغییر»
     * about a service that was then deleted and paid for. Claimed here, the two cannot both win.
     *
     * An add-on order (extra volume / days / users) has no service of its own to delete or disable;
     * what it settles is the add-on, taken back off the service it was bought for — see revokeAddOn().
     * `$deleteService` does not apply to it: the service is an earlier sale the customer still owns.
     *
     * @return array{amount: int, to_credit: bool, deleted: bool, partial: bool, clawed: int, service: ?array, panel_problems: list<array>}|null
     */
    public function refund(Order $order, bool $deleteService, ?int $actorTelegramId = null, ?int $amount = null, ?RefundRequest $request = null): ?array
    {
        if (! in_array($order->status, ['paid', 'active'], true) || ($order->meta['refunded'] ?? false) || self::refusal($order) !== null) {
            return null;
        }

        // Claim, reversals, money and flag in ONE transaction against a freshly LOCKED order.
        //
        // The claim used to be a bare status CAS outside any transaction: correct about letting only
        // one refund win, and wrong about everything after it. The order was `refunded` from the
        // instant of the CAS, so a wallet write that threw — a lock timeout, a connection dropped
        // mid-refund — left an order marked refunded, a customer with no money, and a state no later
        // attempt would ever fix, because every path (this one included) refuses an order that is
        // already refunded. The other two refund paths were rebuilt around a row lock for exactly
        // this reason; this one is the last to follow, and now all three fail the same way: cleanly,
        // leaving nothing behind to retry around.
        $result = DB::transaction(function () use ($order, $amount, $request, $actorTelegramId): ?array {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if (! $locked
                || ! in_array($locked->status, ['paid', 'active'], true)
                || ($locked->meta['refunded'] ?? false)
                || ($locked->meta['ff_refunded'] ?? false)
                || self::refusal($locked) !== null) {
                return null;
            }

            // The request this refund answers, still undecided and still about THIS order — read
            // under a lock, after the order's, in the one order every path takes them in. Across
            // tenants with the order's own tenant, because the request belongs to wherever the
            // order does, and a refund run from outside that shop's context must still find it.
            $claimed = null;
            if ($request !== null) {
                $claimed = RefundRequest::acrossTenants()->where('tenant_id', $locked->tenant_id)
                    ->whereKey($request->id)->lockForUpdate()->first();
                if (! $claimed || ! $claimed->isPending() || (int) $claimed->order_id !== (int) $locked->id) {
                    return null;
                }
            }

            $full = max(0, (int) $locked->amount);
            $amount = $amount === null ? $full : max(0, min($full, $amount));
            $partial = $amount < $full;

            // Refused BEFORE anything moves. See partialBlocked() for why these orders are
            // full-refund-only.
            if ($partial && self::partialBlocked($locked)) {
                return null;
            }

            $user = $locked->botUser;

            // Refund to whatever actually paid — a reseller-credit purchase goes back to credit,
            // every other rail becomes wallet store-credit (the same rule the auto-refund path
            // follows). Which payment «actually paid» is Order::settlingPayment(); it used to be
            // `latest('id')`, which on an imported order reads the rail of a renewal up to 441 days
            // younger than the sale being refunded.
            $payment = $locked->settlingPayment(lock: true);
            $ambiguous = $locked->settlementCandidates();
            $reseller = app(OrderService::class)->resellerForRefund($locked, $user);
            $toCredit = ($payment?->rail === 'rcredit' || ($locked->meta['reseller_buy'] ?? false)) && $reseller;

            if ($amount > 0 && $toCredit) {
                $lockedReseller = Reseller::whereKey($reseller->id)->lockForUpdate()->first();
                if (! $lockedReseller) {
                    return null;
                }
                $lockedReseller->increment('credit', $amount);
                ResellerTransaction::log($lockedReseller, $amount, 'refund', 'بازپرداخت سفارش '.$locked->tracking_number, $locked);
            } elseif ($user && $amount > 0) {
                app(WalletService::class)->credit($user, $amount, 'refund', 'Refund '.$locked->tracking_number, $locked);
            }

            // Everything the sale paid out — the reseller's wholesale charge and the
            // buyer's cashback — handed back with the price. See SaleReversal.
            //
            // AFTER the refund has landed, and the order matters. The cashback is reclaimed only as
            // far as the wallet stretches, so reversing first leaves «spend the cashback, then ask
            // for a refund» working exactly as it did before: an empty wallet gives nothing back,
            // and the customer keeps the reward for a purchase that no longer exists. Reversing
            // afterwards reclaims it out of the refund itself, and the customer is left with what
            // they paid, less what they already spent of the reward.
            //
            // A PARTIAL refund reclaims a matching share of the cashback and no more — half the
            // price back must not cost the customer the whole reward on a service they half used.
            $clawed = app(SaleReversal::class)->reverse($locked, $full > 0 ? $amount / $full : 1.0);

            // WHAT this refund settles, decided before the order is marked refunded — the paying
            // renewal is found by asking which renewal pays for the service, and once this one reads
            // `refunded` the answer can move (see payingRenewal()). An add-on settles its add-on
            // instead of a service, and whether it reached the panel is read now, under the lock.
            $addOn = self::addOnOf($locked);
            $applied = self::applied($locked);
            $service = $addOn === null ? $this->serviceOf($locked) : null;

            // `refunded_at` is the refund's own timestamp. The accounting layer used to date refunds
            // by `updated_at`, which is the last time anything touched the row — so a later meta
            // stamp moved a refund into a different month and changed two months' figures at once.
            $locked->update([
                'status' => 'refunded',
                'refunded_at' => $locked->refunded_at ?? now(),
                // A PARTIAL refund says how much went back. The order's `amount` stays what the
                // customer paid — the sale happened — and the books read the refund off this, or they
                // would report the whole price refunded for a service that was half used.
                'meta' => array_merge($locked->meta ?? [], ['refunded' => true], $partial
                    ? ['refund_partial' => true, 'refund_amount' => $amount]
                    : [], self::unappliedStamp($locked)),
            ]);

            $this->closeRequests($locked, $service, $claimed, $actorTelegramId, $amount, $partial);

            return [
                'amount' => $amount, 'full' => $full, 'partial' => $partial,
                'to_credit' => (bool) $toCredit, 'clawed' => $clawed,
                'paid_via' => $payment?->id, 'ambiguous' => $ambiguous,
                'add_on' => $addOn, 'applied' => $applied, 'service' => $service,
            ];
        });

        if ($result === null) {
            return null;
        }

        $order->refresh();
        [$amount, $full, $partial, $toCredit, $clawed] = [$result['amount'], $result['full'], $result['partial'], $result['to_credit'], $result['clawed']];

        // Outside the transaction, because it makes a network call to the panel: a refund must not
        // hold the order's row lock open for the length of somebody else's HTTP timeout.
        $settled = $result['add_on'] !== null
            ? $this->revokeAddOn($order, $result['add_on'], $result['applied'])
            : $this->settleService($order, $result['service']?->fresh(['panel']), $deleteService, $actorTelegramId);
        // A renewal queued as the user's next plan is cancelled with the money — see NextPlanRenewal.
        $nextPlanNote = NextPlanRenewal::onRefund($order);

        $problems = array_values(array_filter(
            [$settled],
            fn (?array $s): bool => $s !== null && in_array($s['state'], self::PROBLEMS, true),
        ));

        AuditLog::record($order->tenant_id, 'order.refunded', $actorTelegramId, $order, [
            'amount' => $amount,
            'paid' => $full,
            'partial' => $partial,
            'deleted' => $deleteService,
            'to_credit' => (bool) $toCredit,
            // WHICH payment's rail decided where the money went, and whether there was more than
            // one it could have been. On an ordinary order `ambiguous` is 0 and this is just a
            // reference; on an imported one it is the difference between a refund a human can
            // check and a refund nobody can explain afterwards.
            'paid_via_payment' => $result['paid_via'],
            'settlement_candidates' => $result['ambiguous'],
            // What the panel actually did — the part the operator's screen used to guess.
            'service_state' => $settled['state'] ?? null,
            'panel_problems' => array_map(fn (array $p): string => $p['state'].':'.$p['external_id'], $problems),
        ]);

        return [
            'amount' => $amount, 'to_credit' => (bool) $toCredit, 'deleted' => $deleteService, 'partial' => $partial,
            'clawed' => $clawed, 'next_plan_note' => $nextPlanNote,
            'service' => $settled, 'panel_problems' => $problems,
        ];
    }

    /**
     * Why this order is never refunded through here, in Persian — or null.
     *
     * A BALANCE top-up (Order::isBalanceTopUp): «♻️ بازپرداخت» credited the wallet with the amount the
     * top-up had already put there, so one payment became twice the balance — and on a reseller's
     * credit top-up the same. There is no service to take back and no sale to reverse; the honest
     * correction, when one is needed, is the operator adjusting the balance by hand, which is what
     * the sentence says.
     */
    public static function refusal(Order $order): ?string
    {
        if (! $order->isBalanceTopUp()) {
            return null;
        }

        return isset($order->meta['reseller_credit'])
            ? 'این سفارش شارژ اعتبار نمایندگی است، نه خرید؛ مبلغش همان موقع به اعتبار اضافه شده و بازپرداختش آن را دو بار حساب می‌کند. اگر لازم است، اعتبار را دستی اصلاح کنید.'
            : 'این سفارش شارژ کیف پول است، نه خرید؛ مبلغش همان موقع به کیف پول اضافه شده و بازپرداختش آن را دو بار حساب می‌کند. اگر لازم است، موجودی را دستی اصلاح کنید.';
    }

    /**
     * Extra volume / days / users bought for a service the customer already has — or null.
     *
     * The shape ServiceTopUpScreen writes (`type = topup`, `meta.account_id`, one of `add_gb`,
     * `add_days`, `add_users`), and the free hand-outs written the same way. Not a wallet top-up,
     * which shares the type and has no service.
     *
     * @return array{kind: 'gb'|'days'|'users', amount: int|float}|null
     */
    public static function addOnOf(Order $order): ?array
    {
        $meta = $order->meta ?? [];
        if ($order->type !== 'topup' || (int) ($meta['account_id'] ?? 0) <= 0 || $order->isBalanceTopUp()) {
            return null;
        }

        return match (true) {
            (float) ($meta['add_gb'] ?? 0) > 0 => ['kind' => 'gb', 'amount' => (float) $meta['add_gb']],
            (int) ($meta['add_days'] ?? 0) > 0 => ['kind' => 'days', 'amount' => (int) $meta['add_days']],
            (int) ($meta['add_users'] ?? 0) > 0 => ['kind' => 'users', 'amount' => (int) $meta['add_users']],
            default => null,
        };
    }

    /**
     * Did the change this order paid for reach the panel?
     *
     * `active` is the job's own «done». `add_gb_applied` is addTraffic()'s stamp the moment the panel
     * took the gigabytes — the one relative write, which the order can still fail after (ReEnable,
     * the local update) — and `renew_applied` / `add_days_applied` the same for a period or days the
     * panel already extended. `built_after_refund` is the job finishing on an order refunded under it.
     * Anything else — `paid` with the job not yet run, `failed` before the panel answered — never
     * changed the service, and taking its add-on «back» would take what the customer never had.
     */
    public static function applied(Order $order): bool
    {
        return $order->status === 'active'
            || is_array($order->meta['add_gb_applied'] ?? null)
            || is_array($order->meta['renew_applied'] ?? null)
            || is_array($order->meta['add_days_applied'] ?? null)
            || isset($order->meta['built_after_refund'])
            // A renewal sent to a supplier (Tunnelino): a request that may have landed counts as
            // applied until a person settles it — refunding it would hand back money for days the
            // customer may now hold. `abandoned` is the person saying it did not happen.
            || in_array($order->meta['supplier_renewal']['state'] ?? null, ['claimed', 'unknown', 'applied'], true);
    }

    /**
     * The stamp a refund leaves on a renewal or add-on whose change never reached the panel.
     *
     * Every refund path writes it — this one, the provisioning job's and the fulfilment one — because
     * afterwards nothing else on the row can tell «refunded before it applied» from «refunded after
     * the customer had it», and payingRenewal() has to: the first never paid for the service, the
     * second did and ends the refunds on it.
     *
     * @return array<string, true>
     */
    public static function unappliedStamp(Order $order): array
    {
        return in_array($order->type, ['renew', 'topup'], true) && ! self::applied($order)
            ? ['refunded_unapplied' => true]
            : [];
    }

    /**
     * Every request still waiting on this money, closed with it.
     *
     * A request is about an order, and an order is refunded exactly once — so whichever door the
     * refund came through, the request is answered by it. It used to be answered only by its own
     * screen: «♻️ بازپرداخت» by tracking code, «♻️ حذف سرویس + بازگشت مبلغ» or a product deleted with
     * refunds left it `pending` for ever. Its screen then offered no buttons (the order was no longer
     * refundable), and the customer's own «🗑 حذف سرویس» stayed blocked by «a request still open».
     *
     *  · the request this refund was approved FROM: approved, with the amount;
     *  · any other request on the same order (only reachable when the refund came from elsewhere):
     *    approved too — the customer did get their money back;
     *  · a request on another order of the service this refund ended (an older renewal of a renewed
     *    trial): refused, with the reason, because there is no service left for it to be about.
     *
     * Inside the refund's transaction, and BEFORE the service row can go: the request's account_id
     * nulls on delete, and after that nothing ties it to the service it was about.
     *
     * Public for the two failure refunds (ProvisionAccountJob's and OrderService's), which return
     * the same money by another door: a request filed on a renewal that then failed is answered by
     * the refund of that renewal just the same.
     */
    public function closeRequests(Order $locked, ?Account $service = null, ?RefundRequest $claimed = null, ?int $actorTelegramId = null, ?int $amount = null, bool $partial = false): void
    {
        $amount ??= max(0, (int) $locked->amount);
        $now = now();
        $approved = ['status' => 'approved', 'amount' => $amount, 'partial' => $partial, 'decided_by' => $actorTelegramId, 'decided_at' => $now];

        $claimed?->update($approved);

        $others = RefundRequest::acrossTenants()->where('tenant_id', $locked->tenant_id)->pending()
            ->where(fn ($q) => $q->where('order_id', $locked->id)
                ->when($service !== null, fn ($q) => $q->orWhere('account_id', $service->id)))
            ->when($claimed !== null, fn ($q) => $q->whereKeyNot($claimed->id))
            ->lockForUpdate()
            ->get();

        foreach ($others as $other) {
            $same = (int) $other->order_id === (int) $locked->id;
            $other->update($same ? $approved : [
                'status' => 'rejected',
                'note' => 'این سرویس با بازپرداخت سفارش دیگری ('.$locked->tracking_number.') تسویه شد.',
                'decided_by' => $actorTelegramId,
                'decided_at' => $now,
            ]);
            AuditLog::record((int) $locked->tenant_id, 'refund_request.closed', $actorTelegramId, $other, [
                'by_order' => $locked->id,
                'status' => $other->status,
            ]);
        }
    }

    /**
     * The sentence that follows a refund amount when cashback was taken out of it.
     *
     * The refund credits the price, then SaleReversal claws the reward back out of that credit. A
     * message that names only the price — «۱۰۰٬۰۰۰ تومان بازگردانده شد» against a wallet that moved
     * by ۹۴٬۰۰۰ — is a message about a number the customer cannot find. Naming the clawback is what
     * makes the two figures add up.
     *
     * @param  array{clawed?: int}  $outcome
     */
    public static function clawbackNote(array $outcome): string
    {
        $clawed = (int) ($outcome['clawed'] ?? 0);

        return $clawed > 0
            ? "\n🎁 کش‌بک این سفارش (".number_format($clawed).' تومان) از کیف پول کسر شد.'
            : '';
    }

    /**
     * Why a PARTIAL refund is refused on some orders.
     *
     * The reseller reversal that rides along with a refund is all-or-nothing by construction — guarded
     * by a boolean on the row so it can happen at most once. A sale made inside a reseller's sub-bot
     * billed that reseller's prepaid credit at markPaid.
     *
     * Return half the price to the customer while reversing the WHOLE wholesale charge, and the
     * reseller keeps half the customer's money and gets the entire cost back — money out of the
     * parent seller's pocket for traffic that was actually delivered. Reversing them fractionally is
     * the correct answer and is not a change that can be made carefully in the same breath as adding
     * a button: it turns an idempotency boolean into an amount, on a path where a mistake mints money.
     *
     * So these orders are offered the full refund only, and the screen says why. A restriction the
     * operator can see beats an arithmetic they cannot check.
     */
    public static function partialBlocked(Order $order): bool
    {
        return (bool) ($order->meta['reseller_charged'] ?? false);
    }

    /**
     * The renewal that paid for a service its own order did not — or null.
     *
     * «مورد رایگانِ تمدیدشده در بازگشت وجه رو هم درست کن». A test, a link brought in
     * from the panel, a service an admin built: each starts on a zero-amount order, and a customer who
     * liked it renews it for money. The refund rules only ever read the account's OWN order, so that
     * customer had paid and could not ask for it back, and the operator's «♻️ حذف سرویس + بازگشت مبلغ»
     * was not there either.
     *
     * …and the renewal a BOUGHT service runs on now. It used to be refunded from its first sale whatever had happened
     * since: bought for 100,000, used up, renewed for 150,000 — «حذف سرویس + بازگشت مبلغ» measured the renewed period,
     * found it untouched, and gave back the 100,000 of the month already used while the 150,000 was lost with the service.
     *
     * The LATEST renewal that took money and that the service actually ran on. A refunded one still
     * counts when its period reached the panel: this then answers a refunded order, which nobody may
     * refund again — rather than stepping back to the renewal before it, whose period the customer
     * already used up, and handing out a second refund on one service.
     *
     * What does NOT count is a renewal the service never ran on: one that `failed`, and one refunded
     * before it applied (`refunded_unapplied`, stamped by every refund path — see unappliedStamp()).
     * Both used to be «the latest» too, so a failed renewal — or its compensating refund — hid the
     * paid renewal before it, the one the customer was actually using, and the refund button vanished
     * from a service they had paid for. A row refunded before that stamp existed cannot be told
     * apart, and counts, which keeps the old answer — no second refund — for history.
     *
     * A zero-amount admin renewal is not a payment and does not count.
     */
    public static function payingRenewal(Account $account): ?Order
    {
        $origin = $account->order;
        $bought = $origin !== null && (int) $origin->amount > 0;

        $renewals = Order::where('tenant_id', $account->tenant_id)
            ->where('type', 'renew')
            ->where('meta->account_id', (int) $account->id)
            ->where('amount', '>', 0)
            ->where(fn ($q) => $q->whereIn('status', ['paid', 'provisioning', 'active'])
                ->orWhere(fn ($q) => JsonFlag::isNotTrue($q->where('status', 'refunded'), 'meta->refunded_unapplied')))
            ->latest('id');

        if (! $bought) {
            return $renewals->first();
        }

        // Only a renewal the service really ran on: one still in the queue has not replaced the bought period yet. A
        // refunded one answers too, exactly as above — else refunding the renewal made the SALE refundable again, and
        // the month already used was paid back on top of it.
        return $renewals->limit(20)->get()->first(fn (Order $r): bool => $r->status === 'refunded' || self::applied($r));
    }

    /**
     * The service this order's refund ends: the one it BUILT, or — for the renewal payingRenewal()
     * names — the one it renewed.
     *
     * settleService() used to find a service only by the order that built it, and a renewal built
     * nothing, so refunding the renewal of a once-free service returned the money and left the
     * service running. Refunding any other renewal changes nothing about the service, as before.
     */
    public function serviceOf(Order $order): ?Account
    {
        $built = Account::where('order_id', $order->id)->with('panel')->first();
        if ($built !== null) {
            // The sale of a service that has since been renewed: its period is over and somebody else's money — the
            // renewal's — is keeping the service on. Giving this sale back must not switch that off.
            return self::renewedBy($order, $built) === null ? $built : null;
        }

        $id = (int) ($order->meta['account_id'] ?? 0);
        if ($order->type !== 'renew' || $id <= 0) {
            return null;
        }

        $account = Account::where('tenant_id', $order->tenant_id)->with('panel')->find($id);

        return $account !== null && self::payingRenewal($account)?->is($order) ? $account : null;
    }

    /**
     * The paid renewal this BOUGHT service runs on instead of on this order, or null while the order is what pays for it
     * — also once that renewal is refunded: nothing else keeps the service on then, so an operator who refunds the sale
     * by its code ends the service with it.
     */
    public static function renewedBy(Order $order, ?Account $account = null): ?Order
    {
        $account ??= Account::where('order_id', $order->id)->first();

        $renewal = $account !== null && (int) $order->amount > 0 ? self::payingRenewal($account) : null;

        return $renewal?->status === 'refunded' ? null : $renewal;
    }

    /**
     * Money back → service off. Disabled by default, deleted when asked.
     *
     * The panel call is best-effort; the LOCAL state change is not — and the order of those two
     * statements is the whole point. Both used to sit inside the try, after the panel call, so a
     * panel that threw skipped them while the order was marked refunded anyway. A panel delete
     * throws for an account already gone from the panel (four of the eight adapters do), which is the
     * ordinary case when an admin has tidied up by hand: the customer then had their money back AND
     * kept the row in «سرویس‌های من», while the seller was told the service was deleted.
     *
     * Best-effort is not the same as silent, though. What the panel did comes back as the `state`,
     * and the screens say it: a refused call used to be swallowed here while the operator read
     * «حذف شد» about a client still serving on the panel.
     *
     * @return array{state: string, external_id: string, name: string, deleted: bool}|null null: no service
     */
    private function settleService(Order $order, ?Account $account, bool $deleteService, ?int $actorTelegramId = null): ?array
    {
        if (! $account) {
            return null;
        }

        $state = $this->settleOnPanel($account, $deleteService);
        $settled = ['state' => $state, 'external_id' => (string) $account->external_id, 'name' => $account->displayName(), 'deleted' => $deleteService];

        if ($deleteService) {
            // Its own entry beside `order.refunded`, so a search for what happened to THIS service
            // finds it — the refund entry is keyed on the order.
            MoneyInFlight::recordDeletion($account, 'refund', $actorTelegramId, 'order #'.$order->id.' refunded with its service', [
                'panel' => $state,
            ]);
            $account->delete();
        } else {
            $account->update(['status' => 'disabled']);
        }

        return $settled;
    }

    /**
     * The panel half of settleService(), and which of the outcomes it was.
     *
     * Deleted only what the bot built there — see Account::builtByBot(). An account that was on the
     * seller's own panel before the bot knew about it («➕ افزودن سرویس قبلی», a migrated shop) is not
     * the bot's to remove. It used to be left exactly as it was, which on a refund means ON: the
     * customer had the money back and the panel user kept serving the days the refunded renewal had
     * put on it. Disabling is the answer for those — it is reversible, it is what the refund is FOR
     * (the customer stops having a working service), and it takes nothing from the seller's panel
     * that they cannot switch back on.
     */
    private function settleOnPanel(Account $account, bool $deleteService): string
    {
        if (! $account->panel) {
            return self::SERVICE_LOCAL;
        }

        $delete = $deleteService && $account->builtByBot();

        try {
            if ($delete) {
                $account->deleteOnPanel();

                return self::SERVICE_DELETED;
            }

            app(PanelAdapterFactory::class)->make($account->panel)->setEnabled((string) $account->external_id, false);

            return $deleteService ? self::SERVICE_ADOPTED : self::SERVICE_DISABLED;
        } catch (Throwable $e) {
            report($e);
            if ($delete) {
                PanelLeftovers::remember($account, 'refund', $e);
            }

            return $delete ? self::SERVICE_DELETE_FAILED : self::SERVICE_DISABLE_FAILED;
        }
    }

    /**
     * An add-on's refund: what it added, taken back off the service.
     *
     * The refund used to return the money — and on a reseller's sub-bot the reseller's wholesale too
     * (3457600) — while the volume, days or users stayed on the service, and the screen said
     * «سرویس غیرفعال گردید» about a service nobody had touched. The customer kept both.
     *
     * Taken back with the same ABSOLUTE writes the operator's own «📊 تغییر حجم» / «⏳ تغییر زمان» /
     * «👥 تعداد کاربر» make, computed from the local row: the panel is told the new ceiling, the new
     * date, the new limit — never «minus ten», which a retry would apply twice. Floored where those
     * floors are (MIN_CAP_GB, now(), one user), so a customer who already used the gigabytes ends
     * over their limit rather than on an unlimited account.
     *
     * Only when the add-on reached the panel (applied()). A `paid` add-on whose job has not run
     * never will — the job stops at «refunded» — and taking it back would take what was never given.
     *
     * @param  array{kind: string, amount: int|float}  $addOn
     * @return array{state: string, external_id: string, name: string, added: string}
     */
    private function revokeAddOn(Order $order, array $addOn, bool $applied): array
    {
        $account = Account::acrossTenants()->where('tenant_id', $order->tenant_id)
            ->with('panel')->find((int) ($order->meta['account_id'] ?? 0));
        $done = ['external_id' => (string) ($account?->external_id ?? ''), 'name' => $account?->displayName() ?? '', 'added' => self::addOnLabel($addOn)];

        if (! $applied) {
            return ['state' => self::ADDON_UNAPPLIED] + $done;
        }
        if (! $account || ! $account->isPanelBacked()) {
            return ['state' => self::ADDON_NOTHING] + $done;
        }

        $provisioning = app(ProvisioningService::class);
        try {
            $changed = match ($addOn['kind']) {
                // Null for an unlimited service: the add left it unlimited (every adapter does), so
                // there is no ceiling to lower and nothing was handed out to take back.
                'gb' => $provisioning->adjustVolume($account, -(float) $addOn['amount']),
                // Null for a service with no end date: addTime() left that one as it was.
                'days' => $provisioning->adjustDays($account, -(int) $addOn['amount']),
                'users' => (int) ($account->ip_limit ?? 0) > 0
                    ? $provisioning->setIpLimit($account, max(1, (int) $account->ip_limit - (int) $addOn['amount']))
                    : null,
                default => null,
            };
        } catch (Throwable $e) {
            report($e);

            return ['state' => self::ADDON_FAILED] + $done;
        }

        return ['state' => $changed !== null ? self::ADDON_REVOKED : self::ADDON_NOTHING] + $done;
    }

    /** «۱۰ گیگ حجم», «۷ روز», «۲ کاربر» — what an add-on added, in the words the screens use. */
    private static function addOnLabel(array $addOn): string
    {
        return match ($addOn['kind']) {
            'gb' => Num::persian(Ui::gb((float) $addOn['amount'])).' گیگ حجم',
            'days' => Num::persian((string) (int) $addOn['amount']).' روز',
            default => Num::persian((string) (int) $addOn['amount']).' کاربر',
        };
    }

    /**
     * What the refund did to the service, for the operator — the clause after «… افزوده شد و».
     *
     * One wording for every screen that refunds, so the sentence follows what HAPPENED (the outcome's
     * `service`) rather than what the button asked for. The parts the operator must act on are not
     * here; they are operatorNotes().
     *
     * @param  array{service?: ?array}  $outcome
     */
    public static function serviceNote(array $outcome): string
    {
        $s = $outcome['service'] ?? null;
        if ($s === null) {
            return 'سرویسی تغییر نکرد';
        }

        return match ($s['state']) {
            self::SERVICE_DELETED => 'سرویس حذف شد',
            self::SERVICE_DISABLED => 'سرویس غیرفعال گردید',
            self::SERVICE_ADOPTED => 'سرویس از ربات حذف شد و روی پنل غیرفعال شد',
            self::SERVICE_LOCAL => ($s['deleted'] ?? false) ? 'سرویس حذف شد' : 'سرویس غیرفعال گردید',
            self::SERVICE_DELETE_FAILED => 'سرویس از ربات حذف شد',
            self::SERVICE_DISABLE_FAILED => 'سرویس در ربات غیرفعال شد',
            self::ADDON_REVOKED => $s['added'].' افزوده‌شده از سرویس «'.$s['name'].'» پس گرفته شد',
            self::ADDON_UNAPPLIED => $s['added'].' هنوز روی سرویس اعمال نشده بود و دیگر اعمال نمی‌شود',
            self::ADDON_FAILED => 'پس‌گرفتن '.$s['added'].' از سرویس انجام نشد',
            default => 'روی سرویس چیزی برای پس‌گرفتن نبود (سرویس حذف شده یا محدودیتی برای کم‌کردن ندارد)',
        };
    }

    /**
     * The same, for the customer — the clause after «… بازگردانده شد», or '' when there is nothing
     * about their service to tell them.
     *
     * @param  array{service?: ?array}  $outcome
     */
    public static function customerServiceNote(array $outcome): string
    {
        $s = $outcome['service'] ?? null;
        if ($s === null) {
            return '';
        }

        return match ($s['state']) {
            self::SERVICE_DELETED, self::SERVICE_ADOPTED, self::SERVICE_DELETE_FAILED => ' و سرویس شما حذف شد',
            self::SERVICE_LOCAL => ($s['deleted'] ?? false) ? ' و سرویس شما حذف شد' : ' و سرویس غیرفعال گردید',
            self::SERVICE_DISABLED, self::SERVICE_DISABLE_FAILED => ' و سرویس غیرفعال گردید',
            self::ADDON_REVOKED => ' و '.$s['added'].' افزوده‌شده از سرویس «'.$s['name'].'» پس گرفته شد',
            // Owed, not done: the operator is told to take it back by hand.
            self::ADDON_FAILED => ' و '.$s['added'].' افزوده‌شده از سرویس «'.$s['name'].'» پس گرفته می‌شود',
            self::ADDON_UNAPPLIED => ' و '.$s['added'].' روی سرویس اعمال نمی‌شود',
            default => '',
        };
    }

    /**
     * What the operator has to know or do after the refund — '' when the panel did as asked.
     *
     * The shape AdminServiceScreen::destroy() has always used for a plain delete: say that the panel
     * did not confirm it, name the client so it can be found there, and say what to do by hand.
     * Takes the problems of one refund or of many (a product deleted with refunds), and stops listing
     * after ten — the count is the message by then.
     *
     * @param  list<array{state: string, external_id: string, added?: string}>  $problems
     */
    public static function operatorNotes(array $problems): string
    {
        if ($problems === []) {
            return '';
        }

        $lines = [];
        foreach (array_slice($problems, 0, 10) as $p) {
            $who = '«'.$p['external_id'].'»';
            $lines[] = match ($p['state']) {
                self::SERVICE_ADOPTED => "ℹ️ کاربر {$who} را ربات نساخته بود (سرویس واردشده یا منتقل‌شده)، پس از پنل شما حذف نشد و فقط روی پنل غیرفعال شد.",
                self::SERVICE_DELETE_FAILED => "⚠️ پنل حذف کاربر {$who} را تأیید نکرد (در دسترس نبود یا خطا داد). اگر هنوز روی پنل هست، آن را دستی حذف کنید.",
                self::SERVICE_DISABLE_FAILED => "⚠️ پنل غیرفعال‌سازی کاربر {$who} را تأیید نکرد (در دسترس نبود یا خطا داد). آن را دستی روی پنل غیرفعال کنید.",
                self::ADDON_FAILED => '⚠️ پنل پس‌گرفتن '.($p['added'] ?? 'افزودنی')." از کاربر {$who} را نپذیرفت؛ آن را دستی روی پنل کم کنید.",
                default => '',
            };
        }
        if (count($problems) > 10) {
            $lines[] = '… و '.Num::persian((string) (count($problems) - 10)).' مورد دیگر — جزئیات در «📜 رویدادها».';
        }

        return "\n\n".implode("\n", array_filter($lines));
    }
}
