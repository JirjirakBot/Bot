<?php

namespace App\Bot\Kernel;

use SergiX44\Nutgram\Hydrator\Hydrator;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use Throwable;

/**
 * A typed word, delivered to the bot as the button press it stands for.
 *
 * The reply keyboard sends TEXT. Everything a customer can open — the shop, their services, their
 * wallet, the admin panel — is a callback handler that redraws the message it was tapped from with
 * `editMessageText`. Those two facts do not meet: a text update's «current message» is the
 * customer's own, and a bot cannot edit somebody else's message.
 *
 * The alternative was a send-mode variant of every screen — a second code path per screen, kept in
 * step by hand, differing only in one verb. Instead this manufactures the missing half of the
 * situation: post an anchor message the bot DOES own, then hand Nutgram a callback_query update
 * pointing at it. From there the existing routing table draws the screen exactly as a real tap
 * would, because as far as everything downstream is concerned it was one.
 *
 * ── Two things about the deception ──────────────────────────────────────────────────────────
 *
 * The update keeps the REAL update_id. BotHandlers memoises one BotContext per update, and a made-up
 * id would fetch the customer's row a second time to build a context identical to the one already in
 * hand.
 *
 * The callback id is a sentinel, so `answerCallbackQuery()` — which nearly every screen ends with —
 * is answering a query Telegram never issued and is refused. That refusal arrives AFTER the screen
 * has drawn and means nothing, so BotHandlers registers an onApiError for it; see
 * BotHandlers::register(). Without that it would surface as a reported exception on every single
 * tap of the bottom menu.
 *
 * ── …except when the ALERT *is* the screen ──────────────────────────────────────────────────
 *
 * «Means nothing» holds only while the screen actually drew something. A good number of them
 * answer a tap entirely with `answerCallbackQuery(show_alert: true)` and return — «حجم این سرویس
 * نامحدود است», «خرید حجم اضافه برای این سرویس فعال نیست», «این سرویس روی پنلی نیست». For those the
 * refused alert was the whole response, so swallowing it left the customer looking at the anchor —
 * a bare «⏳ …» — for ever, with no message and no error anywhere to say why.
 *
 * Reported from a shop: tapping «➕ افزایش حجم» on a low-traffic notification returned a clock that
 * never became anything. Nothing was logged, because nothing had failed: the bot said its piece
 * into a callback id Telegram refuses by design.
 *
 * So the tap now watches what the screen did. If it produced no message of its own and tried to
 * alert instead, that text is written into the anchor — the customer gets the sentence the screen
 * meant to show them, in the place they were already looking.
 */
final class SyntheticTap
{
    /** The callback id no Telegram query will ever have. Also what the error handler recognises. */
    public const SENTINEL = 'synthetic-tap';

    /**
     * The anchor currently being served, or null outside a synthetic tap.
     *
     * @var array{chat: int|string, message: int}|null
     */
    private static ?array $anchor = null;

    /** Did the screen send or edit anything of its own while serving this tap? */
    private static bool $produced = false;

    /** Did the screen draw ON the anchor (edit it), rather than beside it? */
    private static bool $usedAnchor = false;

    /** Alert text the screen tried to deliver through the sentinel callback id. */
    private static ?string $alert = null;

    /**
     * Watch one outgoing API call made while a synthetic tap is being served.
     *
     * Hung on the same `beforeApiRequest` slot as the other normalizers (see BotFactory), because
     * that is the one place every screen's output passes through whatever it calls. The request is
     * returned untouched — this only looks.
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public static function watch(array $request, string $endpoint): array
    {
        if (self::$anchor === null) {
            return $request;
        }

        $params = OutgoingRequest::fields($request) ?? [];

        if (str_contains($endpoint, 'answerCallbackQuery')) {
            $text = trim((string) ($params['text'] ?? ''));
            // Only the sentinel's own refusal counts: a real query answered mid-tap is somebody
            // else's business.
            if ($text !== '' && ($params['callback_query_id'] ?? null) === self::SENTINEL) {
                self::$alert = $text;
            }

            return $request;
        }

        // Anything that puts words in front of the person who tapped counts as the screen having
        // answered — in THEIR chat. «📤 ارسال دوبارهٔ کانفیگ» on an ops alert sends the config to the
        // CUSTOMER and reports back with an alert; counting that send as «answered» swallowed the
        // report, and the admin was left with a «⏳ …» that never became anything. A message to some
        // other chat is the screen's work, not its answer.
        $chat = $params['chat_id'] ?? null;
        if ($chat !== null && (string) $chat !== (string) self::$anchor['chat']) {
            return $request;
        }
        foreach (['sendMessage', 'editMessageText', 'sendPhoto', 'sendDocument', 'editMessageCaption'] as $drawn) {
            if (str_contains($endpoint, $drawn)) {
                self::$produced = true;

                break;
            }
        }
        if (str_contains($endpoint, 'editMessage') && (int) ($params['message_id'] ?? 0) === self::$anchor['message']) {
            self::$usedAnchor = true;
        }

        return $request;
    }

    /**
     * Draw `$callbackData`'s screen in a fresh message, as though its button had been tapped.
     *
     * Returns false when there is nothing to draw into — no chat, no user, or the anchor could not
     * be posted — so the caller can fall back to whatever it would otherwise have said.
     *
     * `$keyboard` is the bottom menu for wherever this tap is going, and it travels on the anchor
     * because a reply keyboard can only arrive attached to a message the bot SENDS — Telegram has no
     * «edit reply keyboard». The anchor is the one message a bottom-menu tap already costs, so a
     * keyboard that follows the customer from section to section costs nothing on top of it. See
     * ReplyNav.
     */
    public static function open(
        Nutgram $bot,
        string $callbackData,
        string $anchor = '⏳ …',
        ?ReplyKeyboardMarkup $keyboard = null,
    ): bool {
        $chatId = $bot->chatId();
        $user = $bot->user();

        if ($chatId === null || $user === null) {
            return false;
        }

        try {
            $message = $bot->sendMessage(text: $anchor, chat_id: $chatId, reply_markup: $keyboard);
        } catch (Throwable) {
            return false;
        }

        if (! $message?->message_id) {
            return false;
        }

        $payload = [
            'update_id' => (int) ($bot->update()?->update_id ?? 0),
            'callback_query' => [
                'id' => self::SENTINEL,
                'chat_instance' => (string) $chatId,
                'data' => $callbackData,
                'from' => [
                    'id' => (int) $user->id,
                    'is_bot' => (bool) ($user->is_bot ?? false),
                    'first_name' => (string) ($user->first_name ?? ''),
                    'last_name' => $user->last_name,
                    'username' => $user->username,
                    'language_code' => $user->language_code,
                ],
                'message' => [
                    'message_id' => (int) $message->message_id,
                    'date' => (int) ($message->date ?? time()),
                    // The REAL chat type, when the anchor came back with one. It was hardcoded
                    // «private», which is true of the bottom-menu tap this class was written for and
                    // false of an admin tapping a button on a notification that went to a channel or
                    // a supergroup — and a screen that reads the chat type would then be told it was
                    // somewhere it is not.
                    'chat' => [
                        'id' => $chatId,
                        'type' => (string) ($message->chat?->type?->value ?? $message->chat?->type ?? 'private'),
                    ],
                ],
            ],
        ];

        try {
            /** @var Update $update */
            $update = $bot->getContainer()->get(Hydrator::class)->hydrate($payload, Update::class);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        self::$anchor = ['chat' => $chatId, 'message' => (int) $message->message_id];
        self::$produced = false;
        self::$usedAnchor = false;
        self::$alert = null;

        try {
            $bot->processUpdate($update);
        } finally {
            $anchor = self::$anchor;
            $alert = self::$alert;
            $produced = self::$produced;
            $usedAnchor = self::$usedAnchor;

            self::$anchor = null;
            self::$alert = null;
            self::$produced = false;
            self::$usedAnchor = false;
        }

        // The screen answered with a NEW message beside the anchor — «🔗 لینک و QR» sends the config
        // as its own message — and never touched the anchor, which then sat above it as a «⏳ …»
        // that looked like work still going on. It has nothing left to say, so it goes. Not when it
        // carries the bottom menu: a reply keyboard arrives only on a message the bot sends, and the
        // anchor is that message (ReplyNav).
        if ($produced && ! $usedAnchor && $anchor !== null && $keyboard === null) {
            try {
                $bot->deleteMessage(chat_id: $anchor['chat'], message_id: $anchor['message']);
            } catch (Throwable) {
                // Older than 48 hours, or already gone: harmless — it was only an hourglass.
            }
        }

        // The screen's whole answer was an alert Telegram refused to deliver. Put it where the
        // customer is already looking, instead of leaving them the anchor for ever.
        if ($alert !== null && ! $produced && $anchor !== null) {
            try {
                // With a way out. The alert this replaces was a popup — it closed itself and left
                // the customer where they were. Written into a message it does not, so without a
                // button this is a dead end: the reason they were given for the tap failing, and
                // nothing to do about it. They tap the old button again, get the same sentence
                // again, and the shop looks stuck in a loop rather than merely unable to help.
                $bot->editMessageText(
                    text: $alert,
                    chat_id: $anchor['chat'],
                    message_id: $anchor['message'],
                    reply_markup: InlineKeyboardMarkup::make()->addRow(
                        InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'),
                    ),
                );
            } catch (Throwable $e) {
                report($e);
            }
        }

        return true;
    }

    /** Is this API failure just the sentinel callback being refused, as it always will be? */
    public static function isSentinelRefusal(string $message): bool
    {
        foreach (['query is too old', 'query ID is invalid', 'QUERY_ID_INVALID'] as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}
