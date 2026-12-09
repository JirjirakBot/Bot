<?php

namespace App\Support;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Concerns\TenantScope;
use App\Models\Order;
use App\Models\Panel;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Is money for this service still on its way?» — the one rule every account delete asks first.
 *
 * ── The case that made it ───────────────────────────────────────────────────────────────────
 *
 * A customer placed a renewal for 45,000 تومان by card at 15:46 and sent the receipt. By 16:13, when
 * an admin approved it, the service row was gone. The renewal then failed «account not found» on
 * every attempt and the money went back six hours later — and nothing anywhere recorded who had
 * deleted the service. Seven paths delete an account and not one of them asked whether an order was
 * still pointed at it.
 *
 * ── What counts ─────────────────────────────────────────────────────────────────────────────
 *
 * An order that targets an EXISTING service carries `meta.account_id` (renew, extra volume, extra
 * time, extra users, a location move, the trial extensions, the referral top-ups). It holds money
 * for that service while it is:
 *
 *  · `pending` with a pending payment that carries a receipt — the customer has transferred the
 *    money and a human has not looked yet. A pending order WITHOUT a receipt is only an invoice
 *    nobody paid, and blocking a delete on it would lock a service behind every abandoned tap on
 *    «تمدید»;
 *  · `paid` / `provisioning` — the money is taken and the change is being made;
 *  · `failed`, not refunded, with an amount — the money is still held and «🔄 تلاش مجدد» needs the
 *    service to still exist.
 *
 * Each arm is bounded in time, so a stuck row from months ago cannot pin a service for ever.
 */
final class MoneyInFlight
{
    /** How far back a receipt-bearing, paid or provisioning order still counts. */
    public const OPEN_WINDOW_DAYS = 30;

    /** How far back an unrefunded failure still counts — the window an admin retries or refunds in. */
    public const FAILED_WINDOW_DAYS = 7;

    /** How long a hybrid's rail, opened and not yet paid, counts as being paid — see walletPromise(). */
    public const HYBRID_PAYING_MINUTES = 60;

    /** How long an approved hybrid top-up waits for its order to settle before the promise lapses. */
    public const HYBRID_SETTLING_MINUTES = 15;

    /** The order holding money for this service, or null when nothing is in flight. */
    public static function orderFor(Account $account): ?Order
    {
        return self::query([(int) $account->tenant_id])
            ->where('meta->account_id', (int) $account->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Every account id with money in flight, across the given shops — for the sweeps.
     *
     * Asked once up front and excluded in SQL rather than filtered per row: a purge page ordered by
     * id that skipped the same held account every run would starve everything behind it. The set is
     * small by construction — it is the orders being worked on right now.
     *
     * @param  iterable<int>  $tenantIds
     * @return list<int>
     */
    public static function accountIds(iterable $tenantIds): array
    {
        $ids = [];
        foreach ($tenantIds as $id) {
            $ids[] = (int) $id;
        }
        if ($ids === []) {
            return [];
        }

        $out = [];
        self::query($ids)->select(['id', 'meta'])->lazyById(500)->each(function (Order $order) use (&$out): void {
            $accountId = (int) ($order->meta['account_id'] ?? 0);
            if ($accountId > 0) {
                $out[$accountId] = $accountId;
            }
        });

        return array_values($out);
    }

    /**
     * The order a «🧩 پرداخت ترکیبی» has promised this customer's wallet to, while the other half is
     * on its way — or null.
     *
     * A hybrid checkout pays an order from the wallet PLUS a top-up for the rest, and the wallet half
     * moves only once that top-up is approved (OrderService::settleHybrid). Until then the balance
     * looks like spare credit and is not: take it — the admin's «🗑 صفر کردن کیف پول» — and the
     * approval lands a top-up that no longer covers the order, so a customer who paid exactly what they
     * were asked is told to pay again.
     *
     * «On its way» is the customer having sent money — a receipt or a TXID waiting for review, as
     * query() reads it — or having opened a rail for it within the last hour: at a gateway right now,
     * or about to send the receipt. A hybrid tapped and abandoned days ago promises nothing.
     *
     * It also covers the seconds after the top-up is approved. The approval credits the wallet and
     * marks the top-up done, and only THEN — after the customer's and the admins' Telegram notices —
     * settles the order (OrderService::markPaid → settleHybrid). A zero in that gap would take the old
     * balance and the fresh top-up together. So an approved hybrid top-up whose order is still pending
     * keeps the promise for a quarter of an hour; a settlement that failed leaves the order pending
     * and the promise then lapses.
     */
    public static function walletPromise(BotUser $user): ?Order
    {
        $paying = now()->subMinutes(self::HYBRID_PAYING_MINUTES);
        $settling = now()->subMinutes(self::HYBRID_SETTLING_MINUTES);

        $topups = Order::acrossTenants()
            ->where('tenant_id', $user->tenant_id)
            ->where('bot_user_id', $user->id)
            ->whereNotNull('meta->then_pay_order')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', 'pending')
                    ->where('created_at', '>', now()->subDays(self::OPEN_WINDOW_DAYS))
                    ->whereHas('payments', fn ($p) => $p->withoutGlobalScope(TenantScope::class)->where(fn ($q) => $q
                        ->awaitingReview()
                        ->orWhere(fn ($q) => $q->where('status', 'pending')->where('created_at', '>', $paying)))))
                ->orWhere(fn ($q) => $q->whereIn('status', ['paid', 'active'])->where('updated_at', '>', $settling)))
            ->orderByDesc('id')
            ->get(['id', 'meta']);

        foreach ($topups as $topup) {
            $order = Order::acrossTenants()
                ->where('tenant_id', $user->tenant_id)
                ->where('bot_user_id', $user->id)
                ->whereKey((int) $topup->meta['then_pay_order'])
                ->where('status', 'pending')
                ->first();
            if ($order) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Does this order change a service that no longer exists?
     *
     * Asked on the receipt a reviewer is about to approve, because approving it confirms money for a
     * change that can only fail: provisioning looks the service up by `meta.account_id` and throws
     * «account not found» on every attempt.
     */
    public static function targetGone(?Order $order): bool
    {
        $accountId = (int) ($order?->meta['account_id'] ?? 0);
        if ($accountId <= 0 || ($order->meta['wallet_topup'] ?? false)) {
            return false;
        }

        // Across tenants, because provisioning's own lookup is unscoped: the question is «will the
        // job find it», and that is what this answers.
        return ! Account::acrossTenants()->whereKey($accountId)->exists();
    }

    /** «تمدید» / «افزایش حجم» … — what the order does to the service, for the sentences below. */
    public static function kindLabel(Order $order): string
    {
        $meta = $order->meta ?? [];

        return match (true) {
            $order->type === 'renew' => 'تمدید',
            $order->type === 'migrate' || (bool) ($meta['migrate'] ?? false) => 'تغییر لوکیشن',
            (bool) ($meta['add_gb'] ?? false) => 'افزایش حجم',
            (bool) ($meta['add_days'] ?? false) => 'افزایش زمان',
            (bool) ($meta['add_users'] ?? false) => 'افزایش کاربر',
            default => 'سفارش',
        };
    }

    /** Where the order stands, in the customer's and the admin's words. */
    public static function stateLabel(Order $order): string
    {
        return match ($order->status) {
            'pending' => 'رسید پرداخت در انتظار بررسی است',
            'paid', 'provisioning' => 'پرداخت شده و در حال انجام است',
            'failed' => 'پرداخت شده ولی انجام نشده و هنوز بازپرداخت نشده',
            default => 'در جریان است',
        };
    }

    /** One line naming the order: «تمدید ۴۵,۰۰۰ تومان (کد پیگیری …) — رسید پرداخت در انتظار بررسی است». */
    public static function describe(Order $order): string
    {
        $amount = (int) $order->amount > 0 ? ' '.Ui::toman((int) $order->amount) : '';
        $tracking = $order->tracking_number ? ' (کد پیگیری '.$order->tracking_number.')' : '';

        return self::kindLabel($order).$amount.$tracking.' — '.self::stateLabel($order);
    }

    /** What a customer is told when their delete is refused. */
    public static function customerRefusal(Order $order): string
    {
        return "⏳ این سرویس فعلاً قابل حذف نیست.\n\n"
            .'برای آن یک '.self::describe($order).".\n"
            ."تا تکلیف این پرداخت روشن نشود، حذف سرویس باعث از دست رفتن آن می‌شود.\n\n"
            .'اگر می‌خواهید سفارش لغو شود یا سؤالی دارید، از «🎧 پشتیبانی» به ما بگویید.';
    }

    /** The same refusal in one sentence, for the mini app's toast. */
    public static function shortRefusal(Order $order): string
    {
        return '⏳ برای این سرویس یک '.self::describe($order).'؛ تا تکلیف آن روشن نشود قابل حذف نیست. '
            .'اگر سؤالی دارید از پشتیبانی بپرسید.';
    }

    /**
     * What a customer is told when a location change is refused because money is still on its way
     * for the service — a move already being built, a renewal paid and not yet applied. A move swaps
     * the panel account underneath that order, so the two must not run on top of each other.
     */
    public static function moveRefusal(Order $order): string
    {
        return '⏳ برای این سرویس یک '.self::describe($order).'؛ تا تکلیف آن روشن نشود لوکیشن سرویس عوض نمی‌شود. '
            .'چند دقیقهٔ دیگر دوباره امتحان کنید یا از پشتیبانی بپرسید.';
    }

    /**
     * Record an account delete in the audit log — every path, so «who deleted it?» has an answer.
     *
     * `$by` names the kind of actor ('customer', 'customer:miniapp', 'admin', 'admin:panel', 'platform:panel',
     * 'reseller:api', 'system:purge', 'system:cleanup-trials', 'refund'); `$actorTelegramId` is the person
     * when there is one (an admin-console operator has no Telegram id: `user_id` in `$extra` names them). Written BEFORE the row goes, so the snapshot still has everything the question needs.
     *
     * The link (and the bot's own `sub_token`) is kept too: a deleted service's link is otherwise
     * recorded nowhere, and it is what a customer pastes when it stops working.
     *
     * `$action` stays `service.deleted` everywhere except the admin card, which has written
     * `service.deleted_by_admin` since before this existed and keeps it so its history reads on.
     *
     * @param  array<string, mixed>  $extra
     */
    public static function recordDeletion(
        Account $account,
        string $by,
        ?int $actorTelegramId,
        string $reason,
        array $extra = [],
        string $action = 'service.deleted',
    ): void {
        AuditLog::record((int) $account->tenant_id, $action, $actorTelegramId, $account, self::deletionChanges($account, $by, $reason, $extra));
    }

    /**
     * recordDeletion() for a whole batch of accounts, as one INSERT per few hundred rows — for a panel
     * deleted with its services (PanelTeardown::forceRun), where a row each meant a round trip each.
     *
     * Unlike record(), this THROWS: it runs in the same transaction as the delete it documents, and a
     * delete that could not leave its trail must not happen.
     *
     * @param  iterable<Account>  $accounts
     * @param  array<string, mixed>  $extra
     */
    public static function recordDeletions(iterable $accounts, string $by, ?int $actorTelegramId, string $reason, array $extra = []): void
    {
        $now = now();
        $rows = [];
        foreach ($accounts as $account) {
            $rows[] = [
                'tenant_id' => (int) $account->tenant_id,
                'actor_type' => $actorTelegramId ? 'telegram' : null,
                'actor_id' => $actorTelegramId,
                'action' => 'service.deleted',
                'subject_type' => $account::class,
                'subject_id' => $account->getKey(),
                'changes' => json_encode(self::deletionChanges($account, $by, $reason, $extra)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            AuditLog::insert($chunk);
        }
    }

    /**
     * What a deletion's audit row records.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function deletionChanges(Account $account, string $by, string $reason, array $extra): array
    {
        return array_merge([
            'by' => $by,
            'reason' => $reason,
            'external_id' => $account->external_id,
            'bot_user_id' => $account->bot_user_id,
            'order_id' => $account->order_id,
            'panel_id' => $account->panel_id,
            'status' => $account->status,
            'expires_at' => $account->expires_at?->toIso8601String(),
            // The link, so a customer's «this link gives 404» can still be traced to whose it was
            // after the row is gone — see LinkTrace::deletion().
            'subscription_url' => $account->subscription_url,
        ] + array_filter(['sub_token' => $account->sub_token]), $extra);
    }

    /** @param list<int> $tenantIds */
    private static function query(array $tenantIds): Builder
    {
        return self::holdingMoney(Order::acrossTenants()->whereIn('tenant_id', $tenantIds)->whereNotNull('meta->account_id'));
    }

    /**
     * The three arms above, on any query of orders.
     *
     * The receipt arm reads payments with their tenant scope OFF: the orders are already confined to
     * the tenants asked about, and inside a shop's context the scope would hide a reseller sub-bot's
     * payment — so its customer's receipt, waiting for the very review that would fail once the
     * service is gone, was never counted.
     */
    private static function holdingMoney(Builder $orders): Builder
    {
        $open = now()->subDays(self::OPEN_WINDOW_DAYS);
        $failed = now()->subDays(self::FAILED_WINDOW_DAYS);

        return $orders->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereIn('status', ['paid', 'provisioning'])->where('updated_at', '>', $open))
            ->orWhere(fn ($q) => $q->where('status', 'pending')
                ->where('created_at', '>', $open)
                ->whereHas('payments', fn ($p) => $p->withoutGlobalScope(TenantScope::class)->awaitingReview()))
            ->orWhere(fn ($q) => $q->where('status', 'failed')
                ->where('amount', '>', 0)
                ->where('updated_at', '>', $failed)
                ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->refunded'))));
    }
}
