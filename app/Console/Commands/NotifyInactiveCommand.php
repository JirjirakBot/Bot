<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Panel;
use App\Support\JsonFlag;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Console\Command;

/**
 * Nudges customers who bought a service but never connected within a grace window —
 * a common cause of "it doesn't work" tickets and silent churn. Sent once per account.
 * Per-tenant `cron_inactive` switch gates it; `last_connect_at` is populated by the
 * sync-accounts command from the panel's online list.
 *
 * That last sentence is a hard precondition, not a footnote: only 3x-ui implements listOnline().
 * Marzban and PasarGuard return an empty list, so `last_connect_at` stays NULL on their accounts
 * forever — and "never connected" was therefore true of EVERY service on those panels, including
 * the ones being used daily. This ran every day telling perfectly happy customers that their
 * service appeared unused, which is both wrong and the kind of message that prompts a refund
 * request. Accounts on a panel that cannot report are now skipped rather than assumed idle.
 */
class NotifyInactiveCommand extends Command
{
    protected $signature = 'bot:notify-inactive {--days=3 : Notify if not connected within this many days of purchase}'
        .' {--limit=300 : Max accounts to notify per run}';

    protected $description = 'Notify customers who have not connected to their new service';

    /** How long after purchase «you have not connected yet» is still worth saying. */
    private const WINDOW_DAYS = 30;

    public function handle(): int
    {
        $cutoff = now()->subDays((int) $this->option('days'));

        // Every skip that can be asked in SQL is asked there. Filtered in PHP over «the first N by
        // id», a customer already nudged, a panel that cannot report connections and a shop with the
        // nudge off were each skipped and never stamped — so they were the first N again tomorrow,
        // and a shop's newer customers were never reached. And a window: a service bought a month
        // ago that has never connected is not a «you have not connected yet» any more.
        $shops = SweepScope::tenantIds(fn ($t) => $t->bot_token && $t->switch('cron_inactive', true));
        $cap = max(1, (int) $this->option('limit'));

        $accounts = Account::with(['tenant', 'botUser', 'panel'])
            ->forActiveTenant()
            ->whereIn('tenant_id', $shops)
            ->where('status', 'active')
            ->whereNull('last_connect_at')
            ->where('created_at', '<', $cutoff)
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->inactive_notified'))
            ->whereHas('panel', fn ($q) => $q->whereIn('type', Panel::REPORTS_ONLINE))
            // A customer who blocked the bot cannot be nudged, and asking Telegram again costs the
            // same refused call it cost last time (BroadcastReach). Left unstamped, so they are
            // nudged the day they come back.
            ->whereHas('botUser', fn ($q) => $q->whereNull('blocked_bot_at'))
            ->lazyById(200);

        $notified = 0;

        foreach ($accounts as $account) {
            if ($notified >= $cap) {
                break;
            }
            // A null last_connect_at only means "not connected" on a panel that reports online
            // status at all. Elsewhere it means "we have no idea", which is not something to
            // message a paying customer about.
            if (! $account->panel?->reportsOnlineStatus()) {
                continue;
            }
            if (($account->meta['inactive_notified'] ?? false)) {
                continue;
            }
            if (! $account->tenant?->switch('cron_inactive', true)) {
                continue;
            }
            $chatId = $account->botUser?->telegram_id;
            if (! $account->tenant?->bot_token || ! $chatId) {
                continue;
            }

            // The service by the name the customer knows it by — it used to print the panel's
            // internal username — and the two things that get someone connected one tap away
            // instead of «go and find 📦 سرویس‌های من» (NotifyTrialNotConnectedCommand::keyboard).
            $text = "🔌 هنوز به سرویس خود متصل نشده‌اید؟\n"
                ."سرویس «{$account->displayName()}» فعال است اما اتصالی از آن ثبت نشده.\n\n"
                .'«🔗 دریافت لینک و QR» را بزنید و لینک را در برنامهٔ اتصال‌تان وارد کنید. اگر وصل نشد، «🔧 عیب‌یابی» علتش را پیدا می‌کند.';

            // A transient failure leaves the flag unset so tomorrow's run retries; a delivered
            // or permanently-undeliverable nudge is stamped so nobody is pestered twice.
            $outcome = TelegramSender::toTenantChat(
                $account->tenant,
                $chatId,
                fn ($bot) => $bot->sendMessage(text: $text, chat_id: (int) $chatId, reply_markup: NotifyTrialNotConnectedCommand::keyboard($account)),
            );
            if ($outcome !== 'failed') {
                $account->stampMeta(['inactive_notified' => true]);
            }
            $notified += $outcome === 'sent' ? 1 : 0;
        }

        $this->info("Notified {$notified} customers who never connected.");

        return self::SUCCESS;
    }
}
