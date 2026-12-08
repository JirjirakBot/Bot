<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Order;
use App\Models\Panel;
use App\Panels\Contracts\ReservesNextPlan;
use App\Panels\Data\AccountResult;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ReEnable;
use Throwable;

/**
 * «🗓 تمدید رزروی» — a renewal of a service that is still running, queued as PasarGuard's `next_plan`
 * instead of applied now.
 *
 * ── What the panel does (PasarGuard/panel v5.6.0, see PasarGuardAdapter::reserveNextPlan) ──────
 * The next plan waits on the user and is switched in when the user becomes `expired` OR `limited` —
 * whichever comes first. The switch is a full reset: usage zeroed, `expire = then + plan seconds`,
 * `data_limit = plan volume` (+ whatever volume was left when `add_remaining_traffic`). So:
 *  • the customer loses nothing when the days run out first, and (without «انتقال حجم») loses the
 *    unused days if the VOLUME runs out first — said in the setting's help;
 *  • it is always «حجم و زمان» (RenewMode::BOTH). A panel set to another renew mode renews live
 *    services immediately: a date-only or add-on renewal cannot be expressed as a next plan.
 *
 * ── The money rules ───────────────────────────────────────────────────────────────────────────
 *  1. A paid renewal is never lost. Anything that stops a reservation — setting off, panel refusing the
 *     admin's role, an older panel that ignores the field, a read-back that does not match — makes the
 *     renewal apply NOW, the normal way, and the customer is told (order meta `next_plan_fallback`).
 *  2. A second renewal while one is reserved is not queued over the first (a replace would eat a
 *     paid period). The buy screens and auto-renew refuse it before any money moves; one that is
 *     already paid (a mini-app tap, an API call) is applied immediately — the reserved plan then
 *     still waits behind it, so nothing is lost either way.
 *  3. Refunding the order that reserved it cancels the reservation (onRefund) — the customer never had
 *     the plan. Once the panel has switched over, a refund is an ordinary renewal refund.
 *  4. The bot's own expiry/volume/status numbers follow the panel: reconcile() runs in the account sync,
 *     clears the reservation when the panel has consumed it, and tells a seller when it vanished
 *     without the period turning over (cancelled in the panel's UI) because a paid renewal is gone.
 *
 * State is kept twice on purpose: `accounts.meta.next_plan` (what the customer sees) and
 * `orders.meta.next_plan_reserved` (the stamp a retried job and a refund read).
 */
final class NextPlanRenewal
{
    /** Today's behaviour and the default — every renewal is applied at once. */
    public const OFF = 'off';

    /** Reserve; the volume left at the switch-over is not carried. */
    public const RESERVE = 'reserve';

    /** Reserve and carry the volume left at the switch-over into the new plan (`add_remaining_traffic`). */
    public const CARRY = 'carry';

    public const MODES = [
        self::OFF => '⚡️ اعمال فوری',
        self::RESERVE => '🗓 رزرو بعد از پایان',
        self::CARRY => '🗓 رزرو + انتقال حجم باقی‌مانده',
    ];

    public const HELP = [
        self::OFF => 'تمدید همان لحظه روی سرویس اعمال می‌شود. (پیش‌فرض)',
        self::RESERVE => 'اگر سرویس هنوز فعال است، تمدید در صف می‌ماند و وقتی زمان یا حجم فعلی تمام شد خودِ پاسارگارد آن را شروع می‌کند (مصرف صفر، مدت پلن از همان لحظه).',
        self::CARRY => 'مثل رزرو؛ ولی حجمِ باقی‌ماندهٔ دورهٔ قبل (اگر زمان زودتر تمام شود) روی حجم پلن جدید اضافه می‌شود. روی سرویس نامحدود یا پلن نامحدود اثری ندارد.',
    ];

    public const NOTE = "ℹ️ فقط وقتی اثر دارد که سرویس هنوز فعال باشد؛ سرویسی که تمام شده یا حجمش پر شده، مثل همیشه همان لحظه تمدید می‌شود.\n"
        ."• رزرو همیشه «حجم و زمان» است؛ اگر «نوع تمدید» این پنل چیز دیگری باشد (فقط زمان، فقط حجم، افزودن)، تمدید فوری انجام می‌شود.\n"
        ."• دورهٔ فعلی با اتمام حجم هم تمام می‌شود: اگر حجم زودتر تمام شود، روزهای باقی‌مانده سوخت می‌شود (مشتری باید بداند).\n"
        ."• تا وقتی یک تمدید رزرو شده، تمدید دوباره (دستی و خودکار) پذیرفته نمی‌شود.\n"
        ."• اگر پاسارگارد رزرو را قبول نکند (مثلاً نقش ادمین اجازهٔ «پلن بعدی» ندارد)، همان لحظه تمدید می‌شود و به مشتری گفته می‌شود — پرداخت هیچ‌وقت گم نمی‌شود.\n"
        .'• بازپرداخت سفارشی که رزرو شده، رزرو را هم لغو می‌کند.';

    public static function supported(?Panel $panel): bool
    {
        return $panel !== null && $panel->type === 'pasarguard';
    }

    public static function of(?Panel $panel): string
    {
        $mode = is_string($panel?->meta['next_plan_mode'] ?? null) ? $panel->meta['next_plan_mode'] : self::OFF;

        return isset(self::MODES[$mode]) && self::supported($panel) ? $mode : self::OFF;
    }

    public static function save(Panel $panel, string $mode): bool
    {
        if (! isset(self::MODES[$mode]) || ! self::supported($panel)) {
            return false;
        }
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['next_plan_mode' => $mode])]);
        $panel->refresh();

        return true;
    }

    public static function label(string $mode): string
    {
        return self::MODES[$mode] ?? self::MODES[self::OFF];
    }

    public static function help(string $mode): string
    {
        return self::HELP[$mode] ?? self::HELP[self::OFF];
    }

    /**
     * The service's meta as the database holds it NOW. A sync page is read from the panel for minutes
     * with its accounts already in memory; writing that copy back would erase every stamp another job
     * made meanwhile (and act on a reservation a refund or the seller had already taken off).
     *
     * @return array<string, mixed>
     */
    private static function currentMeta(Account $account): array
    {
        $meta = Account::withoutGlobalScopes()->whereKey($account->id)->value('meta');

        return is_array($meta) ? $meta : [];
    }

    /** The reservation the bot holds on this service, or null. */
    public static function reserved(Account $account): ?array
    {
        $r = $account->meta['next_plan'] ?? null;

        return is_array($r) ? $r : null;
    }

    /**
     * Would a renewal of this service be reserved? Everything that can make it «apply now» is here, so
     * the buy screens, the job and the tests ask one question.
     */
    public static function wanted(Order $order, Account $account): bool
    {
        $panel = $account->panel;
        if (self::of($panel) === self::OFF || RenewMode::of($panel) !== RenewMode::BOTH) {
            return false;
        }
        // A support renewal (admin) and an explicit «now» are applied as asked.
        if (($order->meta['admin_renew'] ?? false) || ($order->meta['renew_now'] ?? false)) {
            return false;
        }
        // A plan with no end date has no «after the current one» to wait for.
        if (! $order->plan || ! $order->plan->hasExpiry()) {
            return false;
        }

        return self::running($account);
    }

    /**
     * Still running — the only state a reservation makes sense in. Expired, limited, paused, waiting
     * for a first connection, inside a courtesy grace or out of volume all renew immediately.
     */
    public static function running(Account $account): bool
    {
        if ($account->status !== 'active' || $account->starts_on_first_use || ReEnable::heldOff($account)) {
            return false;
        }
        if (! $account->expires_at || ! $account->expires_at->isFuture() || ($account->meta['grace_granted'] ?? false)) {
            return false;
        }
        $cap = (float) ($account->data_limit_gb ?? 0);

        return ! ($cap > 0 && (int) $account->used_traffic_bytes >= (int) round($cap * 1073741824));
    }

    /** The plan's length in seconds, the way PasarGuard wants it. */
    public static function seconds(Order $order): int
    {
        $from = now()->startOfSecond();
        $secs = $order->plan->addDurationTo($from->copy())->getTimestamp() - $from->getTimestamp();
        $bonus = max(0, (int) ($order->meta['bonus_days'] ?? 0));

        return max(60, $secs + $bonus * 86400);
    }

    /** «۳۰ روز · ۵۰ گیگ» — what is reserved, for the customer and the seller. */
    public static function describe(array $r): string
    {
        $days = (int) round(((int) ($r['seconds'] ?? 0)) / 86400);
        $gb = (float) ($r['gb'] ?? 0);

        return Num::persian((string) $days).' روز · '.($gb > 0 ? Num::persian(Ui::gb($gb)).' گیگ' : 'حجم نامحدود')
            .(! empty($r['carry']) ? ' (+ حجم باقی‌مانده)' : '');
    }

    /** The line on the service card. */
    public static function serviceLine(Account $account): string
    {
        $r = self::reserved($account);
        if ($r === null) {
            return '';
        }

        return "\n🗓 تمدید رزرو شده: ".($r['plan_name'] ?? 'پلن').' — '.self::describe($r)
            ."\n   بعد از پایان زمان یا حجم فعلی، خودکار شروع می‌شود.";
    }

    /** What a buy screen says when a renewal is already waiting. */
    public const REFUSAL = 'این سرویس یک تمدید رزرو شده دارد؛ بعد از شروع آن می‌توانید دوباره تمدید کنید.';

    /**
     * The refund of the order that reserved it: take the plan back off the panel. Best-effort on the
     * panel (reported, never thrown — the refund has already happened), always local.
     *
     * @return string|null a sentence for the operator when the panel could not be cleared
     */
    public static function onRefund(Order $order): ?string
    {
        $stamp = $order->meta['next_plan_reserved'] ?? null;
        if (! is_array($stamp)) {
            return null;
        }

        $account = Account::acrossTenants()->where('tenant_id', $order->tenant_id)->with('panel')
            ->find((int) ($order->meta['account_id'] ?? 0));
        if (! $account) {
            return null;
        }
        // Another renewal's reservation, or one the panel already switched to: not this refund's to touch.
        $held = self::reserved($account);
        if ($held === null || (int) ($held['order_id'] ?? 0) !== (int) $order->id) {
            return null;
        }

        $note = null;
        try {
            $adapter = $account->panel ? app(PanelAdapterFactory::class)->make($account->panel) : null;
            if ($adapter instanceof ReservesNextPlan) {
                $adapter->clearNextPlan((string) $account->external_id);
            }
        } catch (Throwable $e) {
            report($e);
            $note = 'رزرو تمدید روی پنل پاک نشد؛ «پلن بعدی» کاربر «'.$account->external_id.'» را خودتان در پنل حذف کنید.';
        }

        $meta = self::currentMeta($account);
        unset($meta['next_plan']);
        $account->forceFill(['meta' => $meta])->save();

        return $note;
    }

    /** Cancelled by the seller on the service card — the money is theirs to settle. Same as a refund, no order. */
    public static function cancel(Account $account): ?string
    {
        $held = self::reserved($account);
        if ($held === null) {
            return null;
        }
        $order = Order::where('tenant_id', $account->tenant_id)->find((int) ($held['order_id'] ?? 0));
        if ($order) {
            return self::onRefund($order);
        }
        $meta = self::currentMeta($account);
        unset($meta['next_plan']);
        $account->forceFill(['meta' => $meta])->save();

        return null;
    }

    /**
     * Called by the account sync with what the panel just said. Keeps the reservation honest:
     *  • panel says it holds none and the period turned over (expiry moved forward, or usage fell) →
     *    consumed: clear it, re-arm the alerts, apply the plan's fair-use flag, tell the customer;
     *  • panel says it holds none and nothing turned over → somebody removed it in the panel: clear it
     *    and tell the seller, because a paid renewal just disappeared;
     *  • the panel does not mention next_plan at all → no information, nothing changes.
     */
    public static function reconcile(Account $account, AccountResult $r, bool $periodTurned, int $previousUsed): void
    {
        if (self::reserved($account) === null || ! array_key_exists('next_plan', $r->raw) || $r->raw['next_plan'] !== null) {
            return;
        }
        $meta = self::currentMeta($account);
        $held = is_array($meta['next_plan'] ?? null) ? $meta['next_plan'] : null;
        if ($held === null) {
            return; // taken off (refund, the seller) while this page was being read
        }

        $turned = $periodTurned || $r->usedTrafficBytes < $previousUsed;
        unset($meta['next_plan']);
        if ($turned) {
            $meta = array_merge($meta, ['reminders_sent' => [], 'expiry_reminded' => false, 'traffic_alerts' => []]);
            if (array_key_exists('fair_use', $held)) {
                $meta['fair_use'] = (bool) $held['fair_use'];
            }
        }
        $account->forceFill(['meta' => $meta])->save();

        $tenant = $account->tenant;
        if (! $tenant) {
            return;
        }
        try {
            if ($turned) {
                $chat = $account->botUser?->telegram_id;
                if ($chat) {
                    TelegramSender::toTenantChat($tenant, $chat, fn ($bot) => $bot->sendMessage(
                        text: '🗓 تمدید رزرو شدهٔ سرویس «'.$account->displayName()."» شروع شد.\n".self::describe($held)
                            .($account->expires_at ? "\n📅 تاریخ انقضا: ".Jalali::date($account->expires_at) : ''),
                        chat_id: $chat,
                    ));
                }

                return;
            }
            AdminNotifier::send($tenant, "⚠️ تمدید رزروی سرویس «{$account->displayName()}» ({$account->external_id}) از پنل پاک شد، بی‌آنکه شروع شده باشد.\n"
                .'مشتری آن را پرداخت کرده ('.self::describe($held).'); در پنل «پلن بعدی» برداشته شده. تمدید را دستی اعمال کنید یا پولش را برگردانید.', stream: 'ops');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
