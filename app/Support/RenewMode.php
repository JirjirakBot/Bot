<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;

/**
 * What a renewal DOES — decided per panel, because panels do not agree on what renewing means.
 *
 * A renewal touches two things: the clock and the quota. Until now the bot had one hard-coded
 * opinion about both — zero the usage, restore the plan's cap, push the expiry out by the plan's
 * days — and that opinion is wrong on real panels in both directions.
 *
 * A shop selling a fixed-quota product on a panel whose accounts are never time-limited wants the
 * volume back and the date left alone. A shop selling monthly unlimited-traffic accounts wants the
 * date moved and nothing said about traffic — zeroing usage there is a write that means nothing and
 * a support call when the numbers on the panel stop matching the numbers in the bot. And a shop
 * whose customers renew mid-period without wanting a fresh quota wants the two ADDED, not replaced:
 * the volume they paid for on top of the volume they still have.
 *
 * ── Reset means reset, and ADD is the mode that carries the remainder ───────────────────────
 *
 * The four modes are orthogonal on purpose, and the seller asked the question that made it matter:
 * «اشتراکی که ۱۰ روز مونده باشه تمدید بشه یک ماه، ۴۰ روز میشه یا ۳۰ روز؟» — thirty. A reset mode
 * starts the period at now(), so ten unused days are ten days the customer loses, and «حجم و زمان»
 * means what it says instead of quietly being «افزودن» for the date and «reset» for the quota.
 *
 * That distinction is the whole reason ADD exists. A shop that does not want to take those ten days
 * off its customers picks «افزودن به اشتراک»: the plan's days go ON TOP of the current expiry and
 * the plan's volume ON TOP of the current ceiling, with the usage left where it stands. So both
 * policies are available and the label tells you which one you chose — where before, both modes
 * carried the remainder and the two could only be told apart by reading the code.
 *
 * The other axis is the quota. A reset restores the plan's cap and zeroes the usage — the customer
 * starts the period at zero of thirty. ADD raises the cap by the plan's volume and leaves the usage
 * alone — twenty-eight of sixty. On an uncapped account both do nothing, deliberately: turning an
 * unlimited service into a capped one is not a renewal.
 *
 * Grace is still not paid time. It only affects ADD now — the reset modes start from now() anyway —
 * so a renewal from inside a courtesy window can never add the courtesy to the period bought.
 */
final class RenewMode
{
    /** Both, and the default — what every shop got before this was a choice. */
    public const BOTH = 'both';

    /** The quota comes back; the expiry date is not touched. */
    public const VOLUME = 'volume';

    /** The period moves; the quota and its usage are not touched. */
    public const TIME = 'time';

    /** The plan's volume and days are ADDED to what the service already has. */
    public const ADD = 'add';

    /** Mode => the button label. Short enough to sit alone on a row. */
    public const MODES = [
        self::BOTH => '♻️ حجم و زمان',
        self::VOLUME => '📦 فقط حجم',
        self::TIME => '📅 فقط زمان',
        self::ADD => '➕ افزودن به اشتراک',
    ];

    /**
     * Mode => what it does, in one line, because none of these is self-evident from its label.
     *
     * Each line says what happens to the DATE in the words a seller uses, because «ریست» and
     * «اضافه» are the entire difference between the first mode and the last and the labels alone
     * did not carry it — «گزینه اول، یعنی دو تاش ریست بشه؟» is a question nobody should have to ask.
     */
    public const HELP = [
        self::BOTH => 'هر دو ریست می‌شوند: مصرف صفر، سقف = حجم پلن، و انقضا از همین لحظه + مدت پلن. (پیش‌فرض)',
        self::VOLUME => 'فقط حجم ریست می‌شود: مصرف صفر و سقف = حجم پلن؛ تاریخ انقضا دست نمی‌خورد.',
        self::TIME => 'فقط زمان ریست می‌شود: انقضا از همین لحظه + مدت پلن؛ حجم و مصرف دست نمی‌خورد.',
        self::ADD => 'اضافه می‌شوند: حجم پلن روی سقف فعلی و مدت پلن روی انقضای فعلی؛ مصرف صفر نمی‌شود.',
    ];

    /**
     * The arithmetic, with the numbers the question was asked in — shown under the four buttons.
     *
     * A worked example is the only form of this that cannot be misread: «۱۰ روز مانده + پلن ۳۰
     * روزه» has one answer per mode and the seller can point at the one they want.
     */
    public const EXAMPLE = "مثال: سرویسی که ۱۰ روز اعتبار مانده، با پلن ۳۰ روزه تمدید می‌شود:\n"
        ."• ♻️ حجم و زمان → ۳۰ روز (۱۰ روز باقی‌مانده حساب نمی‌شود)\n"
        ."• 📅 فقط زمان → ۳۰ روز\n"
        ."• 📦 فقط حجم → تاریخ همان است\n"
        .'• ➕ افزودن به اشتراک → ۴۰ روز';

    /** This panel's mode, defaulting to the behaviour every shop already had. */
    public static function of(?Panel $panel): string
    {
        $mode = is_string($panel?->meta['renew_mode'] ?? null) ? $panel->meta['renew_mode'] : self::BOTH;

        return isset(self::MODES[$mode]) ? $mode : self::BOTH;
    }

    /** The mode a renewal of THIS service runs under. A pool-sold config has no panel and no renewal. */
    public static function forAccount(Account $account): string
    {
        return self::of($account->panel);
    }

    /** Store one panel's mode. Rejects anything not in the table rather than writing a dead value. */
    public static function save(Panel $panel, string $mode): bool
    {
        if (! isset(self::MODES[$mode])) {
            return false;
        }

        $panel->update(['meta' => array_merge($panel->meta ?? [], ['renew_mode' => $mode])]);
        $panel->refresh();

        return true;
    }

    public static function label(string $mode): string
    {
        return self::MODES[$mode] ?? self::MODES[self::BOTH];
    }

    public static function help(string $mode): string
    {
        return self::HELP[$mode] ?? self::HELP[self::BOTH];
    }

    /** Does this mode give the quota back — zero the usage and restore the plan's cap? */
    public static function resetsVolume(string $mode): bool
    {
        return $mode === self::BOTH || $mode === self::VOLUME;
    }

    /** Does this mode move the expiry date? */
    public static function movesExpiry(string $mode): bool
    {
        return $mode !== self::VOLUME;
    }

    /** Does this mode ADD the plan's volume on top of the current cap instead of restoring it? */
    public static function addsVolume(string $mode): bool
    {
        return $mode === self::ADD;
    }

    /**
     * Does the period start from the CURRENT expiry (keeping unused days) or from now()?
     *
     * ADD alone keeps it — that is what «افزودن به اشتراک» promises. A reset mode that quietly
     * carried the remainder would be the same thing under a different name, which is exactly the
     * confusion this answers: ten days left renewed on a thirty-day plan is thirty days, not forty,
     * unless the seller chose the mode whose label says otherwise.
     */
    public static function keepsRemainder(string $mode): bool
    {
        return $mode === self::ADD;
    }
}
