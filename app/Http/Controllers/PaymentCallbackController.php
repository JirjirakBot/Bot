<?php

namespace App\Http\Controllers;

use App\Accounting\RailSurcharge;
use App\Models\Payment;
use App\Payments\PaymentManager;
use App\Services\OrderService;
use App\Services\PaymentReviewService;
use Illuminate\Http\Request;
use Throwable;

/**
 * Single callback endpoint for gateway redirects and provider webhooks:
 *   /payments/callback/{rail}/{payment}
 *
 * Asks the rail's provider whether the money really moved, and hands a yes to
 * PaymentReviewService::approve() — the one place that confirms a payment, whichever rail or human
 * decided it. The provider only answers the question; it writes nothing.
 *
 * NOTE for anyone editing routes/payments.php: this action depends on route-model binding, and the
 * file it is registered in gets no middleware group — SubstituteBindings is listed explicitly there
 * for that reason. Drop it and `$payment` silently becomes an empty model, so every callback 404s.
 */
class PaymentCallbackController
{
    /** Rails whose "callback" is a server-to-server webhook rather than a browser coming back. */
    private const WEBHOOK_RAILS = ['crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'];

    public function __construct(
        private readonly PaymentManager $payments,
        private readonly OrderService $orders,
        private readonly PaymentReviewService $review,
    ) {}

    public function __invoke(Request $request, string $rail, Payment $payment)
    {
        // SECURITY: bind the URL rail to the payment's OWN rail. Without this, any payment
        // (e.g. a pending card payment awaiting manual approval) could be pushed through a
        // different provider's verify() — bypassing that rail's controls. IDs are sequential
        // and the endpoint is unauthenticated, so a mismatch is treated as not-found.
        abort_unless($payment->rail === $rail, 404);

        $provider = $this->payments->forRail($rail);

        // SECURITY: never trust the callback body. For every rail (NowPayments included) we
        // re-check the payment's real status server-to-server with the provider, so a
        // forged `{"status":"paid"}` POST cannot confirm an unpaid order. `verify()`
        // asks NowPayments / the gateway directly and is authoritative.
        $result = $provider->verify($payment);

        // Confirming goes through the SAME service an admin's «✅ تأیید» tap does, so an online sale
        // gets the audit entry, the buyer's "payment accepted" message and the fulfilment that a
        // card sale gets. It used to call markPaid() directly while the provider flipped the status
        // itself, which left online payments with no audit trail and the buyer told nothing.
        //
        // Everything after the confirmation is wrapped: by this point the money is real and the
        // claim has been made, so a failure in provisioning/referral/cashback must not answer the
        // provider with a 500. A gateway would show the buyer an error page for a payment that
        // actually succeeded, and `bot:recover-orders` already sweeps paid-but-unfulfilled orders.
        try {
            if ($result->isConfirmed()) {
                $extra = array_filter([
                    'reference_id' => $result->externalRef,
                    'verified_amount' => $result->paidAmount,
                ], fn ($v) => $v !== null);

                $decision = $this->review->approve($payment, null, $rail, $extra);

                // Not processed means someone already claimed it — normally a replayed callback,
                // whose order is long since paid. But it is also what a payment confirmed by an
                // earlier attempt whose fulfilment never ran looks like, so finish that here:
                // markPaid() is idempotent, and a paid customer with no service is the one failure
                // mode worth an extra no-op call. Read the order fresh — the relation may already
                // have been loaded (and cached) by verify() before any of this ran.
                if (! $decision['processed']) {
                    $order = $payment->order()->first();
                    $fresh = $payment->fresh();
                    $claimed = $fresh?->status === 'confirmed';
                    if (! $claimed && ! empty($fresh?->payload[PaymentReviewService::UNDERPAID_CREDITS] ?? null)) {
                        // Part of this invoice already went to the wallet as an underpayment (a notice
                        // that landed while this one was being read). The rest follows it there, and
                        // only the difference is credited — paidOnSettledOrder() would count the
                        // already-credited part a second time.
                        $this->review->creditUnderpayment($payment, $rail, (string) $result->externalRef, RailSurcharge::baseOf($payment) + (int) ($result->excess ?? 0));
                    } elseif ($order && $order->status === 'pending' && $claimed) {
                        $this->orders->markPaid($order);
                    } elseif ($order && ! $claimed) {
                        // The order was settled some other way (the wallet, a second tab of this
                        // gateway, a card receipt) — or refunded — before this money arrived; the
                        // order may still read `pending` while that payment's fulfilment runs. Or the
                        // invoice was RETIRED — raised for a total the order no longer has (see
                        // OrderPricing::retirePendingPayments) — and paid anyway. verify() has already
                        // captured the money and nothing will ever confirm this payment, so it goes to
                        // the customer's wallet rather than into silence.
                        $stale = ! ($decision['order_settled'] ?? false) && $order->status === 'pending';
                        $this->review->paidOnSettledOrder($payment, $order, $rail, $stale);
                    }
                }
            } elseif ($result->isUnderpaid()) {
                // Sent LESS than the invoice: the money arrived, so it goes to the wallet and the
                // order stays unpaid — see PaymentReviewService::creditUnderpayment().
                $this->review->creditUnderpayment($payment, $rail, (string) $result->externalRef, (int) $result->paidAmount);
            } elseif ($result->status === 'failed') {
                // The provider does not show this as paid — the buyer cancelled at the bank, or the
                // card was refused. Tell them, once, and leave the payment PENDING: see
                // tellBuyerPaymentIncomplete() for why closing it here loses money. A 'pending'
                // result says nothing at all ("we could not reach the gateway", or a request we
                // could not authenticate) and is passed over in silence.
                $this->review->tellBuyerPaymentIncomplete($payment, $rail, $result->raw['reason'] ?? null);
                $payment->stampDead((string) ($result->raw['status'] ?? ''));
            }
        } catch (Throwable $e) {
            report($e);
        }

        // Sent MORE than the invoice: the extra is the customer's, whether the invoice itself
        // fulfilled the order or went to the wallet above. Credited once, replays or not. Apart from
        // the block above, so a failure in fulfilment does not also cost the customer the extra.
        if ($result->isConfirmed() && $result->excess) {
            try {
                $fresh = $payment->fresh();
                if ($fresh && ($fresh->status === 'confirmed' || ($fresh->payload['paid_on_settled_order'] ?? false))) {
                    $this->review->creditOverpayment($fresh, $rail, $result->excess);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Webhooks (NowPayments, HooshPay, Variza, CubePay) retry until they get a 2xx, so they must never be
        // handed the redirect a browser gets — NowPayments treated that 302 as a failed delivery.
        if (in_array($rail, self::WEBHOOK_RAILS, true)) {
            // Only «we could not reach the gateway» asks for a retry. A forged or mismatched body stays
            // 200 — retrying it would only repeat the same refusal.
            if (! $result->isConfirmed() && ($result->raw['unreachable'] ?? false) === true) {
                return response()->json(['ok' => false, 'retry' => true], 503);
            }

            return response()->json(['ok' => true]);
        }

        $botUsername = $payment->tenant?->bot_username;

        return $botUsername
            ? redirect()->away("https://t.me/{$botUsername}")
            : response('Payment '.$result->status);
    }
}
