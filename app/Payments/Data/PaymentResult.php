<?php

namespace App\Payments\Data;

final class PaymentResult
{
    public function __construct(
        public string $status,                  // pending|confirmed|failed|expired|refunded
        public ?string $externalRef = null,
        public ?int $paidAmount = null,
        public array $raw = [],
    ) {}

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }
}
