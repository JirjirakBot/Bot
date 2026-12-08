<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * How long an expired service waits for its renewal before bot:purge removes it — from the panel
 * and from the bot.
 *
 * It was a flat fourteen days for every shop, with only the on/off switch («🗑 حذف منقضی‌ها») in
 * the seller's hands. A shop that wanted a dead service off its panel after three days, or one
 * whose customers come back a month later, had no number to change — only «on» or «never».
 *
 * Kept in `branding['purge_after_days']` on the shop itself, beside the switch it refines. Read per
 * shop, not from the parent: like `cron_purge`, a reseller's bot decides for the services it sold.
 */
final class ExpiredPurge
{
    public const KEY = 'purge_after_days';

    public const DEFAULT_DAYS = 14;

    public const MIN_DAYS = 1;

    public const MAX_DAYS = 365;

    /** Quick picks on «🗓 حذف پس از». */
    public const PRESETS = [3, 7, 14, 30, 60];

    /** The shop's own window, or `$fallback` (bot:purge's `--account-days`) when it never set one. */
    public static function days(Tenant $tenant, int $fallback = self::DEFAULT_DAYS): int
    {
        $days = $tenant->branding[self::KEY] ?? null;

        return is_numeric($days) ? self::clamp((int) $days) : self::clamp($fallback);
    }

    public static function valid(int $days): bool
    {
        return $days >= self::MIN_DAYS && $days <= self::MAX_DAYS;
    }

    public static function save(Tenant $tenant, int $days): void
    {
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = self::clamp($days);
        $tenant->update(['branding' => $branding]);
    }

    /** «۱۴ روز», for the button and the confirmation. */
    public static function label(int $days): string
    {
        return Num::persian((string) $days).' روز';
    }

    private static function clamp(int $days): int
    {
        return max(self::MIN_DAYS, min(self::MAX_DAYS, $days));
    }
}
