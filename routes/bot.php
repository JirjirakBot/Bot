<?php

use App\Http\Controllers\Bot\WebhookController;
use Illuminate\Support\Facades\Route;

/*
| Telegram webhook gateway — one route serves every tenant bot.
| Set each bot's webhook to: {APP_URL}/bot/webhook/{tenant.webhook_secret}
| with secret_token = the same webhook_secret.
*/
Route::post('/bot/webhook/{secret}', WebhookController::class)->name('bot.webhook');
