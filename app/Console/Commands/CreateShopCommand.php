<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Provisioning\ShopBootstrap;
use App\Services\Provisioning\TenantProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Create THE shop of a fresh install: its name, its Telegram bot and its first bot admin.
 *
 * The installer runs this once. It refuses to run twice — this edition hosts exactly one shop (plus
 * its resellers' own sub-bots, which the resellers create from inside the bot). See ShopBootstrap.
 *
 * The bot token is read from the SHOP_BOT_TOKEN environment variable by preference, for the same
 * reason bot:create-admin reads ADMIN_PASSWORD: an argument is visible in `ps` and shell history.
 */
class CreateShopCommand extends Command
{
    protected $signature = 'bot:create-shop
        {--name= : the shop\'s name}
        {--admin= : the Telegram numeric id of the first bot admin}
        {--token= : the bot token from @BotFather (prefer the SHOP_BOT_TOKEN env var)}
        {--slug= : short id used in the mini-app address (defaults to the name)}';

    protected $description = 'Create the one shop of this install (first-install step; refuses a second shop)';

    public function handle(ShopBootstrap $bootstrap, TenantProvisioner $provisioner): int
    {
        if ($existing = Tenant::root()) {
            $this->error(ShopBootstrap::alreadyExistsMessage($existing));

            return self::FAILURE;
        }

        // getenv(), not env(): a one-shot process variable the installer passes for this single run,
        // not application configuration (env() stops reading anything once config is cached).
        $name = (string) ($this->option('name') ?: (getenv('SHOP_NAME') ?: ''));
        $admin = (string) ($this->option('admin') ?: (getenv('SHOP_ADMIN_ID') ?: ''));
        $token = (string) ($this->option('token') ?: (getenv('SHOP_BOT_TOKEN') ?: ''));

        if ($name === '') {
            $name = (string) $this->ask('Shop name');
        }
        if ($admin === '') {
            $admin = (string) $this->ask('Your numeric Telegram id (message @userinfobot to find it) — you become the shop\'s first bot admin');
        }
        if ($token === '') {
            $token = (string) $this->secret('Bot token from @BotFather');
        }

        $validator = Validator::make(
            ['name' => trim($name), 'admin' => trim($admin), 'token' => trim($token)],
            [
                'name' => ['required', 'string', 'max:120'],
                'admin' => ['required', 'regex:/^\d{3,}$/'],
                'token' => ['required', 'regex:/^\d+:[A-Za-z0-9_-]{20,}$/'],
            ],
            [
                'admin.regex' => 'The admin id must be the numeric Telegram id — a @username will not do.',
                'token.regex' => 'That does not look like a bot token (it is «123456:ABC…» from @BotFather).',
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        try {
            $shop = $bootstrap->create([
                'name' => $name,
                'bot_token' => $token,
                'admin_ids' => [(int) $admin],
                'slug' => (string) $this->option('slug'),
            ]);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("✅ Shop created: {$shop->name} (slug {$shop->slug}).");

        // Never throws. A refusal here leaves the shop saved and only the webhook undone, so say how to finish.
        $armed = $provisioner->armOrFinishLater($shop);

        if ($armed['ok']) {
            $this->info('🤖 Bot @'.($armed['username'] ?? '—').' is connected — open it in Telegram and send /start.');
        } elseif ($armed['queued']) {
            $this->warn('Telegram did not answer; the webhook will be retried for an hour. Re-run `php artisan bot:set-webhook '.$shop->slug.'` to force it.');
        } else {
            $this->warn('The shop is saved but its bot is not connected yet ('.($armed['error'] ?? 'unknown').'). '
                .'Check that TELEGRAM_WEBHOOK_BASE_URL in the .env file is a public https address and the token, then run `php artisan bot:set-webhook '.$shop->slug.'` '
                .'or fix it in the web panel → «تنظیمات فروشگاه».');
        }

        return self::SUCCESS;
    }
}
