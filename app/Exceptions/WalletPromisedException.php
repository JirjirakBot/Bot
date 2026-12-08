<?php

namespace App\Exceptions;

use App\Models\Order;

/**
 * The balance is promised to a payment still on its way — WalletService::zero() wrote nothing.
 *
 * `$order` is the order a «🧩 پرداخت ترکیبی» will pay from this wallet once its other half is
 * approved (MoneyInFlight::walletPromise()).
 */
class WalletPromisedException extends WalletException
{
    public function __construct(public readonly Order $order)
    {
        parent::__construct('این موجودی صرف یک پرداخت ترکیبی در جریان می‌شود.');
    }
}
