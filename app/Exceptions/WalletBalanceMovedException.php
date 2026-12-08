<?php

namespace App\Exceptions;

/**
 * The balance is no longer the figure an admin confirmed — WalletService::zero() wrote nothing.
 *
 * `$balance` is what the row holds now, for the confirmation drawn again in its place.
 */
class WalletBalanceMovedException extends WalletException
{
    public function __construct(public readonly int $balance)
    {
        parent::__construct('موجودی کیف پول از وقتی این صفحه باز شد تغییر کرده است.');
    }
}
