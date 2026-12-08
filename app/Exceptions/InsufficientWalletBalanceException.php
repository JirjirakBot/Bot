<?php

namespace App\Exceptions;

/** The debit would take the wallet below zero. */
class InsufficientWalletBalanceException extends WalletException
{
    public function __construct(string $message = 'موجودی کیف پول کافی نیست.')
    {
        parent::__construct($message);
    }
}
