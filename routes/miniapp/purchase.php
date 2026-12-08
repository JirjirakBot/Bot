<?php

use App\Http\Controllers\MiniAppPurchaseController;
use App\Http\Middleware\BindTenantContext;
use Illuminate\Support\Facades\Route;

/*
| Mini app v2 — custom service and the renewal invoice.
| Same contract as routes/miniapp.php: POST /app/{slug}/api/<name>, authenticated per request by
| Telegram's signed initData; read endpoints in the first group, anything that writes in the second.
*/

Route::middleware([BindTenantContext::class, 'throttle:miniapp-read'])->group(function () {
    Route::post('/app/{slug}/api/customLimits', [MiniAppPurchaseController::class, 'customLimits'])->name('miniapp.customLimits');
    Route::post('/app/{slug}/api/customQuote', [MiniAppPurchaseController::class, 'customQuote'])->name('miniapp.customQuote');
});

Route::middleware([BindTenantContext::class, 'throttle:miniapp-write'])->group(function () {
    Route::post('/app/{slug}/api/renewOpen', [MiniAppPurchaseController::class, 'renewOpen'])->name('miniapp.renewOpen');
    Route::post('/app/{slug}/api/customOrder', [MiniAppPurchaseController::class, 'customOrder'])->name('miniapp.customOrder');
});
