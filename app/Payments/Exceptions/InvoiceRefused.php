<?php

namespace App\Payments\Exceptions;

use RuntimeException;

/**
 * A provider refused to create this invoice for a reason the customer can act on — today, an amount
 * under the provider's own minimum.
 *
 * NowPayments prices in dollars and keeps its floors in its own dashboard,
 * so the bot cannot hide those rails in advance the way it hides HooshPay's (RailLimits).
 * Their refusal used to reach the customer as «خطا در ایجاد پرداخت … بعداً دوباره تلاش کنید»: a
 * customer topping up 50,000 Toman retried the same rail, which could never take that amount.
 *
 * The message stays English for the log; customerMessage() is what the customer reads.
 */
final class InvoiceRefused extends RuntimeException
{
    private bool $eitherSide = false;

    /** The provider's error text says the amount is under its minimum. */
    public static function isBelowMinimum(string $providerMessage): bool
    {
        return (bool) preg_match('/\bmin(imal|imum)?\b|too (small|low)|less than|at least|below/i', $providerMessage);
    }

    public static function belowMinimum(string $provider, string $providerMessage): self
    {
        return new self($provider.' refused the invoice: amount below its minimum ('.$providerMessage.')');
    }

    /** Outside the provider's range, and it does not say on which side. */
    public static function outOfRange(string $provider, string $providerMessage): self
    {
        $refused = new self($provider.' refused the invoice: amount outside its range ('.$providerMessage.')');
        $refused->eitherSide = true;

        return $refused;
    }

    public function customerMessage(): string
    {
        if ($this->eitherSide) {
            return 'این درگاه این مبلغ را نمی‌پذیرد؛ از کمترین مقدارش کمتر یا از بیشترینش بیشتر است. مبلغ دیگری وارد کنید یا روش پرداخت دیگری را انتخاب کنید.';
        }

        return 'این مبلغ از حداقل پرداخت این درگاه کمتر است. مبلغ بیشتری وارد کنید یا روش پرداخت دیگری را انتخاب کنید.';
    }
}
