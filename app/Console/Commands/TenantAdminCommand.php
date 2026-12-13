<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\AdminPanelScope;
use Illuminate\Console\Command;

/**
 * Grant, revoke or list a shop's BOT admins from the server.
 *
 * The last way in. Bot admin rights live in `branding['admin_ids']`, and the two screens that edit
 * that list are both behind it: the bot's own «ادمین‌ها» screen needs you to be an admin already,
 * and the web console needs somebody to be able to log into the web console. A shop that loses its
 * list — an owner who changed Telegram accounts, a restore from a stale backup, the branding-wipe
 * this command was written alongside — has no route back that does not start here.
 *
 * It also turns the master switch back on, because the two failures arrive together: the shop that
 * cannot reach its admin panel is usually the shop somebody switched off first.
 */
class TenantAdminCommand extends Command
{
    protected $signature = 'bot:tenant-admin
        {tenant : the shop\'s slug, or its numeric id}
        {telegram_id? : the admin to add (omit to just list)}
        {--remove : remove this id instead of adding it}
        {--wake : also switch the bot master switch back on}';

    protected $description = 'List, add or remove a tenant bot admin (recovery path when nobody can get in)';

    public function handle(): int
    {
        $key = (string) $this->argument('tenant');
        $tenant = ctype_digit($key)
            ? Tenant::find((int) $key)
            : Tenant::where('slug', $key)->first();

        if (! $tenant) {
            $this->error("No tenant matches [{$key}]. Try `php artisan bot:tenant-admin --help`.");

            return self::FAILURE;
        }

        $branding = $tenant->branding ?? [];
        $admins = array_values(array_unique(array_map('intval', $branding['admin_ids'] ?? [])));

        $id = $this->argument('telegram_id');
        if ($id !== null) {
            if (! ctype_digit((string) $id)) {
                $this->error('The telegram id must be numeric — a @username will not do.');

                return self::FAILURE;
            }
            $id = (int) $id;

            if ($this->option('remove')) {
                $admins = array_values(array_filter($admins, fn (int $a): bool => $a !== $id));
                $this->info("Removed {$id}.");
            } elseif (! in_array($id, $admins, true)) {
                $admins[] = $id;
                $this->info("Added {$id}.");
            } else {
                $this->line("{$id} was already an admin.");
            }

            $branding['admin_ids'] = $admins;
            // A scope row for somebody no longer on the list would silently narrow them when
            // re-added later; and one left behind is what makes the two lists disagree.
            if ($this->option('remove')) {
                unset($branding['admin_scopes'][(string) $id]);
                // …and the panels they were limited to (AdminPanelScope), likewise.
                unset($branding[AdminPanelScope::KEY][(string) $id]);
            }
            $tenant->update(['branding' => $branding]);
        }

        if ($this->option('wake')) {
            $switches = $tenant->switches ?? [];
            $switches['bot'] = true;
            $tenant->update(['switches' => $switches]);
            $this->info('Master switch «bot» is on.');
        }

        $tenant->refresh();
        $this->line("Shop: {$tenant->name} ({$tenant->slug})");
        $this->line('Bot switch: '.($tenant->switch('bot', true) ? 'on' : 'OFF'));
        $this->line('Admins: '.(implode(', ', $tenant->branding['admin_ids'] ?? []) ?: '(none — nobody can administer this bot)'));

        return self::SUCCESS;
    }
}
