<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * Telegram Stars (XTR) as a price — the conversion, and the rules around it.
 *
 * Stars are Telegram's own in-app currency. The customer buys them from Telegram (App Store, Google
 * Play, Fragment, their card) and spends them inside the bot in two taps, with no gateway, no
 * merchant account and no card number leaving Telegram. For a shop whose customers cannot reach an
 * Iranian gateway — or will not hand their card details to one — that is the difference between a
 * sale and no sale.
 *
 * What it costs the shop is the exchange rate. Telegram keeps a cut and pays out in Toncoin after a
 * holding period, so a star is worth meaningfully less to the seller than its sticker price. There
 * is no published Toman rate and no API to ask for one, so the seller sets it: how many Toman one
 * star is worth TO THEM. Everything here is that one number, applied carefully.
 *
 * Rounding is always UP. Stars are whole numbers, so a 20 000 Toman order at 15 000 Toman/star is
 * either one star or two; charging one would sell it at a discount the seller never agreed to.
 */
final class Stars
{
    /** Telegram's currency code for Stars. Not a real ISO 4217 code, and treated specially by them. */
    public const CURRENCY = 'XTR';

    /** Telegram's own ceiling for a single Stars invoice. */
    public const MAX = 100_000;

    /** How many Toman one ⭐ is worth to this shop, or 0 when the seller has not set a rate. */
    public static function rate(Tenant $tenant): int
    {
        return max(0, (int) ($tenant->payment_config['stars']['rate'] ?? 0));
    }

    public static function setRate(Tenant $tenant, int $rate): void
    {
        $config = $tenant->payment_config ?? [];
        $config['stars'] = array_merge($config['stars'] ?? [], ['rate' => max(0, $rate)]);
        $tenant->update(['payment_config' => $config]);
        $tenant->refresh();
    }

    /** A shop can only be paid in Stars once it has said what a star is worth. */
    public static function configured(Tenant $tenant): bool
    {
        return self::rate($tenant) > 0;
    }

    /**
     * An amount in Toman as a whole number of Stars, or null when it cannot be charged that way.
     *
     * Null for an unconfigured shop, and null above Telegram's per-invoice ceiling — a 200-million
     * Toman order is not a Stars purchase, and offering a button that the API will refuse is worse
     * than not offering it.
     */
    public static function forToman(Tenant $tenant, int $toman): ?int
    {
        $rate = self::rate($tenant);
        if ($rate <= 0 || $toman <= 0) {
            return null;
        }

        $stars = (int) ceil($toman / $rate);

        return ($stars >= 1 && $stars <= self::MAX) ? $stars : null;
    }

    /** «⭐ ۱۲۰» — the price as the customer will see it on the button. */
    public static function label(int $stars): string
    {
        return '⭐ '.number_format($stars);
    }

    /**
     * What ties a Telegram payment back to one of our rows.
     *
     * The tenant id travels with it because pre-checkout and successful-payment updates arrive at a
     * bot that may serve a reseller's shop as well as its own, and a payment id alone is only unique
     * within this database — not within this Telegram conversation.
     */
    public static function payload(int $tenantId, int $paymentId): string
    {
        return "stars:{$tenantId}:{$paymentId}";
    }

    /** @return array{0:int,1:int}|null [tenantId, paymentId] */
    public static function parse(?string $payload): ?array
    {
        if (! is_string($payload) || ! preg_match('/^stars:(\d+):(\d+)$/', $payload, $m)) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
    }
}
