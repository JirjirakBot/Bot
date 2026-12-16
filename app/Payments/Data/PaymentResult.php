<?php

namespace App\Payments\Data;

final class PaymentResult
{
    public function __construct(
        public string $status,                  // pending|confirmed|underpaid|failed|expired|refunded
        public ?string $externalRef = null,
        public ?int $paidAmount = null,
        public array $raw = [],
        /**
         * Toman paid ON TOP of a confirmed invoice, for a rail that can measure it (NowPayments).
         * Null or 0: nothing extra, or a rail that cannot tell. Credited to the buyer's wallet by
         * PaymentReviewService::creditOverpayment(), never added to the order.
         */
        public ?int $excess = null,
    ) {}

    /**
     * Money arrived, but less than the invoice: the provider has it, the order is not paid. For this
     * status `paidAmount` is the Toman worth of EVERYTHING received on this provider payment so far,
     * and the caller credits it to the wallet (PaymentReviewService::creditUnderpayment()).
     */
    public function isUnderpaid(): bool
    {
        return $this->status === 'underpaid';
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }
}
