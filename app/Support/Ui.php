<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Location;
use SergiX44\Nutgram\Telegram\Types\Keyboard\DisabledButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

/**
 * The bot's visual vocabulary, in one place.
 *
 * Two halves, both of which already existed as unwritten convention and drifted where nobody was
 * looking:
 *
 * TYPOGRAPHY. Every tenant-editable text in BotText::BOT is built the same way — an emoji, a title,
 * a rule, then emoji-prefixed fields. All thirty-odd of them, with the rule the same width every
 * time. The screens assembled inline in PHP were the ones that drifted, and the worst offender was
 * the pre-invoice: the single screen where a customer decides to spend money had no title, no rule
 * and no emphasis on the amount, sitting between two screens that had all three.
 *
 * COLOUR. Telegram gives inline buttons three styles — primary (blue), success (green), danger
 * (red). The bot used green and red for toggles and deletes, and BLUE NOWHERE outside the main menu
 * the seller configures by hand. So on every other screen the action the customer came to perform
 * looked exactly like «بازگشت» next to it, and there was nothing for the eye to land on. The
 * constants below name what each colour means so that stays true:
 *
 *   PRIMARY      the one thing this screen exists for. At most one per screen — two blue buttons
 *                is the same as none.
 *   CONFIRM      completes something, or an ON state in a toggle pair.
 *   DESTRUCTIVE  irreversible, or costs money to undo, or an OFF state in a toggle pair.
 *   (unstyled)   navigation and everything secondary. The default has to stay the common case,
 *                or colour stops carrying information.
 *
 * A list of ALTERNATIVES — the payment rails, a plan list — is deliberately left unstyled: they are
 * peers, and colouring them all makes the screen louder without making any choice easier.
 */
final class Ui
{
    /** The one action a screen exists for. Blue. At most one per screen. */
    public const PRIMARY = 'primary';

    /** Completes something, or the ON half of a toggle. Green. */
    public const CONFIRM = 'success';

    /** Irreversible or costly to undo, or the OFF half of a toggle. Red. */
    public const DESTRUCTIVE = 'danger';

    /** The header rule under every screen title. One width, everywhere. */
    public const RULE = '━━━━━━━━━━━━━━';

    /**
     * A screen: title, rule, then body lines. Blank strings become blank lines, so a caller can
     * space a long screen without hand-assembling "\n\n".
     *
     * Ui::screen('🧾 پیش‌فاکتور', '📦 پلن: ماهانه', '', '💰 مبلغ: 200,000 تومان')
     */
    public static function screen(string $title, string ...$lines): string
    {
        return $title."\n".self::RULE.($lines ? "\n".implode("\n", $lines) : '');
    }

    /** `۱۲۳,۴۵۶ تومان` — the one place the currency word is attached, so it reads the same everywhere. */
    public static function toman(int|float $amount): string
    {
        return number_format((int) $amount).' تومان';
    }

    /** A labelled field line: `💰 مبلغ: 200,000 تومان`. */
    public static function field(string $emoji, string $label, string $value): string
    {
        return trim($emoji.' '.$label).': '.$value;
    }

    /**
     * Shorten a value for a one-line summary, with an ellipsis so the reader knows it was cut.
     *
     * Unlike label(), this is for TEXT rather than a button: a receipt note in an admin card, a
     * panel's error string. It lived as a private static on ReceiptNotificationHandlers and was
     * called from two other traits — legal, because PHP flattens trait members into the composing
     * class, and misleading for exactly the same reason.
     */
    public static function clip(?string $value, int $max): string
    {
        $value = trim((string) $value);

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1).'…' : $value;
    }

    /**
     * Trim a user-supplied value to something safe to draw into a button label.
     *
     * Length caps were applied uncomfortably unevenly — a reseller's brand name was cut to 60
     * characters while a plan name was taken whole and then drawn into every buy keyboard, where an
     * over-long one pushes the row out of shape on a phone. Control characters go for the same
     * reason: a newline inside a button label breaks the layout of the whole markup, and a bidi
     * override can make a label render as text it does not contain.
     *
     * ── ZWNJ is a letter here, not a control character ───────────────────────────────────────
     *
     * The original stripped all of \p{C}, which includes U+200C ZERO WIDTH NON-JOINER — the character
     * that separates «می‌شود» from «می شود». Persian uses it constantly, so «دسته‌بندی» was silently
     * saved as «دسته بندی» and the seller was left looking at what reads as their own typo. In a bot
     * whose entire interface is Persian that is not an edge case: it hit plan names, category names,
     * manual product names and reseller brand names, i.e. everything a seller types.
     *
     * Both joiners (ZWNJ, ZWJ) are now preserved. Everything else in \p{C} still goes, which keeps the
     * bidi-override characters out — they are the ones that actually break a keyboard.
     *
     * ── Never through a premium-emoji tag ─────────────────────────────────────────────────────
     *
     * A name may carry a `<tg-emoji …>` tag — ~50 characters of markup for one glyph — and a plain
     * mb_substr counted every one of them. «مولتی تانل 🇦🇿» behind the 🖥 of the buy list came to
     * exactly 60 at `</tg`, so the button went out as `<tg-emoji emoji-id="…">🇦🇿</tg` — no longer a
     * tag the outgoing normalizer could lift or strip — and the customer read the raw markup. The cut
     * is PremiumEmoji::truncate's, which counts a tag as its glyph and never stops inside one; for a
     * label without a tag it is the same mb_substr as before.
     */
    /**
     * A button that is a label, not an action — a section heading, a page counter, an option shown for
     * reading (Bot API 10.3 `DisabledButton`). It used to carry `callback_data: 'noop'`, which took a
     * round trip to the server and a spinner on the button for a tap that meant nothing; a disabled
     * button does nothing on the phone itself. The `noop` route stays for keyboards already sent.
     */
    public static function inert(string $text): InlineKeyboardButton
    {
        return InlineKeyboardButton::make($text, disabled: new DisabledButton);
    }

    /**
     * «▰▰▰▱▱▱▱▱▱▱ ۳۰٪» — a fraction as a bar, in plain characters every Telegram client draws.
     *
     * Not a rich-message progress block: those need a client from this year, and a customer on an
     * old or unofficial app would see nothing where their usage should be.
     */
    public static function bar(float $ratio, int $width = 10): string
    {
        $ratio = max(0.0, min(1.0, $ratio));
        // Full only when it IS full: 99.6% rounded to a full bar and «۱۰۰٪» reads as a service that is
        // out, while it still has room.
        $filled = $ratio < 1 ? min($width - 1, (int) round($ratio * $width)) : $width;
        $percent = $ratio < 1 ? min(99, (int) round($ratio * 100)) : 100;

        return str_repeat('▰', $filled).str_repeat('▱', $width - $filled).' '.Num::persian((string) $percent).'٪';
    }

    public static function label(string $value, int $limit = 60): string
    {
        return PremiumEmoji::truncate(self::clean($value), $limit);
    }

    /**
     * label() without the cut — control characters gone, whitespace collapsed, nothing shortened.
     *
     * For the one case where the CUT has to be done by somebody else: a label that may carry a
     * `<tg-emoji …>` tag has to be shortened by PremiumEmoji::truncate(), which counts a tag as the
     * one glyph a reader sees. mb_substr counts its ~50 characters of markup instead, and stopping
     * inside them leaves `<tg-emoji emoji-id="5">🛒</tg-emo` on a button — which Telegram prints.
     */
    public static function clean(string $value): string
    {
        $value = preg_replace('/(?!\x{200C}|\x{200D})\p{C}/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /**
     * A GB figure with its trailing zeros gone: 0.10→«0.1», 1.0→«1», 2.50→«2.5».
     *
     * Volumes are stored as floats because half-gigabyte trials are a real thing, and a plain
     * number_format then prints «1.000 گیگ» on a plan the seller entered as 1. Three decimals is the
     * ceiling because that is a megabyte, below which nobody is selling.
     */
    public static function gb(float $gb): string
    {
        return rtrim(rtrim(number_format($gb, 3, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * Whole days and hours as one phrase: «۲ روز و ۵ ساعت», «۵ ساعت», «نامحدود».
     *
     * Both parts exist because the useful trial lengths live below a day, and a days-only field makes
     * a shop choose between «۱ روز» and nothing. Folding them into one phrase is what stops the
     * customer being shown «۰ روز و ۶ ساعت», which reads as a bug even though it is arithmetic.
     */
    public static function duration(int $days, int $hours): string
    {
        // Persian digits, as the examples above have always said. The numbers went out in Latin, so
        // the customer's «مدت تست» line read «1 روز» in the middle of a screen counting in ۱۲۳ — and
        // the admin screen quoted the duration one way and the cap beside it the other.
        $parts = [];
        if ($days > 0) {
            $parts[] = Num::persian((string) $days).' روز';
        }
        if ($hours > 0) {
            $parts[] = Num::persian((string) $hours).' ساعت';
        }

        return $parts ? implode(' و ', $parts) : 'نامحدود';
    }

    /**
     * A secret shown back to the admin who set it: last four characters, the rest as dots.
     *
     * Enough to confirm they pasted the right key, never enough to reconstruct it — an API secret
     * echoed in full sits in a Telegram chat forever, on every device that account is signed into.
     * Under five characters nothing at all is revealed, because «last four of five» is the secret.
     */
    public static function mask(string $value): string
    {
        $len = mb_strlen($value);

        if ($len <= 4) {
            return str_repeat('•', $len);
        }

        return str_repeat('•', min(8, $len - 4)).mb_substr($value, -4);
    }

    /**
     * The coloured dot in front of a service's status.
     *
     * A status word in Persian sits inside a sentence and has to be read; the dot is found by the eye
     * in a list of twenty. Both are shown — the dot is a shortcut to the word, never a replacement,
     * because a customer who is colour-blind or on a monochrome screen still gets the whole answer.
     */
    public static function statusDot(string $status): string
    {
        return match ($status) {
            'active' => '🟢',
            'limited' => '🟡',
            'expired' => '🔴',
            'disabled' => '⚫️',
            default => '⚪️',
        };
    }

    /**
     * A service's status in Persian. Admin screens must never show the raw enum.
     *
     * «limited» carries its cause — «محدود (اتمام حجم)» — because a bare «محدود» sends an operator
     * looking for a restriction somebody applied, when in fact the customer simply used their data.
     */
    public static function serviceStatus(string $status, bool $fairUse = false): string
    {
        return match ($status) {
            'active' => 'فعال',
            // A fair-use service was sold as unlimited: it never «ran out of volume».
            'limited' => $fairUse ? 'سقف مصرف منصفانه' : 'محدود (اتمام حجم)',
            'expired' => 'منقضی',
            'disabled' => 'غیرفعال',
            default => $status,
        };
    }

    /**
     * The dot for a whole SERVICE, not just for its `status` column.
     *
     * ── The state the card could not say ────────────────────────────────────────────────────
     *
     * `accounts.status` is what the panel last told us about the client. It is not the only thing
     * that decides whether the service works, and one of the others is invisible: a service the
     * panel has stopped knowing about ({@see Account::hasVanished()}) keeps `status='active'` and a
     * future `expires_at` for ever, because nothing on the panel side is left to move them.
     *
     * On this shop that is 80 of the 129 active services. Every one of them drew 🟢 فعال next to a
     * date in the future, and the first thing that ever said otherwise was the renewal REFUSING —
     * `InvoiceScreen` and `AutoRenewCommand` both ask `hasVanished()` and act on it,
     * and the two screens the customer actually looks at did not. So the moment of discovery was the
     * moment of trying to spend money.
     *
     * 👻 rather than 🔴: «expired» is a thing the customer can fix by paying, and this is not. It is
     * the same glyph the admin-facing «سرویسی از روی پنل ناپدید شده» alert already uses, so the two
     * ends of the same problem look like the same problem.
     */
    public static function accountDot(Account $account): string
    {
        return $account->hasVanished() ? '👻' : self::statusDot((string) $account->status);
    }

    /** …and the words beside it, for the places that print both. */
    public static function accountStatus(Account $account): string
    {
        return $account->hasVanished()
            ? 'نیازمند بررسی (روی سرور پیدا نشد)'
            : self::serviceStatus((string) $account->status, $account->isFairUse());
    }

    /** A reseller's standing: awaiting approval, trading, or suspended. */
    public static function resellerStatus(string $status): string
    {
        return match ($status) {
            'pending' => 'در انتظار تأیید',
            'active' => 'فعال',
            'suspended' => 'تعلیق‌شده',
            default => $status,
        };
    }

    /** What to call a customer's service: their own label if they set one, else the panel's id. */
    public static function accountName(Account $account): string
    {
        return $account->displayName();
    }

    /**
     * Labels for a LIST of one customer's services, made to tell each other apart.
     *
     * A service is named for the panel account behind it, and that name is only unique per panel —
     * deliberately, because that is where a panel needs it to be unique. So a customer with a
     * service on four different nodes sees «alice_1000001» four times, taps one of them, and
     * is shown a screen that says nothing about which one it is. What they report is not «my
     * services have the same name»; it is «I am connected and using data and the bot says I am not
     * connected and have no usage» — because three of those four rows are services they are not
     * currently using, and nothing on screen distinguishes the fourth.
     *
     * The distinguisher is the node, because that is the word a customer thinks in — «the German
     * one». Where the node cannot separate them, the expiry can; where nothing can, the id will.
     * Names that were already unique are left completely alone: a list of one service, or of three
     * differently-named ones, gains no decoration it does not need.
     *
     * @param  iterable<Account>  $accounts
     * @return array<int,string> keyed by account id
     */
    public static function accountLabels(iterable $accounts): array
    {
        $accounts = is_array($accounts) ? $accounts : iterator_to_array($accounts);

        $seen = [];
        foreach ($accounts as $a) {
            $name = self::accountName($a);
            $seen[$name] = ($seen[$name] ?? 0) + 1;
        }

        $labels = [];
        foreach ($accounts as $a) {
            $name = self::accountName($a);
            $labels[$a->id] = ($seen[$name] ?? 0) > 1
                ? $name.' — '.self::distinguisher($a)
                : $name;
        }

        // The node may not have separated them either — two services on ONE node, or two nodes a
        // shop gave the same name. Whatever is left ambiguous falls back to the id, which cannot
        // collide. Ugly, and still better than two buttons that do different things and look the
        // same.
        $count = array_count_values($labels);
        foreach ($accounts as $a) {
            if (($count[$labels[$a->id]] ?? 0) > 1) {
                $labels[$a->id] .= ' #'.$a->id;
            }
        }

        return $labels;
    }

    /** The shortest true thing that sets one service apart from its namesake. */
    private static function distinguisher(Account $account): string
    {
        $location = $account->location;
        if ($location) {
            return trim(($location->flag ? $location->flag.' ' : '').$location->name);
        }

        return $account->expires_at ? Jalali::date($account->expires_at) : '#'.$account->id;
    }

    /**
     * The same treatment for LOCATIONS — «flag + name» is not unique either.
     *
     * `accountLabels()` exists because a service's name is only unique per panel. A location's name
     * is not unique even within ONE panel: an inbound is usually named for its port, so a server
     * offering vless and vmess on 8880 has two locations both called «8880» — which is exactly what
     * this shop has (ids 11 and 13, panel «Real»). The buy flow, the reseller buy flow, the custom
     * builder and the bulk-create wizard all printed `flag + name` and nothing else, so the customer
     * chose between two identical buttons and the only thing separating them — the protocol — was
     * the one field not on screen.
     *
     * The admin node list has shown the protocol since it was written; these four never did.
     *
     * Protocol first because it is the difference that matters to a client app, then the port, then
     * the id, which cannot collide. Only ever appended to a name that actually repeats: a shop whose
     * locations are «آلمان» and «فنلاند» sees no change.
     *
     * @param  iterable<int, Location>  $locations
     * @return array<int, string> location id => label
     */
    public static function locationLabels(iterable $locations): array
    {
        $locations = is_array($locations) ? $locations : iterator_to_array($locations);

        $name = static fn ($l): string => trim((string) ($l->flag ?? '').' '.(string) $l->name);

        $seen = [];
        foreach ($locations as $l) {
            $key = $name($l);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
        }

        $labels = [];
        foreach ($locations as $l) {
            $key = $name($l);
            $extra = trim((string) ($l->protocol ?? '')) ?: (($l->port ?? null) ? 'پورت '.$l->port : '');
            $labels[$l->id] = ($seen[$key] ?? 0) > 1 && $extra !== ''
                ? $key.' · '.$extra
                : $key;
        }

        // Two locations with the same name AND the same protocol — the port is the same too, or the
        // shop simply named two inbounds identically. Fall back to the id, as accountLabels does.
        $count = array_count_values($labels);
        foreach ($locations as $l) {
            if (($count[$labels[$l->id]] ?? 0) > 1) {
                $labels[$l->id] .= ' #'.$l->id;
            }
        }

        return $labels;
    }

    /** An order's lifecycle status in Persian — admin screens must never show the raw enum. */
    public static function orderStatus(string $status): string
    {
        return match ($status) {
            'pending' => 'در انتظار پرداخت',
            'paid' => 'پرداخت‌شده',
            'provisioning' => 'در حال ساخت',
            'active' => 'فعال',
            'failed' => 'ناموفق',
            'canceled' => 'لغوشده',
            'refunded' => 'بازپرداخت‌شده',
            default => $status,
        };
    }
}
