<?php

use App\Http\Controllers\PaymentCallbackController;
use App\Http\Controllers\VarizaWebhookController;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

/*
| Payment callbacks — gateway redirects (GET) and provider webhooks (POST).
| CSRF-exempt (loaded outside the web group), like the bot webhook.
|
| SubstituteBindings is listed EXPLICITLY. This file is loaded from the `then` callback in
| bootstrap/app.php, which attaches no middleware group at all — so the `web`/`api` groups'
| bindings middleware never runs here. Without it the controller's `Payment $payment` argument
| is not resolved from the URL: Laravel falls back to building an EMPTY model out of the
| container, `$payment->rail` is null, and every single callback 404s on the rail check — i.e.
| no online payment on any rail (gateway, customgw, nowpay) can ever be confirmed.
| The route's own regression test is PaymentCallbackTest::test_the_callback_route_resolves_the_payment_model.
|
| Throttled per PAYMENT rather than per caller: every provider (NowPayments, the
| shetabit gateways) calls from a handful of fixed addresses, so an IP bucket is shared by every
| tenant on the install by construction — one shop's callback volume would throttle another shop's
| checkout. Per-payment is also the right granularity for the thing this actually guards against,
| which is one callback being replayed. Throttling stays in FRONT of the binding so a flood of
| bogus payment ids costs a rate-limit hit rather than a database lookup each.
*/
Route::match(['get', 'post'], '/payments/callback/{rail}/{payment}', PaymentCallbackController::class)
    ->middleware(['throttle:payment-callback', SubstituteBindings::class])
    ->name('payments.callback');

// Variza's webhook is ONE address per seller (its profile holds a single callback_url), so the payment is found
// by the invoice slug in the body — see VarizaWebhookController.
Route::post('/webhooks/variza/{tenant}', VarizaWebhookController::class)
    ->middleware(['throttle:variza-webhook'])
    ->whereNumber('tenant')
    ->name('payments.variza-webhook');
