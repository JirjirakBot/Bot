<?php

namespace App\Support;

use App\Models\Plan;

/**
 * One rank's prize in a raffle, and how it reads.
 *
 * Five kinds, because «کد تخفیف، شارژ کیف پول یا کانفیگ خاص» turned out to be five different things
 * to hand over:
 *
 *   · a percentage or a flat-toman DISCOUNT CODE — minted at the draw, one use, for that winner, with
 *     an expiry (OfferCode, the same coupons the prize wheel mints);
 *   · WALLET credit;
 *   · a PLAN — a service built for free on the panel, or one item out of a ready product's stock: both
 *     are a zero-toman paid order the provisioning job fulfils, so one kind covers both;
 *   · the admin's own TEXT, sent exactly as written — a config they made by hand, a gift-card code.
 *
 * Stored as plain arrays on `raffles.prizes`, one per rank.
 */
final class RafflePrize
{
    public const PERCENT = 'percent';

    public const FIXED = 'fixed';

    public const WALLET = 'wallet';

    public const PLAN = 'plan';

    public const TEXT = 'text';

    public const KINDS = [
        self::PERCENT => '🎟 کد تخفیف درصدی',
        self::FIXED => '🎟 کد تخفیف مبلغی',
        self::WALLET => '👛 شارژ کیف پول',
        self::PLAN => '📦 سرویس یا محصول آماده',
        self::TEXT => '✍️ متن دلخواه',
    ];

    /** Days a won discount code stays valid when the admin does not say. */
    public const DEFAULT_DAYS = 7;

    /** The longest a prize text may be — one Telegram message, with room for the congratulations. */
    public const MAX_TEXT = 1500;

    /** «🥇 نفر اول», «🥈 نفر دوم», … — a medal for the podium, a number after it. */
    public static function rankLabel(int $rank): string
    {
        $words = [1 => 'اول', 2 => 'دوم', 3 => 'سوم', 4 => 'چهارم', 5 => 'پنجم', 6 => 'ششم', 7 => 'هفتم', 8 => 'هشتم', 9 => 'نهم', 10 => 'دهم'];
        $medal = [1 => '🥇', 2 => '🥈', 3 => '🥉'][$rank] ?? '🏅';

        return $medal.' نفر '.($words[$rank] ?? Num::persian((string) $rank));
    }

    /** What the prize is, in a phrase — «کد تخفیف ۲۰٪ (۷ روزه)», «۵۰٬۰۰۰ تومان شارژ کیف پول». */
    public static function label(array $prize): string
    {
        return match ($prize['kind'] ?? null) {
            self::PERCENT => 'کد تخفیف '.Num::persian((string) (int) ($prize['value'] ?? 0)).'٪ ('.Num::persian((string) (int) ($prize['days'] ?? self::DEFAULT_DAYS)).' روزه)',
            self::FIXED => 'کد تخفیف '.Ui::toman((int) ($prize['value'] ?? 0)).' ('.Num::persian((string) (int) ($prize['days'] ?? self::DEFAULT_DAYS)).' روزه)',
            self::WALLET => Ui::toman((int) ($prize['value'] ?? 0)).' شارژ کیف پول',
            self::PLAN => '📦 '.(self::plan($prize)?->name ?? 'پلن حذف‌شده'),
            self::TEXT => '✍️ '.Ui::label((string) ($prize['text'] ?? ''), 40),
            default => '—',
        };
    }

    /**
     * The prize as the ANNOUNCEMENT shows it — the same as label(), except a text prize.
     *
     * A text prize is usually the thing itself: a config, a gift-card code. label() quotes its first
     * forty characters for the admin, and the announcement went to every customer — so the prize was
     * handed to the whole shop before anybody had won it.
     */
    public static function publicLabel(array $prize): string
    {
        return ($prize['kind'] ?? null) === self::TEXT ? '🎁 جایزهٔ ویژه' : self::label($prize);
    }

    public static function plan(array $prize): ?Plan
    {
        $id = (int) ($prize['plan_id'] ?? 0);

        return $id > 0 ? Plan::find($id) : null;
    }

    /** Is this prize complete enough to be drawn for? A plan since deleted, or an empty text, is not. */
    public static function isComplete(array $prize): bool
    {
        return match ($prize['kind'] ?? null) {
            self::PERCENT => (int) ($prize['value'] ?? 0) >= 1 && (int) ($prize['value'] ?? 0) <= 100,
            self::FIXED, self::WALLET => (int) ($prize['value'] ?? 0) > 0,
            self::PLAN => self::plan($prize) !== null,
            self::TEXT => trim((string) ($prize['text'] ?? '')) !== '',
            default => false,
        };
    }
}
