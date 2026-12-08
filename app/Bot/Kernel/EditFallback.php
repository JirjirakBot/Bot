<?php

namespace App\Bot\Kernel;

use SergiX44\Nutgram\Hydrator\Hydrator;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A tap on a message Telegram will no longer let us edit, answered with a new message instead.
 *
 * Almost every screen in this bot is drawn with `editMessageText`: a tap replaces the screen it was
 * on, which is what makes the panel feel like one surface rather than a growing transcript. Telegram
 * only permits that for 48 hours. After that the same button is still sitting in the customer's chat,
 * still tappable, and the edit comes back «Bad Request: message can't be edited» — the callback is
 * answered, so the spinner stops, and NOTHING happens on screen. 461 of those in three weeks, spread
 * across every customer-facing screen (the shop menu, the plan list, «سرویس‌های من», the wallet),
 * because the trigger is not a bug in a screen: it is a chat that has been open for two days.
 *
 * There is no per-screen fix for it. A screen cannot know how old the message under it is, and 445
 * edit sites cannot each carry a fallback. So the recovery lives at the API boundary, where the
 * failed request is still in hand:
 *
 *  1. remember(), one of BotFactory's outgoing normalizers, keeps the payload of the last
 *     `editMessageText` — its chat, text, parse mode and keyboard, AFTER the other normalizers have
 *     had it, so what is remembered is what was actually sent.
 *  2. install() registers an `onApiError` handler for exactly the three refusals that mean «this
 *     message cannot be edited, ever». A pattern-scoped handler intercepts only those: everything
 *     else still throws, so TelegramSender goes on telling a 429 apart from a blocked customer.
 *  3. The handler re-sends the same screen as a NEW message — but only into a PRIVATE chat. The
 *     chat grows by one message, which is the whole cost, and the customer gets the screen they
 *     asked for. A failed edit of a channel post is left alone: re-sending that would publish the
 *     shop's announcement a second time to all of its subscribers.
 *
 * «message is not modified» is caught here too and answered with nothing at all: it means the screen
 * already shows exactly what we were about to draw, which is a no-op, not a failure — and it was
 * being reported as an error 34 times.
 */
final class EditFallback
{
    /**
     * The last `editMessageText` payload this process sent.
     *
     * A static is safe for the same reason BotFactory's shared handler stack is: PHP serialises
     * execution per worker under both FrankenPHP worker mode and FPM, so no two updates are inside
     * an API call at the same instant. It is consumed on use, so a stale payload cannot be re-sent
     * against a later error.
     *
     * @var array<string,mixed>|null
     */
    private static ?array $lastEdit = null;

    /**
     * Refusals that mean the message can never be edited again.
     *
     * Anchored regexes (Nutgram matches `^…$` against the exception message), so these are exact.
     *
     * @var list<string>
     */
    public const IMPOSSIBLE = [
        "Bad Request: message can't be edited",
        'Bad Request: message to edit not found',
        'Bad Request: there is no text in the message to edit',
    ];

    /** Not a failure: the message already reads exactly as the edit would have left it. */
    public const NOT_MODIFIED = 'Bad Request: message is not modified: specified new message content and reply markup are exactly the same as a current content and reply markup of the message';

    /** Forget anything remembered (tests, and a worker that must not carry one update into the next). */
    public static function flush(): void
    {
        self::$lastEdit = null;
        self::$installed = [];
    }

    /**
     * Keep the payload of an outgoing `editMessageText`; a pass-through for every other endpoint.
     *
     * @param  array<string,mixed>  $request
     * @return array<string,mixed>
     */
    public static function remember(array $request, string $endpoint): array
    {
        try {
            if (self::method($endpoint) === 'editMessageText') {
                // Either body shape: JSON before nutgram 4.50.3, multipart after it.
                $fields = OutgoingRequest::fields($request);
                if ($fields !== null) {
                    self::$lastEdit = $fields;
                }
            }
        } catch (Throwable) {
            // Remembering is a convenience; never let it break the send it is riding along with.
        }

        return $request;
    }

    /**
     * Bots already carrying the handlers, by object id.
     *
     * normalizeOutgoing() runs twice on a production bot — once at construction and again when the
     * handlers are registered — and it is idempotent only because `beforeApiRequest` ASSIGNS its one
     * slot. `onApiError` appends, so without this the second pass would hang a duplicate of every
     * handler. Harmless (Nutgram fires only the first match) but a leak worth not having.
     *
     * @var array<int, true>
     */
    private static array $installed = [];

    /** Hang the recovery on a bot. Called from BotFactory::normalizeOutgoing, so every bot has it. */
    public static function install(Nutgram $bot): void
    {
        if (isset(self::$installed[spl_object_id($bot)])) {
            return;
        }
        self::$installed[spl_object_id($bot)] = true;

        foreach (self::IMPOSSIBLE as $pattern) {
            $bot->onApiError($pattern, fn (Nutgram $bot) => self::resend($bot));
        }

        // Swallowed, not recovered: there is nothing to draw that is not already on screen.
        $bot->onApiError(self::NOT_MODIFIED, fn () => null);
    }

    /**
     * Send the screen that could not be edited as a new message.
     *
     * Returns null in every case, which is what the intercepted `editMessageText` then returns — the
     * same thing an edit of an inline message returns, and what its callers already tolerate.
     */
    public static function resend(Nutgram $bot): mixed
    {
        $payload = self::$lastEdit;
        self::$lastEdit = null;

        $chatId = $payload['chat_id'] ?? null;
        $text = trim((string) ($payload['text'] ?? ''));

        if ($payload === null || $chatId === null || $text === '') {
            return null;
        }

        // ONLY a private chat, and this is the guard that matters most.
        //
        // A Telegram user id is positive; a group, supergroup or channel id is negative, and a
        // channel can also be addressed as «@name». An admin screen is a private conversation, so
        // re-sending it costs one message. A failed edit of a CHANNEL POST is a different thing
        // entirely: sending its text again would publish a second copy of the announcement to the
        // shop's subscribers, which is exactly the failure this class must not cause while fixing a
        // different one.
        if (! is_int($chatId) && ! (is_string($chatId) && ctype_digit($chatId))) {
            return null;
        }
        if ((int) $chatId <= 0) {
            return null;
        }

        // The keyboard travels only when it is still the object `sendMessage` accepts. A markup that
        // some normalizer turned into JSON would be a TypeError here, and a screen without its
        // buttons is worth far more than no screen at all.
        $markup = self::markup($bot, $payload['reply_markup'] ?? null);

        try {
            $bot->sendMessage(
                text: $text,
                chat_id: is_string($chatId) ? $chatId : (int) $chatId,
                parse_mode: is_string($payload['parse_mode'] ?? null) ? $payload['parse_mode'] : null,
                reply_markup: $markup,
            );
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }

    /**
     * The remembered keyboard as the object `sendMessage` accepts: it already is one on the JSON
     * shape, and an array (decoded from the multipart body's JSON string) on the other.
     */
    private static function markup(Nutgram $bot, mixed $markup): ?InlineKeyboardMarkup
    {
        if ($markup instanceof InlineKeyboardMarkup) {
            return $markup;
        }
        if (is_string($markup)) {
            $markup = json_decode($markup, true);
        }
        if (! is_array($markup) || ! is_array($markup['inline_keyboard'] ?? null)) {
            return null;
        }

        try {
            return $bot->getContainer()->get(Hydrator::class)->hydrate($markup, InlineKeyboardMarkup::class);
        } catch (Throwable) {
            return null;
        }
    }

    /** `editMessageText` out of whatever shape the endpoint arrives in (a path, or a bare name). */
    private static function method(string $endpoint): string
    {
        $trimmed = trim($endpoint, '/');
        $slash = strrpos($trimmed, '/');

        return $slash === false ? $trimmed : substr($trimmed, $slash + 1);
    }
}
