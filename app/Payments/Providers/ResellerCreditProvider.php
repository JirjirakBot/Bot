<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Instant rail — an active reseller pays for their own purchase from their prepaid credit.
 * Credit may go negative down to the reseller's floor (0 for N, -credit_ceiling for N2).
 * The debit is atomic (row lock) so concurrent purchases can't overshoot the floor.
 */
class ResellerCreditProvider implements PaymentProvider
{
    public function rail(): string
    {
        return 'rcredit';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $reseller = $payment->order?->botUser?->reseller;
        if (! $reseller?->isTrading()) {
            throw new RuntimeException('Reseller credit is not available for this buyer.');
        }

        DB::transaction(function () use ($reseller, $payment) {
            $locked = Reseller::whereKey($reseller->id)->lockForUpdate()->first();
            if (((int) $locked->credit - (int) $payment->amount) < $locked->creditFloor()) {
                throw new RuntimeException('Insufficient reseller credit.');
            }
            $locked->decrement('credit', (int) $payment->amount);
            ResellerTransaction::log($locked, -(int) $payment->amount, 'purchase', 'پرداخت از اعتبار نمایندگی', $payment->order);
        });

        $payment->update(['status' => 'confirmed', 'confirmed_at' => now()]);

        return new InvoiceData(
            amount: (int) $payment->amount,
            currency: $payment->currency,
            instructions: 'پرداخت از اعتبار نمایندگی با موفقیت انجام شد.',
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
