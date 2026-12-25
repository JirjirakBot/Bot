<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\DiscountReservation;
use App\Services\PaymentReviewService;
use App\Support\ExpiredPurge;
use App\Support\MoneyInFlight;
use App\Support\SweepScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Housekeeping: removes long-dead data so the DB and panels don't accumulate cruft.
 *  1. Accounts expired for longer than the retention window → deleted from panel + bot. The window
 *     is each shop's own («🗓 حذف پس از», ExpiredPurge); `--account-days` is the one a shop that
 *     never picked a number gets.
 *  2. Never-paid orders older than the unpaid window → deleted with their payments. «Never paid»
 *     is read strictly: an order is kept while a card receipt or TXID awaits a reviewer, while an
 *     online invoice (gateway / crypto / Stars) is younger than config('purge.provider_window_days')
 *     and so still payable at the provider, while any payment on it is already confirmed (the
 *     recovery sweep's job, not this one's), and while a payment on it carries a late-payment mark
 *     that a person still has to settle.
 *  3. Expired, never-used single-customer offer codes → deleted.
 *  4. Migration uploads abandoned for two days → deleted.
 * Per-tenant `cron_purge` switch gates the first one only: a never-paid invoice is nobody's to keep.
 */
class PurgeCommand extends Command
{
    protected $signature = 'bot:purge {--account-days=14 : Delete accounts expired for this many days, in a shop that never set its own window}'
        .' {--order-days=3 : Delete unpaid orders older than this many days}'
        .' {--code-days=7 : Delete expired, unused machine-minted offer codes this long after expiry}'
        .' {--limit=500 : Max rows per category per run}';

    protected $description = 'Purge long-expired accounts and stale unpaid orders';

    public function handle(PanelAdapterFactory $factory): int
    {
        $limit = (int) $this->option('limit');

        // Active shops with purge on, asked before the page: a shop with it off left its rows, never
        // touched, as the oldest-first page — and a suspended shop's panel is usually gone, so
        // deleting on it only waited out a timeout per account.
        $shops = SweepScope::tenantIds(fn ($t) => $t->switch('cron_purge', true));
        // Unpaid invoices go in every operational shop. A shop switches the purge off to keep its
        // EXPIRED services for a late renewal; riding on the same switch, its never-paid invoices
        // piled up by the hundred (one shop: 303 older than 20 days).
        $operational = SweepScope::tenantIds(fn () => true);

        // 1) Long-expired accounts → remove from panel + bot.
        //
        // Except one a customer is paying to bring back. «Expired for fourteen days» is exactly the
        // service a renewal is bought for, and a renewal whose receipt is waiting (or that is being
        // built right now) looks its service up by id — purging it underneath turned a paid renewal
        // into «account not found» and a refund hours later. Excluded in SQL, so a held account at
        // the front of the page cannot starve the rest of it.
        //
        // Each shop's own window, grouped so the page is still one query: a cutoff per distinct
        // number of days, not per shop. Filtered in SQL rather than after the page, or a shop with a
        // long window and many expired rows at the front of the id order starved every other shop.
        $held = MoneyInFlight::accountIds($shops);
        $fallback = (int) $this->option('account-days');
        $windows = [];
        foreach (Tenant::whereIn('id', $shops)->get(['id', 'branding']) as $shop) {
            $windows[ExpiredPurge::days($shop, $fallback)][] = $shop->id;
        }
        $accounts = $windows === [] ? collect() : Account::with(['panel', 'tenant'])
            ->whereIn('tenant_id', $shops)
            ->when($held !== [], fn ($q) => $q->whereNotIn('id', $held))
            ->where('status', 'expired')
            ->withoutReservation()   // never delete a service whose paid renewal is queued on the panel
            ->whereNotNull('expires_at')
            ->where(function ($q) use ($windows) {
                foreach ($windows as $days => $ids) {
                    $q->orWhere(fn ($w) => $w->whereIn('tenant_id', $ids)->where('expires_at', '<', now()->subDays($days)));
                }
            })
            ->orderBy('id')->limit($limit)->get();

        $accDeleted = 0;
        foreach ($accounts as $account) {
            if (! $account->tenant?->switch('cron_purge', true)) {
                continue;
            }
            // Only what the bot BUILT on that panel. An account adopted from the seller's own
            // panel — «➕ افزودن سرویس قبلی», or carried over from WizWiz/Mirza — existed there
            // first and is not the bot's to remove; reported as «من نمیخوام از پنل حذف بشه».
            // The bookkeeping row still goes: that part IS the bot's. A panel that refused keeps it
            // for the next run (Account::removeForSweep).
            if (! $account->removeForSweep('purge')) {
                continue;
            }
            MoneyInFlight::recordDeletion($account, 'system:purge', null, 'expired for more than '.ExpiredPurge::days($account->tenant, $fallback).' days');
            $account->delete();
            $accDeleted++;
        }

        // 2) Stale never-paid orders → delete with their pending payments.
        // An order whose customer uploaded a card receipt is NOT "never paid" — it is money in
        // the seller's account waiting on a human. It sits `pending` until an admin taps approve,
        // and it is exactly what the «درخواست‌های خرید» queue lists. Purging it after a slow
        // weekend destroyed the payment and left that queue's button reporting "not found",
        // with no record left to approve or refund.
        //
        // Nor is an order whose ONLINE invoice is still open at the provider. A crypto invoice
        // stays payable for hours to days after the customer closed the bot, and when they pay it
        // late the webhook names a Payment and an Order by id — deleting both on day three turned
        // that payment into a 404 at the provider, with the money moved and nothing on this side
        // to confirm it against. The invoice is kept for `purge.provider_window_days` from its
        // creation, unless the provider has already called it dead (`payload.dead_status`).
        //
        // And never an order with money actually on it: a CONFIRMED payment whose fulfilment never
        // ran is bot:recover-orders' case, and a payment stamped `paid_after_retired` or
        // `paid_on_settled_order` is money a person was told to settle by hand — a record that
        // must outlive the sweep.
        $window = now()->subDays(max(0, (int) config('purge.provider_window_days', 7)));
        $orders = Order::with('tenant')
            ->whereIn('tenant_id', $operational)
            ->where('status', 'pending')
            ->where('created_at', '<', now()->subDays((int) $this->option('order-days')))
            ->whereDoesntHave('payments', fn ($q) => $q->awaitingReview())
            // A retired one (`failed`: the order's total changed under it) is just as payable at the provider.
            ->whereDoesntHave('payments', fn ($q) => $q->whereIn('status', ['pending', 'failed'])
                ->whereIn('rail', Payment::OPEN_INVOICE_RAILS)
                ->whereNull('payload->dead_status')
                ->where('created_at', '>=', $window))
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', 'confirmed'))
            // Stars carry a charge id only once Telegram has taken them: the one refund handle.
            ->whereDoesntHave('payments', fn ($q) => $q->where('rail', 'stars')->whereNotNull('external_ref'))
            // A hybrid checkout's receipt sits on its top-up order, not here: while that is pending, so is this.
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('orders as topup')
                ->whereColumn('topup.id', 'orders.meta->hybrid_topup_order')
                ->where('topup.status', 'pending'))
            // Grouped explicitly: an OR loose inside the relation's subquery would sit beside the
            // order↔payment correlation and match ANY payment carrying the mark.
            ->whereDoesntHave('payments', fn ($q) => $q->where(fn ($marked) => $marked
                ->whereNotNull('payload->paid_after_retired')
                ->orWhereNotNull('payload->paid_on_settled_order')
                // Held for the finance staff to decide, or already credited short to the wallet: the
                // payment is the only record of money that did arrive.
                ->orWhereNotNull('payload->held_for_support')
                ->orWhereNotNull('payload->'.PaymentReviewService::UNDERPAID_CREDITS)))
            ->orderBy('id')->limit($limit)->get();

        $ordDeleted = 0;
        foreach ($orders as $order) {
            // Hand back any discount slot this never-paid order was holding (reserved at
            // apply-time). Keyed off the redemption rows, so a reservation made before
            // `discount_id` was recorded in meta is freed too.
            DiscountReservation::release($order);
            $order->payments()->delete();
            $order->delete();
            $ordDeleted++;
        }

        // 3) Expired welcome/offer codes nobody ever used.
        //
        // One is minted per invited customer (Support\ReferralGift), which is a row per ARRIVAL rather
        // than per sale — a shop with a working referral programme mints thousands, and «🎟 کد تخفیف» lists them all. The seller's own campaign codes end up
        // pages deep behind machine-made ones that expired weeks ago and were never typed.
        //
        // Three conditions, and each one is doing work:
        //
        //  · the prefix — only codes this system minted itself. A seller names their own codes and
        //    those are never touched, whatever state they are in.
        //  · expired, with a grace window past the expiry, so a code is never removed while a
        //    customer could still be looking at the message that gave it to them.
        //  · never redeemed — no `used_count`, no redemption row. A code that was USED is history:
        //    the redemption explains a discount on a real invoice, and deleting the code would
        //    cascade that away. Those stay.
        $codeCutoff = now()->subDays((int) $this->option('code-days'));
        $deadCodes = DiscountCode::query()
            ->where('used_count', '<=', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $codeCutoff)
            ->where(fn ($q) => $q->where('code', 'like', 'REF-%')->orWhere('code', 'like', 'WIN-%'))
            // A raw NOT EXISTS rather than a relation: `discount_code_redemptions` has no model —
            // every other place that touches it goes through the query builder — and adding one for
            // a single housekeeping query is a model to keep in step for no gain.
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('discount_code_redemptions')
                ->whereColumn('discount_code_redemptions.discount_code_id', 'discount_codes.id'))
            ->orderBy('id')->limit($limit)->pluck('id');

        $codeDeleted = $deadCodes->isEmpty() ? 0 : DiscountCode::whereIn('id', $deadCodes)->delete();

        // 4) Migration uploads nobody finished with. A dump holds a whole shop's customers, phone
        // numbers and sales history; the import deletes its file, and so do «لغو» and a second upload
        // — but an admin who sends a backup and walks away leaves it on disk with nothing pointing at
        // it. Two days is longer than any mapping session and shorter than anybody should keep one.
        $dumpsDeleted = $this->purgeMigrationDumps(now()->subDays(2)->getTimestamp());

        $this->info("Purged {$accDeleted} expired accounts, {$ordDeleted} stale orders, {$codeDeleted} dead offer codes and {$dumpsDeleted} abandoned migration files.");

        return self::SUCCESS;
    }

    /** Delete migration uploads last touched before `$before`. */
    private function purgeMigrationDumps(int $before): int
    {
        $deleted = 0;

        foreach (glob(storage_path('app/migrations/*')) ?: [] as $file) {
            if (is_file($file) && (int) @filemtime($file) < $before && @unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
