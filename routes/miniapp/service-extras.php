<?php

use App\Http\Controllers\MiniAppServiceExtrasController;
use App\Http\Controllers\MiniAppServiceRequestsController;
use App\Http\Middleware\BindTenantContext;
use Illuminate\Support\Facades\Route;

/*
| Mini app v2 — add-ons, server move, refund and replacement requests, notes, import.
| Same contract as routes/miniapp.php: POST /app/{slug}/api/<name>, authenticated per request by
| Telegram's signed initData; read endpoints in the first group, anything that writes in the second.
*/

Route::middleware([BindTenantContext::class, 'throttle:miniapp-read'])->group(function () {
    Route::post('/app/{slug}/api/addons', [MiniAppServiceExtrasController::class, 'addons'])->name('miniapp.addons');
    Route::post('/app/{slug}/api/moveTargets', [MiniAppServiceExtrasController::class, 'moveTargets'])->name('miniapp.moveTargets');
    Route::post('/app/{slug}/api/movePreview', [MiniAppServiceExtrasController::class, 'movePreview'])->name('miniapp.movePreview');
    Route::post('/app/{slug}/api/refundQuote', [MiniAppServiceRequestsController::class, 'refundQuote'])->name('miniapp.refundQuote');
    Route::post('/app/{slug}/api/replacement', [MiniAppServiceRequestsController::class, 'replacement'])->name('miniapp.replacement');
    Route::post('/app/{slug}/api/serviceSearch', [MiniAppServiceRequestsController::class, 'serviceSearch'])->name('miniapp.serviceSearch');
    Route::post('/app/{slug}/api/starSub', [MiniAppServiceRequestsController::class, 'starSub'])->name('miniapp.starSub');
});

Route::middleware([BindTenantContext::class, 'throttle:miniapp-write'])->group(function () {
    Route::post('/app/{slug}/api/addonOrder', [MiniAppServiceExtrasController::class, 'addonOrder'])->name('miniapp.addonOrder');
    Route::post('/app/{slug}/api/moveConfirm', [MiniAppServiceExtrasController::class, 'moveConfirm'])->name('miniapp.moveConfirm');
    Route::post('/app/{slug}/api/refundRequest', [MiniAppServiceRequestsController::class, 'refundRequest'])->name('miniapp.refundRequest');
    Route::post('/app/{slug}/api/replacementRequest', [MiniAppServiceRequestsController::class, 'replacementRequest'])->name('miniapp.replacementRequest');
    Route::post('/app/{slug}/api/serviceNote', [MiniAppServiceRequestsController::class, 'serviceNote'])->name('miniapp.serviceNote');
    Route::post('/app/{slug}/api/serviceImport', [MiniAppServiceRequestsController::class, 'serviceImport'])->name('miniapp.serviceImport');
    Route::post('/app/{slug}/api/starSubLink', [MiniAppServiceRequestsController::class, 'starSubLink'])->name('miniapp.starSubLink');
    Route::post('/app/{slug}/api/starSubCancel', [MiniAppServiceRequestsController::class, 'starSubCancel'])->name('miniapp.starSubCancel');
});
