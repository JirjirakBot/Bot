<?php

namespace App\Support;

/**
 * Reading and writing numbers the way this bot's users actually type and read them.
 *
 * Persian and Arabic-Indic digits are what a customer's keyboard produces, so every numeric step in
 * the bot has to fold them to ASCII before it can parse anything, and every number shown back has to
 * be folded the other way to look native.
 *
 * ── Why this is in Support and not a trait ───────────────────────────────────────────────────
 *
 * It was a trait method (`self::normalizeDigits`) reachable from anywhere inside BotHandlers, which
 * worked until screens started leaving. LotteryAdminScreen — the first one out — could not call it and
 * pasted its own private copy; StepRenderer needed the inverse and pasted that. Three copies of one
 * mapping, two of them created BY the migration, and they had already diverged over whether a comma
 * is stripped. A screen that moves out must not have to re-derive how a Persian «۵» is read.
 *
 * The trait keeps `normalizeDigits`/`persianDigits` as shims over this, so the ~50 existing `self::`
 * call sites are untouched and there is one mapping to be right about.
 */
final class Num
{
    /** @var array<string,string> */
    private const TO_ASCII = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    /**
     * Fold Persian/Arabic digits to ASCII, leaving everything else alone.
     *
     * Separators are deliberately NOT stripped here: callers that want a number run the result
     * through intOrNull(), which strips every non-digit anyway, and callers that want the text back
     * (a card number, a phone) need the shape the user typed.
     */
    public static function normalize(string $value): string
    {
        return strtr($value, self::TO_ASCII);
    }

    /**
     * Does a typed amount carry a minus — in any of the dashes a phone or a paste produces?
     *
     * `str_contains($value, '-')` saw only the ASCII hyphen, so «−20000» (U+2212, what many keyboards
     * insert) or «–20000» pasted from a note was read as plus: a deduction became a credit.
     */
    public static function isNegative(string $value): bool
    {
        return preg_match('/[\x{2D}\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}]/u', $value) === 1;
    }

    /**
     * The number the user typed, or null when they typed no digits at all.
     *
     * The null is the whole point. Casting a digit-stripped string to int turns «صد هزار», «ten gigs»
     * and an emoji into 0 — and 0 is a legal value in most of these fields, so the mistake is
     * invisible: a plan at price 0, a service with unlimited traffic, a per-GB rate of nothing.
     * Distinguishing «typed zero» from «typed nothing numeric» is what keeps every deliberate 0
     * working while refusing input that contains no number.
     */
    /**
     * A whole number as typed — Persian or Latin digits, thousands separators allowed — or null.
     *
     * Stricter than intOrNull(), which keeps every digit and drops the rest: «1.5» is 15 there and
     * «2-3» is 23. For an amount of money or a quota, refusing is the safe answer.
     *
     * A separator counts only where it groups thousands — one kind throughout, every group three
     * digits — and then a dot is as good as a comma: «1.250.000» is «1,250,000» (the owner's rule for
     * every figure the server reads). «1,5» used to lose its comma and become 15 — a 15٪ discount
     * from someone who typed one and a half; it is refused now, like «1.5».
     */
    public static function whole(string $text): ?int
    {
        $text = (string) preg_replace('/\s+/u', '', self::normalize($text));
        if (preg_match('/^\d{1,3}([,٬،\'.])\d{3}(?:\1\d{3})*$/u', $text, $m) === 1) {
            $text = str_replace($m[1], '', $text);
        }
        if (preg_match('/^\d{1,18}$/', $text) !== 1) {
            return null;
        }

        return (int) $text;
    }

    public static function intOrNull(string $value): ?int
    {
        // «۵۰ هزار» is fifty thousand, not fifty: dropping the word with the other non-digits saved a price a
        // thousand times too low in every field that reads through here. Not wholly an amount → null, asked again.
        if (preg_match('/\d\s*(?:هزار|میلیون|میلیارد|[km])(?![\p{L}])/iu', self::normalize($value)) === 1) {
            return self::toman(ltrim(trim($value), "-+\u{2212}\u{2013}\u{2010}\u{2011}\u{2012}"));
        }

        $digits = preg_replace('/\D+/', '', self::normalize($value));

        if ($digits === '' || $digits === null) {
            return null;
        }

        // Past 18 digits the cast overflows, and past ~309 it goes through INF to 0 — a pasted wall of
        // nines saved as «0», which is «free» or «off» in most fields. Saturate instead: every range
        // check refuses PHP_INT_MAX.
        return strlen(ltrim($digits, '0')) > 18 ? PHP_INT_MAX : (int) $digits;
    }

    /**
     * A decimal the user typed — «۰٫۵», «0.5», «0,5», «۱۲» — or null when it is not one number.
     *
     * Not intOrNull() with a dot allowed: that strips every non-digit, so «0.5» arrives as 5 and a
     * half-gigabyte plan is saved as five. Here anything that is not a single plain number is refused
     * outright, because a volume or a percentage misread by a factor of ten is worse than a retry.
     * The Persian decimal separator «٫» and a comma are both read as the point.
     */
    public static function decimalOrNull(string $value): ?float
    {
        $normalised = self::normalize(trim($value));
        // Grouped thousands. «۱٬۰۰۰», with the Arabic thousands mark, says so unambiguously and is the
        // whole number. «1,000» does not: it is a thousand to most of this bot's users and «1.000» to
        // anyone whose comma is the point — and read as the point it turned a 1000 GB plan into a
        // one-gigabyte one. Refused, like every other input this cannot read one way only.
        if (preg_match('/^[1-9]\d{0,2}(٬\d{3})+$/u', $normalised) === 1) {
            $normalised = str_replace('٬', '', $normalised);
        } elseif (preg_match('/^[1-9]\d{0,2}([,،]\d{3})+$/u', $normalised) === 1) {
            return null;
        }
        $normalised = str_replace(['٫', '،', ','], '.', $normalised);

        if (preg_match('/^\d+(\.\d+)?$|^\.\d+$/', $normalised) !== 1) {
            return null;
        }

        // Past a quadrillion no field of this bot (a price, a volume, a percentage) means anything, and
        // callers cast the result to int: 1e20 is «not representable» there — an ErrorException that
        // swallowed the admin's update — and INF becomes 0, which reads as «free» or «off».
        $number = (float) $normalised;

        return $number > 1.0E15 ? null : $number;
    }

    /**
     * Does the text carry a decimal fraction — «۱٫۵», «0.5», «2,5» — rather than a whole number, or
     * one grouped in thousands («1,000», «۱٬۰۰۰»)? For whole-number fields (days, hours), which must
     * refuse a fraction: intOrNull() strips the point and reads «۱٫۵» as fifteen.
     */
    public static function hasFraction(string $value): bool
    {
        $normalised = self::normalize(trim($value));

        return preg_match('/\d\s*[.٫,،]\s*\d/u', $normalised) === 1
            && preg_match('/^[1-9]\d{0,2}([,٬]\d{3})+$/u', $normalised) !== 1;
    }

    /**
     * A whole, non-negative number the user typed — or null for a fraction, a minus sign, or no digits.
     *
     * For counts and hours, where intOrNull() alone misreads by stripping: «۱٫۵» ساعت became fifteen
     * hours and «-3» became three. Grouped thousands («1,000», «۱٬۰۰۰») are still one number.
     */
    public static function wholeOrNull(string $value): ?int
    {
        if (self::hasFraction($value) || preg_match('/^\s*[-−–]/u', self::normalize($value)) === 1) {
            return null;
        }

        return self::intOrNull($value);
    }

    /**
     * An amount in Toman as a seller writes one: «50000», «۵۰٬۰۰۰ تومان», «۵۰ هزار», «۱.۵ میلیون», «50k».
     *
     * The digits alone read «۵۰ هزار» as fifty Toman. Anything that is not wholly an amount is null, so
     * the caller asks again instead of saving part of it.
     */
    public static function toman(string $value): ?int
    {
        $text = trim((string) preg_replace('/\s*(تومان|تومن|toman|ت)\s*$/iu', '', trim(self::normalize($value))));
        // «۲ میلیون و ۵۰۰ هزار»: each part is an amount of its own.
        $parts = preg_split('/\s+و\s+/u', $text) ?: [$text];
        if (count($parts) > 1) {
            $sum = 0;
            foreach ($parts as $part) {
                $one = str_contains($part, ' و ') ? null : self::toman($part);
                if ($one === null) {
                    return null;
                }
                $sum += $one;
            }

            return $sum;
        }

        $times = 1;
        if (preg_match('/^(.+?)\s*(هزار|میلیون|میلیارد|k|m)$/iu', $text, $m) === 1) {
            $times = match (mb_strtolower($m[2])) {
                'هزار', 'k' => 1_000,
                'میلیارد' => 1_000_000_000,
                default => 1_000_000,
            };
            $text = trim($m[1]);
        }

        $amount = self::whole($text) ?? ($times > 1 ? self::decimalOrNull($text) : null);
        if ($amount === null || $amount * $times > 1.0E12) {
            return null;
        }

        return (int) round($amount * $times);
    }

    /** The inverse, for numbers shown to the user rather than parsed. */
    public static function persian(string|int $value): string
    {
        return str_replace(
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
            (string) $value,
        );
    }
}
