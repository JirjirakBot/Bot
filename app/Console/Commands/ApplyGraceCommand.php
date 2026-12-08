<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Plan;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ReEnable;
use App\Support\FixedTerms;
use App\Support\Jalali;
use App\Support\JsonFlag;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Grace period after expiry (feature #4): when a real (non-trial, non-emergency) paid service
 * lapses and the seller has configured `grace_days` > 0, silently extend the account on the panel
 * by that many days so the customer stays connected long enough to renew — then DM them that the
 * grace window is running. Granted at most once per billing period (meta.grace_granted), cleared
 * by renew()/addTime() so the next cycle can grace again. Read from the source (parent) tenant so
 * a reseller inherits its seller's grace policy.
 */
class ApplyGraceCommand extends Command
{
    protected $signature = 'bot:apply-grace {--limit=300 : Max recently-expired accounts to process per run}';

    protected $description = 'Grant a post-expiry grace window to lapsed customers so they can renew';

    public function handle(PanelAdapterFactory $factory): int
    {
        // Just-lapsed real services. A short look-back keeps this to accounts that crossed expiry
        // recently; grace_granted gating prevents re-granting on later runs.
        //
        // Every exclusion is SQL rather than a filter over the fetched page, because the ones this
        // skips are PERMANENT residents of the window: an account granted grace keeps its
        // `grace_granted` flag until it renews, and a trial never becomes eligible at all. Filtered
        // in PHP they still consumed the `--limit` page, and `orderBy('id')` gives that page to the
        // oldest rows — so a shop with more than `limit` recent expiries re-read the same already-
        // granted accounts every fifteen minutes and granted grace to nobody new. Silent, and worst
        // on the shops with the most customers to lose.
        // Only shops that grant grace, decided per SHOP before any row is read. Grace ships at zero
        // days, so as a PHP skip over «the first N» the shops without it filled the page with rows
        // nothing ever stamped, and the ones with it — later ids — were never reached.
        $shops = SweepScope::tenantIds(fn ($t) => $t->switch('bot', true)
            && (int) ((($t->type === 'reseller' && $t->parent) ? $t->parent : $t)->branding['grace_days'] ?? 0) > 0);
        $cap = max(1, (int) $this->option('limit'));

        $accounts = Account::with(['tenant.parent', 'botUser', 'panel', 'order.plan'])
            ->forActiveTenant()
            ->whereIn('tenant_id', $shops)
            ->whereNotNull('panel_id')
            ->whereNotNull('external_id')
            // A reserved renewal is the extension: a grace date on the panel would push out the very
            // moment it switches to the new period.
            ->withoutReservation()
            ->whereIn('status', ['active', 'limited', 'expired'])
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now()->subDays(2), now()])
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'accounts.meta->grace_granted'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'accounts.meta->trial'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'accounts.meta->emergency'))
            ->whereDoesntHave('order', fn ($q) => JsonFlag::isTrue($q, 'orders.meta->trial'))
            ->lazyById(200);

        $granted = 0;
        foreach ($accounts as $account) {
            if ($granted >= $cap) {
                break;
            }
            $tenant = $account->tenant;
            $panel = $account->panel;
            $chatId = $account->botUser?->telegram_id;
            if (! $tenant || ! $panel || ! $account->external_id) {
                continue;
            }
            // A grace period is an extend(); a fixed-plan panel (IBSng) has none to give, and asking would only
            // record a refusal against every lapsed service on it.
            if (! $panel->controlsRunningAccounts() || FixedTerms::partialTimeBlocked($account)) {
                continue;
            }
            if (! $tenant->switch('bot', true)) {
                continue;
            }

            // Grace policy lives on the source (parent) tenant for resellers.
            $source = ($tenant->type === 'reseller' && $tenant->parent) ? $tenant->parent : $tenant;
            $graceDays = (int) ($source->branding['grace_days'] ?? 0);
            if ($graceDays <= 0) {
                continue;
            }

            // Never longer than the plan itself: see Plan::graceHours().
            $graceHours = $account->order?->plan?->graceHours($graceDays) ?? $graceDays * 24;
            $graceEnd = $account->expires_at->copy()->addHours($graceHours);
            if ($graceEnd->isPast()) {
                // Look-back window is wider than some grace windows; nothing to extend.
                continue;
            }

            // A refusal already recorded against THIS expiry is not asked again. See recordFailure().
            $period = $account->expires_at->toDateTimeString();
            $failed = $account->meta['grace_failed'] ?? null;
            if (is_array($failed) && ($failed['for'] ?? null) === $period && ! empty($failed['gave_up'])) {
                continue;
            }

            try {
                $adapter = $factory->make($panel);
                $result = $adapter->extend($account->external_id, $graceEnd);
                // The notice below promises «ارتباط‌تان قطع نشود», and on x-ui the connection was
                // already cut: the panel disables a client the moment it expires, and a new date
                // alone does not switch it back on. See ReEnable.
                ReEnable::afterNewPeriod($adapter, $account, $result);
                $account->update([
                    'expires_at' => $result->expiresAt ?? $graceEnd,
                    'status' => 'active',
                    'last_sync_at' => now(),
                    'meta->grace_granted' => true,
                    'meta->grace_until' => $graceEnd->toDateTimeString(),
                ]);

                if ($chatId && ! $account->botUser?->is_banned && $tenant->bot_token) {
                    // The two things a grace notice has to answer and this one did not: WHICH
                    // service, and until WHEN. A customer with three subscriptions could not tell
                    // which had lapsed, and «چند روز مهلت» is not a date — the one number they need
                    // in order to act is the day the connection really stops.
                    $text = "⏳ مهلت تمدید فعال شد\n"
                        ."━━━━━━━━━━━━━━\n"
                        .'📦 سرویس: '.$account->displayName()."\n"
                        .'📅 مهلت تا: '.Jalali::date($graceEnd).' ('.Plan::durationPhrase($graceHours).")\n\n"
                        ."سرویس شما به پایان رسیده بود، اما برای اینکه ارتباط‌تان قطع نشود تا این تاریخ باز نگه داشته شد.\n"
                        ."پس از آن، بدون تمدید قطع می‌شود.\n\n"
                        .'🙏 لطفاً همین حالا تمدید کنید تا بدون وقفه ادامه دهید.';
                    TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                        text: $text,
                        chat_id: (int) $chatId,
                        reply_markup: InlineKeyboardMarkup::make()
                            ->addRow(InlineKeyboardButton::make('🔄 تمدید سرویس', callback_data: 'menu:services')),
                    ));
                }
                $granted++;
            } catch (Throwable $e) {
                // A service the panel no longer has (its own auto-delete of expired users, or the
                // seller removed it) is a state, not a fault: recordFailure() writes it on the
                // account and never asks again. Reported, it was 24 ERRORs in three days.
                if (! ($e instanceof PanelRequestFailed && $e->isNotFound())) {
                    report($e);
                }
                $this->recordFailure($account, $period, $e);
            }
        }

        $this->info("Grace windows granted: {$granted}.");

        return self::SUCCESS;
    }

    /** A panel having a bad few minutes gets this many runs (fifteen minutes apart) to recover. */
    private const MAX_TRANSIENT_ATTEMPTS = 6;

    /**
     * Remember that the panel refused grace for this expiry, so the next run does not simply ask again.
     *
     * Nothing used to be written on a failure, and this sweep re-reads every account that lapsed in
     * the last two days every fifteen minutes — so one refusal became ~190 identical calls and
     * errors: twelve accounts produced hundreds in two days. Two of them were answers no
     * retry changes: «User not found» (the service was deleted on the panel) and PasarGuard's
     * «Expire cannot exceed 1.17 months from now» (a policy on the admin). Those give up at once.
     * Anything else — a 5xx, a timeout, a dead token — may clear up, so it is retried, a bounded
     * number of times.
     *
     * Keyed to the EXPIRY it was attempted for rather than a bare flag: renew() and addTime() move
     * the expiry, so the next time the service lapses it is a new period with a fresh chance, and
     * nothing that grants a new period has to know to clear this.
     */
    private function recordFailure(Account $account, string $period, Throwable $e): void
    {
        $permanent = $e instanceof PanelRequestFailed && $e->isRejection();
        $previous = $account->meta['grace_failed'] ?? null;
        $attempts = 1 + ((is_array($previous) && ($previous['for'] ?? null) === $period) ? (int) ($previous['attempts'] ?? 0) : 0);

        try {
            $account->update(['meta->grace_failed' => [
                'for' => $period,
                'reason' => match (true) {
                    $e instanceof PanelRequestFailed && $e->isNotFound() => 'not_found',
                    $permanent => 'rejected',
                    default => 'transient',
                },
                'attempts' => $attempts,
                'gave_up' => $permanent || $attempts >= self::MAX_TRANSIENT_ATTEMPTS,
                'error' => mb_substr($e->getMessage(), 0, 300),
                'at' => now()->toDateTimeString(),
            ]]);
        } catch (Throwable $write) {
            report($write);
        }
    }
}
