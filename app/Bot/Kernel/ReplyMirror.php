<?php

namespace App\Bot\Kernel;

use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * One menu, not two: an inline button whose job the bottom keyboard has taken is not drawn.
 *
 * «منظورم اینه که یا دکمه شیشه ای باشه یا دکمه معمولی پایین صفحه.» With the bottom menu switched on
 * and following the customer (see ReplyNav), every screen it reaches was drawing the SAME options
 * twice — once as glass buttons in the message and once under the message box. Two identical menus
 * one above the other is not twice the menu; it is a screen the customer has to read twice to find
 * out they are the same.
 *
 * ── It removes only what the bottom keyboard is currently carrying ──────────────────────────
 *
 * The set is the callback data of the keyboard that was installed on this very tap, so a button can
 * only ever disappear from the message when the identical button is present under it. Anything the
 * bottom keyboard does not cover — a URL, a copy-to-clipboard, a pager, a toggle whose label carries
 * its own state — stays exactly where it was. That is what makes this safe on a bot with 470
 * callbacks and a map that describes eight of its screens: an unmapped screen is untouched, not
 * emptied.
 *
 * ── Why the escape hatch survives ───────────────────────────────────────────────────────────
 *
 * Telegram lets the customer collapse a reply keyboard with the keyboard icon. A screen stripped down
 * to bare text while the keyboard is put away would be a dead end, so «🏠 منوی اصلی» is never taken
 * out of a message — one inline button is always left to get home with.
 *
 * The main menu itself is the other half of that, and it is deliberately NOT stripped: ReplyNav drops
 * the section map on the way home, so nothing is covered when HomeScreen draws and the welcome keeps
 * its full inline menu. It is the one screen where showing both is the point — the place a customer
 * who has put the keyboard away can still reach everything, and the screen `/start` lands on.
 *
 * ── Armed for one tap only ──────────────────────────────────────────────────────────────────
 *
 * A static, set immediately before the synthetic tap and cleared in a `finally` after it. Nothing
 * outside that window is filtered, which matters twice: a screen reached by tapping an inline button
 * keeps its inline buttons (the customer is evidently using them), and under Octane — where the
 * process outlives the request — there is no state left behind to filter the NEXT customer's screen.
 */
final class ReplyMirror
{
    /** The one inline button never removed, whatever the bottom keyboard offers. */
    private const KEEP = 'menu:main';

    /** @var list<string> callback data the bottom keyboard is carrying right now */
    private static array $covered = [];

    /** …and the one chat those buttons are under. Nothing sent anywhere else is touched. */
    private static ?string $chat = null;

    /**
     * Run `$tap` with the mirror armed for exactly the callbacks `$covered` holds, in `$chatId`.
     *
     * The chat is part of the arming because a screen may notify somebody ELSE while it draws — an
     * admin, the seller's channel — and a message to a third party has no bottom keyboard under it to
     * take a button's place.
     */
    public static function during(array $covered, int|string|null $chatId, callable $tap): mixed
    {
        self::$covered = array_values(array_filter($covered, fn ($c) => is_string($c) && $c !== '' && $c !== self::KEEP));
        self::$chat = $chatId === null ? null : (string) $chatId;

        try {
            return $tap();
        } finally {
            self::$covered = [];
            self::$chat = null;
        }
    }

    public static function armed(): bool
    {
        return self::$covered !== [];
    }

    /**
     * Drop the covered buttons from an outgoing inline keyboard.
     *
     * Registered as one of BotFactory's outgoing normalizers, so it covers every screen rather than
     * the ones that remembered to ask. Wrapped in a catch for the same reason the others are: a
     * normalizer in the send path must never be why a message does not go out.
     */
    public static function normalizeRequest(array $request): array
    {
        if (self::$covered === []) {
            return $request;
        }

        try {
            $fields = OutgoingRequest::fields($request);
            if ($fields === null) {
                return $request;
            }

            // Only the chat the tap came from. A message going anywhere else — an admin alert raised
            // by the same screen — keeps every button it was given.
            if (self::$chat !== null && (string) ($fields['chat_id'] ?? '') !== self::$chat) {
                return $request;
            }

            // The JSON shape carries the Nutgram object; the multipart shape (every editMessageText
            // since nutgram 4.50.3) carries it encoded, which OutgoingRequest decodes to an array.
            $markup = $fields['reply_markup'] ?? null;
            if ($markup instanceof InlineKeyboardMarkup) {
                $grid = $markup->inline_keyboard ?? [];
            } elseif (is_array($markup) && is_array($markup['inline_keyboard'] ?? null)) {
                $grid = $markup['inline_keyboard'];
            } else {
                return $request;   // a reply keyboard, a removal, or no keyboard at all
            }

            $rows = [];
            foreach ($grid as $row) {
                $kept = [];
                foreach ($row as $button) {
                    $data = is_array($button) ? ($button['callback_data'] ?? null) : ($button->callback_data ?? null);
                    if (is_string($data) && in_array($data, self::$covered, true)) {
                        continue;
                    }
                    $kept[] = $button;
                }
                if ($kept !== []) {
                    $rows[] = $kept;
                }
            }

            if ($rows === $grid) {
                return $request;
            }

            // Telegram rejects an empty inline_keyboard, so an emptied keyboard is dropped rather
            // than sent — on an edit that removes the keyboard, which is the intent. `unset` and not
            // `= null`: Nutgram strips nulls BEFORE this hook runs, so a null written here would be
            // serialised as one and refused.
            if ($rows === []) {
                unset($fields['reply_markup']);

                return OutgoingRequest::withFields($request, $fields);
            }

            if ($markup instanceof InlineKeyboardMarkup) {
                $replacement = InlineKeyboardMarkup::make();
                foreach ($rows as $row) {
                    $replacement->addRow(...$row);
                }
                $fields['reply_markup'] = $replacement;
            } else {
                $markup['inline_keyboard'] = $rows;
                $fields['reply_markup'] = $markup;
            }

            return OutgoingRequest::withFields($request, $fields);
        } catch (Throwable) {
            return $request;
        }
    }
}
