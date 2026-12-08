<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Feedback;
use App\Panels\PanelAdapterFactory;
use App\Support\JsonFlag;
use App\Support\MoneyInFlight;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Removes burnt free-trial accounts from both the panel and the bot so they don't
 * linger and consume panel slots. A trial is "burnt" once its time or volume ended.
 * Per-tenant `cron_cleanup` switch gates deletion.
 */
class CleanupTrialsCommand extends Command
{
    protected $signature = 'bot:cleanup-trials {--limit=500 : Max trial accounts to process per run}';

    protected $description = 'Delete expired/over-quota trial accounts from panel and bot';

    public function handle(PanelAdapterFactory $factory): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $deleted = 0;
        $failed = 0;

        // "Is this a trial?" lives in a JSON meta blob (on the account or its order), so it can't
        // be expressed portably in SQL. Paging through the burnt accounts and stopping once we've
        // handled `limit` TRIALS is what keeps the cap meaningful: applying LIMIT to the raw query
        // and filtering afterwards meant that once a tenant accumulated more than `limit` older
        // non-trial expired accounts, every run filtered them all away and no trial was ever
        // cleaned up again.
        // Only trials and emergency configs, and only in shops with cleanup on — in SQL. It walked
        // every expired service in the fleet to find the few that were tests, and a shop with the
        // cleanup off was walked in full every fifteen minutes.
        $shops = SweepScope::tenantIds(fn ($t) => $t->switch('cron_cleanup', true));
        // A burnt trial the customer is paying to extend (the trial nudge sells extra days and
        // volume on exactly these) must still be there when that order runs — see MoneyInFlight.
        $held = MoneyInFlight::accountIds($shops);

        Account::with(['panel', 'tenant', 'order'])
            ->forActiveTenant()
            ->whereIn('tenant_id', $shops)
            ->when($held !== [], fn ($q) => $q->whereNotIn('accounts.id', $held))
            ->where(fn ($q) => JsonFlag::isTrue($q, 'accounts.meta->trial')
                ->orWhere(fn ($q) => JsonFlag::isTrue($q, 'accounts.meta->emergency'))
                ->orWhereHas('order', fn ($o) => $o->where(fn ($o) => JsonFlag::isTrue($o, 'orders.meta->trial')
                    ->orWhere(fn ($o) => JsonFlag::isTrue($o, 'orders.meta->emergency')))))
            // `disabled` is burnt only when the PANEL or an admin switched it off. The customer's own
            // «⏸» writes `disabled` too, with `paused_at` beside it — and a paused test still has its
            // time and volume: it was deleted within fifteen minutes and its owner sent «how was your
            // test?». A paused test goes once its clock (which keeps running) runs out, below.
            ->where(function ($q) {
                $q->whereIn('status', ['expired', 'limited'])
                    ->orWhere(fn ($q) => $q->where('status', 'disabled')->whereNull('meta->paused_at'))
                    ->orWhere(fn ($q) => $q->whereNotNull('expires_at')->where('expires_at', '<', now()));
            })
            ->orderBy('id')
            ->chunkById(200, function ($chunk) use ($limit, &$deleted, &$failed) {
                foreach ($chunk as $account) {
                    if ($deleted >= $limit) {
                        return false; // stop paging
                    }

                    $isTrial = (bool) ($account->meta['trial'] ?? $account->order?->meta['trial'] ?? false);
                    $isEmergency = (bool) ($account->meta['emergency'] ?? $account->order?->meta['emergency'] ?? false);
                    if (! $isTrial && ! $isEmergency) {
                        continue;
                    }
                    if (! $account->tenant?->switch('cron_cleanup', true)) {
                        continue;
                    }

                    // Ask the user to rate the trial BEFORE we delete the account (so we still have
                    // its reply-to message id). Emergency configs are a utility, not a trial — no survey.
                    // Only for a test THIS bot gave. One migrated from another bot was taken there, maybe
                    // months ago, and «how was your test?» about it reads as a message sent in error.
                    // Asked of the order as well as the account: every migrated order is stamped
                    // `imported`, whatever source key the account carries.
                    $migrated = ! $account->builtByBot() || (bool) ($account->order?->meta['imported'] ?? false);

                    // The panel first: a refusal keeps the row for the next run (Account::removeForSweep)
                    // — so the feedback question below is asked once, of a trial that is really going.
                    if (! $account->removeForSweep('trial')) {
                        $failed++;

                        continue;
                    }

                    if (! $isEmergency && ! $migrated) {
                        // One customer's failed survey must not stop every other trial's cleanup.
                        try {
                            $this->requestTrialFeedback($account);
                        } catch (Throwable $e) {
                            report($e);
                        }
                    }

                    MoneyInFlight::recordDeletion($account, 'system:cleanup-trials', null, $isEmergency ? 'burnt emergency config' : 'burnt free trial');
                    $account->delete();
                    $deleted++;
                }

                return true;
            });

        $this->info("Cleaned up {$deleted} burnt trials; {$failed} panel-side failures.");

        return self::SUCCESS;
    }

    /** Send the 1–5 satisfaction survey for an expiring trial (once per order), as a reply to the trial message. */
    private function requestTrialFeedback(Account $account): void
    {
        $tenant = $account->tenant;
        $order = $account->order;
        if (! $tenant?->bot_token || ! $order) {
            return;
        }
        if (Feedback::where('order_id', $order->id)->exists()) {
            return; // already asked
        }
        $chatId = BotUser::whereKey($account->bot_user_id)->value('telegram_id');
        if (! $chatId) {
            return;
        }

        $fb = Feedback::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $account->bot_user_id,
            'order_id' => $order->id,
            'account_ref' => $account->external_id,
            'kind' => 'trial',
            'score' => null,
        ]);

        $stars = ['۱', '۲', '۳', '۴', '۵'];
        $kb = InlineKeyboardMarkup::make()->addRow(
            ...array_map(
                fn (int $n) => InlineKeyboardButton::make($stars[$n - 1].'⭐️', callback_data: "trate:{$fb->id}:{$n}"),
                [1, 2, 3, 4, 5],
            ),
        );
        $text = "🎁 سرویس تست شما به پایان رسید.\nتجربه‌ات از کیفیت سرویس چطور بود؟ لطفاً امتیاز بده (۱ = ضعیف، ۵ = عالی):";
        $replyTo = $account->meta['trial_msg_id'] ?? null;

        // The trial message being replied to may be long gone (the customer cleared the chat):
        // Telegram then sends it as a plain message instead of refusing it. The refusal used to be
        // logged as an ERROR and the send repeated without the reply.
        TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
            text: $text,
            chat_id: (int) $chatId,
            reply_to_message_id: $replyTo ? (int) $replyTo : null,
            allow_sending_without_reply: true,
            reply_markup: $kb,
        ));
    }
}
