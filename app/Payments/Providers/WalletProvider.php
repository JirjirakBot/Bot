<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Services\WalletService;

/** Instant rail — debits the customer's wallet and confirms immediately. */
class WalletProvider implements PaymentProvider
{
    public function __construct(private readonly WalletService $wallet) {}

    public function rail(): string
    {
        return 'wallet';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $order = $payment->order;

        // The bot and the mini-app already tell the customer the purchase happened. A second
        // «از کیف پول کسر شد» on the same tap reads as the shop taking the money twice.
        $this->wallet->debit($order->botUser, (int) $payment->amount, 'purchase', "Order {$order->tracking_number}", $order, notify: false);

        $payment->update(['status' => 'confirmed', 'confirmed_at' => now()]);

        return new InvoiceData(
            amount: (int) $payment->amount,
            currency: $payment->currency,
            instructions: 'پرداخت از کیف پول با موفقیت انجام شد.',
        );
    }

    public function verify(Payment $payment): PaymentResult
    {
        return new PaymentResult(status: $payment->status);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        return new PaymentResult(status: 'confirmed');
    }
}
