<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\MeteredBilling;
use App\Services\WgPanelWebhooks;
use App\Support\NoticeLedger;
use App\Support\OfferCode;
use App\Support\ServiceKeyboard;
use App\Support\ServiceWayForward;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One event pushed by a shop's WGPanel, turned into at most one message to the customer.
 *
 * ── Why this sends, and why it cannot double-send ────────────────────────────────────────
 *
 * The scheduled jobs already tell customers about quota and expiry (SyncPanelAccountsJob every 10
 * minutes, SendExpiryRemindersJob hourly). The alternative — the webhook only refreshing state and the
 * jobs sending on their next pass — would have kept a single sender, but also the 10-minute and hourly
 * delay that the webhook exists to remove: «حجم تمام شد» is exactly the message that is worth sending the
 * second it is true.
 *
 * So both send, and they share ONE record: the stamps a service already carries — `traffic_alerts`
 * (80/95/100) and `reminders_sent` (3/1/0 days) — which renewals already know how to clear, plus
 * `wg_notices` for what only the webhook knows (expired, suspended). Every send, from either side, goes
 * through NoticeLedger: a per-account lock, the stamps read fresh inside it, a stamp written only for a
 * message that was not refused. Whoever gets there second finds it stamped and says nothing.
 *
 * Events that carry nothing for the customer (created, deleted, ping, reseller.*) are ignored; the panel's
 * view of state is left to the sync, which stays the one writer of the account row.
 */
class HandleWgPanelEventJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    /** @param  array<string,mixed>  $event  the decoded delivery body */
    public function __construct(public int $panelId, public array $event)
    {
        // Ops work, and a customer is waiting on it: not behind a broadcast on `bulk`.
        $this->onQueue('default');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(PanelAdapterFactory $factory): void
    {
        $type = (string) ($this->event['type'] ?? '');
        if (! in_array($type, WgPanelWebhooks::EVENTS, true)) {
            return;
        }

        $panel = Panel::query()->find($this->panelId);
        $data = is_array($this->event['data'] ?? null) ? $this->event['data'] : [];
        $account = $panel ? self::resolve($panel, $data) : null;
        if (! $account) {
            return;
        }

        $tenant = $account->tenant;
        $chatId = $account->botUser?->telegram_id;
        // The same gate the scheduled jobs apply: a shop that is not trading, or a customer with no chat,
        // is not messaged — and a reseller's customer is messaged through the reseller's own bot.
        if (! $tenant?->bot_token || ! $chatId || ! $tenant->isOperational()) {
            return;
        }

        match ($type) {
            'account.quota_80' => $this->quota($account, $tenant, $chatId, $data, exhausted: false),
            'account.quota_exhausted' => $this->quota($account, $tenant, $chatId, $data, exhausted: true),
            'account.expiring_soon' => $this->expiringSoon($account, $tenant, $chatId, $data),
            'account.expired' => $this->expired($account, $tenant, $chatId, $data),
            'account.suspended' => $this->suspended($account, $tenant, $chatId, $factory),
            'account.enabled' => $this->enabled($account, $tenant, $chatId),
            default => null,
        };
    }

    /**
     * The service an event is about: through the order id inside `external_ref` («tg:<telegram id>:<order id>»,
     * what the bot gave the panel at creation), and by the panel's own account id when there is no usable
     * ref — a service moved here from another server carries the ref of the MOVE's order, not its own.
     *
     * @param  array<string,mixed>  $data
     */
    public static function resolve(Panel $panel, array $data): ?Account
    {
        $find = fn () => Account::acrossTenants()->with(['tenant', 'botUser', 'order.plan'])->where('panel_id', $panel->id);

        $ref = $data['external_ref'] ?? null;
        if (is_string($ref) && preg_match('/^tg:(\d+):(\d+)(?:#\d+)?$/', $ref, $m) === 1) {
            $byOrder = $find()->where('order_id', (int) $m[2])->first();
            if ($byOrder && (string) $byOrder->botUser?->telegram_id === $m[1]) {
                return $byOrder;
            }
        }

        $id = $data['account_id'] ?? null;

        return is_string($id) && $id !== '' ? $find()->where('external_id', $id)->first() : null;
    }

    /** @param  array<string,mixed>  $data */
    private function quota(Account $account, Tenant $tenant, int|string $chatId, array $data, bool $exhausted): void
    {
        $limitGb = (float) $account->data_limit_gb;
        // The same exclusions maybeAlertTraffic() makes: no cap to warn about, a switch the shop turned
        // off, a wallet ceiling that is not a quota the customer bought.
        if ($limitGb <= 0 || ! $tenant->switch('cron_traffic', true) || MeteredBilling::isMetered($account->order?->plan)) {
            return;
        }

        $fairUse = $account->isFairUse();
        if ($fairUse && ! $exhausted) {
            return;   // a fair-use cap is never named to the customer before it is reached
        }

        // What «already told» means: 80% is moot once 95 or 100 went out; 100% is told once. A fair-use
        // service has one message, at 95–100.
        $counts = match (true) {
            $fairUse => [95, 100],
            $exhausted => [100],
            default => [80, 95, 100],
        };

        // The panel counts a GB as 10^9 bytes, the plan's «۵ GB» is the same number: what is left is read off the event.
        $remaining = is_numeric($data['quota_bytes'] ?? null) && is_numeric($data['used_bytes'] ?? null)
            ? max(0, (int) $data['quota_bytes'] - (int) $data['used_bytes']) / 1_000_000_000
            : max(0, $limitGb - (int) $account->used_traffic_bytes / MeteredBilling::BYTES_PER_GB);
        $svc = $account->displayName();

        $text = match (true) {
            $fairUse => ServiceWayForward::exhaustedText($account, fairUse: true),
            $exhausted => ServiceWayForward::exhaustedText($account),
            default => "⚠️ ۸۰٪ از حجم سرویس «{$svc}» مصرف شد؛ حدود ".Ui::gb($remaining).' گیگ باقی مانده است.',
        };

        NoticeLedger::run($account, 'traffic_alerts', fn (array $sent) => array_intersect($counts, $sent) !== [] ? null : [
            'send' => fn () => TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: $text,
                chat_id: (int) $chatId,
                reply_markup: ServiceKeyboard::forAccount($account, ServiceWayForward::options($account, $fairUse)),
            )),
            // As the poller records it: reaching 100% means 80 and 95 are past too.
            'record' => $exhausted || $fairUse ? [80, 95, 100] : [80],
        ]);
    }

    /** @param  array<string,mixed>  $data */
    private function expiringSoon(Account $account, Tenant $tenant, int|string $chatId, array $data): void
    {
        if (! $tenant->switch('cron_expiry', true) || self::renewedSince($account, $data)) {
            return;
        }

        // Not yet (or no longer) due by the bot's own rules — a short plan, a held one — is left to the poller.
        $offset = SendExpiryRemindersJob::offsetFor($account);
        if ($offset === null) {
            return;
        }

        $plan = $account->order?->plan;
        // «Already reminded» is any offset at or past this one: 3 days is the earliest there is.
        NoticeLedger::run($account, 'reminders_sent', fn (array $sent) => array_filter($sent, fn ($o) => is_int($o) && $o <= $offset) !== [] ? null : [
            'send' => fn () => SendExpiryRemindersJob::deliver($tenant, $account, $chatId, $offset, $plan),
            'record' => [$offset],
        ]);
    }

    /** @param  array<string,mixed>  $data */
    private function expired(Account $account, Tenant $tenant, int|string $chatId, array $data): void
    {
        if (! $tenant->switch('cron_expiry', true) || self::renewedSince($account, $data) || $account->starts_on_first_use) {
            return;
        }
        // A shop with a grace window extends an expired service by itself (bot:apply-grace); «منقضی شد»
        // would be the bot contradicting what it is about to do. Once the grace is spent, it is true.
        $grace = (int) (OfferCode::source($tenant)->branding['grace_days'] ?? 0);
        if ($grace > 0 && ! ($account->meta['grace_granted'] ?? false)) {
            return;
        }

        // Keyed by the expiry it is about, so a renewed service that expires again is told again.
        $key = 'expired:'.($data['expiry_at'] ?? $account->expires_at?->toIso8601String() ?? '');
        $svc = $account->displayName();

        NoticeLedger::run($account, 'wg_notices', fn (array $sent) => in_array($key, $sent, true) ? null : [
            'send' => fn () => TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: "⛔️ سرویس «{$svc}» منقضی شد و قطع است.\nبرای راه‌اندازی دوباره، همین حالا تمدید کنید 👇",
                chat_id: (int) $chatId,
                reply_markup: ServiceKeyboard::forAccount($account, ['🔄 تمدید سرویس' => "svcrenew:{$account->id}"]),
            )),
            'record' => [$key],
        ]);
    }

    /**
     * Suspended — but only the suspensions that are news to the customer. The panel says «suspended» for
     * the bot's own switch-off, for running out of data and for expiry too; the first is the customer's
     * or the shop's doing and the other two have their own messages. What is left (an admin on the panel,
     * an abuse flag) is the one worth a sentence, and only the account itself knows which it was.
     */
    private function suspended(Account $account, Tenant $tenant, int|string $chatId, PanelAdapterFactory $factory): void
    {
        $reason = $factory->make($account->panel)->getAccount((string) $account->external_id)->raw['suspend_reason'] ?? null;
        if (in_array($reason, ['manual', 'expired', 'quota_exceeded'], true) || $account->shopHold() !== null) {
            return;
        }

        $svc = $account->displayName();
        NoticeLedger::run($account, 'wg_notices', fn (array $sent) => in_array('suspended', $sent, true) ? null : [
            'send' => fn () => TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: "⏸ سرویس «{$svc}» توسط مدیر سرور غیرفعال شد.\nبرای پیگیری با پشتیبانی تماس بگیرید.",
                chat_id: (int) $chatId,
                reply_markup: ServiceKeyboard::forAccount($account),
            )),
            'record' => ['suspended'],
        ]);
    }

    /** «Back on» — only for a service the customer was told was switched off, so a pause they asked for stays quiet. */
    private function enabled(Account $account, Tenant $tenant, int|string $chatId): void
    {
        $svc = $account->displayName();

        NoticeLedger::run($account, 'wg_notices', fn (array $sent) => ! in_array('suspended', $sent, true) ? null : [
            'send' => fn () => TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: "✅ سرویس «{$svc}» دوباره فعال شد.",
                chat_id: (int) $chatId,
                reply_markup: ServiceKeyboard::forAccount($account),
            )),
            'record' => [],
            'forget' => ['suspended'],
        ]);
    }

    /** The event is about an expiry the service no longer has: it was renewed since (an hour of slack, as the sync allows). */
    private static function renewedSince(Account $account, array $data): bool
    {
        // A date that is not one is read as none: a throw here fails the job on every retry, and the
        // customer then hears nothing at all.
        try {
            $event = isset($data['expiry_at']) ? now()->parse((string) $data['expiry_at']) : null;
        } catch (\Throwable) {
            $event = null;
        }

        return $account->expires_at !== null && $event !== null && $account->expires_at->gt($event->copy()->addHour());
    }
}
