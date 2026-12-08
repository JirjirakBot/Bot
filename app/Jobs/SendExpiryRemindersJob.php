<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\MeteredBilling;
use App\Support\Jalali;
use App\Support\NextPlanRenewal;
use App\Support\NoticeLedger;
use App\Support\OfferCode;
use App\Support\ServiceKeyboard;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Expiry reminders for ONE tenant.
 *
 * Split out of bot:expiry-reminders so tenants remind in parallel. The command used to walk every
 * tenant's due accounts itself, sending inline from the scheduler — and because Telegram's send
 * budget is per BOT, while that loop was cross-tenant and serial, the whole reminder
 * throughput was one tenant's ~28 messages/second rather than 28/s per tenant. Hundreds of shops with 150
 * due reminders each is tens of thousands of messages: many minutes of a single process, every hour, with
 * every other cron in that tick queued up behind it.
 *
 * One job per tenant means the wall-clock is the slowest single shop, and each shop draws on its
 * own rate budget across the bulk workers.
 */
class SendExpiryRemindersJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /** A big shop's reminder run has to sit out Telegram back-offs; well under the bulk timeout. */
    public int $timeout = 1800;

    public function __construct(public int $tenantId)
    {
        $this->onQueue('bulk');
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // The command runs hourly; a shop whose run is still going must not be started again.
        return [(new WithoutOverlapping('expiry-reminders:'.$this->tenantId))->dontRelease()->expireAfter(1800)];
    }

    public function handle(): int
    {
        $tenant = Tenant::find($this->tenantId);
        // Re-asked here, not only by the command: a run queued before the shop (or its parent
        // seller) was suspended still starts after it, and would remind through a dead shop's bot.
        if (! $tenant?->bot_token || ! $tenant->isOperational() || ! $tenant->switch('cron_expiry', true)) {
            return 0;
        }

        $sent = 0;

        // chunkById, not get(): this matches every service expiring in the next three days, which
        // on a big shop is the whole set — hydrating it at once is what used to OOM the run.
        // `order.plan` is eager-loaded because the reminder's volume line asks each service whether
        // its plan bills by the gigabyte; without it that is two lazy queries per recipient.
        Account::with(['botUser', 'order.plan'])
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'limited'])   // see SendExpiryRemindersCommand
            ->withoutReservation()   // a reserved renewal starts by itself; reminding is noise
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now(), now()->addDays(3)])
            ->orderBy('id')
            ->chunkById(500, function ($accounts) use ($tenant, &$sent) {
                foreach ($accounts as $account) {
                    $sent += $this->remind($tenant, $account) ? 1 : 0;
                }
            });

        return $sent;
    }

    /**
     * Which reminder (0, 1 or 3 days) a service is due, or null when none is yet.
     *
     * A SHORT plan is inside the three-day window from the minute it is bought, so a «۱۲ ساعته»
     * customer was told «امروز منقضی می‌شود — همین حالا تمدید کنید» within the hour of paying. A
     * service is reminded only in the last half of its plan's own length; for any plan longer
     * than six days that is the whole window, exactly as before.
     */
    public static function offsetFor(Account $account): ?int
    {
        if (! $account->expires_at) {
            return null;
        }

        $plan = $account->order?->plan;
        if ($plan && $plan->hasExpiry()
            && now()->diffInMinutes($account->expires_at, false) > intdiv($plan->durationHours() * 60, 2)) {
            return null;
        }

        $daysLeft = (int) now()->startOfDay()->diffInDays($account->expires_at->startOfDay(), false);

        // Map remaining days onto the nearest not-yet-passed reminder offset.
        return match (true) {
            $daysLeft <= 0 => 0,
            $daysLeft === 1 => 1,
            $daysLeft <= 3 => 3,
            default => null,
        };
    }

    /** Remind one customer about one service, at most once per reminder offset. */
    private function remind(Tenant $tenant, Account $account): bool
    {
        // Re-asked on the row in hand: it may have been reserved after the page was read.
        if (NextPlanRenewal::reserved($account) !== null) {
            return false;
        }
        $plan = $account->order?->plan;
        $offset = self::offsetFor($account);
        if ($offset === null) {
            return false;
        }

        // The stamps this account in hand carries are only a first look — cheap, and right nearly
        // always. The decision that counts is taken again inside NoticeLedger, against the row as it
        // is now, because the WGPanel webhook sends these same reminders.
        if (in_array($offset, $account->meta['reminders_sent'] ?? [], true)) {
            return false;
        }

        $chatId = $account->botUser?->telegram_id;
        if (! $chatId) {
            return false;
        }

        // Only a delivered reminder is stamped. A transient failure leaves the offset unclaimed so
        // the next hourly run tries again; a permanently-unreachable customer is stamped so we
        // stop re-attempting them every hour forever.
        return NoticeLedger::run($account, 'reminders_sent', fn (array $sent) => in_array($offset, $sent, true) ? null : [
            'send' => fn () => self::deliver($tenant, $account, $chatId, $offset, $plan),
            'record' => [$offset],
        ]);
    }

    /**
     * The reminder itself — what the customer reads and the buttons under it.
     *
     * Through the shared gate: one cached bot per tenant instead of a fresh Nutgram (and
     * Guzzle client) per recipient, the fleet-wide send budget, and a 429 waited out rather
     * than swallowed as "this customer blocked us".
     *
     * Public so the WGPanel webhook (`account.expiring_soon`) says exactly the same thing, and so a
     * reminder sent from there is the one this job then finds stamped.
     */
    public static function deliver(Tenant $tenant, Account $account, int|string $chatId, int $offset, ?Plan $plan): string
    {
        $when = $offset === 0 ? 'امروز' : "تا {$offset} روز دیگر";

        // What a renewal notice is actually FOR is a decision, and a decision needs the other half of
        // the picture. The date alone answers «when», and the two questions the customer opens the
        // bot to check are «چقدر حجم برایم مانده؟» — because a service with 90 GB left and one that
        // ran out last week are not the same renewal — and «اگر دیر کنم چه می‌شود؟». Both are known
        // here and neither costs a query: the volume is on the row, and the grace window is the
        // shop's own setting, read from the source tenant so a reseller inherits its seller's.
        $left = self::volumeLine($account);
        $grace = (int) (OfferCode::source($tenant)->branding['grace_days'] ?? 0);
        // In the words bot:apply-grace will keep: never longer than the plan itself.
        $graceHours = $plan ? $plan->graceHours($grace) : $grace * 24;

        return TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
            text: '⏰ سرویس «'.$account->displayName()."» {$when} در تاریخ "
                .Jalali::date($account->expires_at)." منقضی می‌شود.\n"
                .($left !== null ? $left."\n" : '')
                .($graceHours > 0
                    ? 'پس از آن '.Plan::durationPhrase($graceHours)." مهلت تمدید دارید و بعدش قطع می‌شود.\n"
                    : "پس از آن سرویس بلافاصله قطع می‌شود.\n")
                .'برای اینکه بدون وقفه ادامه دهید، همین حالا تمدید کنید 👇',
            chat_id: (int) $chatId,
            // A renewal prompt with no renew button just sends the customer hunting.
            reply_markup: ServiceKeyboard::forAccount($account, ['🔄 تمدید سرویس' => "svcrenew:{$account->id}"]),
        ));
    }

    /**
     * «📊 حجم باقی‌مانده: ۱۲ گیگ از ۵۰» — or nothing at all.
     *
     * Null for an unlimited service, because «باقی‌مانده: نامحدود» is a line that tells the reader
     * something they knew when they bought it, and for a metered one, whose ceiling is a wallet
     * allowance rather than a quota the customer bought — quoting it as remaining volume would put
     * a number in front of a pay-as-you-go customer that means nothing to them.
     */
    private static function volumeLine(Account $account): ?string
    {
        $limitGb = (float) ($account->data_limit_gb ?? 0);
        if ($limitGb <= 0 || $account->isFairUse() || MeteredBilling::isMetered($account->order?->plan)) {
            return null;
        }

        $remaining = max(0, $limitGb - (int) $account->used_traffic_bytes / MeteredBilling::BYTES_PER_GB);

        return '📊 حجم باقی‌مانده: '.Ui::gb($remaining).' گیگ از '.Ui::gb($limitGb);
    }
}
