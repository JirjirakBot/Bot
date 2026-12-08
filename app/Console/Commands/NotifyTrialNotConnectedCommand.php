<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Panel;
use App\Support\JsonFlag;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * A free test nobody has connected to yet, half an hour in: help them connect while it still runs.
 *
 * bot:notify-inactive says «you have not connected yet» three days after a purchase. A test lasts
 * two hours in most shops, so it was over long before that — almost no test was ever
 * nudged — and on a live shop about half of the test-takers never used a megabyte. A test that never connects
 * is a sale lost to a setup problem, not to the product.
 *
 * Under the same «🔌 اعلان عدم اتصال» switch, and stamped with the same `inactive_notified`, so one
 * person is never told twice. «Not connected» is only believed on evidence: the panel reports who
 * is online, the account has no connection and no traffic, and it was synced after the nudge
 * window opened — a sync that has not run since the test was made knows nothing yet.
 */
class NotifyTrialNotConnectedCommand extends Command
{
    protected $signature = 'bot:trial-connect-nudge {--limit=300 : Max tests to nudge per run}';

    protected $description = 'Help free-test users who have not connected yet, while the test still runs';

    /** Minutes after delivery before «not connected yet» is worth saying. */
    public const AFTER_MINUTES = 30;

    /** Past this, the test is a day old and the moment has gone. */
    public const LOOKBACK_HOURS = 24;

    /** A test with less than this left is not worth a setup guide. */
    public const MIN_LEFT_MINUTES = 15;

    /** Traffic under this is a client probing, not a connection anybody used. */
    public const USED_BYTES = 1048576;

    public function handle(): int
    {
        $shops = SweepScope::tenantIds(fn ($t) => $t->bot_token && $t->switch('cron_inactive', true));
        $cap = max(1, (int) $this->option('limit'));

        $accounts = Account::with(['tenant', 'botUser', 'panel'])
            ->forActiveTenant()
            ->whereIn('tenant_id', $shops)
            ->where('status', 'active')
            ->where(fn ($q) => JsonFlag::isTrue($q, 'meta->trial'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->inactive_notified'))
            ->where('created_at', '<=', now()->subMinutes(self::AFTER_MINUTES))
            ->where('created_at', '>=', now()->subHours(self::LOOKBACK_HOURS))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()->addMinutes(self::MIN_LEFT_MINUTES)))
            ->whereNull('last_connect_at')
            ->where(fn ($q) => $q->whereNull('used_traffic_bytes')->orWhere('used_traffic_bytes', '<', self::USED_BYTES))
            ->whereNotNull('last_sync_at')
            ->whereHas('panel', fn ($q) => $q->whereIn('type', Panel::REPORTS_ONLINE))
            ->whereHas('botUser', fn ($q) => $q->whereNull('blocked_bot_at'))
            ->lazyById(200);

        $sent = 0;
        foreach ($accounts as $account) {
            if ($sent >= $cap) {
                break;
            }
            // Evidence, not absence: a sync from before the window opened has not looked yet.
            if ($account->last_sync_at->lt($account->created_at->copy()->addMinutes(self::AFTER_MINUTES - 5))) {
                continue;
            }
            $chatId = $account->botUser?->telegram_id;
            if (! $account->tenant || ! $chatId) {
                continue;
            }

            $outcome = TelegramSender::toTenantChat(
                $account->tenant,
                $chatId,
                fn ($bot) => $bot->sendMessage(
                    text: self::text($account),
                    chat_id: (int) $chatId,
                    reply_markup: self::keyboard($account),
                ),
            );
            // As notify-inactive: a transient failure retries next run; delivered or undeliverable is stamped.
            if ($outcome !== 'failed') {
                $account->stampMeta(['inactive_notified' => true]);
            }
            $sent += $outcome === 'sent' ? 1 : 0;
        }

        $this->info("Nudged {$sent} free tests that had not connected.");

        return self::SUCCESS;
    }

    public static function text(Account $account): string
    {
        $left = $account->expires_at ? (int) now()->diffInMinutes($account->expires_at) : null;
        $when = match (true) {
            $left === null => '',
            $left >= 120 => ' — هنوز '.Num::persian((string) intdiv($left, 60)).' ساعت از آن مانده',
            default => ' — هنوز '.Num::persian((string) $left).' دقیقه از آن مانده',
        };

        return "🔌 هنوز به سرویس تست «{$account->displayName()}» وصل نشده‌اید{$when}.\n\n"
            ."۱. «🔗 دریافت لینک و QR» را بزنید و لینک را کپی کنید.\n"
            ."۲. آن را در برنامهٔ اتصال گوشی یا کامپیوترتان وارد کنید (Import from clipboard).\n"
            ."۳. روی اتصال بزنید.\n\n"
            .'اگر باز هم وصل نشد، به پشتیبانی پیام بدهید.';
    }

    public static function keyboard(Account $account): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔗 دریافت لینک و QR', callback_data: "svclink:{$account->id}"));

        // The shop's own app links and FAQ, when it has written any (HomeScreen::help).
        $source = OfferCode::source($account->tenant);
        if (! empty($source->branding['apps']) || ! empty($source->branding['faqs'])) {
            $kb->addRow(InlineKeyboardButton::make('📲 برنامه‌ها و راهنما', callback_data: 'menu:help'));
        }

        return $kb;
    }
}
