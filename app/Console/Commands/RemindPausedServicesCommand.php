<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «⏸ سرویس شما هنوز متوقف است» — the reminder the pause button needs to be safe.
 *
 * A customer can pause their own service from the card. It is the right feature — somebody travelling
 * for a fortnight should not be paying for a connection they are not using — and it has one failure
 * mode that belongs to the shop rather than to them: the clock does not stop.
 *
 * `expires_at` keeps running while a service is disabled. So «I'll pause it for a week» becomes a
 * service that quietly expires while switched off, and the first thing the customer hears is that
 * the time they paid for is gone. They did not do anything wrong; the button simply did not mention
 * the one thing about it that matters.
 *
 * So: one message, once, three days in. It says how long it has been off and when the service expires
 * anyway, and it puts «فعال‌سازی» under it. Three days rather than one, because a short pause is a
 * deliberate thing somebody is still thinking about; and once rather than daily, because a reminder
 * that repeats is a notification people turn off.
 *
 * ── Why the stamp is on the account rather than a table ─────────────────────────────────────
 *
 * `meta.paused_reminded_at` is written when the reminder goes out and cleared when the service comes
 * back, so the next pause is reminded about too. A customer who pauses, resumes and pauses again is
 * a customer who is using the feature, not one to stay quiet at.
 */
class RemindPausedServicesCommand extends Command
{
    protected $signature = 'bot:paused-reminder {--limit=500 : Max paused services to process per run}';

    protected $description = 'Remind customers whose service has been paused for days that its expiry still runs';

    /** How long a service has to sit paused before the reminder is worth sending. */
    private const QUIET_HOURS = 72;

    public function handle(): int
    {
        $accounts = Account::with(['tenant', 'botUser'])
            // Scoped to shops that are actually trading: a suspended tenant's rows keep their own
            // status, so without this the sweep would DM the customers of a shop that has been shut
            // off — see Account::forActiveTenant().
            ->forActiveTenant()
            ->where('status', 'disabled')
            // JSON paths, because the pause stamp rides in `meta` beside the rest of a service's
            // customer-set state rather than owning a column of its own.
            ->whereNotNull('meta->paused_at')
            ->where('meta->paused_at', '<=', now()->subHours(self::QUIET_HOURS)->toDateTimeString())
            ->whereNull('meta->paused_reminded_at')
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $sent = 0;
        foreach ($accounts as $account) {
            $tenant = $account->tenant;
            $user = $account->botUser;
            $chatId = $user?->telegram_id;

            if (! $tenant?->bot_token || ! $chatId || $user?->is_banned) {
                continue;
            }
            if (! $tenant->switch('bot', true)) {
                continue;
            }

            // An already-expired service has nothing left to warn about: the thing this message
            // exists to prevent has happened, and saying it now is only rubbing it in. The expiry
            // reminder owns that conversation.
            if ($account->expires_at && $account->expires_at->isPast()) {
                $account->stampMeta(['paused_reminded_at' => now()->toDateTimeString()]);

                continue;
            }

            // A stamp this sweep cannot read must not end the run for every other customer of every
            // other shop. Re-stamped as «paused now», which is the only honest reading of a date that
            // cannot be read — and three days from now the reminder goes out like any other.
            try {
                $pausedAt = Carbon::parse((string) $account->meta['paused_at']);
            } catch (Throwable) {
                $account->stampMeta(['paused_at' => now()->toDateTimeString()]);

                continue;
            }
            $days = max(1, (int) $pausedAt->diffInDays(now()));
            $lines = [
                Ui::field('📦', 'سرویس', $account->displayName()),
                Ui::field('⏸', 'مدت توقف', Num::persian((string) $days).' روز'),
            ];
            if ($account->expires_at) {
                $lines[] = Ui::field('📅', 'تاریخ انقضا', Jalali::date($account->expires_at));
                $lines[] = '';
                $lines[] = '⚠️ توقف سرویس، تاریخ انقضا را جلو نمی‌اندازد — زمان همچنان می‌گذرد.';
            }
            $lines[] = '';
            $lines[] = 'اگر دیگر به آن نیاز ندارید همین‌طور بماند؛ وگرنه با یک تپ فعالش کنید.';

            $kb = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('▶️ فعال‌سازی سرویس', callback_data: "svcstatus:{$account->id}", style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make('📦 مشاهده سرویس', callback_data: "svc:{$account->id}"));

            try {
                $outcome = TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                    text: Ui::screen('⏸ سرویس شما هنوز متوقف است', ...$lines),
                    chat_id: (int) $chatId,
                    reply_markup: $kb,
                ));

                // Burnt only once it truly went out: a send that failed is a customer who was not
                // warned, and the one-shot stamp would mean they never are.
                if ($outcome !== 'failed') {
                    $account->stampMeta(['paused_reminded_at' => now()->toDateTimeString()]);
                    $sent += $outcome === 'sent' ? 1 : 0;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->info("paused reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
