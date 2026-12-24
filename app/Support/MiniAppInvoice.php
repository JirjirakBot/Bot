<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;

/**
 * An order as the mini app shows it — on the checkout sheet, the status page and the order history.
 *
 * Every mini-app endpoint that sells something mints a pending order the way the bot does and
 * stamps it here; the customer then pays it through MiniAppCheckoutController::pay. One invoice
 * shape for a plan, an add-on, a product and a server move is what lets one sheet and one status
 * page serve all of them.
 */
final class MiniAppInvoice
{
    /** `meta.checkout`: this pending order was minted by a mini-app endpoint, for its checkout. */
    public const VIA = 'miniapp';

    /** `meta.checkout_kind` of a catalogue plan on a server — the kind open() mints and re-validates. */
    public const PLAN = 'plan';

    public const PAYMENT_PREFIX = 'app_pay_';

    public static function paymentPayload(Order $order): string
    {
        return self::PAYMENT_PREFIX.$order->id;
    }

    /**
     * Mark a freshly minted pending order as the mini app's to pay.
     *
     * @param  string  $kind  what was sold — `plan`, or the minting endpoint's own word (`add_gb`, `move`, …)
     * @param  string|null  $title  the line the customer reads for it, when the plan's name is not it
     */
    public static function stamp(Order $order, string $kind, ?string $title = null): Order
    {
        $order->update(['meta' => array_merge($order->meta ?? [], array_filter([
            'checkout' => self::VIA,
            'checkout_kind' => $kind,
            'checkout_title' => $title,
            'via' => 'miniapp',
        ], fn ($v) => $v !== null))]);

        return $order;
    }

    public static function minted(Order $order): bool
    {
        return ($order->meta['checkout'] ?? null) === self::VIA;
    }

    /**
     * One order as the checkout sheet and the status page read it.
     *
     * @return array<string, mixed>
     */
    public static function view(Order $order, BotUser $user): array
    {
        $plan = $order->plan;
        $location = ($id = (int) ($order->meta['location_id'] ?? 0)) > 0 ? Location::with('panel')->find($id) : null;
        $amount = (int) $order->amount;
        $base = (int) ($order->meta['base_amount'] ?? $amount);
        $pending = $order->status === 'pending';
        $spendable = (int) $user->wallet_balance;

        // The card receipt of a split payment sits on the TOP-UP raised for this invoice, not on the
        // invoice: without looking there the page says «unpaid» while a transfer is being reviewed.
        $stage = self::stage($order);
        if ($stage === 'open' && ($topup = (int) ($order->meta['hybrid_topup_order'] ?? 0)) > 0
            && Payment::where('order_id', $topup)->awaitingReview()->exists()) {
            $stage = 'review';
        }

        return ['stage' => $stage] + self::summary($order) + [
            'plan' => $plan === null ? null : [
                'id' => (int) $plan->id,
                'name' => PremiumEmoji::strip((string) $plan->name),
                'gb' => $plan->data_limit_gb && ! $plan->isFairUse() ? (float) $plan->data_limit_gb : null,
                'fairUse' => $plan->isFairUse(),
                'days' => (int) $plan->duration_days,
                'duration' => $plan->durationLabel(),
                'users' => (int) ($plan->ip_limit ?? 0),
            ],
            'server' => $location?->panel === null ? null : [
                'id' => (int) $location->panel->id,
                'name' => PremiumEmoji::strip((string) $location->panel->name),
            ],
            'base' => $base,
            'discount' => max(0, $base - $amount),
            'code' => $order->discount_code,
            'wallet' => $spendable,
            'short' => $pending ? max(0, $amount - $spendable) : 0,
            'canPay' => $pending && $spendable >= $amount,
            // An invoice the bot drew is paid in the bot; the checkout endpoints answer only for the app's own.
            'inApp' => self::minted($order),
            'payInBot' => $pending && $amount > 0 && $order->tenant && Switches::enabled($order->tenant, MiniApp::PAY_IN_BOT),
            // The service this order became, once there is one to connect to.
            'account' => Account::where('order_id', $order->id)->where('bot_user_id', $user->id)->value('id'),
        ];
    }

    /**
     * The line an order takes in a list.
     *
     * @return array<string, mixed>
     */
    public static function summary(Order $order): array
    {
        return [
            'id' => (int) $order->id,
            'tracking' => (string) $order->tracking_number,
            'type' => (string) $order->type,
            'kind' => (string) ($order->meta['checkout_kind'] ?? ''),
            'title' => self::title($order),
            'amount' => (int) $order->amount,
            'status' => (string) $order->status,
            'stage' => self::stage($order),
            'at' => $order->created_at?->toIso8601String(),
            'atJ' => Jalali::dateTime($order->created_at, ''),
        ];
    }

    /**
     * Where an order stands, in the five words the app draws:
     * open → review → preparing → ready, or refunded / closed.
     */
    public static function stage(Order $order): string
    {
        if ($order->status === 'pending') {
            if ($order->payments()->where('status', 'confirmed')->exists()) {
                return 'preparing';   // paid; markPaid is about to (or has yet to) flip it
            }

            return $order->payments()->awaitingReview()->exists() ? 'review' : 'open';
        }

        return match ($order->status) {
            'active' => 'ready',
            'paid', 'provisioning' => 'preparing',
            'refunded' => 'refunded',
            default => 'closed',
        };
    }

    public static function title(Order $order): string
    {
        // What the endpoint that minted the invoice called it — «۲۰ گیگ حجم اضافه», «تغییر سرور به هلند».
        if (is_string($given = $order->meta['checkout_title'] ?? null) && $given !== '') {
            return $given;
        }
        if ($order->meta['wallet_topup'] ?? false) {
            return 'شارژ کیف پول';
        }
        $plan = $order->plan ? PremiumEmoji::strip((string) $order->plan->name) : null;

        return match ($order->type) {
            'renew' => $plan ? "تمدید {$plan}" : 'تمدید سرویس',
            'new' => $plan ?? 'خرید سرویس',
            default => $plan ?? 'سفارش',
        };
    }
}
