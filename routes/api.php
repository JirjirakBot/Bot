<?php

use App\Http\Controllers\Api\ResellerApiController;
use App\Http\Controllers\Api\WgPanelWebhookController;
use App\Http\Middleware\VerifyResellerToken;
use Illuminate\Support\Facades\Route;

/*
| Reseller commerce API — a reseller fronting the owner's catalog from their own site or app.
| Auth: `Authorization: Bearer {panel_token}` (or `X-Reseller-Token`), checked by
| VerifyResellerToken, which ALSO binds TenantContext so the tenant scope confines every query
| to the shop this reseller operates as.
|
| Throttled per TOKEN rather than per IP, for the same reason every other limiter here is
| identity-keyed: a reseller's server is one caller behind one address, and several resellers
| behind one hosting provider would otherwise share a bucket. Applied in FRONT of the token
| check so failed guesses are what gets counted — the token is the only thing between the
| internet and a credit line.
*/
Route::prefix('api/reseller')
    ->middleware(['throttle:reseller-api', VerifyResellerToken::class])
    ->name('reseller.api.')
    ->group(function () {
        Route::get('/me', [ResellerApiController::class, 'me'])->name('me');
        Route::get('/transactions', [ResellerApiController::class, 'transactions'])->name('transactions');
        Route::get('/catalog', [ResellerApiController::class, 'catalog'])->name('catalog');

        Route::get('/services', [ResellerApiController::class, 'index'])->name('services.index');
        Route::post('/services', [ResellerApiController::class, 'store'])->name('services.store');
        Route::get('/services/{id}', [ResellerApiController::class, 'show'])
            ->whereNumber('id')->name('services.show');
        Route::post('/services/{id}/renew', [ResellerApiController::class, 'renew'])
            ->whereNumber('id')->name('services.renew');
        Route::post('/services/{id}/revoke', [ResellerApiController::class, 'revoke'])
            ->whereNumber('id')->name('services.revoke');
        Route::delete('/services/{id}', [ResellerApiController::class, 'destroy'])
            ->whereNumber('id')->name('services.destroy');

        // Where a caller without a webhook finds out whether provisioning finished.
        Route::get('/orders/{id}', [ResellerApiController::class, 'order'])
            ->whereNumber('id')->name('orders.show');
    });

/*
| «اعلان لحظه‌ای» from a shop's WGPanel (v3): quota, expiry and status events for the accounts its API key
| created. Authenticated by the HMAC the panel signs each delivery with, not by anything in the path —
| the panel id is only how the secret is found. Throttled per panel, generously: a sweep can fire a
| burst, and a refused delivery is only retried later.
*/
Route::post('/webhooks/wgpanel/{panel}', WgPanelWebhookController::class)
    ->middleware('throttle:wgpanel-webhook')
    ->name('wgpanel.webhook');
