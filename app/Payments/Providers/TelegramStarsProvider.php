<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Support\Stars;

/**
 * Paying in Telegram Stars — the one rail with no gateway, no card and no redirect.
 *
 * Structurally unlike every other provider here, and the difference is worth naming: there is no
 * URL to send anybody to. Telegram itself is the checkout. The bot posts an invoice MESSAGE, the
 * customer taps «Pay», Telegram asks us to confirm in a pre_checkout_query, and the money is
 * already moved by the time the successful_payment arrives.
 *
 * So this class cannot create the invoice — creating it means sending a Telegram message, which
 * needs the bot, and a provider has none. What it does is price the thing and record the outcome;
 * BuyScreen::pay() posts the invoice, and BotHandlers answers the two updates.
 *
 * ── Confirmation comes from Telegram, and only from Telegram ────────────────────────────────
 *
 * verify() never asks anybody anything. Nothing about a Stars payment is pollable: there is no
 * status endpoint, and the only statement that the money moved is the successful_payment update.
 * Reporting the row's own status is therefore the honest answer, not a stub — this rail is
 * push-confirmed by design.
 */
class TelegramStarsProvider implements PaymentProvider
{
    public function rail(): string
    {
        return 'stars';
    }

    /**
     * Price the order in Stars and record it on the payment.
     *
     * The star figure is stamped into `payload` at the moment of purchase rather than recomputed
     * later, because the seller's rate is a setting they will change: an order priced at 120 stars
     * must stay a 120-star order even if tomorrow that same Toman amount is worth 90.
     */
    public function createInvoice(Payment $payment): InvoiceData
    {
        $tenant = $payment->tenant;
        $stars = $tenant ? Stars::forToman($tenant, (int) $payment->amount) : null;

        if ($stars === null) {
            return new InvoiceData(
                amount: (int) $payment->amount,
                currency: $payment->currency,
                instructions: '⭐ پرداخت با استارز تلگرام در حال حاضر در دسترس نیست.',
            );
        }

        $payment->update(['payload' => array_merge($payment->payload ?? [], [
            'stars' => $stars,
            'stars_rate' => Stars::rate($tenant),
        ])]);

        // The same figures in columns the reports can sum, for the same reason they are in payload:
        // an order priced at 120 stars stays a 120-star order whatever the seller's rate becomes.
        $payment->recordForeignPrice((float) $stars, 'XTR', Stars::rate($tenant));

        return new InvoiceData(
            amount: (int) $payment->amount,
            currency: $payment->currency,
            instructions: 'برای پرداخت، روی دکمهٔ «پرداخت» در فاکتور تلگرام بزنید.',
            raw: ['stars' => $stars, 'payload' => Stars::payload((int) $payment->tenant_id, (int) $payment->id)],
        );
    }

    /** There is nothing to poll: Telegram tells us, once, and that is the whole protocol. */
    public function verify(Payment $payment): PaymentResult
    {
        return new PaymentResult(status: $payment->status, externalRef: $payment->external_ref);
    }

    /**
     * The successful_payment update, as a result.
     *
     * `telegram_payment_charge_id` is the only handle that can ever refund this — refundStarPayment
     * takes it and nothing else — so it is kept as the payment's external reference rather than
     * logged and forgotten.
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $charge = (string) ($payload['telegram_payment_charge_id'] ?? '');

        return new PaymentResult(
            status: $charge !== '' ? 'confirmed' : 'pending',
            externalRef: $charge !== '' ? $charge : null,
            paidAmount: isset($payload['total_amount']) ? (int) $payload['total_amount'] : null,
            raw: $payload,
        );
    }
}
