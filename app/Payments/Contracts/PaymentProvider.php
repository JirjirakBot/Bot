<?php

namespace App\Payments\Contracts;

use App\Models\Payment;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;

/**
 * One interface over every rail: card-to-card, Iranian gateways,
 * NowPayments, and internal wallet.
 */
interface PaymentProvider
{
    /** card | gateway | crypto | wallet */
    public function rail(): string;

    public function createInvoice(Payment $payment): InvoiceData;

    /** Poll/verify current state (gateway callback verify, crypto confirmations…). */
    public function verify(Payment $payment): PaymentResult;

    /** Handle an async callback/webhook payload from the provider. */
    public function handleCallback(array $payload): PaymentResult;
}
