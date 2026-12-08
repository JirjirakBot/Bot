<?php

use App\Http\Controllers\BotSubscriptionController;
use App\Http\Controllers\InstallRedirectController;
use Illuminate\Support\Facades\Route;

/*
| Customer-facing links that are opened on a PHONE, not inside the app — the one-tap client-install
| hand-off today. Loaded from the `then` callback in bootstrap/app.php, so no middleware group is
| attached: there is no session and no CSRF here by construction (GET only), and authentication is
| the unguessable `sub_token` in the path, exactly as it is for the subscription itself.
|
| The token pattern is part of the security boundary, not tidiness. `sub_token` is a 32-char
| Str::random, and accounts provisioned before it was minted have NULL — so an unconstrained
| parameter would let a blank or one-character token reach a `where('sub_token', …)` lookup and
| match those rows. The length floor makes that unreachable from the router, and the controller's
| whereNotNull backs it up.
|
| Throttled per token: the link is pasted into a chat and may legitimately be tapped by the same
| customer several times across devices, while a caller enumerating tokens should be paying for it.
*/
Route::get('/i/{app}/{token}', InstallRedirectController::class)
    ->where('app', '[a-z0-9]{2,20}')
    ->where('token', '[A-Za-z0-9]{16,64}')
    ->middleware('throttle:install-link')
    ->name('install.link');

/*
| The bot-hosted subscription (BotSubscription): the panel's own body relayed with the usage headers a
| client draws its bar from. Same credential and pattern as the install link above; clients refresh
| it on a timer, so the budget is per token and generous for one device, tight for a token sweep.
*/
Route::get('/sub/{token}', BotSubscriptionController::class)
    ->where('token', '[A-Za-z0-9]{16,64}')
    ->middleware('throttle:bot-sub')
    ->name('bot.subscription');
