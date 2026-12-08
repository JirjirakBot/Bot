<?php

namespace App\Accounting;

use App\Models\Order;
use App\Support\JsonFlag;
use Illuminate\Database\Eloquent\Builder;

/**
 * What each money word MEANS — one definition per figure, for every surface that quotes one.
 *
 * A figure a seller makes decisions on must have exactly one implementation, the way `PriceBreakdown`
 * owns «why is this not the catalogue price» and `Payment::RAIL_LABELS` owns what a rail is called.
 * Here: what was handed back (refunds), what a period's sales kept once refunds are taken off
 * (kept sales), and how one order's price was reduced (discount split).
 *
 * Every method takes the tenant explicitly. A missing `where tenant_id` in a money figure does not
 * produce a wrong number, it produces ANOTHER SHOP'S number.
 */
final class Money
{
    /**
     * Rails on which money enters the business from outside.
     *
     * `wallet` and `rcredit` are deliberately absent. Both are internal transfers: the customer's
     * balance and the reseller's credit were funded by an EARLIER payment on one of the rails below,
     * and counting the spend as well as the funding is the same double-count that made revenue wrong.
     * Kept in sync with `Payment::RAIL_LABELS`, which is the list of every rail that exists.
     *
     * @var list<string>
     */
    public const EXTERNAL_RAILS = ['card', 'gateway', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'customgw', 'stars'];

    /**
     * Money handed back, in Toman — contra-revenue.
     *
     * Dated by the refund's own stamp, `refunded_at` (see refundedIn() for rows older than it). A
     * refund lands in the period it was PAID BACK in, not the one the sale was made in, which is what
     * a seller asking «چقدر این ماه برگشت خورد» means. It also means a past month's figure is not
     * retroactively reduced by a refund granted later.
     */
    public static function refunds(Period $period, ?int $tenantId = null): int
    {
        $query = self::refundCandidates(Order::query());

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        return self::handedBack(self::refundedIn($query, $period));
    }

    /**
     * How many refunds refunds() is made of — the same rows, counted.
     *
     * The digest's «↩️ بازگشت وجه: N مورد» counted every refunded row of its own, so a reversed wallet
     * load and a zero-toman free order closed out as `refunded` were each a «refund» there while the
     * money figure beside them, rightly, ignored both.
     */
    public static function refundCount(Period $period, ?int $tenantId = null): int
    {
        $query = self::refundCandidates(Order::query());

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        return (int) self::refundedIn($query, $period)->count();
    }

    /**
     * What the period's OWN sales kept by the time it ended — «🛒 فروش» and «💰 درآمد» on a report
     * that sits beside a net figure built from revenue() and refunds().
     *
     * ── Why not `sales()` ───────────────────────────────────────────────────────────────────
     *
     * `sales()` answers «is this order live NOW», and drops a refunded order whole. Beside a net line
     * of booked − refunded, that disagreed in two ways: a 200,000 sale with 50,000 handed back
     * pro-rata vanished from revenue (0) while net kept 150,000 of it, so net exceeded revenue; and a
     * sale refunded tomorrow disappeared from TODAY's figure after today's report had already
     * printed it, so «نسبت به روز قبل» compared against a number no report ever showed.
     *
     * Here a period's sales are what was booked in it less what of THOSE orders had been handed back
     * before it closed — the same refund predicate and the same partial amounts as refunds(), so
     * `revenue − refunds = kept − (refunds of earlier sales)` holds exactly, and a closed day's figure
     * never changes afterwards. A partly refunded sale is still a sale; a wholly refunded one is not.
     *
     * @return array{count:int, amount:int}
     */
    public static function keptSales(Period $period, ?int $tenantId = null): array
    {
        $booked = $period->scope(self::booked($tenantId), 'orders.created_at');

        return [
            'count' => (int) self::keptSalesQuery($period, $tenantId)->count(),
            'amount' => (int) (clone $booked)->sum('amount')
                - self::handedBack(self::refundedIn((clone $booked)->where('orders.status', 'refunded'), $period)),
        ];
    }

    /**
     * The orders behind keptSales()'s count — for the questions a sum cannot answer: who bought, at
     * what hour, and which of them are still waiting to be built.
     */
    public static function keptSalesQuery(Period $period, ?int $tenantId = null): Builder
    {
        return $period->scope(self::booked($tenantId), 'orders.created_at')
            ->whereNot(fn (Builder $q) => self::refundedIn(
                $q->where('orders.status', 'refunded')
                    ->where(fn (Builder $whole) => JsonFlag::isNotTrue($whole, 'orders.meta->refund_partial')),
                $period,
            ));
    }

    /** Refunded orders whose money counts against revenue: a real amount, and not a wallet load. */
    private static function refundCandidates(Builder $query): Builder
    {
        // Excluding wallet top-ups on this side too. Revenue never counted the top-up, so reversing
        // one must not reduce revenue either — a returned 5,000,000 balance would otherwise be
        // subtracted from sales it was never part of. Reversing a top-up is a cash event; it shows
        // in the wallet ledger and in cash-in, which is where it belongs.
        return $query->where('orders.status', 'refunded')
            ->where('orders.amount', '>', 0)
            ->notWalletTopUp();
    }

    /**
     * Narrow refunded orders to those handed back within the period.
     *
     * Dated by the refund's own stamp. Rows refunded before that column existed fall back to
     * `updated_at`, which is what they were dated by then — a worse answer, but the only one those
     * rows can give, and better than dropping historical refunds out of the books.
     */
    private static function refundedIn(Builder $query, Period $period): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $stamped) => $period->scope($stamped->whereNotNull('orders.refunded_at'), 'orders.refunded_at'))
            ->orWhere(fn (Builder $legacy) => $period->scope($legacy->whereNull('orders.refunded_at'), 'orders.updated_at')));
    }

    /**
     * How much the refunded orders in the query handed back, in Toman.
     *
     * A pro-rata refund of a half-used service handed back PART of the price, and says how much on
     * the order (Order::refundedAmount()). Summing `amount` for those booked the whole price as
     * refunded. They are rare, so they are read row by row rather than through a JSON sum no two
     * databases spell the same way; every other refund is still one SUM.
     */
    private static function handedBack(Builder $refunded): int
    {
        $whole = (int) (clone $refunded)->where(fn (Builder $q) => JsonFlag::isNotTrue($q, 'orders.meta->refund_partial'))->sum('orders.amount');
        $partial = 0;
        (clone $refunded)->where(fn (Builder $q) => JsonFlag::isTrue($q, 'orders.meta->refund_partial'))
            ->select(['orders.id', 'orders.amount', 'orders.status', 'orders.meta'])
            ->chunkById(500, function ($orders) use (&$partial) {
                foreach ($orders as $order) {
                    $partial += $order->refundedAmount();
                }
            }, 'orders.id', 'id');

        return $whole + $partial;
    }

    /**
     * The two reductions on ONE order: what the pricing quote took off, and what the code took off.
     *
     * `list > base` rather than `list > amount`. Only
     * what was recorded ON the order is read; recomputing from today's catalogue would let a report
     * printed this month explain itself with a price the seller changed last week.
     *
     * `PriceBreakdown` renders these same numbers on the invoice, and reads them from here, which is
     * why the shape carries `list`/`base` and the two «is there one» flags as well as the amounts:
     * everything either surface needs to decide what to SHOW, so neither has to re-derive when.
     *
     * @return array{quote:int, code:int, list:int, base:int, hasQuote:bool, hasCode:bool}
     */
    public static function discountSplit(Order $order): array
    {
        $meta = $order->meta ?? [];
        $amount = (int) $order->amount;
        $base = (int) ($meta['base_amount'] ?? $amount);
        $quote = is_array($meta['quote'] ?? null) ? $meta['quote'] : null;
        $list = (int) ($quote['list'] ?? 0);
        $hasQuote = $quote !== null && $list > $base;
        $hasCode = trim((string) $order->discount_code) !== '';

        return [
            'quote' => $hasQuote ? $list - $base : 0,
            'code' => $hasCode ? max(0, $base - $amount) : 0,
            'list' => $list,
            'base' => $base,
            'hasQuote' => $hasQuote,
            'hasCode' => $hasCode,
        ];
    }

    /** Sales as BOOKED — including ones later refunded. See Order::scopeBooked(). */
    private static function booked(?int $tenantId): Builder
    {
        $query = Order::query()->booked();

        return $tenantId !== null ? $query->where('tenant_id', $tenantId) : $query;
    }
}
