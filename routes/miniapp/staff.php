<?php

use App\Http\Controllers\MiniAppStaffController;
use App\Http\Controllers\MiniAppStaffOpsController;
use App\Http\Controllers\MiniAppStaffTicketsController;
use App\Http\Middleware\BindTenantContext;
use Illuminate\Support\Facades\Route;

/*
| Mini app v2 — seller pages: today, receipts, tickets, stats, refunds, customers.
| Same contract as routes/miniapp.php: POST /app/{slug}/api/<name>, authenticated per request by
| Telegram's signed initData; read endpoints in the first group, anything that writes in the second.
|
| Every handler here answers 403 to anyone who is not an admin of the shop with the scope the
| matching bot screen asks for — see MiniAppStaffController::staff().
*/

// A receipt's photo and a ticket's attachment, through our proxy (a Telegram file URL carries the bot
// token). Signed GETs, so an <img> can show them: the signature is bound to the admin who was handed
// the link and the scope is re-checked on every request.
Route::get('/app/{slug}/staff/receipt/{payment}', [MiniAppStaffController::class, 'staffReceiptImage'])
    ->middleware([BindTenantContext::class, 'throttle:miniapp-file'])
    ->whereNumber('payment')
    ->name('miniapp.staffReceiptImage');
Route::get('/app/{slug}/staff/file/{message}', [MiniAppStaffTicketsController::class, 'staffTicketFile'])
    ->middleware([BindTenantContext::class, 'throttle:miniapp-file'])
    ->whereNumber('message')
    ->name('miniapp.staffTicketFile');

Route::middleware([BindTenantContext::class, 'throttle:miniapp-read'])->group(function () {
    Route::post('/app/{slug}/api/staffToday', [MiniAppStaffController::class, 'staffToday'])->name('miniapp.staffToday');
    Route::post('/app/{slug}/api/staffReceipts', [MiniAppStaffController::class, 'staffReceipts'])->name('miniapp.staffReceipts');
    Route::post('/app/{slug}/api/staffRefunds', [MiniAppStaffController::class, 'staffRefunds'])->name('miniapp.staffRefunds');
    Route::post('/app/{slug}/api/staffTickets', [MiniAppStaffTicketsController::class, 'staffTickets'])->name('miniapp.staffTickets');
    Route::post('/app/{slug}/api/staffTicket', [MiniAppStaffTicketsController::class, 'staffTicket'])->name('miniapp.staffTicket');
    Route::post('/app/{slug}/api/staffCanned', [MiniAppStaffTicketsController::class, 'staffCanned'])->name('miniapp.staffCanned');
    Route::post('/app/{slug}/api/staffStats', [MiniAppStaffOpsController::class, 'staffStats'])->name('miniapp.staffStats');
    Route::post('/app/{slug}/api/staffPanels', [MiniAppStaffOpsController::class, 'staffPanels'])->name('miniapp.staffPanels');
    Route::post('/app/{slug}/api/staffCustomerSearch', [MiniAppStaffOpsController::class, 'staffCustomerSearch'])->name('miniapp.staffCustomerSearch');
    Route::post('/app/{slug}/api/staffCustomer', [MiniAppStaffOpsController::class, 'staffCustomer'])->name('miniapp.staffCustomer');
    Route::post('/app/{slug}/api/staffCustomerLedger', [MiniAppStaffOpsController::class, 'staffCustomerLedger'])->name('miniapp.staffCustomerLedger');
});

Route::middleware([BindTenantContext::class, 'throttle:miniapp-write'])->group(function () {
    Route::post('/app/{slug}/api/staffReceiptApprove', [MiniAppStaffController::class, 'staffReceiptApprove'])->name('miniapp.staffReceiptApprove');
    Route::post('/app/{slug}/api/staffReceiptReject', [MiniAppStaffController::class, 'staffReceiptReject'])->name('miniapp.staffReceiptReject');
    Route::post('/app/{slug}/api/staffRefundDecide', [MiniAppStaffController::class, 'staffRefundDecide'])->name('miniapp.staffRefundDecide');
    Route::post('/app/{slug}/api/staffTicketReply', [MiniAppStaffTicketsController::class, 'staffTicketReply'])->name('miniapp.staffTicketReply');
    Route::post('/app/{slug}/api/staffTicketNote', [MiniAppStaffTicketsController::class, 'staffTicketNote'])->name('miniapp.staffTicketNote');
    Route::post('/app/{slug}/api/staffTicketReact', [MiniAppStaffTicketsController::class, 'staffTicketReact'])->name('miniapp.staffTicketReact');
    Route::post('/app/{slug}/api/staffTicketClose', [MiniAppStaffTicketsController::class, 'staffTicketClose'])->name('miniapp.staffTicketClose');
    Route::post('/app/{slug}/api/staffTicketArchive', [MiniAppStaffTicketsController::class, 'staffTicketArchive'])->name('miniapp.staffTicketArchive');
    Route::post('/app/{slug}/api/staffWalletAdjust', [MiniAppStaffOpsController::class, 'staffWalletAdjust'])->name('miniapp.staffWalletAdjust');
});
