<?php

namespace App\Support;

use SergiX44\Nutgram\Nutgram;
use Throwable;

/**
 * A topic id belongs to the chat it came from, and must not ride along to a different one.
 *
 * Nutgram fills the omitted parameters of every send from the CURRENT update — `chat_id`,
 * `message_thread_id`, `direct_messages_topic_id`. That is exactly right for the usual case («reply
 * where you were spoken to») and silently wrong for the other one: a handler that names a different
 * `chat_id` still inherits the thread id of the chat the admin was standing in.
 *
 * Which is how this was found. A shop runs its ticket notifications into a supergroup WITH TOPICS and
 * the admin answers from inside the topic. Every reply to a customer then carried that topic's id
 * into a private chat that has no topics, and Telegram refused each one:
 *
 *     400 Bad Request: message thread not found
 *
 * The bot reported that to the seller as «the customer has probably blocked the bot» — so the one
 * person who could have noticed was told the opposite of the truth, and every ticket reply and every
 * admin-to-customer message sent from that group failed silently for as long as it took someone to
 * doubt the explanation.
 *
 * ── INHERITED, not merely present ───────────────────────────────────────────────────────────
 *
 * The first cut of this dropped the topic ids from every cross-chat send, and that was too much: the
 * notify channels deliver INTO topics on purpose — «فروش» is thread 7 of the shop's group, «گزارش‌ها»
 * is thread 14 — and those sends are triggered by a customer's action, so their target chat is never
 * the chat the update came from. Stripping their thread id put every sale alert, receipt and ops
 * notice into the group's General topic, which reads exactly like the notifications having stopped.
 *
 * So the test is not «is there a topic id» but «is it the one Nutgram just copied in». A value equal to
 * the current update's thread was inherited and means nothing elsewhere; a different value was chosen
 * by the caller, who knows something this normalizer does not.
 *
 * ── Why this is at the API boundary ─────────────────────────────────────────────────────────
 *
 * The fields cannot be cleared at the call site: they are filled with `??=`, so passing null gets the
 * inherited value anyway. And the rule is not «this screen sends across chats» but «a topic id means
 * nothing outside its chat» — a property of the API, checked once for all ~630 send sites, the same
 * seam and the same reasoning as PremiumEmoji's normalizer.
 */
final class ChatScope
{
    /** Parameters that belong to the current chat/connection, and mean nothing in another one. */
    private const CHAT_SCOPED = ['message_thread_id', 'direct_messages_topic_id'];

    /**
     * Strip the current chat's topic ids from a request aimed somewhere else.
     *
     * @param  array{json?: array<string,mixed>, multipart?: list<array{name:string,contents:mixed}>}  $request
     * @return array{json?: array<string,mixed>, multipart?: list<array{name:string,contents:mixed}>}
     */
    public static function normalizeRequest(array $request, Nutgram $bot): array
    {
        try {
            $here = $bot->chatId();

            if ($here === null) {
                return $request;   // no incoming chat, so nothing was inherited
            }

            $inherited = self::inherited($bot);

            if (isset($request['json']) && is_array($request['json'])) {
                $request['json'] = self::strip($request['json'], $here, $inherited);

                return $request;
            }

            if (isset($request['multipart']) && is_array($request['multipart'])) {
                $target = null;
                foreach ($request['multipart'] as $part) {
                    if (is_array($part) && ($part['name'] ?? null) === 'chat_id') {
                        $target = $part['contents'] ?? null;
                    }
                }
                if (! self::elsewhere($target, $here)) {
                    return $request;
                }
                $request['multipart'] = array_values(array_filter(
                    $request['multipart'],
                    fn ($part) => ! (is_array($part) && self::wasInherited(
                        (string) ($part['name'] ?? ''),
                        $part['contents'] ?? null,
                        $inherited,
                    )),
                ));
            }
        } catch (Throwable) {
            // A normalizer in the send path must never be the reason a message does not go out.
        }

        return $request;
    }

    /**
     * @param  array<string,mixed>  $params
     * @param  array<string,int|string|null>  $inherited
     * @return array<string,mixed>
     */
    private static function strip(array $params, int|string $here, array $inherited): array
    {
        if (! self::elsewhere($params['chat_id'] ?? null, $here)) {
            return $params;
        }

        foreach (self::CHAT_SCOPED as $key) {
            if (self::wasInherited($key, $params[$key] ?? null, $inherited)) {
                unset($params[$key]);
            }
        }

        return $params;
    }

    /**
     * What the current update would have contributed to a send that named none of it.
     *
     * @return array<string,int|string|null>
     */
    private static function inherited(Nutgram $bot): array
    {
        return [
            'message_thread_id' => $bot->messageThreadId(),
            'direct_messages_topic_id' => $bot->directMessagesTopicId(),
        ];
    }

    /**
     * Is this value the one Nutgram copied from the current update — rather than one the caller chose?
     *
     * A caller that names a topic in another chat knows something this does not (the notify channels
     * name one per stream), so only the inherited value is taken away. The two being equal by
     * coincidence is possible and is read as inherited: dropping it puts the message in the chat's
     * General topic, keeping it risks «message thread not found», and the first failure is visible
     * while the second is a lost message.
     *
     * @param  array<string,int|string|null>  $inherited
     */
    private static function wasInherited(string $key, mixed $value, array $inherited): bool
    {
        if ($value === null || $value === '' || ! array_key_exists($key, $inherited)) {
            return false;
        }

        return $inherited[$key] !== null && (string) $value === (string) $inherited[$key];
    }

    /**
     * Is this send aimed at a chat other than the one the update came from?
     *
     * A missing target is the current chat (Nutgram is about to fill it in), so it is NOT elsewhere.
     * Compared as strings because a chat can be addressed as `-1001234567890` or as `@channelname`,
     * and the numeric form arrives as either an int or a string depending on the caller.
     */
    private static function elsewhere(mixed $target, int|string $here): bool
    {
        if ($target === null || $target === '') {
            return false;
        }

        return (string) $target !== (string) $here;
    }
}
