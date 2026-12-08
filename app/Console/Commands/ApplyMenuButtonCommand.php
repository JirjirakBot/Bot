<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\BotMenuButton;
use Illuminate\Console\Command;

/**
 * Re-apply the composer menu button to shops that are already running.
 *
 * The button is set when a bot becomes a tenant's bot — webhook arming, provisioning, a change to the
 * mini-app row of the menu layout — and at no other time. That is right for a new shop and useless
 * for the ones already live: when the LABEL changed (from a right-to-left «مینی‌اپ» that Telegram drew
 * across the typing box, to «App»), every existing shop kept the old one until somebody happened to
 * re-arm its webhook. The seller's fix was «می نی اپ رو خاموش روشن کنید» — toggle the feature off and
 * on — which is a workaround for a correction that should have arrived on its own.
 *
 * So this exists to push it, per shop or across all of them. It writes only to Telegram, nothing in
 * the database, and it is safe to run again: setChatMenuButton is idempotent.
 */
class ApplyMenuButtonCommand extends Command
{
    protected $signature = 'bot:menu-button {tenant? : tenant slug or id} {--all : every active tenant with a bot token}';

    protected $description = "Point each bot's composer menu button at its own mini-app (or clear it)";

    public function handle(): int
    {
        $arg = $this->argument('tenant');

        if ($arg === null && ! $this->option('all')) {
            $this->error('Name a tenant, or pass --all.');

            return self::FAILURE;
        }

        $tenants = $arg !== null
            ? Tenant::query()->where('slug', $arg)->orWhere('id', $arg)->get()
            : Tenant::query()->where('status', 'active')->whereNotNull('bot_token')->orderBy('id')->get();

        if ($tenants->isEmpty()) {
            $this->error($arg !== null ? "Tenant [{$arg}] not found." : 'No active tenant has a bot token.');

            return self::FAILURE;
        }

        $done = 0;
        $failed = 0;

        foreach ($tenants as $tenant) {
            if (! trim((string) $tenant->bot_token)) {
                $this->line("— {$tenant->slug}: no bot token, skipped");

                continue;
            }

            // The URL, or null for a shop with no mini-app — which is written too, so a shop that has
            // opted out stops advertising one rather than keeping a button to a 404.
            $target = BotMenuButton::url($tenant) ?? 'commands';

            if (BotMenuButton::applyFor($tenant)) {
                $done++;
                $this->line("✅ {$tenant->slug}: {$target}");
            } else {
                $failed++;
                $this->line("❌ {$tenant->slug}: failed (see the log)");
            }
        }

        $this->info("Menu button applied to {$done} shop(s)".($failed > 0 ? ", {$failed} failed" : '').'.');

        return $failed > 0 && $done === 0 ? self::FAILURE : self::SUCCESS;
    }
}
