<?php

namespace App\Support;

use App\Bot\Screens\WalletScreen;
use App\Models\BotUser;
use App\Models\Tenant;

/**
 * «این مبلغ را از داخل ربات پرداخت کنید» — a wallet top-up the mini app cannot take but the bot can.
 *
 * The webview completes only some rails (bank gateway, custom gateway, the crypto gateways, HooshPay,
 * card-to-card). TonPays, Variza, CubePay and Stars exist only in the bot's
 * invoice. A shop whose webview rails have a per-rail amount range (RailLimits) that excludes the
 * typed figure used to answer 422 «حداقل …» even when one of those bot-only rails accepted it: a dead
 * end, in a shop that could in fact be paid.
 *
 * The same per-person gates the bot's keyboard asks decide whether a rail counts: its switch, its
 * credentials (railReady), the hide list / trust / membership gates (allowsRailFor) and the shop's
 * range for this customer's group. The invoice the deep link opens asks them all again.
 */
final class TopUpHandoff
{
    /** `t.me/<bot>?start=topup_250000` — the plain `topup` payload opens the amount menu instead. */
    public const PREFIX = 'topup_';

    /** Rails that exist in the bot's invoice only. */
    public const BOT_ONLY = ['tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'stars'];

    /** Every rail a top-up can come in on, the mini app's and the bot's. */
    private const ALL = ['card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'stars'];

    /** The amount a `topup_<n>` start payload carries, or null when it is not one. */
    public static function amountFrom(string $payload): ?int
    {
        if (! str_starts_with($payload, self::PREFIX)) {
            return null;
        }
        $digits = substr($payload, strlen(self::PREFIX));
        if ($digits === '' || strlen($digits) > 9 || ! ctype_digit($digits)) {
            return null;
        }

        return (int) $digits;
    }

    public static function payload(int $amount): string
    {
        return self::PREFIX.$amount;
    }

    public static function link(Tenant $tenant, int $amount): ?string
    {
        return $tenant->bot_username ? 'https://t.me/'.$tenant->bot_username.'?start='.self::payload($amount) : null;
    }

    /** Is this rail on, configured and allowed for this customer — everything but the amount. */
    private static function offered(Tenant $tenant, ?BotUser $user, string $rail): bool
    {
        return PaymentKeyboard::railReady($tenant, $rail, buyer: $user)
            && Switches::enabled($tenant, 'payment_'.$rail)
            && PaymentKeyboard::allowsRailFor($tenant, $user, $rail);
    }

    /**
     * The bot-only rails that would take this amount from this customer.
     *
     * @return list<string>
     */
    public static function botRailsFor(Tenant $tenant, ?BotUser $user, int $amount): array
    {
        $out = [];
        foreach (self::BOT_ONLY as $rail) {
            if (! self::offered($tenant, $user, $rail) || RailLimits::refusal($tenant, $user, $rail, $amount) !== null) {
                continue;
            }
            if ($rail === 'stars' && Stars::forToman($tenant, $amount) === null) {
                continue; // over Telegram's per-invoice ceiling
            }
            if ($amount < RailLimits::hardMin($rail)) {
                continue;
            }
            $out[] = $rail;
        }

        return $out;
    }

    /**
     * The amounts this customer may top up with, across every rail offered to them — merged ranges.
     *
     * @return list<array{min:int,max:int}> max 0 = no ceiling
     */
    public static function ranges(Tenant $tenant, ?BotUser $user): array
    {
        $spans = [];
        foreach (self::ALL as $rail) {
            if (! self::offered($tenant, $user, $rail)) {
                continue;
            }
            $rule = RailLimits::effective($tenant, $user, $rail);
            $min = max($rule['min'], WalletScreen::MIN);
            $max = $rule['max'] > 0 ? min($rule['max'], WalletScreen::MAX) : 0;
            if ($max > 0 && $min > $max) {
                continue;
            }
            $spans[] = ['min' => $min, 'max' => $max];
        }
        usort($spans, fn ($a, $b) => $a['min'] <=> $b['min']);

        $merged = [];
        foreach ($spans as $s) {
            $last = count($merged) - 1;
            if ($last >= 0 && ($merged[$last]['max'] === 0 || $s['min'] <= $merged[$last]['max'] + 1)) {
                if ($merged[$last]['max'] !== 0) {
                    $merged[$last]['max'] = $s['max'] === 0 ? 0 : max($merged[$last]['max'], $s['max']);
                }

                continue;
            }
            $merged[] = $s;
        }

        return $merged;
    }

    /** «از ۵۰٬۰۰۰ تا ۲٬۰۰۰٬۰۰۰ تومان» (several ranges joined with «یا»), or null when no rail is offered at all. */
    public static function rangeText(Tenant $tenant, ?BotUser $user): ?string
    {
        $ranges = self::ranges($tenant, $user);
        if ($ranges === []) {
            return null;
        }

        return implode(' یا ', array_map(fn ($r) => RailLimits::describe($r['min'], $r['max']), $ranges));
    }
}
