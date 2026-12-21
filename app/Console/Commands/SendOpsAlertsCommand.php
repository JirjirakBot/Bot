<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\AdminNotifier;
use App\Support\JsonFlag;
use App\Support\NoticeAction;
use App\Support\NotificationSettings;
use App\Support\Num;
use App\Support\PlatformHealth;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Hourly operational alerts, to two different audiences.
 *
 * To each SHOP's admins, about that shop:
 *  - support tickets left unanswered by admins beyond the SLA (once per ticket),
 *  - a burst of provisioning failures in the last hour (a likely panel-wide problem).
 * Each is gated by its own switch and throttled so admins aren't spammed.
 *
 * To the install's OWNER (the backup bot and chat), about the server the shop runs on: a filling disk and a Redis
 * that has stopped accepting writes. Kept here rather than in a cron of its own because the check
 * is two syscalls and this pass already runs — and kept strictly apart from the tenant loop
 * because it is not a seller's problem and not a seller's business. See platformHealth().
 */
class SendOpsAlertsCommand extends Command
{
    protected $signature = 'bot:ops-alerts';

    protected $description = 'Alert admins about stale tickets, provisioning-failure bursts and a queue that has stopped';

    /** How long a paid order may sit UNATTEMPTED before it counts towards a stalled queue. */
    private const STALL_MINUTES = 20;

    /** One is a bad night on one server; this many, none attempted, is the worker. */
    private const STALL_ORDERS = 3;

    public function handle(): int
    {
        $tickets = 0;
        $bursts = 0;
        $stalled = 0;

        // Before anything per-tenant, because if this is failing there is no point asking about
        // tickets: the install itself is what is broken. Runs once per pass, not once per shop.
        $platform = $this->platformHealth();

        Tenant::where('status', 'active')->whereNotNull('bot_token')->chunkById(50, function ($tenants) use (&$tickets, &$bursts, &$stalled) {
            foreach ($tenants as $tenant) {
                // A reseller bot whose seller is suspended is suspended too; its own row still reads active.
                if (! $tenant->isOperational()) {
                    continue;
                }
                // One shop's failure — a query, a malformed setting — is reported and the next shop
                // still gets its alerts; it used to end the pass for every shop after it.
                try {
                    $settings = NotificationSettings::forTenant($tenant);

                    // ── Unanswered support tickets past the SLA ──
                    if ($tenant->switch('notify_ticket_sla', true)) {
                        $stale = Ticket::where('tenant_id', $tenant->id)
                            ->where('status', 'open') // 'open' = last message was the customer's
                            ->notArchived()
                            ->where('last_message_at', '<=', now()->subHours($settings['ticket_sla_hours']))
                            // Not yet alerted, asked HERE: filtered in the loop, twenty open tickets that
                            // had been alerted and never answered were the page, and no new ticket was
                            // ever reported again.
                            ->whereNull('meta->sla_alerted_at')
                            ->with('botUser')
                            ->orderBy('last_message_at')
                            ->limit(20)
                            ->get();
                        foreach ($stale as $ticket) {
                            if ($ticket->meta['sla_alerted_at'] ?? null) {
                                continue; // alerted once already; a customer reply re-opens via post()
                            }
                            $name = trim((string) ($ticket->botUser?->first_name ?? '')) ?: (string) $ticket->botUser?->telegram_id;
                            // NoticeAction: `aticket:` draws with editMessageText, so a raw callback here
                            // replaced the SLA alert with the ticket screen — and the alert is the only
                            // record that this ticket breached, which is what the sla_alerted_at stamp
                            // below then stops from ever being sent again.
                            $kb = InlineKeyboardMarkup::make()->addRow(NoticeAction::button('💬 مشاهده و پاسخ', "aticket:{$ticket->id}"));
                            // Sent to «tickets», not «ops». It was filed under ops only because no ticket
                            // stream existed; the people who answer support are not the people who watch
                            // for panel outages, and an unanswered ticket is actionable by the former.
                            $reached = AdminNotifier::send(
                                $tenant,
                                "⏰ تیکت بی‌پاسخ #{$ticket->id}\n━━━━━━━━━━━━━━\nکاربر «{$name}» بیش از {$settings['ticket_sla_hours']} ساعت است منتظر پاسخ مانده.",
                                $kb,
                                'tickets',
                            );
                            // Stamped only once somebody was told. Nobody reachable (quiet hours holding
                            // the stream, no admin to DM) is an alert still owed, not one delivered.
                            if ($reached > 0) {
                                // Onto the ticket as it is NOW, and only if nobody wrote since it was
                                // read: a customer message in between started a new wait (Ticket::post
                                // cleared the stamp), and this copy's meta would put the old one back.
                                $now = $ticket->fresh();
                                if ($now && (string) $now->last_message_at === (string) $ticket->last_message_at) {
                                    $now->update(['meta' => array_merge($now->meta ?? [], ['sla_alerted_at' => now()->toIso8601String()])]);
                                }
                                $tickets++;
                            }
                        }
                    }

                    // ── Provisioning-failure burst in the last hour ──
                    if ($tenant->switch('notify_panel_fail', true)) {
                        $failCount = Order::where('tenant_id', $tenant->id)
                            ->where('status', 'failed')
                            ->where('updated_at', '>=', now()->subHour())
                            ->count();
                        $lastAlert = $tenant->branding['notify']['panel_fail_at'] ?? null;
                        $throttled = $lastAlert && Carbon::parse($lastAlert)->gt(now()->subHours(3));
                        if ($failCount >= 3 && ! $throttled) {
                            // «وضعیت پنل‌ها را بررسی کنید» is an instruction, and the message carried no
                            // way to follow it. Both doors an operator needs are one tap away instead:
                            // the servers, and the queue of orders that failed.
                            $reached = AdminNotifier::send(
                                $tenant,
                                "🚨 هشدار تحویل سرویس\n━━━━━━━━━━━━━━\nدر یک ساعت گذشته {$failCount} سفارش با خطای تحویل مواجه شده‌اند.",
                                InlineKeyboardMarkup::make()->addRow(
                                    NoticeAction::button('🖥 سرورها', 'admin:panels'),
                                ),
                                'ops',
                            );
                            // The three-hour throttle starts from an alert somebody GOT — not from one
                            // quiet hours held, which then silenced the burst for three hours more.
                            if ($reached > 0) {
                                $branding = $tenant->branding ?? [];
                                $branding['notify'] = array_merge($branding['notify'] ?? [], ['panel_fail_at' => now()->toIso8601String()]);
                                $tenant->update(['branding' => $branding]);
                                $bursts++;
                            }
                        }
                    }

                    $stalled += $this->warnIfNothingIsBeingBuilt($tenant) ? 1 : 0;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });

        $this->info("Ops alerts: {$tickets} stale tickets, {$bursts} failure bursts, {$stalled} stalled shops{$platform}.");

        return self::SUCCESS;
    }

    /**
     * Nothing is being built at all — which is a different fact from «this order failed».
     *
     * A failed order has a panel behind it that said no, and the shop already hears about it. This
     * is the other shape: orders are taken, money is confirmed, and they simply sit — because the
     * thing that turns a paid order into a service is not running. A dead Redis takes Horizon down
     * with it, and every path that would normally notice runs THROUGH the queue, so the shop's own
     * screens keep saying «در حال آماده‌سازی» and nobody learns anything until a customer asks.
     *
     * Told apart from a panel outage by COUNT: one order stuck is a bad night on one server, and
     * bot:recover-orders escalates it on its own. Three or more, none of which has even been
     * attempted — no `provisioning` record was ever written onto them — is not a server, it is the
     * worker.
     *
     * Deliberately measured from the orders rather than by asking Redis whether it is alive. A
     * health probe answers «the queue process is up»; this answers «customers are waiting», which
     * is the thing the seller actually needs and is true whatever the cause — a crashed worker, a
     * full disk, a queue connection pointed at the wrong driver after a deploy.
     */
    private function warnIfNothingIsBeingBuilt(Tenant $tenant): bool
    {
        // Once every three hours per shop. The condition does not clear on its own, and an alert
        // per hour about it is how a seller learns to mute the channel.
        $last = $tenant->branding['notify']['queue_stalled_at'] ?? null;
        if ($last && Carbon::parse($last)->gt(now()->subHours(3))) {
            return false;
        }

        $waiting = Order::where('tenant_id', $tenant->id)
            ->whereIn('status', ['paid', 'provisioning'])
            ->where('updated_at', '<', now()->subMinutes(self::STALL_MINUTES))
            // The shape that is «paid» for ever by design — a wallet top-up — and never becomes a
            // service of its own. Same exclusion RecoverStuckOrdersCommand applies, and for the
            // same reason.
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->wallet_topup'))
            // Never even attempted: ProvisioningService writes `meta.provisioning` on every outcome,
            // success or failure, so its absence means no worker ever picked the order up.
            ->whereNull('meta->provisioning')
            ->count();

        if ($waiting < self::STALL_ORDERS) {
            return false;
        }

        $reached = AdminNotifier::send($tenant, Ui::screen(
            '🚨 هیچ سفارشی تحویل نمی‌شود',
            Ui::field('🧾', 'سفارش منتظر', Num::persian((string) $waiting).' مورد'),
            Ui::field('⏱', 'قدیمی‌تر از', Num::persian((string) self::STALL_MINUTES).' دقیقه'),
            '',
            'این سفارش‌ها پرداخت شده‌اند و هنوز حتی یک بار برای ساخت تلاش نشده — یعنی مشکل از سرور شما نیست،',
            'از سرویسی است که سفارش‌ها را پردازش می‌کند. مشتری‌ها منتظرند و چیزی در حال ساخت نیست.',
            '',
            'اگر ربات را خودتان میزبانی می‌کنید، وضعیت صف (Horizon و Redis) را ببینید؛ وگرنه همین پیام را به پشتیبانی بدهید.',
        ), InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('📥 رسیدها', 'admin:requests'),
        ), stream: 'ops');
        // Like the other two alerts: held by quiet hours, or no admin reachable, is not «told» — the
        // three-hour silence starts only once somebody has actually heard it.
        if ($reached === 0) {
            return false;
        }

        $branding = $tenant->branding ?? [];
        $branding['notify'] = array_merge($branding['notify'] ?? [], ['queue_stalled_at' => now()->toIso8601String()]);
        $tenant->update(['branding' => $branding]);

        return true;
    }

    /**
     * The install's own two vital signs, told to the server operator — never to a seller.
     *
     * A full disk is not a shop's problem and a shop can do nothing about it; routing it through
     * AdminNotifier would send every tenant an alert about infrastructure they do not own and
     * cannot see. It goes to the same explicitly-configured, operator-owned chat the database
     * backup goes to, and stays silent when that is not configured.
     *
     * ── Why this rides an existing hourly command ───────────────────────────────────────────
     *
     * A disk fills over days, so an hourly check has hours of margin — and the schedule this hangs
     * off already runs, already has its own lock, and already costs a process. A separate cron for
     * one `statvfs` call would be a second thing to forget to install.
     *
     * Throttled to one message every six hours per condition. The condition it reports does not
     * clear on its own: an alert per hour about a disk that is still 91% full is how an operator
     * learns to mute the channel that will later carry the one that matters.
     */
    private function platformHealth(): string
    {
        $notes = [];

        if ($disk = PlatformHealth::disk()) {
            $notes[] = ', disk '.$disk['percent'].'%';

            if ($disk['percent'] >= PlatformHealth::diskWarnPercent()) {
                $this->tellPlatform('disk', "🗄 فضای دیسک سرور رو به اتمام است\n"
                    .Ui::RULE."\n"
                    .PlatformHealth::diskLine($disk)."\n\n"
                    ."با پرشدن کامل دیسک، Redis نوشتن را متوقف می‌کند و ربات‌ها از کار می‌افتند —\n"
                    .'بدون آنکه کانتینری خاموش شود یا هشداری بدهد.');
            }
        }

        // The symptom the outage actually presented as, and the one worth reporting even when the
        // disk looks fine: a Redis that has lost its disk for any other reason fails identically.
        if ($reason = PlatformHealth::redis()) {
            $notes[] = ', REDIS UNWRITABLE';
            $this->tellPlatform('redis', "⛔️ Redis نوشتن را نمی‌پذیرد\n"
                .Ui::RULE."\n"
                .$reason."\n\n"
                .'تا رفع این وضعیت، هیچ ربات فروشگاهی به پیام‌ها پاسخ نمی‌دهد.');
        }

        return implode('', $notes);
    }

    /**
     * One alert to the operator-owned chat, at most once per six hours per condition.
     *
     * The throttle is a cache key rather than a column because it is genuinely disposable: losing
     * it re-sends one message, which is the harmless direction to fail in.
     */
    private function tellPlatform(string $key, string $text): void
    {
        $token = config('backup.bot_token');
        $chatId = config('backup.chat_id');

        if (! $token || ! $chatId || Cache::has("platform:alert:{$key}")) {
            return;
        }

        Cache::put("platform:alert:{$key}", true, now()->addHours(6));

        // Through TelegramSender rather than BotFactory, like every other send in the app: the
        // operator alert bot has its own per-bot budget and its own 429s, and BulkThroughputTest sweeps
        // this directory for exactly that shortcut.
        TelegramSender::toBotChat($token, $chatId, fn ($bot) => $bot->sendMessage(
            text: $text,
            chat_id: (int) $chatId,
        ));
    }
}
