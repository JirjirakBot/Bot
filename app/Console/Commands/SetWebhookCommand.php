<?php

namespace App\Console\Commands;

use App\Bot\BotFactory;
use App\Models\Tenant;
use App\Support\BotMenuButton;
use Illuminate\Console\Command;
use Throwable;

class SetWebhookCommand extends Command
{
    protected $signature = 'bot:set-webhook {tenant : tenant slug or id} {--url= : public base URL (defaults to config)}';

    protected $description = 'Register the Telegram webhook for a tenant bot (via the configured proxy)';

    public function handle(): int
    {
        $arg = $this->argument('tenant');
        $tenant = Tenant::query()->where('slug', $arg)->orWhere('id', $arg)->first();

        if (! $tenant) {
            $this->error("Tenant [{$arg}] not found.");

            return self::FAILURE;
        }

        if (! $tenant->bot_token) {
            $this->error("Tenant [{$tenant->slug}] has no bot_token set.");

            return self::FAILURE;
        }

        $base = rtrim($this->option('url') ?: (string) config('services.telegram.webhook_base_url'), '/');

        if (! $base) {
            $this->error('No webhook base URL. Pass --url= or set TELEGRAM_WEBHOOK_BASE_URL.');

            return self::FAILURE;
        }

        $url = "{$base}/bot/webhook/{$tenant->webhook_secret}";
        $bot = BotFactory::make($tenant->bot_token, $tenant);

        try {
            $me = $bot->getMe();
            $bot->setWebhook($url, secret_token: $tenant->webhook_secret);
        } catch (Throwable $e) {
            $this->error('Failed to set webhook: '.$e->getMessage());

            return self::FAILURE;
        }

        // The bot's own mini-app, on its own menu button. Nothing used to set this, so the blue
        // button beside the message box showed whatever URL had last been typed into BotFather —
        // which when one install runs several shops meant one seller's customers opening another
        // seller's storefront. See BotMenuButton.
        $menu = BotMenuButton::apply($bot, $tenant);

        $this->info("✅ Webhook set for @{$me->username}");
        $this->line("   {$url}");
        $this->line('   '.($menu
            ? '🚀 menu button → '.(BotMenuButton::url($tenant) ?? 'commands (no public mini-app URL)')
            : '⚠️ menu button not set (see log)'));

        return self::SUCCESS;
    }
}
