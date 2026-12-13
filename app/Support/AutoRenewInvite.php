<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Services\PricingService;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🔁 دفعهٔ بعد خودکار تمدید شود؟» — the one follow-up after a renewal the customer paid by hand.
 *
 * On a busy shop most renewals were paid card-to-card or from the wallet,
 * while about 1% of the active services had auto-renew on — and the command renewed almost none in 90
 * days. The customers who would benefit most are the ones paying by hand every month, and the moment
 * they are paying is the one moment the bot is already talking to them about this service.
 *
 * ── When it is sent ─────────────────────────────────────────────────────────────────────────
 *
 * Right after the «✅ تمدید شد» notice ARRIVED (ProvisionAccountJob::notifyCustomer), so it never
 * delays or breaks the renewal: it runs after delivery, inside a try/catch that reports and moves on.
 *
 *   · the order is a renewal that was paid by a rail other than the wallet (card, gateway, crypto…) —
 *     a customer who already pays from the wallet is exactly who auto-renew serves and needs no
 *     invitation; a reseller-credit or Stars renewal is not the customer's own money in hand, and a
 *     Stars subscription already renews itself;
 *   · auto-renew is not already on for this service, and the service is not a trial, a pool-sold
 *     config (no panel) or one with no plan behind it (the cron would have nothing to renew ON);
 *   · the panel is renewable() — the invitation is a promise about a renewal that has to be possible;
 *   · the customer has not blocked the bot;
 *   · not more than once per service in DAYS days (`accounts.meta.auto_renew_invited_at`): a customer
 *     who declined once is not asked again next month. Stamped only after the message was delivered.
 *
 * ── Default ─────────────────────────────────────────────────────────────────────────────────
 *
 * ON, unlike the other customer notices: it is one message per service per two months, sent in the
 * thread of a payment the customer has just made, it asks for a tap and changes nothing by itself —
 * the toggle it carries is the same one on the service card. The shop can switch it off under
 * «🔔 اعلان‌ها».
 */
final class AutoRenewInvite
{
    public const SWITCH = 'notify_autorenew_invite';

    /** A service is invited at most once in this many days. */
    public const DAYS = 60;

    /** Rails whose renewal is not the customer paying by hand from their own pocket. */
    private const NOT_BY_HAND = ['wallet', 'rcredit', 'stars'];

    /**
     * Send the invitation if this renewal qualifies. Never throws: the renewal is already done.
     *
     * @return bool whether an invitation was delivered
     */
    public static function afterRenewal(Order $order, Account $account): bool
    {
        try {
            $text = self::message($order, $account);
            if ($text === null) {
                return false;
            }
            $tenant = $order->tenant;
            $chatId = $order->botUser?->telegram_id;
            if (! $tenant || ! $chatId) {
                return false;
            }

            $sent = TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: $text,
                chat_id: $chatId,
                reply_markup: self::keyboard($account),
            )) === 'sent';

            if ($sent) {
                $account->stampMeta(['auto_renew_invited_at' => now()->toIso8601String()]);
            }

            return $sent;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The invitation's text, or null when this renewal does not qualify. */
    public static function message(Order $order, Account $account): ?string
    {
        $account = $account->fresh() ?? $account;
        $tenant = $order->tenant;
        $user = $order->botUser?->fresh();

        if ($order->type !== 'renew' || ! $tenant || ! $user || ! $user->telegram_id) {
            return null;
        }
        if (! Switches::enabled($tenant, self::SWITCH) || BroadcastReach::isBlocked($user)) {
            return null;
        }
        if ((int) $order->amount <= 0 || ! self::paidByHand($order) || ($order->meta['auto'] ?? false)) {
            return null;
        }
        if (($account->meta['auto_renew'] ?? false) || StarSubscriptions::active($account)) {
            return null;
        }
        if (! self::invitable($account)) {
            return null;
        }
        $last = $account->meta['auto_renew_invited_at'] ?? null;
        if ($last && Carbon::parse($last)->isAfter(now()->subDays(self::DAYS))) {
            return null;
        }

        $price = self::price($account, $user);
        if ($price === null) {
            return null;
        }
        $balance = (int) $user->wallet_balance;

        return "🔁 دفعهٔ بعد خودکار تمدید شود؟\n━━━━━━━━━━━━━━\n"
            .'📦 سرویس: '.$account->displayName()."\n"
            ."با تمدید خودکار، یک روز مانده به پایان (یا وقتی حجم زودتر تمام شود) هزینهٔ تمدید از کیف پول شما کم می‌شود و سرویس هیچ‌وقت قطع نمی‌شود؛ هر وقت خواستید از کارت سرویس خاموشش کنید.\n\n"
            .'💰 هزینهٔ تمدید: '.Ui::toman($price)."\n"
            .'👛 موجودی کیف پول: '.Ui::toman($balance)."\n"
            .($balance >= $price
                ? '✅ موجودی شما برای دورهٔ بعد کافی است.'
                : '⚠️ برای دورهٔ بعد '.Ui::toman($price - $balance).' شارژ کم دارید.');
    }

    public static function keyboard(Account $account): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔁 روشن کردن تمدید خودکار', callback_data: "svcautoon:{$account->id}", style: Ui::PRIMARY))
            ->addRow(NoticeAction::button('👛 شارژ کیف پول', 'menu:wallet'));
    }

    /**
     * May auto-renew be switched on for this service at all — a real service on a panel that takes a
     * renewal, with a plan behind it for the cron to renew on, and not a trial? Shared by the
     * invitation and the button it carries, so the two can never disagree.
     */
    public static function invitable(Account $account): bool
    {
        $panel = $account->panel;

        return $panel !== null
            && $panel->renewable()
            && FixedTerms::renewalRefusal($account) === null
            && ! FixedTerms::neverAutoRenews($account)
            && $account->currentPlan() !== null
            && ! ($account->order->meta['trial'] ?? false)
            && ! $account->hasVanished();
    }

    /** What the next renewal costs this customer — priced exactly as the cron and the card price it. */
    public static function price(Account $account, BotUser $user): ?int
    {
        $plan = $account->currentPlan();
        if (! $plan) {
            return null;
        }
        $locationId = $account->order?->meta['location_id'] ?? null;
        $location = $locationId ? Location::find($locationId) : null;

        return (int) app(PricingService::class)->planPrice($plan, $location, $user->activeReseller(), $user);
    }

    /** A confirmed payment on a rail that is the customer's own, by hand — card, gateway, crypto… */
    private static function paidByHand(Order $order): bool
    {
        $rails = $order->payments()->where('status', 'confirmed')->pluck('rail')->all();

        return $rails !== [] && array_diff($rails, self::NOT_BY_HAND) !== [];
    }
}
