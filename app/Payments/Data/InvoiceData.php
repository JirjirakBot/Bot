<?php

namespace App\Payments\Data;

use DateTimeInterface;

/** What the customer needs in order to pay. */
final class InvoiceData
{
    public function __construct(
        public int $amount,
        public string $currency = 'IRT',
        public ?string $payUrl = null,          // gateway redirect / provider page
        public ?string $address = null,         // a payee address, when the rail has one
        public ?string $instructions = null,    // card number/holder, memo…
        // The single value the customer has to transcribe to pay (card number).
        // Surfaced as a one-tap copy button, because hand-typing 16 digits loses sales.
        public ?string $copyValue = null,
        public ?string $copyLabel = null,
        /**
         * Anything ELSE on the invoice that has to be transcribed exactly, as label => value.
         *
         * A card payment with «مبلغ دقیق» on needs two: the amount, which must not be rounded, and
         * the card number. It offered only one, and a customer who cannot copy the sixteen digits
         * types them — which is the single most common way a card payment goes to the wrong account.
         *
         * @var array<string, string>
         */
        public array $copies = [],
        public ?DateTimeInterface $expiresAt = null,
        public array $raw = [],
        /**
         * Extra pay buttons beside the main one, as label => https/t.me url (a gateway's browser checkout).
         *
         * @var array<string, string>
         */
        public array $links = [],
        /**
         * Plain Persian lines shown under the amount on a pay-link invoice — e.g. the exact figure the
         * gateway will ask for when it differs from the order total.
         *
         * @var list<string>
         */
        public array $notes = [],
    ) {}
}
