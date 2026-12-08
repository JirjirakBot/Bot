<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;

/**
 * The «سرویس شما فعال شد» a customer reads when a panel service is delivered — the plan's own, or
 * the shop's.
 *
 * A VPN plan may carry `activation_text`; when it does, it REPLACES the shop-wide `purchase_activated`
 * BotText for services sold on that plan. Both are rendered through the same placeholders, so a
 * seller who learns `{service}` on one of them can use it on the other.
 *
 * Sent with no parse_mode: PremiumEmoji's outgoing normaliser escapes the seller's wording and turns
 * only their `<tg-emoji>` tags into custom emoji — the same path every other seller-authored text takes.
 */
final class DeliveryText
{
    /** Long enough for an install guide; short enough to leave the config message the spotlight. */
    public const MAX = 1500;

    /** @var array<string,string> placeholder => what it becomes */
    public const PLACEHOLDERS = [
        'service' => 'نام سرویس',
        'plan' => 'نام پلن',
        'volume' => 'حجم سرویس',
        'expires' => 'تاریخ انقضا',
        'user' => 'نام مشتری',
    ];

    /** The plan's own text, or null to follow the shop's. A hand-delivered product never has one. */
    public static function ofPlan(?Plan $plan): ?string
    {
        if (! $plan || $plan->is_manual) {
            return null;
        }
        $text = (string) ($plan->activation_text ?? '');

        return trim($text) === '' ? null : $text;
    }

    /** What the customer is sent for this delivery, placeholders filled. */
    public static function activation(Tenant $tenant, Order $order, Account $account): string
    {
        $rep = self::replacements($order, $account);

        // A test account has its own wording once the shop writes it — and it then outranks the
        // plan's text, since a trial is the shop's own «try it» message. Until it is edited, nothing
        // changes: a trial gets the plan's text or `purchase_activated`, exactly as before.
        if (($order->meta['trial'] ?? false) && BotText::isOverridden($tenant, 'trial_activated')) {
            return BotText::get($tenant, 'trial_activated', $rep);
        }

        $own = self::ofPlan($order->plan);

        $text = $own !== null
            ? self::fill($own, $rep)
            : BotText::get($tenant, 'purchase_activated', $rep);

        // The owner's own line to the customer on a service given by hand (GiftedService).
        $note = trim((string) ($order->meta['gift_note'] ?? ''));

        return $note !== '' ? $text."\n\n💬 ".$note : $text;
    }

    /** @return array<string,string> */
    public static function replacements(Order $order, Account $account): array
    {
        return [
            'service' => $account->displayName(),
            'plan' => (string) ($order->plan?->name ?? ''),
            'volume' => $account->customerVolumeLabel(),
            'expires' => $account->starts_on_first_use
                ? 'از اولین اتصال'
                : ($account->expires_at ? Jalali::date($account->expires_at) : 'بدون انقضا'),
            'user' => (string) ($order->botUser?->first_name ?? ''),
        ];
    }

    /** @param  array<string,string>  $rep */
    public static function fill(string $text, array $rep): string
    {
        foreach ($rep as $k => $v) {
            $text = str_replace('{'.$k.'}', $v, $text);
        }

        return $text;
    }

    /** The placeholder legend, one per line, for the edit prompt and the view screen. */
    public static function legend(): string
    {
        $lines = [];
        foreach (self::PLACEHOLDERS as $key => $label) {
            $lines[] = '• {'.$key.'} = '.$label;
        }

        return implode("\n", $lines);
    }
}
