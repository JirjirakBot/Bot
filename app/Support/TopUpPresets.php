<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The quick-pick buttons on «➕ افزایش حجم» and «📅 افزایش زمان» — set by the shop.
 *
 * «این ۴ تا پیش فرض رو میشه تغییر داد؟» They were `[10, 30, 50, 100]` GB and `[30, 60, 90, 180]` days
 * written into the screen, so a shop selling 5 GB top-ups, or 365-day extensions, could only send
 * its customers to «✏️ مقدار دلخواه».
 *
 * Stored in `branding['topup_gb_presets']` / `['topup_days_presets']` and read from the OFFER SOURCE,
 * like the per-GB price they sit beside: inside a reseller's sub-bot the buttons are the owner's.
 * Absent means «the defaults», which is why resetting REMOVES the key — a default improved later
 * reaches every shop that never customised it.
 *
 * Whole numbers only: the top-up order builders take an int (`volumeOrder`, `daysOrder`), and a
 * fractional gigabyte would be silently rounded by the cast. The ranges are exactly the builders' own
 * (1–10000 GB, 1–3650 days), so a preset can never be a button whose tap the builder then refuses.
 */
final class TopUpPresets
{
    public const GB = 'gb';

    public const DAYS = 'days';

    /** Four buttons is two rows of two; eight is four rows, which still fits a phone without scrolling. */
    public const MAX = 8;

    private const KEYS = [self::GB => 'topup_gb_presets', self::DAYS => 'topup_days_presets'];

    private const DEFAULTS = [self::GB => [10, 30, 50, 100], self::DAYS => [30, 60, 90, 180]];

    /** The inclusive range the order builder accepts for this kind. @return array{0:int,1:int} */
    public static function range(string $kind): array
    {
        return $kind === self::DAYS ? [1, 3650] : [1, 10000];
    }

    /** @return list<int> */
    public static function defaults(string $kind): array
    {
        return self::DEFAULTS[$kind];
    }

    /**
     * The presets a customer of this shop is shown, ascending, never empty.
     *
     * @return list<int>
     */
    public static function get(Tenant $tenant, string $kind): array
    {
        $stored = OfferCode::source($tenant)->branding[self::KEYS[$kind]] ?? null;
        $clean = self::clean(is_array($stored) ? $stored : [], $kind);

        return $clean !== [] ? $clean : self::DEFAULTS[$kind];
    }

    /** Has the shop set its own list? (Only the shop's own branding — the screen is owner-only.) */
    public static function isCustom(Tenant $tenant, string $kind): bool
    {
        return is_array($tenant->branding[self::KEYS[$kind]] ?? null)
            && self::clean($tenant->branding[self::KEYS[$kind]], $kind) !== [];
    }

    /**
     * Add one value. Null when it was added, otherwise the Persian reason it was not.
     */
    public static function add(Tenant $tenant, string $kind, int $value): ?string
    {
        [$min, $max] = self::range($kind);
        if ($value < $min || $value > $max) {
            return 'عدد باید بین '.Num::persian((string) $min).' و '.Num::persian((string) $max).' باشد.';
        }

        $list = self::get($tenant, $kind);
        if (in_array($value, $list, true)) {
            return 'این عدد قبلاً در لیست هست.';
        }
        if (count($list) >= self::MAX) {
            return 'حداکثر '.Num::persian((string) self::MAX).' گزینه مجاز است؛ ابتدا یکی را حذف کنید.';
        }

        self::save($tenant, $kind, [...$list, $value]);

        return null;
    }

    /** Remove one value. Null when removed, otherwise the reason. */
    public static function remove(Tenant $tenant, string $kind, int $value): ?string
    {
        $list = self::get($tenant, $kind);
        if (! in_array($value, $list, true)) {
            return 'این گزینه دیگر در لیست نیست.';
        }
        if (count($list) <= 1) {
            return 'حداقل یک گزینه باید بماند؛ برای برگشت به لیست اولیه «بازگشت به پیش‌فرض» را بزنید.';
        }

        self::save($tenant, $kind, array_values(array_diff($list, [$value])));

        return null;
    }

    /** Back to the shipped list — by removing the key, so the shop follows the defaults again. */
    public static function reset(Tenant $tenant, string $kind): void
    {
        $branding = $tenant->branding ?? [];
        unset($branding[self::KEYS[$kind]]);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** @param  list<int>  $list */
    private static function save(Tenant $tenant, string $kind, array $list): void
    {
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [self::KEYS[$kind] => self::clean($list, $kind)])]);
        $tenant->refresh();
    }

    /**
     * In range, whole, unique, ascending, at most MAX — whatever was stored.
     *
     * @param  array<mixed>  $raw
     * @return list<int>
     */
    private static function clean(array $raw, string $kind): array
    {
        [$min, $max] = self::range($kind);
        $out = [];
        foreach ($raw as $value) {
            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                continue;
            }
            $value = (int) $value;
            if ($value >= $min && $value <= $max) {
                $out[$value] = $value;
            }
        }
        ksort($out);

        return array_slice(array_values($out), 0, self::MAX);
    }
}
