<?php

use App\Http\Controllers\MiniAppRewardsController;
use App\Http\Middleware\BindTenantContext;
use Illuminate\Support\Facades\Route;

/*
| Mini app v2 — trial, lucky wheel, raffle, referral page.
| Same contract as routes/miniapp.php: POST /app/{slug}/api/<name>, authenticated per request by
| Telegram's signed initData; read endpoints in the first group, anything that writes in the second.
*/

Route::middleware([BindTenantContext::class, 'throttle:miniapp-read'])->group(function () {
    Route::post('/app/{slug}/api/trial', [MiniAppRewardsController::class, 'trial'])->name('miniapp.trial');
    Route::post('/app/{slug}/api/lottery', [MiniAppRewardsController::class, 'lottery'])->name('miniapp.lottery');
    Route::post('/app/{slug}/api/raffles', [MiniAppRewardsController::class, 'raffles'])->name('miniapp.raffles');
    Route::post('/app/{slug}/api/referralClub', [MiniAppRewardsController::class, 'referralClub'])->name('miniapp.referralClub');
});

Route::middleware([BindTenantContext::class, 'throttle:miniapp-write'])->group(function () {
    Route::post('/app/{slug}/api/trialClaim', [MiniAppRewardsController::class, 'trialClaim'])->name('miniapp.trialClaim');
    Route::post('/app/{slug}/api/lotterySpin', [MiniAppRewardsController::class, 'lotterySpin'])->name('miniapp.lotterySpin');
    Route::post('/app/{slug}/api/raffleJoin', [MiniAppRewardsController::class, 'raffleJoin'])->name('miniapp.raffleJoin');
});
