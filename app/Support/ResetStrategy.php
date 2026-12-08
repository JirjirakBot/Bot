<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;
use App\Models\Plan;
use App\Panels\PanelAdapterFactory;
use InvalidArgumentException;

/**
 * «نوع ریست حجم» — whether a plan's data cap refills on a cycle while the service runs.
 *
 * A «۵۰ گیگ ماهانه» sold for three months is a different product from «۱۵۰ گیگ سه‌ماهه»: the first
 * hands back 50 GB on each month's boundary, the second hands over everything up front. Only the
 * PANEL can do the refilling — it is the one counting the bytes — so the plan names a cycle and the
 * adapter translates it into whatever field its panel keeps (Marzban's `data_limit_reset_strategy`,
 * Hiddify's `mode`, 3x-ui's per-client `trafficReset`), and a panel with no such field says so
 * through `PanelAdapter::supportedResetStrategies()` instead of silently selling a promise.
 *
 * Stored on `plans.data_reset` as one of the keys below; null reads as NONE, which is what every
 * plan has always been.
 *
 * Renewal keeps it without doing anything: every adapter's extend/top-up is a partial update or a
 * read-modify-write that carries the panel's own value forward, so the cycle set at creation stays.
 */
final class ResetStrategy
{
    public const NONE = 'no_reset';

    public const DAY = 'day';

    public const WEEK = 'week';

    public const MONTH = 'month';

    public const YEAR = 'year';

    /** @var array<string,string> */
    public const LABELS = [
        self::NONE => '♾ بدون ریست',
        self::DAY => '📆 روزانه',
        self::WEEK => '🗓 هفتگی',
        self::MONTH => '🈷️ ماهانه',
        self::YEAR => '📅 سالانه',
    ];

    /** The periodic ones — the only values a panel can support or not. */
    public const PERIODIC = [self::DAY, self::WEEK, self::MONTH, self::YEAR];

    /** A known key, or null for anything else (null = NONE). */
    public static function normalize(?string $value): ?string
    {
        return in_array($value, self::PERIODIC, true) ? $value : null;
    }

    /** The plan's cycle, or null when it has none. */
    public static function of(?Plan $plan): ?string
    {
        return self::normalize($plan?->data_reset);
    }

    /**
     * The cycle this ACCOUNT was built (or last re-set) with — stamped on `meta.data_reset` by
     * ProvisioningService, not read off a plan.
     *
     * The plan is the wrong source once the service has moved on from it: a renewal can be sold on
     * a different plan, and the seller can change a plan's cycle after selling it. An account with
     * no stamp predates the feature, and every panel account made before it was «بدون ریست».
     */
    public static function ofAccount(Account $account): ?string
    {
        return self::normalize(is_string($account->meta['data_reset'] ?? null) ? $account->meta['data_reset'] : null);
    }

    public static function label(?string $value): string
    {
        return self::LABELS[self::normalize($value) ?? self::NONE];
    }

    /**
     * The periodic cycles this panel can run.
     *
     * @return list<string>
     */
    public static function supportedBy(Panel $panel): array
    {
        try {
            return array_values(array_intersect(self::PERIODIC, app(PanelAdapterFactory::class)->make($panel)->supportedResetStrategies()));
        } catch (InvalidArgumentException) {
            return [];   // a panel type this build has no adapter for can run nothing
        }
    }

    /**
     * The cycles EVERY one of these panels can run — what a plan sold on all of them may promise.
     *
     * An intersection, because a plan's customer lands on whichever of its servers has room: a cycle
     * one server honours and another ignores is a promise kept for some buyers and not others.
     *
     * @param  iterable<Panel>  $panels
     * @return list<string>
     */
    public static function supportedByAll(iterable $panels): array
    {
        $common = null;
        foreach ($panels as $panel) {
            $mine = self::supportedBy($panel);
            $common = $common === null ? $mine : array_values(array_intersect($common, $mine));
        }

        return $common ?? [];
    }

    /**
     * The panels in this set that CANNOT run the cycle — named on the card so «ماهانه» is never a
     * promise the seller does not know is broken on one of their servers.
     *
     * @param  iterable<Panel>  $panels
     * @return list<string>
     */
    public static function ignoringNames(iterable $panels, string $strategy): array
    {
        $out = [];
        foreach ($panels as $panel) {
            if (! in_array($strategy, self::supportedBy($panel), true)) {
                $out[] = (string) $panel->name;
            }
        }

        return array_values(array_unique($out));
    }
}
