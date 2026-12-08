<?php

namespace App\Console\Commands;

use App\Bot\BotFactory;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * Ask each shop's bot what it is called, and write the answer down.
 *
 * `tenants.name` is set once, at signup, to the bot's USERNAME, and nothing has updated it since —
 * so a seller who changes their bot keeps the old one for ever. A shop can run @ExampleVpnBot
 * and was still called «OldName_bot» in its mini-app title, its storefront heading and its
 * <title> tag: the username of a bot it no longer uses. `bot_username` had been corrected, because
 * the panel's health check corrects that one; the display name nobody was storing at all.
 *
 * getMe() has carried both the whole time. `first_name` is «🛍 EXAMPLE SHOP» — the name the seller
 * actually chose, in front of their own customers — and it is a far better default for a shop than
 * any username. So it is stored under branding['bot_name'], which Tenant::brandName() reads after
 * the seller's own answer and before the stale row.
 *
 * Daily, not hourly: this is one API call per shop for a string that changes when somebody renames
 * a bot, which is roughly never. A failure is skipped rather than blanked — a shop whose token is
 * temporarily rejected must not lose the name it already had.
 */
class RefreshBotIdentityCommand extends Command
{
    protected $signature = 'bot:refresh-identity {--tenant= : only this tenant id}';

    protected $description = 'Refresh each shop bot username and display name from Telegram';

    public function handle(): int
    {
        $query = Tenant::query()
            ->whereNotNull('bot_token')
            ->where('bot_token', '!=', '')
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->when(! $this->option('tenant'), fn ($q) => $q->where('status', 'active'));

        $changed = 0;
        $failed = 0;

        foreach ($query->cursor() as $tenant) {
            try {
                $me = BotFactory::make($tenant->bot_token)->getMe();
            } catch (Throwable $e) {
                $failed++;
                $this->line("  #{$tenant->id} unreachable: ".mb_substr($e->getMessage(), 0, 80));

                continue;
            }

            $updates = [];
            $username = trim((string) ($me->username ?? ''));
            $display = trim((string) ($me->first_name ?? ''));

            if ($username !== '' && $username !== $tenant->bot_username) {
                $updates['bot_username'] = $username;
            }

            if ($display !== '' && $display !== ($tenant->branding['bot_name'] ?? null)) {
                $updates['branding'] = array_merge($tenant->branding ?? [], ['bot_name' => $display]);
            }

            if ($updates === []) {
                continue;
            }

            $tenant->update($updates);
            $changed++;
            $this->line("  #{$tenant->id} → @{$username} «{$display}»");
        }

        $this->info("Bot identity: {$changed} updated, {$failed} unreachable.");

        return self::SUCCESS;
    }
}
