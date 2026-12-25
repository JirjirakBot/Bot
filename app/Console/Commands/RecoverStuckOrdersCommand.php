<?php

namespace App\Console\Commands;

use App\Jobs\DeliverReceiptForReviewJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\PaymentManager;
use App\Services\Migration\SourceDetector;
use App\Services\OrderService;
use App\Services\PaymentReviewService;
use App\Support\AdminNotifier;
use App\Support\Jalali;
use App\Support\JsonFlag;
use App\Support\NoticeAction;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Rescue orders that were PAID but never became a service.
 *
 * markPaid() flips an order pending → paid atomically and only then dispatches provisioning. That
 * flip is also the idempotency guard, so anything that goes wrong after it is permanent: if the
 * dispatch never lands — Redis unreachable for that instant, the process killed between the two,
 * the queue flushed by a deploy or a `down -v` — the order sits at `paid` forever. Nothing retried
 * it, nothing swept it, and nobody was told. The customer has paid and is waiting.
 *
 * `provisioning` is the same story one step later: the job sets that status before calling the
 * panel, so a worker killed mid-call (OOM, container restart) leaves it there. Redis normally
 * re-delivers, but only after retry_after — and not at all if the queue was cleared.
 *
 * Re-dispatching is safe: provisioning keys its account on `order_id` via updateOrCreate, so a
 * second run adopts the existing account rather than building a duplicate.
 *
 * Orders that legitimately have no account of their own are skipped: a gift mints a claimable link,
 * a family parent spawns children, a wallet top-up only moves money.
 */
class RecoverStuckOrdersCommand extends Command
{
    /** How many automatic retries a transient failure gets before it becomes a human's problem. */
    private const TRANSIENT_MAX_RETRIES = 6;

    /** The first gap between automatic retries; it doubles each time. */
    private const TRANSIENT_BASE_MINUTES = 10;

    protected $signature = 'bot:recover-orders
        {--minutes=30 : How long an order may sit paid/provisioning before it counts as stuck}
        {--limit=200 : Max orders to examine per run}
        {--attempts=3 : Re-dispatches before escalating to the admins instead}';

    protected $description = 'Re-dispatch or escalate paid orders that never became a service';

    public function handle(): int
    {
        $cutoff = now()->subMinutes(max(1, (int) $this->option('minutes')));
        $maxAttempts = max(1, (int) $this->option('attempts'));

        // The exclusions are SQL, not a PHP filter over the page, and that distinction is the whole
        // difference between this sweep working and it silently doing nothing.
        //
        // An order that is `paid` for ever by design (a wallet top-up never becomes a service of its
        // own) filtered in PHP would still occupy the `--limit` page, and `orderBy('id')` hands the
        // page to the OLDEST rows: once a shop had accumulated `limit` of them, every run fetched the
        // same permanent residents, discarded all of them, and swept nothing.
        $stuck = Order::with('tenant')
            ->forActiveTenant()
            ->whereIn('status', ['paid', 'provisioning'])
            ->where('updated_at', '<', $cutoff)
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->wallet_topup'))
            // An order already escalated to a human is theirs now, and it stays `paid`/`provisioning`
            // for ever — so left in the query it was a permanent resident of the page, exactly the
            // gift-order failure described above, arriving one escalation at a time.
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->recovery_alerted'))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get()
            // An order imported from another bot is HISTORY. Its service — if it ever had one —
            // already exists on a panel this bot did not build it on, and it carries no plan to
            // rebuild from. Sweeping one dispatches provisioning that can only fail, and alerts
            // the seller about a sale somebody made years ago in a different shop. Left in PHP
            // because the importer writes a status this query never selects, so it is a backstop
            // rather than a filter with a page to defend.
            ->filter(fn (Order $o) => ! $this->imported($o));

        $redispatched = 0;
        $completed = 0;
        $escalated = 0;

        foreach ($stuck as $order) {
            // The account exists, so provisioning DID succeed and only the status write was lost.
            // Nothing to rebuild — just tell the truth about the order.
            if (Account::where('order_id', $order->id)->exists()) {
                $order->update(['status' => 'active']);
                $completed++;

                continue;
            }

            // A renewal sent to a supplier: whatever the worker left behind (a claim with no answer),
            // the only thing to do with it is READ the supplier's account — never re-dispatch, never
            // the generic «paid but never provisioned» alert. recheck() closes it, or holds it and
            // tells the admins what it is, with the buttons that settle it.

            $attempts = (int) ($order->meta['recovery_attempts'] ?? 0);

            // The Account check above is the «did provisioning already succeed?» test, and it only
            // works for a NEW purchase — that is the only kind whose account is keyed on this
            // order. A renewal, a node change and the add-volume/add-time/add-capacity top-ups all
            // mutate a service that belongs to an EARLIER order, so no row here ever proves they
            // ran. Re-dispatching one that did run is not a no-op: renew() re-anchors on the
            // account's current expiry, so an additive renewal sells a second month for free, and
            // addTraffic() hands the gigabytes out again.
            //
            // `provisioning` is precisely the status where that is possible (the job started; it
            // may have finished the panel calls and died before the status write), so those go to a
            // human instead. `paid` still auto-recovers: there the job never ran at all, which is
            // the case this sweep exists for.
            if ($order->status === 'provisioning' && $this->mutatesExistingService($order)) {
                if (! ($order->meta['recovery_alerted'] ?? false)) {
                    $this->escalate($order, $attempts);
                    $order->stampMeta(['recovery_alerted' => true]);
                    $escalated++;
                }

                continue;
            }

            if ($attempts >= $maxAttempts) {
                if (! ($order->meta['recovery_alerted'] ?? false)) {
                    $this->escalate($order, $attempts);
                    $order->stampMeta(['recovery_alerted' => true]);
                    $escalated++;
                }

                continue;
            }

            $order->stampMeta([
                'recovery_attempts' => $attempts + 1,
                'recovery_last_at' => now()->toIso8601String(),
            ]);
            // markPaid is a no-op for fulfilment on an already-paid row, but it retries the
            // wholesale debit when chargeResellerCredit threw after the pending→paid CAS.
            // Dispatching the job alone used to provision for free in that hole. If the charge
            // still throws, do not provision — the next sweep retries.
            try {
                app(OrderService::class)->markPaid($order->fresh());
            } catch (Throwable $e) {
                report($e);

                continue;
            }
            ProvisionAccountJob::dispatch($order->id);
            $redispatched++;
        }

        $settled = $this->settleConfirmedPending();
        $retried = $this->retryTransientFailures();
        $undelivered = $this->redeliverReceipts();
        $reconciled = $this->reconcileOnlinePayments();

        $this->info("Stuck orders — re-dispatched {$redispatched}, completed {$completed}, escalated {$escalated}"
            .($settled ? ", settled {$settled} confirmed-but-pending" : '')
            .($retried ? ", retried {$retried} transient failures" : '')
            .($undelivered ? ", re-sent {$undelivered} receipts" : '')
            .($reconciled ? ", reconciled {$reconciled} online payments" : '').'.');

        return self::SUCCESS;
    }

    /**
     * A CONFIRMED payment whose order is still `pending` — top-ups included.
     *
     * approve() commits the confirmation and only then runs markPaid(); a throw there (a lock timeout
     * crediting a wallet, a worker killed by a deploy) left a paid customer on a pending order that the
     * sweep above never selects, the purge skips, and a second admin tap answers «قبلاً بررسی شده».
     * markPaid() claims `pending` atomically, so running it again is safe. Recent only, like the
     * transient retries: a months-old one may have been settled by hand long ago.
     */
    private function settleConfirmedPending(): int
    {
        $payments = Payment::with(['order', 'tenant'])
            ->forActiveTenant()
            ->where('status', 'confirmed')
            ->where('confirmed_at', '<', now()->subMinutes(10))
            ->where('confirmed_at', '>', now()->subDay())
            ->whereHas('order', fn ($q) => $q->where('status', 'pending'))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $settled = 0;
        foreach ($payments as $payment) {
            try {
                TenantContext::for($payment->tenant, fn () => app(OrderService::class)->markPaid($payment->order));
                Log::warning('bot:recover-orders settled a confirmed payment left on a pending order', [
                    'tenant_id' => $payment->tenant_id, 'payment_id' => $payment->id, 'order_id' => $payment->order_id,
                ]);
                $settled++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $settled;
    }

    /**
     * Keep trying a FAILED order whose cause reads as temporary, instead of waiting for a tap.
     *
     * ── Why «failed» needed its own sweep ───────────────────────────────────────────────────
     *
     * The sweep above rescues orders stuck at paid/provisioning — the ones whose job never ran. An
     * order that ran and FAILED is a different case and was handled entirely by hand: the admin gets
     * «⚠️ خطا در ساخت سرویس» with a «🔄 تلاش مجدد» button, and nothing happens until somebody taps it.
     *
     * For a panel that timed out at 3am that is the wrong shape. The three job retries are spent ten
     * seconds apart — all inside the same outage — and then the order simply waits for a human. And
     * the alert usually reaches the seller as a FORWARD, which Telegram strips the buttons off, so
     * the retry the message talks about is not even there to tap.
     *
     * ── Why not simply retry everything, forever ────────────────────────────────────────────
     *
     * «Retry until it works» is right for an outage and wrong for everything else. A panel with no
     * inbound configured, a rejected token, a plan pointing at a deleted group — these fail
     * identically every time, and retrying them on a schedule turns one honest alert into a
     * permanent background load and an admin who stops reading the alerts. So only causes that read
     * as TRANSIENT are picked up, the gap widens with each attempt, and after the last one it
     * escalates once and stops.
     */
    private function retryTransientFailures(): int
    {
        // The flags that can be asked in SQL are asked there, and the rest of the day's failures are
        // walked in chunks rather than read as one `--limit` page. A failure that is not transient —
        // a rejected token, a deleted group — stays `failed` for its whole 24-hour window, and as one
        // page ordered by id enough of those left no room for the outage this exists to ride out.
        // The cap is on what is RE-DISPATCHED, not on what is looked at.
        $orders = Order::with('tenant')
            ->forActiveTenant()
            ->where('status', 'failed')
            // Recent only. Resurrecting a months-old failure would build a service for somebody who
            // was refunded, complained, and moved on long ago.
            ->where('updated_at', '>', now()->subDay())
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->refunded'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->wallet_topup'))
            // Not a free test: its failure handed the test back (ProvisionAccountJob::resetTrial) and
            // told the customer to take it again from the menu. Rebuilding THIS order as well gave
            // them two — one of them counted nowhere.
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->trial'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->transient_alerted'))
            ->lazyById(200)
            ->filter(fn (Order $o) => ! $this->imported($o)
                && ! Account::where('order_id', $o->id)->exists()
                // Same reason as the guard in handle(): re-running a renewal or a top-up is not a
                // no-op, and «failed» does not mean nothing landed — extend() can have succeeded
                // and the traffic reset thrown right after it. These keep their «🔄 تلاش مجدد»
                // alert, where a human decides; only a build-from-scratch order retries itself.
                && ! $this->mutatesExistingService($o)
                && self::looksTransient((string) ($o->meta['error'] ?? ''))
                && $this->dueForRetry($o));

        $retried = 0;
        $cap = max(1, (int) $this->option('limit'));

        foreach ($orders as $order) {
            if ($retried >= $cap) {
                break;
            }
            $attempts = (int) ($order->meta['transient_retries'] ?? 0);

            if ($attempts >= self::TRANSIENT_MAX_RETRIES) {
                if (! ($order->meta['transient_alerted'] ?? false)) {
                    $this->escalate($order, $attempts);
                    $order->stampMeta(['transient_alerted' => true]);
                }

                continue;
            }

            $order->stampMeta([
                'transient_retries' => $attempts + 1,
                'transient_last_at' => now()->toIso8601String(),
            ]);
            ProvisionAccountJob::dispatch($order->id);
            $retried++;
        }

        return $retried;
    }

    /**
     * Has this order waited long enough for another go?
     *
     * The gap doubles — 10 minutes, then 20, 40, 80, 160, 320 — because an outage that is still
     * going after five hours is not going to be fixed by asking again in ten minutes, and every
     * pointless attempt is a request against a panel that is already unwell. Six attempts spread
     * over roughly ten hours covers an overnight outage, which is the case this exists for.
     */
    private function dueForRetry(Order $order): bool
    {
        $last = $order->meta['transient_last_at'] ?? null;

        if (! $last) {
            return true;
        }

        $attempts = max(1, (int) ($order->meta['transient_retries'] ?? 1));

        try {
            return CarbonImmutable::parse($last)
                ->addMinutes(self::TRANSIENT_BASE_MINUTES * (2 ** ($attempts - 1)))
                ->isPast();
        } catch (Throwable) {
            return true; // an unparseable stamp must not freeze the order out of retrying
        }
    }

    /**
     * Does this error read as «try again later» rather than «this will never work»?
     *
     * Matched on the message because that is all a failed order keeps — `meta.error` is the
     * adapter's own RuntimeException text, which carries the HTTP status and the panel's words.
     *
     * The list is deliberately short and specific. Anything unrecognised is treated as PERMANENT and
     * left for a human, which is the safe direction to be wrong in: a missed retry costs one admin
     * tap, while wrongly retrying a broken configuration costs a background loop nobody asked for.
     */
    private static function looksTransient(string $error): bool
    {
        $error = mb_strtolower($error);

        foreach (['timed out', 'timeout', 'curl error', 'connection', 'could not resolve',
            'network', 'unreachable', 'refused', 'reset by peer', 'http 502', 'http 503',
            'http 504', 'http 500', 'temporarily', 'try again'] as $needle) {
            if (str_contains($error, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Online payments whose CALLBACK never arrived.
     *
     * The gateway return is a browser redirect and the NowPayments confirmation is a webhook — both are
     * best-effort. On mobile the buyer routinely pays and then closes the tab or loses signal before
     * the redirect fires, and a webhook can be lost to an outage on either side. The money has moved
     * and this side knows nothing about it.
     *
     * That was not merely a missing notification: `bot:purge` deletes never-paid pending orders
     * after three days, taking their pending payments with them. A real payment whose callback was
     * lost therefore ended up with no order, no service and no record it ever existed.
     *
     * Asking the provider is the whole fix, and it is the same question the callback asks — verify()
     * is a pure query and PaymentReviewService::approve() is the only thing that records a
     * confirmation, so this net cannot drift away from the callback path.
     *
     * Deliberately CONFIRM-ONLY. A 'failed' verdict here would tell every buyer who idly opened a
     * gateway and walked away that their payment failed; the callback is the right place for that,
     * because the person was just looking at the screen. This exists to find money, not to close
     * abandoned checkouts.
     */
    private function reconcileOnlinePayments(): int
    {
        // Verified server-to-server, so a rail whose verify() needs the inbound request (a signed
        // NowPayments IPN, a customgw return token) is simply a no-op here rather than wrong.
        $pending = Payment::with('order')
            ->forActiveTenant()
            ->where('status', 'pending')
            ->whereIn('rail', ['gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'])
            // An order still waiting for its money — or one settled another way in the last two days: a buyer whose
            // gateway callback was lost pays again from the wallet, and the first payment is theirs to get back.
            ->where(fn ($q) => $q->whereHas('order', fn ($o) => $o->where('status', 'pending'))
                ->orWhere(fn ($w) => $w->where('created_at', '>', now()->subDays(2))
                    ->whereHas('order', fn ($o) => $o->whereNotIn('status', ['pending', 'canceled', 'cancelled']))))
            ->whereNull('payload->paid_on_settled_order')
            // The provider already answered «expired / cancelled / failed» — asking again for the rest
            // of the five days only burns its rate limit (the row stays pending for a late payment).
            ->whereNull('payload->dead_status')
            // Old enough that the callback has plainly not arrived, young enough that the provider
            // still knows the transaction. The upper bound sits beyond bot:purge's 3-day window so
            // nothing is deleted without having been asked about.
            ->where('created_at', '<', now()->subMinutes(10))
            ->where('created_at', '>', now()->subDays(5))
            // Taking turns. «The oldest 100 by id», stamping nothing, asked the same abandoned
            // invoices every ten minutes, and a real payment whose callback was lost waited behind
            // them for days. Never-asked first, newest first among those — a lost callback is almost
            // always a recent one — then whichever was asked longest ago.
            ->orderByRaw('last_verified_at IS NOT NULL')
            ->orderBy('last_verified_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $confirmed = 0;

        foreach ($pending as $payment) {
            try {
                if (! $payment->tenant) {
                    continue;
                }

                // Stamped before asking, so a gateway that throws still hands the turn on.
                // Straight to the table: an Eloquent save would move `updated_at` too, and that column
                // means «the payment changed», which being looked at is not.
                Payment::whereKey($payment->id)->toBase()->update(['last_verified_at' => now()]);
                $result = app(PaymentManager::class)->forRail($payment->rail)->verify($payment);

                if ($result->status === 'failed') {
                    $payment->stampDead((string) ($result->raw['status'] ?? ''));

                    continue;
                }

                // A short payment and money on an order settled another way land in the wallet here, exactly
                // as the callback would have put them.
                app(PaymentReviewService::class)->settleVerdict($payment, $result, $payment->rail, ['reconciled' => true]);
                $confirmed += (int) ($result->isConfirmed() && $payment->fresh()?->status === 'confirmed');
            } catch (Throwable $e) {
                // One tenant's broken gateway credentials must not stop the sweep for everyone else.
                report($e);
            }
        }

        return $confirmed;
    }

    /**
     * Receipts that were stored but never reached a reviewer.
     *
     * Delivery is queued with retries, but retries can still run out — a channel the bot was removed
     * from, a long outage on the route to Telegram. The payment then sits `pending` with a receipt
     * attached and nobody aware of it, which from the customer's side is indistinguishable from
     * being ignored. This is the net under that: anything still undelivered after a grace period
     * gets another attempt, because a paid customer waiting on a human is not something to lose.
     */
    private function redeliverReceipts(): int
    {
        // A shop that is suspended, or whose admins cannot be reached, never marks a receipt
        // delivered — so as «the oldest 100», stamping nothing, a hundred of those stopped every
        // other shop's receipts from being re-sent. Active shops only, and in turns.
        $stale = Payment::forActiveTenant()
            ->whereIn('rail', Payment::REVIEWED_RAILS)
            ->awaitingReview()
            ->whereNull('receipt_delivered_at')
            ->where('updated_at', '<', now()->subMinutes(15))
            ->where(fn ($q) => $q->whereNull('receipt_retried_at')->orWhere('receipt_retried_at', '<', now()->subMinutes(15)))
            ->orderByRaw('receipt_retried_at IS NOT NULL')
            ->orderBy('receipt_retried_at')
            ->orderBy('id')
            ->limit(100)
            ->get();

        foreach ($stale as $payment) {
            Payment::whereKey($payment->id)->toBase()->update(['receipt_retried_at' => now()]);
            DeliverReceiptForReviewJob::dispatch($payment->id);
        }

        return $stale->count();
    }

    /**
     * Does this order CHANGE a service that already exists, rather than build a new one?
     *
     * The distinction decides whether a re-dispatch is free. `provision()` keys its account on
     * `order_id` through updateOrCreate, so running it twice adopts the row it made the first time.
     * Everything here works on an account that belongs to an earlier order and applies a DELTA —
     * another period, more gigabytes, more days, more connections — so a second run charges nothing
     * and hands out the same goods again.
     */
    private function mutatesExistingService(Order $o): bool
    {
        return in_array((string) $o->type, ['renew', 'migrate'], true)
            || (bool) ($o->meta['add_gb'] ?? false)
            || (bool) ($o->meta['add_days'] ?? false)
            || (bool) ($o->meta['add_users'] ?? false);
    }

    /** Was this order carried in from another bot rather than sold here? */
    private function imported(Order $o): bool
    {
        foreach (array_keys(SourceDetector::SOURCES) as $source) {
            if (isset($o->meta[$source])) {
                return true;
            }
        }

        return (bool) ($o->meta['imported'] ?? false);
    }

    /**
     * A paid order we cannot rebuild is a person owed either a service or their money, so it goes to
     * the humans with the buttons that resolve it rather than only to a log line.
     */
    private function escalate(Order $order, int $attempts): void
    {
        $tenant = $order->tenant;
        if (! $tenant?->bot_token) {
            return;
        }

        $u = $order->botUser;
        AdminNotifier::sendHtml($tenant, "🚨 <b>سفارش پرداخت‌شده بدون سرویس</b>\n━━━━━━━━━━━━━━\n"
            .'🏷 کد پیگیری: <code>'.e($order->tracking_number).'</code>'."\n"
            .'👤 کاربر: '.e(trim((string) ($u->first_name ?? 'کاربر'))).($u?->username ? ' (@'.e($u->username).')' : '')."\n"
            .'🆔 شناسهٔ تلگرام: <code>'.($u?->telegram_id ?? '—').'</code>'."\n"
            .'💰 مبلغ: '.number_format((int) $order->amount).' تومان'."\n"
            .'🗓 '.Jalali::dateTime($order->created_at)."\n"
            ."🔁 تلاش خودکار: {$attempts} بار — ناموفق\n\n"
            .'این سفارش پرداخت شده اما سرویسی ساخته نشده است.',
            // The retry already exists — «🔄 تلاش مجدد» is what the provisioning-failure message
            // carries — and this, the alert an operator actually reads when a customer has paid and
            // has nothing, ended with «لطفاً دستی بررسی کنید» and no way to do it. They were left to
            // find the order by its tracking number and work out the rest by hand.
            new InlineKeyboardMarkup()
                ->addRow(NoticeAction::button('🔄 تلاش مجدد برای تحویل', "provretry:{$order->id}"))
                ->addRow(NoticeAction::button('👤 پروندهٔ مشتری', 'auser:'.(int) $order->bot_user_id)),
            'ops');
    }
}
