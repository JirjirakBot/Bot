<?php

use App\Http\Controllers\MiniAppInfoController;
use App\Http\Controllers\MiniAppResellerController;
use App\Http\Middleware\BindTenantContext;
use Illuminate\Support\Facades\Route;

/*
| Mini app v2 — help and FAQ, purchase report, reseller pages.
| Same contract as routes/miniapp.php: POST /app/{slug}/api/<name>, authenticated per request by
| Telegram's signed initData; read endpoints in the first group, anything that writes in the second.
*/

// The report as a download. A GET the webview opens cannot carry initData, so it is authorised by a
// signed, short-lived link minted by `purchaseReport` — the way a ticket attachment is (ticketFile).
Route::get('/app/{slug}/report/{from}/{to}', [MiniAppInfoController::class, 'purchaseReportCsv'])
    ->middleware([BindTenantContext::class, 'throttle:miniapp-file'])
    ->where(['from' => '[0-9]{8}', 'to' => '[0-9]{8}'])
    ->name('miniapp.purchaseReportCsv');

Route::middleware([BindTenantContext::class, 'throttle:miniapp-read'])->group(function () {
    Route::post('/app/{slug}/api/help', [MiniAppInfoController::class, 'help'])->name('miniapp.help');
    Route::post('/app/{slug}/api/purchaseReport', [MiniAppInfoController::class, 'purchaseReport'])->name('miniapp.purchaseReport');
    Route::post('/app/{slug}/api/reseller', [MiniAppResellerController::class, 'reseller'])->name('miniapp.reseller');
});

Route::middleware([BindTenantContext::class, 'throttle:miniapp-write'])->group(function () {
    Route::post('/app/{slug}/api/resellerApply', [MiniAppResellerController::class, 'resellerApply'])->name('miniapp.resellerApply');
    Route::post('/app/{slug}/api/resellerWithdraw', [MiniAppResellerController::class, 'resellerWithdraw'])->name('miniapp.resellerWithdraw');
    Route::post('/app/{slug}/api/resellerMessage', [MiniAppResellerController::class, 'resellerMessage'])->name('miniapp.resellerMessage');
    Route::post('/app/{slug}/api/resellerCreditOrder', [MiniAppResellerController::class, 'resellerCreditOrder'])->name('miniapp.resellerCreditOrder');
});
