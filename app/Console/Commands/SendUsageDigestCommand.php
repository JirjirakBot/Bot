<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Support\Jalali;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Console\Command;

/**
 * Monthly personal usage summary: DM each active customer how much data they used and how long
 * is left — a gentle retention + renewal nudge. Opt-in via the `notify_usage_digest` switch;
 * sent at most once per calendar month per account (accounts.usage_digest_month).
 */
class SendUsageDigestCommand extends Command
{
    protected $signature = 'bot:usage-digest {--limit=1000 : Max accounts to process per run}';

    protected $description = 'Send customers a monthly personal usage summary';

    /** The digest goes out over the first days of a month — see handle(). */
    private const SEND_DAYS = 3;

    public function handle(): int
    {
        $month = now()->format('Y-m');

        // The first few days of the month, run daily: one run a month, capped, left whoever the cap
        // did not reach without their summary until next month — and then the same people again.
        if (now()->day > self::SEND_DAYS) {
            $this->info('Usage digests go out in the first '.self::SEND_DAYS.' days of the month.');

            return self::SUCCESS;
        }

        // Only shops that send it — it ships OFF, and as a PHP skip their rows, never stamped, were
        // the whole capped page.
        $shops = SweepScope::tenantIds(fn ($t) => $t->bot_token && $t->switch('notify_usage_digest', false));
        $cap = max(1, (int) $this->option('limit'));

        // The "already sent this month" gate belongs in the WHERE, not in the loop. Skipping it in
        // PHP meant the LIMIT was spent on the same lowest-id accounts every month — they were
        // selected, found to be already done, and `continue`d — so no account past the first page
        // of the id order ever received a digest at all.
        $accounts = Account::with(['tenant', 'botUser'])
            ->forActiveTenant()
            ->whereIn('tenant_id', $shops)
            ->where('status', 'active')
            // A pool-sold config has no panel, and so no traffic counter behind it: every figure in
            // this digest would read «۰ GB از نامحدود» for a customer who bought a ready account and
            // never had a connection to measure. In the WHERE rather than the loop for the same
            // reason the month gate is — a skip decided in PHP still spends the run's limit.
            ->whereNotNull('panel_id')
            ->where(fn ($q) => $q->whereNull('usage_digest_month')->orWhere('usage_digest_month', '!=', $month))
            ->lazyById(200);

        $sent = 0;
        foreach ($accounts as $account) {
            if ($sent >= $cap) {
                break;
            }
            $tenant = $account->tenant;
            $chatId = $account->botUser?->telegram_id;
            if (! $tenant?->bot_token || ! $chatId || $account->botUser?->is_banned) {
                continue;
            }
            if (! $tenant->switch('notify_usage_digest', false)) {
                continue;
            }

            $usedGb = round($account->used_traffic_bytes / 1073741824, 2);
            $limit = $account->usageCapLabel();
            $expiry = $account->expires_at ? Jalali::date($account->expires_at) : 'نامحدود';
            $daysLeft = $account->expires_at ? max(0, (int) now()->startOfDay()->diffInDays($account->expires_at->startOfDay(), false)) : null;
            $leftLine = $daysLeft !== null ? "\n⏳ روزهای باقی‌مانده: {$daysLeft}" : '';

            $text = "📊 خلاصه مصرف ماهانه\n━━━━━━━━━━━━━━\n"
                ."سرویس: {$account->external_id}\n"
                ."مصرف: {$usedGb} GB از {$limit}\n"
                ."📅 انقضا: {$expiry}{$leftLine}\n\n"
                .($account->isFairUse()
                    ? 'برای تمدید سرویس، به «📦 سرویس‌های من» مراجعه کنید.'
                    : 'برای تمدید یا افزایش حجم، به «📦 سرویس‌های من» مراجعه کنید.');

            $outcome = TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: $text,
                chat_id: (int) $chatId,
            ));
            // Only mark the month done when the digest is not coming back — otherwise a busy
            // queue silently costs the customer their monthly summary.
            if ($outcome !== 'failed') {
                $account->update(['usage_digest_month' => $month]);
            }
            $sent += $outcome === 'sent' ? 1 : 0;
        }

        $this->info("Sent {$sent} usage digests.");

        return self::SUCCESS;
    }
}
