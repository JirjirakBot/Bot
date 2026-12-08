<?php

namespace App\Console\Commands;

use App\Models\BotMessageExpiry;
use App\Models\Tenant;
use App\Support\PaymentMessages;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Throwable;

/**
 * Deletes the payment messages a shop asked to have removed from its customers' chats.
 *
 * See Support\PaymentMessages for what is recorded and why. This is the sweep: every row whose shop
 * still has the setting on and whose delay has passed is deleted through that shop's own bot, and
 * closed whatever Telegram says.
 *
 * ── No retry storms ─────────────────────────────────────────────────────────────────────────
 *
 * Telegram answers «message to delete not found» when the customer already deleted it and
 * «message can't be deleted» past its 48-hour limit, and neither will ever change its mind. So any
 * answer from Telegram except a 429 CLOSES the row: an error that repeated every five minutes for a
 * day is the thing this has to not become. A 429 or a network fault is left for the next run, and
 * given up on after three tries. Rows past 48 hours are closed without a call at all.
 *
 * Scoped to running shops (see sweepable()): a suspended shop's token is usually revoked, and sweeping
 * its rows would be one 401 per message forever. Its rows age out through the 48-hour close instead.
 * A reseller bot that is merely paused or switched off keeps its working token, and is swept.
 */
class ExpirePaymentMessagesCommand extends Command
{
    protected $signature = 'bot:expire-payment-messages';

    protected $description = 'Delete customer-side payment messages older than each shop\'s auto-delete delay';

    /** Rows handled per shop per run — a backlog drains over a few runs instead of one long one. */
    private const PER_TENANT = 300;

    private const MAX_ATTEMPTS = 3;

    /** Closed rows are kept this long for the settings screen's counters, then removed. */
    private const KEEP_DAYS = 7;

    public function handle(): int
    {
        // Past Telegram's window: nothing can delete these any more, so stop carrying them.
        BotMessageExpiry::acrossTenants()
            ->whereNull('done_at')
            ->where('created_at', '<', now()->subHours(PaymentMessages::TELEGRAM_LIMIT_HOURS))
            ->update(['done_at' => now(), 'outcome' => 'expired']);

        BotMessageExpiry::acrossTenants()
            ->whereNotNull('done_at')
            ->where('done_at', '<', now()->subDays(self::KEEP_DAYS))
            ->delete();

        $tenantIds = BotMessageExpiry::acrossTenants()
            ->whereNull('done_at')
            ->whereHas('tenant', fn ($q) => self::sweepable($q))
            ->distinct()
            ->pluck('tenant_id');

        $deleted = 0;
        foreach (Tenant::whereIn('id', $tenantIds)->where(fn ($q) => self::sweepable($q))->get() as $tenant) {
            // A shop that switched the feature off keeps its messages — including the ones recorded
            // while it was on. Nothing is deleted on a setting nobody holds any more.
            if (! PaymentMessages::enabled($tenant)) {
                continue;
            }
            $deleted += $this->sweep($tenant);
        }

        $this->info("Payment messages deleted: {$deleted}.");

        return self::SUCCESS;
    }

    /**
     * The shops whose bot may still be used to delete: running ones, and a reseller bot that is off
     * only by its own switches — paused by the reseller, disabled by its shop's admin, or stopped
     * with its whole reseller. Those tokens are still the reseller's and still work; only the webhook
     * went down, and the card numbers the setting promised to clear would otherwise sit in their
     * customers' chats until Telegram's window closed. A bot the reseller DELETED is not one of them
     * (its token may be serving another shop by now), and neither is a suspension by the operator.
     */
    private static function sweepable($query)
    {
        return $query->where('status', 'active')->orWhere(fn ($q) => $q
            ->where('type', 'reseller')
            ->whereNull('removed_at')
            ->whereIn('suspended_by', ['bot_paused', 'bot_disabled', 'reseller']));
    }

    private function sweep(Tenant $tenant): int
    {
        $bot = TelegramSender::bot($tenant);
        if ($bot === null) {
            return 0;
        }

        $rows = BotMessageExpiry::acrossTenants()
            ->where('tenant_id', $tenant->id)
            ->whereNull('done_at')
            ->where('created_at', '<=', now()->subHours(PaymentMessages::hours($tenant)))
            ->orderBy('id')
            ->limit(self::PER_TENANT)
            ->get();

        $deleted = 0;
        foreach ($rows as $row) {
            if (! TelegramSender::gate((string) $tenant->id)) {
                break; // the shop's send budget is spent; the rest wait for the next run
            }

            try {
                $bot->deleteMessage(chat_id: (int) $row->chat_id, message_id: (int) $row->message_id);
                $row->update(['done_at' => now(), 'outcome' => 'deleted']);
                $deleted++;
            } catch (TelegramException $e) {
                if ($e->getCode() === 429) {
                    $this->retryLater($row);

                    break;
                }
                // Not found, too old, chat gone, bot blocked — final answers, so the row is closed.
                $row->update(['done_at' => now(), 'outcome' => 'gone']);
            } catch (Throwable $e) {
                report($e);
                $this->retryLater($row);
            }
        }

        return $deleted;
    }

    private function retryLater(BotMessageExpiry $row): void
    {
        $attempts = (int) $row->attempts + 1;
        $row->update($attempts >= self::MAX_ATTEMPTS
            ? ['attempts' => $attempts, 'done_at' => now(), 'outcome' => 'failed']
            : ['attempts' => $attempts]);
    }
}
