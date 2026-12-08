<?php

namespace App\Support;

use App\Models\Plan;
use App\Models\Tenant;

/**
 * How small and how large a «سرویس دلخواه» may be — the seller's own range, per shop.
 *
 * The bounds were constants in the wizard: 0–100000 GB and 1–3650 days. A shop pricing by the
 * gigabyte had no way to stop a customer building a 1 GB, one-day service that costs less than the
 * support it generates, nor a 5000 GB one its panel package cannot carry. So the four numbers live in
 * `branding['custom_limits']`, beside the shop's other price-list settings, and the wizard enforces
 * and quotes whatever the seller chose.
 *
 * A key that is absent means «the default», so a shop that never opens the screen behaves exactly as
 * before, and «🔄 پیش‌فرض» is simply removing the key.
 *
 * ── Zero volume ─────────────────────────────────────────────────────────────────────────────
 *
 * 0 GB is «unlimited» in this wizard. It is offered only while the minimum volume is 0: a seller who
 * sets a floor of 5 GB is saying the smallest thing they sell is five gigabytes, and an unlimited
 * service priced off its days alone is the one thing that floor exists to stop.
 */
final class CustomServiceLimits
{
    public const KEY = 'custom_limits';

    /** @var array<string,int|float> */
    public const DEFAULTS = [
        'min_gb' => 0,
        'max_gb' => 100000,
        'min_days' => 1,
        'max_days' => 3650,
        // «👥 تعداد کاربر» — the concurrent-connection count a customer may choose at purchase, on
        // panels that enforce one (Panel::supportsIpLimit()). `base_users` is how many come with the
        // price; every user above it costs `branding['price_per_user']`. Read by UserCount for both
        // the custom build and the optional chooser on a plan purchase.
        'min_users' => 1,
        'max_users' => 10,
        'base_users' => 1,
    ];

    /**
     * What each field may be set to at all — the old hard-coded limits, which are also what the
     * price arithmetic in PricingService::customPrice() is safe for.
     *
     * The volume bounds are gigabytes and may be fractions — a shop that sells half-gigabyte plans
     * can let a customer build one too — down to Plan::MIN_GB. Days are whole.
     *
     * @var array<string,array{0:int|float,1:int}>
     */
    public const BOUNDS = [
        'min_gb' => [0, 100000],
        'max_gb' => [Plan::MIN_GB, 100000],
        'min_days' => [1, 3650],
        'max_days' => [1, 3650],
        // Twenty, because the customer picks the count from a grid of buttons, and a grid larger
        // than that is a screen nobody scrolls through.
        'min_users' => [1, 20],
        'max_users' => [1, 20],
        'base_users' => [1, 20],
    ];

    /** @var array<string,string> */
    public const LABELS = [
        'min_gb' => 'کمترین حجم (گیگ)',
        'max_gb' => 'بیشترین حجم (گیگ)',
        'min_days' => 'کمترین مدت (روز)',
        'max_days' => 'بیشترین مدت (روز)',
        'min_users' => 'کمترین تعداد کاربر',
        'max_users' => 'بیشترین تعداد کاربر',
        'base_users' => 'کاربرِ شاملِ قیمت',
    ];

    /**
     * The shop's effective range. A pair whose stored minimum exceeds its maximum — possible only by
     * hand-editing the JSON — falls back to the defaults for that pair rather than refusing everyone.
     *
     * @return array{min_gb:float,max_gb:float,min_days:int,max_days:int,min_users:int,max_users:int,base_users:int}
     */
    public static function forTenant(Tenant $tenant): array
    {
        $stored = self::stored($tenant);
        $out = [];
        foreach (self::DEFAULTS as $field => $default) {
            [$lo, $hi] = self::BOUNDS[$field];
            $value = array_key_exists($field, $stored) ? min($hi, max($lo, (float) $stored[$field])) : $default;
            $out[$field] = self::isGb($field) ? round((float) $value, 3) : (int) $value;
        }

        foreach (['gb', 'days', 'users'] as $dim) {
            if ($out["min_{$dim}"] > $out["max_{$dim}"]) {
                $out["min_{$dim}"] = self::DEFAULTS["min_{$dim}"];
                $out["max_{$dim}"] = self::DEFAULTS["max_{$dim}"];
            }
        }

        /** @var array{min_gb:float,max_gb:float,min_days:int,max_days:int,min_users:int,max_users:int,base_users:int} $out */
        return $out;
    }

    /** Has the seller set this field themselves, or is it the default? */
    public static function isCustom(Tenant $tenant, string $field): bool
    {
        return array_key_exists($field, self::stored($tenant));
    }

    /**
     * Why `$value` cannot be saved for `$field`, or null when it can.
     *
     * Checked against the field's bounds AND against its partner, so the range can never be saved
     * upside down — a minimum above the maximum would refuse every customer who tried.
     */
    public static function problem(Tenant $tenant, string $field, int|float $value): ?string
    {
        if (! isset(self::BOUNDS[$field])) {
            return 'این تنظیم شناخته نشد.';
        }
        [$lo, $hi] = self::BOUNDS[$field];
        if ($value < $lo || $value > $hi) {
            return 'عدد باید بین '.self::figure($field, $lo).' و '.self::figure($field, $hi).' باشد.';
        }
        // A capped floor below ten megabytes is not a product (Plan::MIN_GB); zero is «unlimited».
        if (self::isGb($field) && $value > 0 && $value < Plan::MIN_GB) {
            return 'کمترین حجم قابل فروش '.self::figure($field, Plan::MIN_GB).' گیگ است (۰ یعنی نامحدود).';
        }

        $limits = self::forTenant($tenant);
        $dim = self::dim($field);
        $unit = match ($dim) {
            'gb' => 'گیگ',
            'days' => 'روز',
            default => 'کاربر',
        };
        // The included count has no partner: it may sit anywhere in the range, and a base above the
        // ceiling simply means no customer is ever charged for an extra user.
        if ($field === 'base_users') {
            return null;
        }
        if (str_starts_with($field, 'min_') && $value > $limits["max_{$dim}"]) {
            return 'کمترین مقدار نمی‌تواند از بیشترین ('.self::figure($field, $limits["max_{$dim}"])." {$unit}) بیشتر باشد.";
        }
        if (str_starts_with($field, 'max_') && $value < $limits["min_{$dim}"]) {
            return 'بیشترین مقدار نمی‌تواند از کمترین ('.self::figure($field, $limits["min_{$dim}"])." {$unit}) کمتر باشد.";
        }

        return null;
    }

    /** Which pair a field belongs to: «gb», «days» or «users». */
    public static function dim(string $field): string
    {
        return substr($field, (int) strpos($field, '_') + 1);
    }

    /** Is this one of the two volume fields (gigabytes, fractions allowed) rather than a day count? */
    public static function isGb(string $field): bool
    {
        return str_ends_with($field, '_gb');
    }

    /** A field's value as the seller reads it: «۰.۵», «۱۰۰,۰۰۰», «۳۰». */
    public static function figure(string $field, int|float $value): string
    {
        return self::isGb($field)
            ? Num::persian(fmod((float) $value, 1.0) == 0.0 ? number_format((float) $value) : Ui::gb((float) $value))
            : Num::persian(number_format((int) $value));
    }

    /** Store one field; null puts it back to the default. */
    public static function save(Tenant $tenant, string $field, int|float|null $value): void
    {
        if (! isset(self::DEFAULTS[$field])) {
            return;
        }
        $stored = self::stored($tenant);
        if ($value === null) {
            unset($stored[$field]);
        } else {
            $stored[$field] = self::isGb($field) ? round((float) $value, 3) : (int) $value;
        }

        $branding = $tenant->branding ?? [];
        if ($stored === []) {
            unset($branding[self::KEY]);
        } else {
            $branding[self::KEY] = $stored;
        }
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** Every field back to the default, in one write. */
    public static function reset(Tenant $tenant): void
    {
        $branding = $tenant->branding ?? [];
        unset($branding[self::KEY]);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * May a customer build `$gb` gigabytes? 0 («unlimited») only while the floor is 0; a capped build
     * from the floor — or Plan::MIN_GB, the smallest volume any plan is sold in — to the ceiling.
     */
    public static function acceptsGb(array $limits, int|float $gb): bool
    {
        if ((float) $gb == 0.0) {
            return (float) $limits['min_gb'] == 0.0;
        }

        return $gb >= self::smallestCapped($limits) && $gb <= (float) $limits['max_gb'];
    }

    /** The smallest capped volume a customer may build. */
    public static function smallestCapped(array $limits): float
    {
        return max(Plan::MIN_GB, (float) $limits['min_gb']);
    }

    public static function acceptsDays(array $limits, int $days): bool
    {
        return $days >= (int) $limits['min_days'] && $days <= (int) $limits['max_days'];
    }

    /** «۵ تا ۱۰۰ گیگ» — plus «(۰ = نامحدود)» while unlimited is on offer. */
    public static function gbRange(array $limits): string
    {
        return self::figure('min_gb', self::smallestCapped($limits)).' تا '.self::figure('max_gb', $limits['max_gb']).' گیگ'
            .((float) $limits['min_gb'] == 0.0 ? ' (۰ = نامحدود)' : '');
    }

    /** «۷ تا ۹۰ روز». */
    public static function daysRange(array $limits): string
    {
        return Num::persian((string) (int) $limits['min_days']).' تا '.Num::persian(number_format((int) $limits['max_days'])).' روز';
    }

    /** May a customer choose `$users` concurrent users? */
    public static function acceptsUsers(array $limits, int $users): bool
    {
        return $users >= (int) $limits['min_users'] && $users <= (int) $limits['max_users'];
    }

    /** «۱ تا ۵ کاربر». */
    public static function usersRange(array $limits): string
    {
        return Num::persian((string) (int) $limits['min_users']).' تا '.Num::persian((string) (int) $limits['max_users']).' کاربر';
    }

    /** @return array<string,int|float> */
    private static function stored(Tenant $tenant): array
    {
        $raw = $tenant->branding[self::KEY] ?? [];

        return is_array($raw) ? array_intersect_key($raw, self::DEFAULTS) : [];
    }
}
