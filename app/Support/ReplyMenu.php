<?php

namespace App\Support;

use App\Bot\Kernel\ReplyNav;
use App\Models\BotUser;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\WebApp\WebAppInfo;

/**
 * The shop's menu again, as the buttons that sit under the message box and never scroll away.
 *
 * The inline menu is attached to ONE message. Scroll past it, tap through three screens, come back
 * tomorrow — it is somewhere up the history and the way back is `/start`. A reply keyboard is
 * attached to the CHAT: it is on screen whatever the customer is looking at, which is why almost
 * every Persian shop bot has one and why customers of the ones without it keep typing `/start`.
 *
 * ── One layout, two renderings ──────────────────────────────────────────────────────────────
 *
 * There is no second layout editor. What the seller arranged on «چیدمان منوی کاربر» — which buttons,
 * in what order, on which rows, which are off — is what this draws, because two menus that can
 * disagree are two menus somebody has to keep agreeing. The only thing this owns is whether it is
 * shown at all.
 *
 * ── Installed once, not on every message ────────────────────────────────────────────────────
 *
 * A reply keyboard cannot share a message with an inline keyboard: `reply_markup` holds one or the
 * other. So it cannot ride along on the welcome, and sending a second message every time somebody
 * opens the menu would be a second message every time somebody opens the menu.
 *
 * Instead each customer carries a FINGERPRINT of the keyboard they were last given. It is installed
 * when that fingerprint changes — first `/start`, and again after the seller rearranges the menu —
 * and at no other time. Turning the feature off is a change like any other, so the next `/start`
 * takes the keyboard away rather than leaving it stranded for people who never come back.
 */
final class ReplyMenu
{
    /** Where the fingerprint of the last keyboard we installed lives on the customer's row. */
    private const STAMP = 'reply_menu';

    /**
     * The stamp's value while a SECTION keyboard is on screen instead of the main one.
     *
     * Not null, and that is the whole point. «دکمه های پایین غیر فعال کردم ولی اینا موندن … ربات‌م
     * استارت ردم، نرفت — برای کاربر. مال خودم درسته.» forgetInstalled() used to write null, and
     * wasNeverInstalled() reads null as «this person never had a keyboard, so there is nothing to take
     * away and nothing to say». Both statements were true of the same value, so every customer who
     * had ever tapped «🛒 خرید سرویس» kept the bottom menu after the seller switched it off — while
     * the seller, who had not, lost theirs correctly and could not reproduce it.
     *
     * A sentinel says the third thing that was missing: they HOLD one, we just do not know which.
     */
    private const NAV = 'nav';

    /** Menu id => the callback the inline button of the same name carries. */
    public const ACTIONS = [
        'buy' => 'menu:buy',
        'trial' => 'menu:trial',
        'services' => 'menu:services',
        'wallet' => 'menu:wallet',
        'invite' => 'menu:invite',
        'support' => 'menu:support',
        'lottery' => 'menu:lottery',
        'account' => 'menu:account',
        'help' => 'menu:help',
        // Drawn only where HomeScreen drew it: selling on, or the customer owns a seat.
        // Drawn only where HomeScreen drew it: the shop has a product this customer may buy.
        'store' => 'menu:store',
    ];

    /**
     * Labels of buttons that used to be on the main keyboard and now live inside «👤 حساب کاربری».
     * A customer whose phone still shows the old keyboard taps one of these until the new one is
     * installed on their next /start, so the tap keeps working.
     */
    private const LEGACY_LABELS = [
        '🧾 سوابق خرید' => 'menu:orders',
        '🤝 درخواست نمایندگی' => 'reseller:menu',
    ];

    /** Not part of the layout: always last, and only for the people they belong to. */
    private const HOME = '🏠 منوی اصلی';

    private const ADMIN = '🔧 مدیریت ربات';

    /** Only on the compact bar: the whole of `/start`, not just the way home. */
    private const RESTART = '🔄 شروع مجدد';

    /**
     * Which bottom keyboard this shop shows.
     *
     *   off     — none, which is the default and what every shop had before this existed.
     *   full    — the whole main menu under the message box, and each section's own keyboard as the
     *             customer moves through it. The bottom keyboard IS the navigator.
     *   compact — two buttons and nothing else: «🏠 منوی اصلی» and «🔄 شروع مجدد». A seller showed
     *             this from another shop's bot and asked for it. The full menu covers half the chat
     *             on a phone; what a customer most needs from a keyboard that never scrolls away is
     *             the way back to the start, so they stop pressing «بازگشت» five times to get there.
     */
    public const MODE_OFF = 'off';

    public const MODE_FULL = 'full';

    public const MODE_COMPACT = 'compact';

    public const MODES = [self::MODE_OFF, self::MODE_FULL, self::MODE_COMPACT];

    public static function mode(Tenant $tenant): string
    {
        $config = $tenant->branding['reply_menu'] ?? [];
        $mode = (string) ($config['mode'] ?? '');

        if (in_array($mode, self::MODES, true)) {
            return $mode;
        }

        // Written before there were modes, when the only switch was `enabled` and ON meant the full
        // menu. Read that way so a shop that turned it on keeps exactly what it had.
        return ($config['enabled'] ?? false) ? self::MODE_FULL : self::MODE_OFF;
    }

    public static function enabled(Tenant $tenant): bool
    {
        return self::mode($tenant) !== self::MODE_OFF;
    }

    public static function compact(Tenant $tenant): bool
    {
        return self::mode($tenant) === self::MODE_COMPACT;
    }

    public static function setMode(Tenant $tenant, string $mode): void
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : self::MODE_OFF;

        $branding = $tenant->branding ?? [];
        // `enabled` is still written so anything reading the old key sees the truth.
        $branding['reply_menu'] = ['mode' => $mode, 'enabled' => $mode !== self::MODE_OFF];
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** The old on/off switch: on is the full menu, which is what «on» always meant. */
    public static function setEnabled(Tenant $tenant, bool $enabled): void
    {
        self::setMode($tenant, $enabled ? self::MODE_FULL : self::MODE_OFF);
    }

    /** Is this text the compact bar's «🔄 شروع مجدد», as the phone sent it back? */
    public static function isRestart(Tenant $tenant, string $text): bool
    {
        return self::enabled($tenant) && self::isLabel($tenant, trim($text), self::RESTART);
    }

    /**
     * The keyboard for this person, or null when the shop does not use one.
     *
     * `$available` is the same set HomeScreen computes for the inline menu — trial only when trials
     * are on, the mini-app only when there is an HTTPS base URL to open — so the two menus offer the
     * same things rather than the bottom one advertising a screen that is switched off.
     *
     * @param  list<string>  $available
     */
    public static function keyboard(Tenant $tenant, array $available, bool $isAdmin, ?string $miniAppUrl = null): ?ReplyKeyboardMarkup
    {
        if (! self::enabled($tenant)) {
            return null;
        }

        // Two buttons that never change, whatever the customer is looking at. No layout, no sections:
        // the bar's whole job is to be the same way out from every screen.
        if (self::compact($tenant)) {
            $kb = ReplyKeyboardMarkup::make(resize_keyboard: true)
                ->addRow(KeyboardButton::make(self::HOME), KeyboardButton::make(self::RESTART));
            if ($isAdmin) {
                $kb->addRow(KeyboardButton::make(self::ADMIN));
            }

            return $kb;
        }

        $layout = MainMenuLayout::forTenant($tenant);
        $rows = MainMenuLayout::visibleRows($layout, $available);
        $labels = MainMenuLayout::buttonsFor($tenant);
        // NOT persistent. `is_persistent: true` asks Telegram to keep the keyboard on screen even when
        // the customer hides it — so tapping the keyboard icon to put it away did nothing and it came
        // straight back. A menu that cannot be closed has taken the person's keyboard hostage; the
        // default behaviour is the right one: hidden and reopened with the same icon, and every
        // message the bot sends brings it back anyway.
        // NO input_field_placeholder. It is drawn inside the message field itself, and beside a chat
        // menu button — which Telegram also draws in that row — a right-to-left hint and the button's
        // label ended up overlapping: text appeared to be written across the box the customer types
        // in. The keyboard below is already the instruction; the field does not need to repeat it.
        $kb = ReplyKeyboardMarkup::make(resize_keyboard: true);
        $drawn = 0;

        foreach ($rows as $row) {
            $buttons = [];
            foreach ($row as $id) {
                $label = $labels[$id] ?? null;
                if ($label === null) {
                    continue;
                }
                // The colour the seller picked on «چیدمان منوی کاربر», honoured here too. A reply
                // button carries a `style` exactly like an inline one does; it was simply never
                // passed, so a shop that painted «خرید سرویس» blue got a blue button on the inline
                // menu and a plain one on the keyboard right under it — «اگه امکانش هست به آپدیت
                // بیارین که دکمه های پایین هم رنگی بشه».
                $style = MainMenuLayout::style($layout, $id);
                // The mini-app opens from the keyboard itself; every other button is a word the
                // customer sends, which the tap router turns back into its menu action.
                //
                // With no URL there is no button. A plain «🚀 مینی‌اپ» would send its own words like
                // any other label, and «miniapp» is the one menu id with no entry in ACTIONS — so it
                // would answer «برای شروع دستور /start را بزنید». Both callers derive `$available`
                // from the same place as the URL, so this is a guard rather than a live path.
                if ($id === 'miniapp' && $miniAppUrl === null) {
                    continue;
                }
                $buttons[] = $id === 'miniapp'
                    ? KeyboardButton::make($label, web_app: WebAppInfo::make(url: $miniAppUrl), style: $style)
                    : KeyboardButton::make($label, style: $style);
            }
            if ($buttons !== []) {
                $kb->addRow(...$buttons);
                $drawn += count($buttons);
            }
        }

        if ($drawn === 0) {
            return null; // every button hidden — an empty keyboard is rejected by Telegram
        }

        $kb->addRow(...array_filter([
            KeyboardButton::make(self::HOME),
            $isAdmin ? KeyboardButton::make(self::ADMIN) : null,
        ]));

        return $kb;
    }

    /**
     * What a tapped label means, or null if this text is not one of our buttons.
     *
     * Matched on the WHOLE label, emoji included. That is deliberate: the router runs on ordinary
     * customer messages, and «کیف پول» is something a person might type, while «👛 کیف پول» —
     * character for character, emoji and space — is something they almost certainly tapped.
     */
    public static function actionFor(Tenant $tenant, string $text, ?BotUser $user = null): ?string
    {
        if (! self::enabled($tenant)) {
            return null;
        }

        $text = trim($text);
        // isLabel(), not `===`, for the same reason every other label uses it: with an emoji set
        // switched on, «🏠 منوی اصلی» is drawn as «منوی اصلی» plus an icon and arrives without the
        // house. Compared strictly, the two buttons that are on EVERY keyboard — the way home and the
        // admin's way in — were dead in exactly the shops that had bought an emoji set.
        if (self::isLabel($tenant, $text, self::HOME)) {
            return 'menu:main';
        }
        if (self::isLabel($tenant, $text, self::ADMIN)) {
            return 'admin:menu';
        }

        // A custom button the shop invented. `url` kinds land here too: a reply-keyboard button
        // cannot open a link, so tapping it sends the address as a message — which is the closest
        // thing to «open it» that this keyboard can do, and better than a tap that does nothing.
        foreach (CustomMenuButtons::of($tenant) as $id => $custom) {
            if (self::isLabel($tenant, $text, $custom['label'])) {
                return 'cbtn:'.$id;
            }
        }

        $labels = MainMenuLayout::buttonsFor($tenant);
        foreach (self::ACTIONS as $id => $callback) {
            if (self::isLabel($tenant, $text, $labels[$id] ?? null)) {
                return $callback;
            }
        }

        if (isset(self::LEGACY_LABELS[$text])) {
            return self::LEGACY_LABELS[$text];
        }

        // A SECTION keyboard's labels — this shop's own servers, categories, plans, services. Those
        // cannot be recognised from a constant («🖥 آلمان» is `buyp:7` here and nothing next door), so
        // ReplyNav records what it drew and this reads it back. Consulted last, so the shop's main
        // menu always means the main menu even if a section happened to reuse one of its labels.
        return $user !== null ? ReplyNav::actionFor($user, $text) : null;
    }

    /**
     * Is this message the tap of a button carrying `$label`?
     *
     * Not `===`, because a label holding a premium emoji is not sent as stored: PremiumEmoji lifts
     * its first tag into the button's icon field and reduces the rest to their fallback glyphs, so
     * what Telegram echoes back when somebody taps it is the label MINUS that emoji. String equality
     * against the stored value would leave exactly the decorated buttons dead — a tap that does
     * nothing, on the buttons a shop took the trouble to style.
     */
    private static function isLabel(Tenant $tenant, string $text, ?string $label): bool
    {
        if ($label === null || $label === '') {
            return false;
        }

        return $text === $label
            || $text === PremiumEmoji::buttonLabel($tenant, $label)
            || $text === PremiumEmoji::strip($label);
    }

    /**
     * A short, stable description of the keyboard this person should have.
     *
     * Everything that changes what is drawn goes in: the switch, the layout, the button NAMES, their
     * COLOURS, and whether they see the admin row. Not the mini-app URL — it moves with the tunnel in
     * development and would reinstall the keyboard on every restart for no visible difference.
     *
     * The names have to be in it. Renaming «🛒 خرید سرویس» changes the keyboard under every
     * customer's chat, and a fingerprint blind to that would leave them all tapping the old wording
     * — which, being nobody's label any more, routes nowhere. The colours for the same reason, one
     * step milder: recolouring a button changes the keyboard but not its labels, so a fingerprint
     * blind to it would leave every existing customer on the old colours until something else moved.
     */
    public static function fingerprint(Tenant $tenant, array $available, bool $isAdmin): string
    {
        if (! self::enabled($tenant)) {
            return 'off';
        }

        // The compact bar is its own shape and gets its own fingerprint.
        //
        // It used to share the full menu's, because both were hashed from the same layout — so a
        // seller who turned the compact bar on and then the full menu kept the compact bar: the new
        // keyboard's fingerprint matched the one already installed, and installReplyMenu() sent
        // nothing. Reported the day it shipped: «منوی پایین صفحه رو فعال کردم منوی قبلی نیومد».
        //
        // And it deliberately ignores the layout, because it draws none of it: moving «خرید سرویس»
        // changes nothing on a bar that is only «منوی اصلی» and «شروع مجدد», and re-sending it to
        // every customer for that would be a message about nothing.
        //
        // The full menu's own fingerprint below is left byte-for-byte as it was, so no shop already
        // using it re-sends the keyboard to all its customers on deploy.
        if (self::compact($tenant)) {
            return substr(hash('sha256', json_encode([self::MODE_COMPACT, self::HOME, self::RESTART, $isAdmin])), 0, 16);
        }

        $layout = MainMenuLayout::forTenant($tenant);
        $rows = MainMenuLayout::visibleRows($layout, $available);
        $labels = MainMenuLayout::buttonsFor($tenant);

        return substr(hash('sha256', json_encode([
            $rows,
            array_map(
                fn (array $row): array => array_map(fn (string $id): string => $labels[$id] ?? $id, $row),
                $rows,
            ),
            array_map(
                fn (array $row): array => array_map(fn (string $id): string => MainMenuLayout::styleKey($layout, $id), $row),
                $rows,
            ),
            $isAdmin,
        ])), 0, 16);
    }

    /** Has this customer already been given exactly this keyboard? */
    public static function isInstalled(BotUser $user, string $fingerprint): bool
    {
        return (string) ($user->meta[self::STAMP] ?? '') === $fingerprint;
    }

    public static function remember(BotUser $user, string $fingerprint): void
    {
        $user->update(['meta' => array_merge($user->meta ?? [], [self::STAMP => $fingerprint])]);
    }

    /**
     * Forget that this person has the main keyboard — because something replaced it.
     *
     * ReplyNav installs a SECTION keyboard over the top of it, and the stamp is the only record of
     * what the customer is holding. Left in place, the next route back to the main menu would see
     * «already installed» and leave them on the buy-menu keyboard forever, which is the same
     * stuck-keyboard bug this whole feature is about — one level down instead of one level up.
     */
    public static function forgetInstalled(BotUser $user): void
    {
        if (($user->meta[self::STAMP] ?? null) === self::NAV) {
            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [self::STAMP => self::NAV])]);
    }

    /**
     * Nothing was ever installed for this person, so there is nothing to take away.
     *
     * Keyed on the PRESENCE of the stamp, not its value. A customer who has held a keyboard carries
     * the key from then on — as a fingerprint, as NAV, or as the null that older versions of
     * forgetInstalled() wrote — and only somebody the bot has never given a keyboard to has no key
     * at all. Reading it by value is what left «اینا موندن» stuck on real phones, and reading it by
     * presence is also what unsticks them: their row already has the key.
     */
    public static function wasNeverInstalled(BotUser $user): bool
    {
        return ! array_key_exists(self::STAMP, $user->meta ?? []);
    }
}
