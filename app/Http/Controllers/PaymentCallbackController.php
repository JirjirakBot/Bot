<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Payments\PaymentManager;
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

    /** Rails that bring the customer's browser back here. */
    private const BROWSER_RAILS = ['gateway', 'customgw'];

    public function __construct(
        private readonly PaymentManager $payments,
        private readonly PaymentReviewService $review,
    ) {}

    public function __invoke(Request $request, string $rail, Payment $payment)
    {
        // SECURITY: bind the URL rail to the payment's OWN rail. Without this, any payment
        // (e.g. a pending card payment awaiting manual approval) could be pushed through a
        // different provider's verify() — bypassing that rail's controls. IDs are sequential
        // and the endpoint is unauthenticated, so a mismatch is treated as not-found.
        abort_unless($payment->rail === $rail, 404);
        // SECURITY: only a rail that HAS a callback. The others answer verify() from what the customer
        // filed (a TXID), so this public address approved a shop-wallet transfer the seller had asked
        // to review by hand.
        abort_unless(in_array($rail, [...self::WEBHOOK_RAILS, ...self::BROWSER_RAILS], true), 404);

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
        $recorded = $this->review->settleVerdict($payment, $result, $rail);
        if ($result->status === 'failed') {
            try {
                // The provider does not show this as paid — the buyer cancelled at the bank, or the
                // card was refused. Tell them, once, and leave the payment PENDING: see
                // tellBuyerPaymentIncomplete() for why closing it here loses money. A 'pending'
                // result says nothing at all ("we could not reach the gateway", or a request we
                // could not authenticate) and is passed over in silence.
                $this->review->tellBuyerPaymentIncomplete($payment, $rail, $result->raw['reason'] ?? null);
                $payment->stampDead((string) ($result->raw['status'] ?? ''));
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Webhooks (NowPayments, HooshPay, Variza, CubePay) retry until they get a 2xx, so they must never be
        // handed the redirect a browser gets — NowPayments treated that 302 as a failed delivery.
        if (in_array($rail, self::WEBHOOK_RAILS, true)) {
            // Only «we could not reach the gateway» asks for a retry. A forged or mismatched body stays
            // 200 — retrying it would only repeat the same refusal.
            // …and «the money is real but could not be written down» (a deadlock, a lost connection):
            // the provider sending it again is the only thing that brings it back.
            if (! $recorded || (! $result->isConfirmed() && ($result->raw['unreachable'] ?? false) === true)) {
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
