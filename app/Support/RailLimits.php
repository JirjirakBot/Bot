<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Payments\Providers\AbanGatewayProvider;
use App\Payments\Providers\CubeCryptoProvider;
use App\Payments\Providers\CubePayProvider;
use App\Payments\Providers\HooshPayProvider;
use App\Payments\Providers\IranPayProvider;
use App\Payments\Providers\TonPaysProvider;
use App\Payments\Providers\VarizaProvider;

/**
 * «📏 حداقل و حداکثر مبلغ» — the smallest and largest amount a shop lets through each payment rail.
 *
 * Stored per tenant in `branding['rail_limits'][rail]` as `['*' => [min, max], '<group_id>' => [min, max]]`
 * (Toman, 0 = no limit on that side) — beside `rail_order`, `hybrid_rails` and `trusted_only_rails`,
 * the other per-shop payment RULES. (`payment_config` holds credentials and has its own edit screens.)
 * `'*'` is the default for everybody; a group key is a COMPLETE rule for that customer group, replacing
 * the default rather than merging into it — «this group has no ceiling» must be sayable, and a stored
 * `[0, 0]` says it. A customer with no group, or a group with no row, gets `'*'`.
 *
 * Reseller bots are tenants of their own and carry their own `branding`, exactly as every other rule
 * above does; nothing is inherited from the shop, and the owner-only screen is not reachable from a
 * reseller's menu, so a reseller bot simply has no limits unless the operator set some.
 *
 * The effective floor is never LOOSER than a provider's own (HooshPay refuses smaller invoices):
 * the shop can raise it, never lower it.
 *
 * The amount judged is the ORDER's — what the customer is buying or topping up, after discounts — not
 * the invoice figure with a gateway surcharge or an exact-amount offset on it. For a «پرداخت ترکیبی»
 * the order is the shortfall top-up, i.e. the money that actually travels on the rail.
 */
final class RailLimits
{
    public const KEY = 'rail_limits';

    public const DEFAULT = '*';

    /** @return list<string> every rail that brings money in (the wallet and reseller credit move what exists) */
    public static function rails(): array
    {
        return array_values(array_diff(PaymentKeyboard::RAILS, ['wallet', 'rcredit']));
    }

    /** What the provider itself refuses below, whatever the shop says. */
    public static function hardMin(string $rail): int
    {
        return match ($rail) {
            'hooshpay' => HooshPayProvider::MIN_AMOUNT,
            'tonpays' => TonPaysProvider::MIN_AMOUNT,
            'variza' => VarizaProvider::MIN_AMOUNT,
            'cubepay' => CubePayProvider::MIN_AMOUNT,
            'iranpay' => IranPayProvider::MIN_AMOUNT,
            'abangateway' => AbanGatewayProvider::MIN_AMOUNT,
            'cubecrypto' => CubeCryptoProvider::MIN_AMOUNT,
            default => 0,
        };
    }

    /**
     * One stored rule, or null when this key has none.
     *
     * @return array{min:int,max:int}|null
     */
    public static function stored(Tenant $tenant, string $rail, string $key): ?array
    {
        $row = (($tenant->branding[self::KEY] ?? [])[$rail] ?? [])[$key] ?? null;
        if (! is_array($row)) {
            return null;
        }

        return ['min' => max(0, (int) ($row[0] ?? 0)), 'max' => max(0, (int) ($row[1] ?? 0))];
    }

    /**
     * The group overrides of a rail.
     *
     * @return array<int, array{min:int,max:int}> group id => rule
     */
    public static function overrides(Tenant $tenant, string $rail): array
    {
        $out = [];
        foreach (array_keys((array) (($tenant->branding[self::KEY] ?? [])[$rail] ?? [])) as $key) {
            if ($key !== self::DEFAULT && ctype_digit((string) $key) && ($rule = self::stored($tenant, $rail, (string) $key))) {
                $out[(int) $key] = $rule;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * What applies to THIS customer on this rail: their group's rule if it has one, else the default,
     * with the provider's own floor laid under it.
     *
     * @return array{min:int,max:int}
     */
    public static function effective(Tenant $tenant, ?BotUser $buyer, string $rail): array
    {
        $rule = null;
        if ($buyer?->group_id) {
            $rule = self::stored($tenant, $rail, (string) (int) $buyer->group_id);
        }
        $rule ??= self::stored($tenant, $rail, self::DEFAULT) ?? ['min' => 0, 'max' => 0];

        return ['min' => max($rule['min'], self::hardMin($rail)), 'max' => $rule['max']];
    }

    /** Save a rule. False when it contradicts itself (min above max) or the rail/key is unknown. */
    public static function set(Tenant $tenant, string $rail, string $key, int $min, int $max): bool
    {
        if (! in_array($rail, self::rails(), true) || ($key !== self::DEFAULT && ! ctype_digit($key))) {
            return false;
        }
        $min = max(0, $min);
        $max = max(0, $max);
        if ($min > 0 && $max > 0 && $min > $max) {
            return false;
        }
        $branding = $tenant->branding ?? [];
        $all = is_array($branding[self::KEY] ?? null) ? $branding[self::KEY] : [];
        $row = is_array($all[$rail] ?? null) ? $all[$rail] : [];
        if ($key === self::DEFAULT && $min === 0 && $max === 0) {
            unset($row[$key]); // «no limit for everybody» is the absence of a rule
        } else {
            $row[$key] = [$min, $max];
        }
        if ($row === []) {
            unset($all[$rail]);
        } else {
            $all[$rail] = $row;
        }
        if ($all === []) {
            unset($branding[self::KEY]);
        } else {
            $branding[self::KEY] = $all;
        }
        $tenant->update(['branding' => $branding]);

        return true;
    }

    /** Remove a group's override (the group goes back to the default). */
    public static function forget(Tenant $tenant, string $rail, string $key): void
    {
        $branding = $tenant->branding ?? [];
        if (isset($branding[self::KEY][$rail][$key])) {
            unset($branding[self::KEY][$rail][$key]);
            if ($branding[self::KEY][$rail] === []) {
                unset($branding[self::KEY][$rail]);
            }
            if ($branding[self::KEY] === []) {
                unset($branding[self::KEY]);
            }
            $tenant->update(['branding' => $branding]);
        }
    }

    /** Why this amount may not go through this rail for this customer — or null when it may. */
    public static function refusal(Tenant $tenant, ?BotUser $buyer, string $rail, int $amount): ?string
    {
        if (! in_array($rail, self::rails(), true)) {
            return null;
        }
        $rule = self::effective($tenant, $buyer, $rail);
        $name = PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail;
        if ($rule['min'] > 0 && $amount < $rule['min']) {
            return 'حداقل مبلغ پرداخت با «'.$name.'» '.self::toman($rule['min']).' است. لطفاً روش دیگری را انتخاب کنید.';
        }
        if ($rule['max'] > 0 && $amount > $rule['max']) {
            return 'حداکثر مبلغ پرداخت با «'.$name.'» '.self::toman($rule['max']).' است. لطفاً روش دیگری را انتخاب کنید.';
        }

        return null;
    }

    /** The few words an inert keyboard row carries instead of the long refusal. */
    public static function short(Tenant $tenant, ?BotUser $buyer, string $rail, int $amount): ?string
    {
        if (self::refusal($tenant, $buyer, $rail, $amount) === null) {
            return null;
        }
        $rule = self::effective($tenant, $buyer, $rail);

        return $rule['min'] > 0 && $amount < $rule['min']
            ? 'حداقل '.self::toman($rule['min'])
            : 'حداکثر '.self::toman($rule['max']);
    }

    /** «از ۵۰٬۰۰۰ تا ۲٬۰۰۰٬۰۰۰ تومان» / «بدون محدودیت». */
    public static function describe(int $min, int $max): string
    {
        return match (true) {
            $min > 0 && $max > 0 => 'از '.Num::persian(number_format($min)).' تا '.self::toman($max),
            $min > 0 => 'حداقل '.self::toman($min),
            $max > 0 => 'حداکثر '.self::toman($max),
            default => 'بدون محدودیت',
        };
    }

    private static function toman(int $amount): string
    {
        return Num::persian(number_format($amount)).' تومان';
    }
}
