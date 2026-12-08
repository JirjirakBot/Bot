<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\Exemptions;
use Illuminate\Support\Facades\DB;

/**
 * «✅ دریافت رایگان (معاف)» — settling a pending order at zero because the buyer is exempt.
 *
 * ── Decided at the tap, never at the draw ───────────────────────────────────────────────────
 *
 * The button is a string in a message that lives on somebody's phone. So nothing about it is taken
 * on trust: the order must be THIS buyer's, still pending, in THIS bot, and the buyer's exemption
 * for this kind of order is asked again now — an exemption removed after the invoice was drawn, or
 * an invoice forwarded to somebody else, is refused.
 *
 * ── The same delivery, none of the money ────────────────────────────────────────────────────
 *
 * Under the order's row lock it goes pending → paid at amount 0 (the claim: every competing payment
 * path CASes on `pending` and now loses), with the list price stamped in `meta.exempt`. The discount
 * reservation is handed back — nothing was discounted — and any open invoice on the order is retired
 * so a card receipt or a matched deposit cannot pay for it a second time. Then OrderService's
 * fulfilment half runs: provisioning, exactly as a paid order.
 *
 * What it therefore never does: charge a reseller's credit or wholesale, pay a referral
 * or cashback, or count as revenue — `amount = 0` keeps it out of `Order::sales()` everywhere, while
 * a `type = new` one is still a «🎁 تحویل رایگان» (`freeFulfilments()`), so the panel quota and the
 * cost of what was handed over are recorded like any other free delivery.
 *
 * ── Decisions worth writing down ────────────────────────────────────────────────────────────
 *
 *  • Auto-renew is NOT exempt: it runs unattended from the wallet the customer loaded, and a renewal
 *    nobody chose to take for free is a silent giveaway nobody audits. Only the manual «🔁 تمدید»
 *    invoice offers the free option.
 *  • A reseller's exemption: in the parent's bot it replaces paying (their «اعتبار نمایندگی» is not
 *    touched); in their own bot it also skips the wholesale charge a sale there would bill them.
 */
final class ExemptCheckout
{
    public function __construct(private readonly OrderService $orders) {}

    /**
     * Settle the order for free, or say why not.
     *
     * @return Order|string the paid order, or a Persian refusal
     */
    public function settle(Tenant $tenant, BotUser $buyer, Order $order): Order|string
    {
        if ((int) $order->tenant_id !== (int) $tenant->id || (int) $order->bot_user_id !== (int) $buyer->id
            || $order->status !== 'pending') {
            return 'سفارش نامعتبر است.';
        }

        $exempt = Exemptions::forOrder($tenant, $order, $buyer);
        if ($exempt === null) {
            return Exemptions::kindOf($order) === null
                ? 'این سفارش مشمول معافیت نمی‌شود.'
                : 'معافیت شما برای این نوع خرید فعال نیست؛ لطفاً با یکی از روش‌های پرداخت ادامه دهید.';
        }

        $settled = DB::transaction(function () use ($order, $buyer, $exempt): Order|string|null {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending' || (int) $locked->bot_user_id !== (int) $buyer->id
                || $locked->payments()->where('status', 'confirmed')->exists()) {
                return null;
            }

            // A card receipt already filed against this invoice is money the buyer says they SENT,
            // waiting on a human. Retiring it below would take it out of the review queue while the
            // transfer sits in the shop's account with nothing on record — the free order delivered,
            // and the real payment silently lost. The receipt is decided first; approved, it pays
            // for the order, and rejected, the free option is there again.
            if ($locked->payments()->awaitingReview()->exists()) {
                return 'رسید پرداخت شما برای این سفارش در حال بررسی است؛ تا مشخص شدن نتیجهٔ بررسی، دریافت رایگان ممکن نیست.';
            }

            $meta = $locked->meta ?? [];
            $list = (int) ($meta['base_amount'] ?? $locked->amount);

            // Nothing was discounted, so the code's slot goes back to its cap.
            DiscountReservation::release($locked);
            unset($meta['discount_id']);

            // Retire every open invoice: a card transfer's expected amount is what the deposit
            // matcher recognises, and a receipt filed against it later must find nothing to pay.
            $locked->payments()->where('status', 'pending')->update(['status' => 'failed', 'expected_amount' => null]);

            $meta['exempt'] = [
                'by' => (int) $buyer->telegram_id,
                'role' => $exempt['role'],
                'kind' => $exempt['kind'],
                'list_price' => $list,
                'at' => now()->toDateTimeString(),
            ];
            $meta['exempt_free'] = true;

            $locked->update([
                'status' => 'paid',
                'amount' => 0,
                'discount_code' => null,
                'vat_percent' => null,
                'vat_amount' => null,
                'meta' => $meta,
            ]);

            return $locked;
        });

        if ($settled === null) {
            return 'این سفارش قبلاً پرداخت شده یا در حال پردازش است.';
        }
        if (is_string($settled)) {
            return $settled;
        }

        AuditLog::record($tenant->id, 'order.exempt', (int) $buyer->telegram_id, $settled, [
            'role' => $exempt['role'],
            'kind' => $exempt['kind'],
            'list_price' => (int) $settled->meta['exempt']['list_price'],
            'tracking' => (string) $settled->tracking_number,
            'reseller_id' => $exempt['reseller']?->id,
        ]);

        $this->orders->fulfilWithoutPayment($settled);

        return $settled->fresh() ?? $settled;
    }
}
