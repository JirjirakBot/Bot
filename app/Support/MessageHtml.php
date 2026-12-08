<?php

namespace App\Support;

use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Telegram\Types\Message\MessageEntity;

/**
 * A message the bot RECEIVED, re-expressed as the HTML that would send it again unchanged.
 *
 * Telegram never hands a bot the markup a person typed. It hands over plain text plus a list of
 * entities — «bold from character 4 for 6», «custom emoji 5368… at character 0» — and `$message->text`
 * is only the first half of that. Reading just the text is how an admin's carefully formatted
 * broadcast arrives at every customer as a wall of unstyled words, and how a premium emoji they
 * placed in it turns into the bare fallback glyph.
 *
 * That matters most for the two «send this to everybody» flows. The admin composes in Telegram, with
 * Telegram's own formatting tools and their own premium emoji keyboard; this is what carries what
 * they saw into what gets sent.
 *
 * ── Offsets are UTF-16, and this is the entire difficulty ───────────────────────────────────
 *
 * Entity offsets count UTF-16 code units, not bytes and not characters. A single emoji is two of
 * them, and Persian text is three bytes per character — so slicing the UTF-8 string by the offsets
 * Telegram gives cuts entities in the middle of characters and produces mojibake. Everything below
 * works on a UTF-16LE copy and converts back per slice.
 */
final class MessageHtml
{
    /** The message's text or caption as Telegram-HTML, entities and all. */
    public static function of(?Message $message): string
    {
        if (! $message) {
            return '';
        }

        $text = $message->text ?? $message->caption ?? '';
        $entities = $message->entities ?? $message->caption_entities ?? [];

        return self::render((string) $text, is_array($entities) ? $entities : []);
    }

    /**
     * The text an admin typed, with the premium emoji they typed IN it — and nothing else changed.
     *
     * The narrow twin of of(). Editing a bot text or a button label is not re-sending a message: the
     * value is stored, interpolated with `{name}`, and sent later by code that owns its own
     * formatting, so promoting the whole thing to HTML would turn every `<` and `&` in the seller's
     * own wording into a markup decision — see the class docblock on PremiumEmoji for why that used
     * to break sends outright. Only `custom_emoji` entities become tags; the surrounding text is left
     * exactly as typed, UNESCAPED, because escapeAround() at the API boundary is what escapes it.
     *
     * This is what makes «just write the text and the emoji you want» true. Before it, a premium
     * emoji reached storage as its bare fallback glyph — the admin had to register the emoji under a
     * short name first and then type `:name:` instead of the emoji they were looking at.
     */
    public static function withPremiumEmoji(?Message $message, string $fallback): string
    {
        $text = (string) ($message?->text ?? $message?->caption ?? '');
        $entities = $message?->entities ?? $message?->caption_entities ?? [];

        if ($text === '' || $text !== $fallback || ! is_array($entities)) {
            return $fallback;   // not the message this text came from; leave it alone
        }

        $tags = [];
        foreach ($entities as $entity) {
            if (self::type($entity) !== 'custom_emoji') {
                continue;
            }
            $id = preg_replace('/\D+/', '', (string) self::field($entity, 'custom_emoji_id'));
            $offset = (int) self::field($entity, 'offset');
            $length = (int) self::field($entity, 'length');
            if ($id === '' || $length <= 0 || $offset < 0) {
                continue;
            }
            $tags[] = ['offset' => $offset, 'end' => $offset + $length, 'id' => $id];
        }

        if ($tags === []) {
            return $fallback;
        }

        usort($tags, fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);

        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $units = (int) (strlen($utf16) / 2);
        $out = '';
        $cursor = 0;

        foreach ($tags as $tag) {
            // Overlapping or out-of-range entities are skipped rather than trusted: they would splice
            // a tag into the middle of another one, and Telegram refuses nested tg-emoji outright.
            if ($tag['offset'] < $cursor || $tag['end'] > $units) {
                continue;
            }
            $out .= self::slice($utf16, $cursor, $tag['offset']);
            $out .= PremiumEmoji::tag($tag['id'], self::slice($utf16, $tag['offset'], $tag['end']));
            $cursor = $tag['end'];
        }

        return $out.self::slice($utf16, $cursor, $units);
    }

    /** True when re-sending this message needs HTML at all — plain text should stay plain. */
    public static function needsHtml(?Message $message): bool
    {
        $entities = $message?->entities ?? $message?->caption_entities ?? [];

        foreach (is_array($entities) ? $entities : [] as $entity) {
            if (isset(self::TAGS[self::type($entity)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Entity type => [open, close]. Anything absent is a type Telegram detects on its own
     * (a bare url, a @mention, a #hashtag) and re-detects when the text is sent again, so wrapping
     * it would only add markup that changes nothing.
     *
     * @var array<string, array{0:string,1:string}>
     */
    private const TAGS = [
        'bold' => ['<b>', '</b>'],
        'italic' => ['<i>', '</i>'],
        'underline' => ['<u>', '</u>'],
        'strikethrough' => ['<s>', '</s>'],
        'spoiler' => ['<tg-spoiler>', '</tg-spoiler>'],
        'code' => ['<code>', '</code>'],
        'pre' => ['<pre>', '</pre>'],
        'blockquote' => ['<blockquote>', '</blockquote>'],
        'expandable_blockquote' => ['<blockquote expandable>', '</blockquote>'],
        // The two that carry a value; the open tag is built per entity below.
        'text_link' => ['', '</a>'],
        'text_mention' => ['', '</a>'],
        'custom_emoji' => ['', '</tg-emoji>'],
    ];

    /** @param list<MessageEntity|array<string,mixed>> $entities */
    public static function render(string $text, array $entities): string
    {
        if ($text === '') {
            return '';
        }
        if ($entities === []) {
            return PremiumEmoji::escape($text);
        }

        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $length = (int) (strlen($utf16) / 2);

        // Outer entities first, so an italic inside a bold opens second and closes first.
        $usable = [];
        foreach ($entities as $entity) {
            $type = self::type($entity);
            if (! isset(self::TAGS[$type])) {
                continue;
            }
            $offset = (int) self::field($entity, 'offset');
            $len = (int) self::field($entity, 'length');
            if ($len <= 0 || $offset < 0 || $offset >= $length) {
                continue;
            }
            $usable[] = ['type' => $type, 'offset' => $offset, 'end' => min($length, $offset + $len), 'entity' => $entity];
        }
        if ($usable === []) {
            return PremiumEmoji::escape($text);
        }

        usort($usable, fn (array $a, array $b): int => $a['offset'] <=> $b['offset'] ?: $b['end'] <=> $a['end']);

        $opens = [];
        $closes = [];
        foreach ($usable as $depth => $e) {
            $opens[$e['offset']][] = [$depth, self::openTag($e['type'], $e['entity'])];
            $closes[$e['end']][] = [$depth, self::closeTag($e['type'], $e['entity'])];
        }

        $out = '';
        $cursor = 0;
        $points = array_unique([...array_keys($opens), ...array_keys($closes), $length]);
        sort($points);

        foreach ($points as $point) {
            if ($point > $cursor) {
                $out .= PremiumEmoji::escape(self::slice($utf16, $cursor, $point));
                $cursor = $point;
            }
            // Innermost first on the way out, outermost first on the way in.
            foreach (self::ordered($closes[$point] ?? [], descending: true) as $tag) {
                $out .= $tag;
            }
            foreach (self::ordered($opens[$point] ?? [], descending: false) as $tag) {
                $out .= $tag;
            }
        }

        if ($cursor < $length) {
            $out .= PremiumEmoji::escape(self::slice($utf16, $cursor, $length));
        }

        return $out;
    }

    /** @param list<array{0:int,1:string}> $tags @return list<string> */
    private static function ordered(array $tags, bool $descending): array
    {
        usort($tags, fn (array $a, array $b): int => $descending ? $b[0] <=> $a[0] : $a[0] <=> $b[0]);

        return array_map(fn (array $t): string => $t[1], $tags);
    }

    private static function openTag(string $type, MessageEntity|array $entity): string
    {
        return match ($type) {
            'text_link' => '<a href="'.htmlspecialchars((string) self::field($entity, 'url'), ENT_QUOTES, 'UTF-8').'">',
            'text_mention' => '<a href="tg://user?id='.(int) self::userId($entity).'">',
            'custom_emoji' => '<tg-emoji emoji-id="'.preg_replace('/\D+/', '', (string) self::field($entity, 'custom_emoji_id')).'">',
            'pre' => ($lang = (string) self::field($entity, 'language')) !== ''
                ? '<pre><code class="language-'.htmlspecialchars($lang, ENT_QUOTES, 'UTF-8').'">'
                : '<pre>',
            default => self::TAGS[$type][0],
        };
    }

    /**
     * The matching close, which for `pre` depends on what openTag() actually opened.
     *
     * A code block with a language opens TWO tags — `<pre><code class="language-…">` — and closing
     * only the `<pre>` leaves the `<code>` unmatched. Telegram does not tolerate that: it refuses
     * the whole send with «Can't find end tag corresponding to start tag "code"», so an admin who
     * pasted a ```python block into a broadcast got no preview and no delivery, with nothing on
     * screen naming the fenced block as the cause.
     */
    private static function closeTag(string $type, MessageEntity|array $entity): string
    {
        return $type === 'pre' && (string) self::field($entity, 'language') !== ''
            ? '</code></pre>'
            : self::TAGS[$type][1];
    }

    /**
     * Did Telegram actually KEEP a custom emoji in the message it sent back?
     *
     * The only honest answer to «may this bot use premium emoji», and it is not the same question as
     * «did the send succeed». Telegram accepts a `<tg-emoji>` tag from a bot that is not entitled to
     * one, answers 200, and quietly renders the fallback glyph with no entity behind it — so a probe
     * that only watches for a 400 proves nothing, and marks an ineligible shop capable.
     *
     * That mistake is expensive on BUTTONS specifically. A button carries no entities, so the emoji
     * travels in `icon_custom_emoji_id`, and lifting it there DELETES the glyph from the label. When
     * Telegram then ignores the icon — as it does for an ineligible bot — the button renders with
     * nothing at all where the seller put an emoji. No API error, nothing in the log: «اضافه کردن
     * اموجی پریمیوم، دکمه‌هاش نیست».
     */
    public static function keptCustomEmoji(?Message $message): bool
    {
        $entities = $message?->entities ?? $message?->caption_entities ?? [];

        if (! is_array($entities)) {
            return false;
        }

        foreach ($entities as $entity) {
            if (self::type($entity) === 'custom_emoji'
                && (string) self::field($entity, 'custom_emoji_id') !== '') {
                return true;
            }
        }

        return false;
    }

    private static function slice(string $utf16, int $from, int $to): string
    {
        return (string) mb_convert_encoding(substr($utf16, $from * 2, ($to - $from) * 2), 'UTF-8', 'UTF-16LE');
    }

    private static function type(MessageEntity|array $entity): string
    {
        $type = self::field($entity, 'type');

        return is_object($type) ? (string) ($type->value ?? '') : (string) $type;
    }

    private static function userId(MessageEntity|array $entity): int
    {
        $user = self::field($entity, 'user');

        return (int) (is_array($user) ? ($user['id'] ?? 0) : ($user?->id ?? 0));
    }

    private static function field(MessageEntity|array $entity, string $key): mixed
    {
        return is_array($entity) ? ($entity[$key] ?? null) : ($entity->{$key} ?? null);
    }
}
