<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The prize wheel's configuration, changed — the writes behind «🎰 گردونه شانس».
 *
 * The admin screen (LotteryAdminScreen) changes the wheel through here, so a
 * switch, an odds mode or a prize list can only ever move in the ways the screen allows. The wheel
 * lives on `branding.lottery`; FairLottery reads and draws it.
 */
final class LotteryWheel
{
    /** @return array<string, mixed> */
    public static function config(Tenant $tenant): array
    {
        return $tenant->branding['lottery'] ?? [];
    }

    /** @param array<string, mixed> $config */
    public static function save(Tenant $tenant, array $config): void
    {
        $tenant->update([
            'branding' => array_merge($tenant->branding ?? [], ['lottery' => $config]),
        ]);
    }

    /** @param array<string, mixed> $changes */
    public static function put(Tenant $tenant, array $changes): void
    {
        self::save($tenant, array_merge(self::config($tenant), $changes));
    }

    /**
     * «🎲 حالت شانسی» on or off.
     *
     * Turned on for the first time, every prize starts at its CURRENT equal share, so flipping the
     * switch changes no chance by itself. Turned off, the percentages are kept (not used).
     */
    public static function setEnabled(Tenant $tenant, bool $on): void
    {
        $config = self::config($tenant);
        $config['enabled'] = $on;
        self::save($tenant, $config);

        // The wheel has ONE switch: turning it on also shows its main-menu button (a shop that once
        // hid the button would otherwise run a wheel nobody can find).
        if ($on) {
            $layout = MainMenuLayout::forTenant($tenant);
            if (! MainMenuLayout::isVisible($layout, 'lottery')) {
                MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible($layout, 'lottery'));
            }
        }
    }

    public static function setWeighted(Tenant $tenant, bool $on): void
    {
        $config = self::config($tenant);
        if (! $on) {
            $config['mode'] = FairLottery::EQUAL;
            self::save($tenant, $config);

            return;
        }

        $config['mode'] = FairLottery::WEIGHTED;
        if (empty($config['weights'])) {
            $config['weights'] = FairLottery::evenWeights($config['prizes'] ?? []);
        }
        self::save($tenant, $config);
    }

    /** «حداقل سفارش برای کد جایزه»: a positive figure sets it, 0 removes it. */
    public static function setCodeMinOrder(Tenant $tenant, int $amount): void
    {
        $config = self::config($tenant);
        if ($amount > 0) {
            $config['code_min_order'] = $amount;
        } else {
            unset($config['code_min_order']);
        }
        self::save($tenant, $config);
    }

    /** Put one prize on the wheel; on a weighted wheel `$percent` is its share. */
    public static function addPrize(Tenant $tenant, array $prize, ?int $percent = null): void
    {
        $config = self::config($tenant);
        $config['prizes'] = array_map(FairLottery::compact(...), array_merge(FairLottery::normalize($config['prizes'] ?? []), [$prize]));
        if ($percent !== null) {
            $config['weights'] = array_merge((array) ($config['weights'] ?? []), [FairLottery::key($prize) => $percent]);
        }
        self::save($tenant, $config);
    }

    /** Take the prize with this id off the wheel (its share is dropped; the others are re-normalised on draw). False when it is not there. */
    public static function removePrize(Tenant $tenant, string $ref): bool
    {
        $config = self::config($tenant);
        $prize = FairLottery::find($config['prizes'] ?? [], $ref);
        if ($prize === null) {
            return false;
        }

        $key = FairLottery::key($prize);
        $config['prizes'] = array_map(FairLottery::compact(...), array_values(array_filter(
            FairLottery::normalize($config['prizes'] ?? []),
            fn (array $p) => FairLottery::key($p) !== $key,
        )));
        if (is_array($config['weights'] ?? null) && ! FairLottery::isBlank($prize)) {
            unset($config['weights'][$key]);
        }
        self::save($tenant, $config);

        return true;
    }

    /**
     * The prize a percentage is for: a listed prize by its id, or the blank share — which has an id
     * of its own whether or not a «۰ تومان» row is on the list.
     *
     * @param  array<string, mixed>  $config
     */
    public static function weightTarget(array $config, string $ref): ?array
    {
        if ($ref === FairLottery::id(FairLottery::cash(0))) {
            return FairLottery::cash(0);
        }

        return FairLottery::find($config['prizes'] ?? [], $ref);
    }

    /** Set one prize's (or the blank's) percentage. False when the prize is not there. */
    public static function setWeight(Tenant $tenant, string $ref, int $percent): bool
    {
        $config = self::config($tenant);
        $prize = self::weightTarget($config, $ref);
        if ($prize === null) {
            return false;
        }

        $config['weights'] = array_merge((array) ($config['weights'] ?? []), [FairLottery::key($prize) => $percent]);
        self::save($tenant, $config);

        return true;
    }
}
