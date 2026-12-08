<?php

return [

    /*
    |--------------------------------------------------------------------------
    | bot:purge — what counts as abandoned
    |--------------------------------------------------------------------------
    |
    | The sweep deletes never-paid pending orders after `--order-days` (three by default). An order
    | with an ONLINE invoice is a different case: the gateway or crypto provider is still holding
    | an invoice the customer can pay late — a NowPayments link stays payable for
    | hours to days, and an Iranian gateway's return can land long after the browser tab closed.
    | When that late payment arrives, its callback names a Payment and an Order; if the purge has
    | deleted both, the money moved and this side has no record to confirm it against.
    |
    */

    // How long an online invoice (gateway, custom gateway, NowPayments, Telegram Stars)
    // is treated as still payable at the provider. A pending order whose online payment is younger
    // than this is kept however old the order itself is; after it, the invoice has lapsed at every
    // provider in use and the order is purged like any other never-paid one.
    //
    // Measured in days from the payment's creation. Seven covers the longest invoice lifetime any
    // configured provider keeps, with room over bot:recover-orders' five-day re-check window, so a
    // payment that sweep can still confirm is never one the purge has already deleted.
    'provider_window_days' => (int) env('PURGE_PROVIDER_WINDOW_DAYS', 7),

];
