<?php

use App\Http\Controllers\MiniAppBackgroundController;
use App\Http\Controllers\MiniAppCheckoutController;
use App\Http\Controllers\MiniAppController;
use App\Http\Middleware\BindTenantContext;
use Illuminate\Support\Facades\Route;

/*
| Telegram Mini-App — the shell page (GET) and its data API (POST).
| CSRF-exempt (loaded outside the web group): the API authenticates each request by
| verifying Telegram's signed initData, so there is no session/CSRF to protect.
|
| Two budget tiers. The signature is good authentication but it is not a budget: a valid initData
| stays usable for its whole freshness window, so anyone holding one could otherwise replay these
| endpoints without limit. The write tier is deliberately tighter because those endpoints move
| money, create orders, upload files and open tickets.
|
| Both are keyed PER TELEGRAM USER, per tenant — not per IP. This shop's customers are largely
| behind carrier-grade NAT, so an IP bucket would have hundreds of unrelated people (across
| different tenants) evicting one another from the app: a security control that reads as an
| outage. A generous per-IP ceiling still sits behind both tiers for a host rotating fake
| identities. See config/throttle.php and AppServiceProvider::registerRateLimiters().
|
| The limits are also only meaningful now that trusted proxies are scoped (see bootstrap/app.php):
| while any caller could spoof X-Forwarded-For, every IP-keyed bucket was a free refill.
*/

Route::get('/app/{slug}', [MiniAppController::class, 'page'])
    ->middleware([BindTenantContext::class, 'throttle:miniapp-read'])
    ->name('miniapp');

// The shop's background picture («🖼 عکس پس‌زمینه»), streamed from its disk under a versioned URL.
Route::get('/app/{slug}/bg', MiniAppBackgroundController::class)
    ->middleware([BindTenantContext::class, 'throttle:miniapp-file'])
    ->name('miniapp.background');

// A ticket attachment, through our proxy (the Telegram file URL carries the bot token). A signed GET
// rather than an initData POST so an <img> can show it and the webview can cache it.
Route::get('/app/{slug}/file/{message}', [MiniAppController::class, 'ticketFile'])
    ->middleware([BindTenantContext::class, 'throttle:miniapp-file'])
    ->whereNumber('message')
    ->name('miniapp.ticketFile');

// Reads: chatty by nature — the app refreshes these as the user navigates.
Route::middleware([BindTenantContext::class, 'throttle:miniapp-read'])->group(function () {
    Route::post('/app/{slug}/api/me', [MiniAppController::class, 'me'])->name('miniapp.me');
    Route::post('/app/{slug}/api/catalog', [MiniAppController::class, 'catalog'])->name('miniapp.catalog');
    Route::post('/app/{slug}/api/services', [MiniAppController::class, 'services'])->name('miniapp.services');
    Route::post('/app/{slug}/api/transactions', [MiniAppController::class, 'transactions'])->name('miniapp.transactions');
    Route::post('/app/{slug}/api/tickets', [MiniAppController::class, 'tickets'])->name('miniapp.tickets');
    Route::post('/app/{slug}/api/ticket', [MiniAppController::class, 'ticket'])->name('miniapp.ticket');
    // The open thread's live poll — every ~3s while it is on screen, so it lives in the read tier.
    Route::post('/app/{slug}/api/ticketPoll', [MiniAppController::class, 'ticketPoll'])->name('miniapp.ticketPoll');
    // QR rendering is CPU work, so it gets its own tighter budget within the read tier.
    Route::post('/app/{slug}/api/qr', [MiniAppController::class, 'qr'])
        ->middleware('throttle:miniapp-write')->name('miniapp.qr');
    // «همهٔ لینک‌های ساب»: reads the service's own subscription from its panel. Cached per account in
    // SubscriptionLinks, but a miss holds this worker on someone else's server for up to 8 s and the
    // cache is per ACCOUNT — a customer cycling through their services misses every time — so it
    // takes the tighter budget, as qr does.
    Route::post('/app/{slug}/api/sublinks', [MiniAppController::class, 'sublinks'])
        ->middleware('throttle:miniapp-write')->name('miniapp.sublinks');
    // Admin read: the shop's own menu layout, for the drag-and-drop editor. Read tier because it is
    // just a fetch; the endpoint answers 403 to everyone who does not administer the shop.
    Route::post('/app/{slug}/api/menu', [MiniAppController::class, 'menu'])->name('miniapp.menu');
    // «روش پرداخت»: the rails a top-up of this amount can be taken on; nothing is created.
    Route::post('/app/{slug}/api/topupRails', [MiniAppController::class, 'topupRails'])->name('miniapp.topupRails');
    Route::post('/app/{slug}/api/order', [MiniAppCheckoutController::class, 'order'])->name('miniapp.order');
    Route::post('/app/{slug}/api/orders', [MiniAppCheckoutController::class, 'orders'])->name('miniapp.orders');
});

// Writes: money, orders, uploads, tickets. A human cannot legitimately do these at speed.
Route::middleware([BindTenantContext::class, 'throttle:miniapp-write'])->group(function () {
    Route::post('/app/{slug}/api/renew', [MiniAppController::class, 'renew'])->name('miniapp.renew');
    Route::post('/app/{slug}/api/buy', [MiniAppController::class, 'buy'])->name('miniapp.buy');
    // Accepting the shop's rules is a record the shop keeps, so it is a write like the others.
    Route::post('/app/{slug}/api/rules', [MiniAppController::class, 'rules'])->name('miniapp.rules');
    Route::post('/app/{slug}/api/topup', [MiniAppController::class, 'topup'])->name('miniapp.topup');
    Route::post('/app/{slug}/api/receipt', [MiniAppController::class, 'receipt'])->name('miniapp.receipt');
    Route::post('/app/{slug}/api/service', [MiniAppController::class, 'service'])->name('miniapp.service');
    Route::post('/app/{slug}/api/wallet', [MiniAppController::class, 'wallet'])->name('miniapp.wallet');
    Route::post('/app/{slug}/api/ticketCreate', [MiniAppController::class, 'ticketCreate'])->name('miniapp.ticketCreate');
    Route::post('/app/{slug}/api/ticketReply', [MiniAppController::class, 'ticketReply'])->name('miniapp.ticketReply');
    Route::post('/app/{slug}/api/ticketReact', [MiniAppController::class, 'ticketReact'])->name('miniapp.ticketReact');
    Route::post('/app/{slug}/api/ticketEdit', [MiniAppController::class, 'ticketEdit'])->name('miniapp.ticketEdit');
    // Admin write: it changes what every customer of this shop sees on their main menu.
    Route::post('/app/{slug}/api/menuSave', [MiniAppController::class, 'menuSave'])->name('miniapp.menuSave');
    // A reseller's own order and colour for the servers in their bot — admin write, reseller bots only.
    Route::post('/app/{slug}/api/menuPanels', [MiniAppController::class, 'menuPanels'])->name('miniapp.menuPanels');
    Route::post('/app/{slug}/api/menuPanelsSave', [MiniAppController::class, 'menuPanelsSave'])->name('miniapp.menuPanelsSave');
    // The order-based checkout (v2): an invoice first, the charge second. See MiniAppCheckoutController.
    Route::post('/app/{slug}/api/checkoutOpen', [MiniAppCheckoutController::class, 'open'])->name('miniapp.checkoutOpen');
    Route::post('/app/{slug}/api/checkoutCode', [MiniAppCheckoutController::class, 'code'])->name('miniapp.checkoutCode');
    Route::post('/app/{slug}/api/checkoutPay', [MiniAppCheckoutController::class, 'pay'])->name('miniapp.checkoutPay');
});

// The rewrite's remaining endpoints, one file per area of the app (routes/miniapp/*.php): each
// declares its own read and write groups with the same two budget tiers as above.
foreach (glob(__DIR__.'/miniapp/*.php') ?: [] as $area) {
    require $area;
}
