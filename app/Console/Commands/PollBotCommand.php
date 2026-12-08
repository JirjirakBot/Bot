<?php

namespace App\Console\Commands;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use SergiX44\Nutgram\RunningMode\Polling;
use Throwable;

/**
 * Runs a tenant bot in long-polling mode — no public webhook URL needed, only an
 * outbound path to api.telegram.org (set TELEGRAM_PROXY if it's blocked). Ideal for
 * local testing from a restricted network.
 */
class PollBotCommand extends Command
{
    protected $signature = 'bot:poll {tenant : tenant slug or id}';

    protected $description = 'Run a tenant bot in long-polling mode (local/dev, no public URL)';

    public function handle(): int
    {
        $arg = $this->argument('tenant');
        $tenant = Tenant::query()->where('slug', $arg)->orWhere('id', $arg)->first();

        if (! $tenant?->bot_token) {
            $this->error("Tenant [{$arg}] not found or has no bot_token.");

            return self::FAILURE;
        }

        $bot = BotFactory::make($tenant->bot_token, $tenant);

        try {
            $me = $bot->getMe();
            $bot->deleteWebhook(); // polling and webhook are mutually exclusive
        } catch (Throwable $e) {
            $this->error('Cannot reach Telegram: '.$e->getMessage());
            $this->line('→ Set TELEGRAM_PROXY to a proxy that can reach api.telegram.org.');

            return self::FAILURE;
        }

        $bot->setRunningMode(Polling::class);
        BotHandlers::register($bot, $tenant);

        $this->info("🤖 Polling as @{$me->username} for tenant [{$tenant->slug}] — Ctrl+C to stop.");
        // Inside the tenant's context, as WebhookController runs every update — without it the
        // BelongsToTenant scope narrows nothing here, so a dev polling session showed behaviour
        // (a sub-bot reading its parent's scoped rows) that production never has.
        TenantContext::for($tenant, fn () => $bot->run());

        return self::SUCCESS;
    }
}
