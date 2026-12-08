<?php

use App\Http\Controllers\MiniAppBiometricController;
use App\Http\Middleware\BindTenantContext;
use Illuminate\Support\Facades\Route;

/*
| Mini app v2 — optional biometric confirmation for money-moving calls (Support\MiniAppBiometric).
| Same contract as the other areas: POST /app/{slug}/api/<name>, signed initData per request.
*/

Route::middleware([BindTenantContext::class, 'throttle:miniapp-read'])->group(function () {
    Route::post('/app/{slug}/api/biometricStatus', [MiniAppBiometricController::class, 'biometricStatus'])->name('miniapp.biometricStatus');
});

Route::middleware([BindTenantContext::class, 'throttle:miniapp-write'])->group(function () {
    Route::post('/app/{slug}/api/biometricRegister', [MiniAppBiometricController::class, 'biometricRegister'])->name('miniapp.biometricRegister');
    Route::post('/app/{slug}/api/biometricProof', [MiniAppBiometricController::class, 'biometricProof'])->name('miniapp.biometricProof');
});
