<?php

namespace App\Support;

use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

/**
 * The buttons under a broadcast — «دکمه خرید زیر پیام», and since the list, several of them in rows.
 *
 * A broadcast used to be text and nothing else, which made every campaign end in an instruction:
 * «برای خرید به منوی اصلی بروید». The customer has to leave the message, find the menu and remember
 * why they were going there, and each of those steps loses some of them. «مثلا پیام کد تخفیف میدم
 * دکمه خرید بزارم . پیام دعوت دوستان بزارم دکمه دعوت بزارم» is the seller asking for the step to be
 * removed, and they are right: the announcement and the action belong in the same message.
 *
 * ── A callback, not a link ──────────────────────────────────────────────────────────────────
 *
 * The presets carry the bot's OWN callback data — `menu:buy`, `menu:invite` — so the tap lands
 * inside the conversation the message is already in, with the recipient's identity attached, and the
 * shop's real buy screen opens. A `t.me/…?start=buy` link would leave the chat to come back to it and
 * relies on Telegram honouring a deep link into a chat the person is already looking at, which it
 * does not do consistently.
 *
 * A custom URL button is the other half — a channel, a tutorial, a web page — and that one has to
 * be a link, so it is kept as a separate kind rather than pretending a URL is a menu.
 *
 * ── Named the way the shop names it ─────────────────────────────────────────────────────────
 *
 * The label comes from MainMenuLayout::buttonsFor(), so a shop that renamed «🛒 خرید سرویس» to
 * «سفارش» gets «سفارش» under its broadcast too. A button in an announcement that does not match the
 * button in the menu reads as a different shop.
 *
 * Only menus the shop actually SHOWS are offered: a button leading to a screen the seller has hidden
 * is a promise the bot then refuses in front of the customer.
 */
final class BroadcastButton
{
    /**
     * The menu destinations worth putting under an announcement, in the order a seller looks for
     * them. `orders`, `miniapp` and `reseller` are deliberately absent — nobody announces a receipt
     * archive, the mini-app needs a web_app button Telegram will not accept from a bulk copy, and the
     * reseller offer has its own recruitment flow.
     *
     * @var list<string>
     */
    public const MENU_IDS = ['buy', 'trial', 'wallet', 'invite', 'services', 'help', 'support', 'lottery'];

    /**
     * The same cap the shop's own button labels carry — MenuLabels::MAX and
     * CustomMenuButtons::MAX_LABEL. A tighter one here would silently shorten a name the seller had
     * already saved and seen, on this button only.
     */
    public const MAX_LABEL = 40;

    /** The `/start` payload prefix a channel post's menu button carries — see make(). */
    public const DEEP_LINK = 'menu_';

    /** The `/start` payload prefix of «🎟 شرकت در قرعه‌کشی» under a raffle posted in a channel. */
    public const RAFFLE_LINK = 'raffle_';

    /**
     * How many buttons one broadcast may carry, and how many sit side by side.
     *
     * Ten is past what anybody reads under an announcement — the point of a button is ONE obvious
     * next step, and a wall of them is a menu the customer already has. Three per row is where a
     * Persian label on a phone stops fitting: a fourth button cuts every label in the row to «…».
     */
    public const MAX_BUTTONS = 10;

    public const MAX_PER_ROW = 3;

    /** The colours a button may wear — see style(). */
    public const COLORS = CustomGateways::COLORS;

    /**
     * A button's own id inside one draft: a letter then five of [a-z0-9].
     *
     * The list editor's 🗑 and row switch used to name a button by its POSITION, and an older copy of
     * the list — still on screen above the current one — then removed whatever had since moved into
     * that slot. A position is not a button; this is. It starts with a letter so it can never be
     * mistaken for the numeric index those older messages still carry.
     */
    private const UID = '/^b[a-z0-9]{5}$/';

    /** A fresh id, unused among `$taken`. */
    public static function uid(array $taken = []): string
    {
        do {
            $uid = 'b'.substr(str_pad(base_convert((string) random_int(0, 36 ** 5 - 1), 10, 36), 5, '0', STR_PAD_LEFT), 0, 5);
        } while (in_array($uid, $taken, true));

        return $uid;
    }

    /**
     * Are these two the same button — the same destination under the same words? Layout and id
     * aside, a second one would only ever be a double tap.
     */
    public static function same(array $a, array $b): bool
    {
        // Colour aside, too: a green «🛒 خرید» beside a blue one is still the same button twice.
        $strip = function (array $x): ?array {
            $b = self::normalize($x);
            unset($b['style']);

            return $b;
        };

        return $strip($a) !== null && $strip($a) === $strip($b);
    }

    /**
     * The presets this shop can offer today, as `menu id => label`.
     *
     * @return array<string, string>
     */
    public static function offered(Tenant $tenant): array
    {
        $labels = MainMenuLayout::buttonsFor($tenant);
        $layout = MainMenuLayout::forTenant($tenant);
        $source = OfferCode::source($tenant);
        $out = [];

        foreach (self::MENU_IDS as $id) {
            if (! MainMenuLayout::isVisible($layout, $id)) {
                continue;
            }
            // Two menus are conditional on a feature being on, exactly as HomeScreen has them.
            if ($id === 'trial' && ! $tenant->switch('trial', true)) {
                continue;
            }
            if ($id === 'lottery' && ! ($source->branding['lottery']['enabled'] ?? false)) {
                continue;
            }
            $out[$id] = $labels[$id] ?? (MainMenuLayout::BUTTONS[$id] ?? $id);
        }

        return $out;
    }

    /**
     * Read a stored button back, or null when there is none / it no longer makes sense.
     *
     * Stored inside the composed broadcast, which means it survives in a queue payload and in the
     * scheduled_broadcasts table — so it is validated on the way out as well as on the way in.
     *
     * @return array{kind:'menu',id:string,label:string}|array{kind:'url',label:string,url:string}|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        // PremiumEmoji::truncate, never mb_substr. A shop that renamed «خرید سرویس» with one of its
        // own premium emoji stores the label as `<tg-emoji emoji-id="…">🛒</tg-emoji> خرید سرویس`, and
        // cutting that by characters stops inside the markup — «دکمه خرید سرویس ایموجی که گذاشتم شلم
        // شوربا نشون داد»: the broadcast arrived at every customer carrying
        // `tg-emoji emoji-id="5">خرید سرویس` as its button text. A broken tag also cannot be stripped
        // at the API boundary, which is what would otherwise have caught it. truncate() counts a tag
        // as the single glyph a reader sees and stops before it rather than inside it.
        $label = PremiumEmoji::truncate(Ui::clean((string) ($raw['label'] ?? '')), self::MAX_LABEL);
        if ($label === '') {
            return null;
        }

        $button = self::shape($raw, $label);
        if ($button !== null && ($style = self::style($raw['style'] ?? null)) !== null) {
            $button['style'] = $style;
        }

        return $button;
    }

    /**
     * The button's colour — one of Telegram's three button styles, or null for the default grey.
     *
     * «وقتی پست هارو میذاریم داخل کانال بتونیم دکمه زیر پست رو رنگی کنیم»: the same three colours a
     * custom gateway and a server button already offer (CustomGateways::COLORS), so the seller meets
     * one vocabulary everywhere. Anything else read back from a payload is no colour, never an error:
     * an unknown style would make Telegram refuse the whole post.
     */
    public static function style(mixed $raw): ?string
    {
        return is_string($raw) && $raw !== '' && isset(self::COLORS[$raw]) ? $raw : null;
    }

    /**
     * @return array{kind:'menu',id:string,label:string}|array{kind:'url',label:string,url:string}|array{kind:'raffle',id:int,label:string}|null
     */
    private static function shape(array $raw, string $label): ?array
    {
        if (($raw['kind'] ?? null) === 'url') {
            $url = self::url((string) ($raw['url'] ?? ''));

            return $url === null ? null : ['kind' => 'url', 'label' => $label, 'url' => $url];
        }

        // «🎟 شرکت در قرعه‌کشی» under a raffle's announcement — a callback into this chat, so the tap
        // arrives with the recipient's identity and the entry is theirs. Only ever set by the raffle
        // screen, never offered in the broadcast composer's own button picker.
        if (($raw['kind'] ?? null) === 'raffle') {
            $raffle = (int) ($raw['id'] ?? 0);

            return $raffle > 0 ? ['kind' => 'raffle', 'id' => $raffle, 'label' => $label] : null;
        }

        $id = (string) ($raw['id'] ?? '');

        return in_array($id, self::MENU_IDS, true)
            ? ['kind' => 'menu', 'id' => $id, 'label' => $label]
            : null;
    }

    /**
     * The keyboard button, or null when the broadcast carries none.
     *
     * `$deepLinkBot` is the bot's username, and it is what makes a menu button work OUTSIDE a private
     * chat. A `callback_data` button under a channel post is tapped by a follower the bot has never
     * met: the tap arrives as a callback query in a chat the bot cannot answer into, so the person
     * sees a spinner and nothing else, and the shop's «🛒 خرید» is a dead button in front of its whole
     * audience. Given a username the same choice renders as `t.me/<bot>?start=menu_<id>`, which opens
     * the bot and lands on that exact screen — see the `menu_` payload in BotHandlers::start().
     */
    public static function make(mixed $raw, ?string $deepLinkBot = null): ?InlineKeyboardButton
    {
        $button = self::normalize($raw);

        if ($button === null) {
            return null;
        }

        $style = $button['style'] ?? null;

        if ($button['kind'] === 'url') {
            return InlineKeyboardButton::make($button['label'], url: $button['url'], style: $style);
        }
        $bot = ltrim(trim((string) $deepLinkBot), '@');

        if ($button['kind'] === 'raffle') {
            // In a channel the join is a link into the bot, for the same reason as a menu button: the
            // follower who taps it may never have opened the bot, and a callback would reach a chat
            // the bot cannot answer into. BotHandlers::startRoute() enters them on arrival.
            return $bot !== ''
                ? InlineKeyboardButton::make($button['label'], url: 'https://t.me/'.$bot.'?start='.self::RAFFLE_LINK.$button['id'], style: $style)
                : InlineKeyboardButton::make($button['label'], callback_data: 'rafjoin:'.$button['id'], style: $style);
        }

        return $bot !== ''
            ? InlineKeyboardButton::make($button['label'], url: 'https://t.me/'.$bot.'?start='.self::DEEP_LINK.$button['id'], style: $style)
            : InlineKeyboardButton::make($button['label'], callback_data: 'menu:'.$button['id'], style: $style);
    }

    /**
     * The buttons under a broadcast, in order — however they were stored.
     *
     * A broadcast used to carry exactly one button, stored as that button's own array. That shape is
     * still out there: in jobs already sitting in the queue when the list shipped, in
     * scheduled_broadcasts rows written before it, in drafts half-composed in an admin's meta, and in
     * the raffle announcement, which still hands over its one «🎟 شرکت در قرعه‌کشی». All of it is read
     * here as a list of one, so nothing written before the list existed loses its button on the way out.
     *
     * Each item is a normalize()d button, plus `same_row: true` when it sits beside the one before it.
     * The flag is recomputed rather than trusted: the first button can never join a previous row, and
     * a row already holding MAX_PER_ROW starts a new one — so what the admin's list says about the
     * layout is always the layout Telegram gets.
     *
     * @return list<array<string, mixed>>
     */
    public static function normalizeList(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        // The single-button shape: an associative array with a `kind`/`label`, not a list.
        if (! array_is_list($raw)) {
            $one = self::normalize($raw);

            return $one === null ? [] : [$one];
        }

        $out = [];
        $inRow = 0;
        $uids = [];
        foreach ($raw as $item) {
            if (count($out) >= self::MAX_BUTTONS) {
                break;
            }
            $button = self::normalize($item);
            if ($button === null) {
                continue;
            }
            // The composer's handle on this one button — see uid(). Kept only when well-formed and
            // unique in the list; a legacy item without one simply has none until the list editor
            // gives it one.
            $uid = is_array($item) ? ($item['uid'] ?? null) : null;
            if (is_string($uid) && preg_match(self::UID, $uid) && ! isset($uids[$uid])) {
                $button['uid'] = $uids[$uid] = $uid;
            }
            if (is_array($item) && ! empty($item['same_row']) && $out !== [] && $inRow < self::MAX_PER_ROW) {
                $button['same_row'] = true;
                $inRow++;
            } else {
                $inRow = 1;
            }
            $out[] = $button;
        }

        return $out;
    }

    /**
     * The list as it is kept — in a draft, a job payload, a scheduled row. Null when there is nothing,
     * so «no buttons» reads the same as it always has to every `?? null` / `=== null` check.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function forStorage(mixed $raw): ?array
    {
        // Without the composer's ids: a job payload or a scheduled row has no list editor, and what
        // leaves the composer is the message, not the handles the admin's screen used to edit it.
        $list = array_map(function (array $b): array {
            unset($b['uid']);

            return $b;
        }, self::normalizeList($raw));

        return $list === [] ? null : $list;
    }

    /** The list as the composer's draft keeps it — forStorage() with each button's id kept. */
    public static function forDraft(mixed $raw): ?array
    {
        $list = self::normalizeList($raw);

        return $list === [] ? null : $list;
    }

    /**
     * The buttons grouped into the rows Telegram will draw.
     *
     * @return list<list<array<string, mixed>>>
     */
    public static function rows(mixed $raw): array
    {
        $rows = [];
        foreach (self::normalizeList($raw) as $button) {
            if (! empty($button['same_row']) && $rows !== []) {
                $rows[array_key_last($rows)][] = $button;
            } else {
                $rows[] = [$button];
            }
        }

        return $rows;
    }

    /**
     * The keyboard rows, built — what BroadcastDelivery puts under the message. `$deepLinkBot` as in
     * make(): under a channel post every menu button becomes a deep link.
     *
     * @return list<list<InlineKeyboardButton>>
     */
    public static function keyboardRows(mixed $raw, ?string $deepLinkBot = null): array
    {
        $out = [];
        foreach (self::rows($raw) as $row) {
            $built = array_values(array_filter(array_map(fn (array $b) => self::make($b, $deepLinkBot), $row)));
            if ($built !== []) {
                $out[] = $built;
            }
        }

        return $out;
    }

    /** What the admin's own screens call the current choice. */
    public static function summary(mixed $raw): string
    {
        $list = self::normalizeList($raw);

        if (count($list) > 1) {
            return Num::persian(count($list)).' دکمه در '.Num::persian(count(self::rows($list))).' ردیف';
        }

        $button = $list[0] ?? null;

        return match (true) {
            $button === null => 'بدون دکمه',
            $button['kind'] === 'url' => $button['label'].' (لینک)',
            $button['kind'] === 'raffle' => $button['label'].' (قرعه‌کشی)',
            default => $button['label'],
        };
    }

    /**
     * A URL Telegram will accept on a button, or null.
     *
     * `t.me/channel` is accepted and completed, because that is how a seller writes their own channel
     * address and Telegram refuses a button whose URL has no scheme — a rejected button takes the
     * whole broadcast down with it, one recipient at a time.
     */
    public static function url(string $raw): ?string
    {
        $url = trim($raw);

        if ($url === '') {
            return null;
        }

        if (preg_match('#^(t\.me|telegram\.me)/#i', $url)) {
            $url = 'https://'.$url;
        }
        if (preg_match('#^@([A-Za-z0-9_]{4,})$#', $url, $m)) {
            $url = 'https://t.me/'.$m[1];
        }

        if (! preg_match('#^(https?|tg)://#i', $url)) {
            return null;
        }

        // Only the scheme was being checked, so «https://t.me/shop کانال ما» (a link pasted with its
        // caption) and a bare «https://» were accepted — and Telegram refuses both, per recipient,
        // taking every message of the broadcast down with them. A URL has no whitespace, and a web
        // link needs a host.
        if (preg_match('/\s/u', $url)) {
            return null;
        }
        if (preg_match('#^https?://#i', $url) && (string) parse_url($url, PHP_URL_HOST) === '') {
            return null;
        }
        if (preg_match('#^tg://$#i', $url)) {
            return null;
        }

        return mb_strlen($url) > 2048 ? null : $url;
    }
}
