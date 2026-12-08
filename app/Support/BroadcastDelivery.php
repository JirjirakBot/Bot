<?php

namespace App\Support;

use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Telegram\Types\Message\MessageId;

/**
 * One composed broadcast, delivered to ONE chat — the single definition of «what a recipient gets».
 *
 * This exists because there were three of them. The fan-out job built the message per recipient, the
 * admin's preview built it again for the admin, and the mass-forward flow built a third variant with
 * copyMessage. They were meant to be identical and they were not: whichever one the admin was looking
 * at was the one that did not carry the other's keyboard or parse mode, so «تأیید» approved a message
 * that differed from the one that shipped — the exact failure the preview step exists to prevent.
 *
 * So the shape of a delivery is described once, here, and BOTH the preview/test send and
 * BroadcastMessageJob hand it the chat id. A test message is not a re-implementation of the send; it
 * is the send, aimed at the admin. Anything added to a broadcast in future (another keyboard row, a
 * different media type) lands in one method and is therefore in the preview by construction.
 */
final class BroadcastDelivery
{
    private ?InlineKeyboardMarkup $keyboard = null;

    private bool $keyboardBuilt = false;

    public function __construct(
        public readonly string $message = '',
        public readonly ?string $parseMode = null,
        public readonly ?string $photo = null,
        public readonly bool $noPreview = false,
        public readonly ?array $button = null,
        public readonly ?string $copyText = null,
        // A mass forward: every recipient gets this message rather than composed text.
        public readonly ?int $copyFromChatId = null,
        public readonly ?int $copyMessageId = null,
        // A real forward («Forwarded from …») rather than a copy that reads as the bot's own words.
        public readonly bool $forward = false,
        // The bot's username, set when this is going somewhere OTHER than a private chat — a channel
        // post. It turns a menu button into a `t.me/<bot>?start=…` deep link, because a callback
        // button is dead in the hands of a channel follower the bot has never spoken to.
        public readonly ?string $deepLinkBot = null,
        // Going to a CHANNEL (or showing an admin what a channel will get): Telegram's custom-emoji
        // rule is different there, and only the caller knows — see PremiumEmoji::inChannels().
        public readonly bool $channel = false,
        // What the file in `$photo` is — see MEDIA. Null (every draft, job and row from before videos)
        // is a photo.
        public readonly ?string $mediaType = null,
    ) {}

    /**
     * The files a broadcast can carry, each with what the admin is told it has.
     *
     * One file handle (`$photo`, kept under that name because queued jobs and stored rows carry it
     * there) and the Telegram method that sends it. A round video message takes no caption at all —
     * Telegram has no field for one — so it travels with its buttons and nothing else.
     */
    public const MEDIA = [
        'photo' => '🖼 دارای عکس',
        'video' => '🎬 دارای ویدیو',
        'animation' => '🎞 دارای گیف',
        'video_note' => '⏺ ویدیو مسیج (دایره‌ای، بدون متن)',
    ];

    /** A stored media type, read safely: anything unknown — or nothing — is the photo it always was. */
    public static function mediaType(?string $type): string
    {
        return isset(self::MEDIA[(string) $type]) ? (string) $type : 'photo';
    }

    /** «🎬 دارای ویدیو» for a draft or row that carries a file, '' for plain text. */
    public static function mediaLabel(?string $file, ?string $type): string
    {
        return trim((string) $file) === '' ? '' : self::MEDIA[self::mediaType($type)];
    }

    /**
     * The admin's composed draft — meta['pending_broadcast'] or meta['pending_post'].
     *
     * Both screens compose the same thing (text or photo, formatting, rows of buttons, link previews); all
     * that differs is who receives it, which is the caller's business and not the message's.
     */
    public static function fromPending(array $p, ?string $deepLinkBot = null, bool $channel = false): self
    {
        return new self(
            message: (string) ($p['message'] ?? ''),
            parseMode: $p['parse_mode'] ?? null,
            photo: $p['photo'] ?? null,
            noPreview: (bool) ($p['no_preview'] ?? false),
            button: BroadcastButton::forStorage($p['button'] ?? null),
            copyText: $p['copy_text'] ?? null,
            deepLinkBot: $deepLinkBot,
            channel: $channel,
            mediaType: $p['media_type'] ?? null,
        );
    }

    /** The captured message of a mass forward — meta['pending_forward']. */
    public static function fromForward(array $p, bool $keepSource = false): self
    {
        return new self(
            copyFromChatId: isset($p['chat_id']) ? (int) $p['chat_id'] : null,
            copyMessageId: isset($p['message_id']) ? (int) $p['message_id'] : null,
            forward: $keepSource,
        );
    }

    private function isCopy(): bool
    {
        return $this->copyFromChatId !== null && $this->copyMessageId !== null;
    }

    /**
     * The recipient's keyboard: the campaign code to copy and the seller's «دکمه خرید»,
     * on one markup. Two separate markups meant the last one built silently replaced the other.
     *
     * Built once per instance — a chunk of 100 recipients would otherwise rebuild it 100 times.
     */
    public function keyboard(): ?InlineKeyboardMarkup
    {
        if ($this->keyboardBuilt) {
            return $this->keyboard;
        }
        $this->keyboardBuilt = true;

        // A real forward reproduces the original message and cannot be given a keyboard at all.
        if ($this->forward) {
            return $this->keyboard = null;
        }

        $kb = InlineKeyboardMarkup::make();
        if ($this->copyText !== null && ($btn = CopyButton::code($this->copyText)) !== null) {
            $kb->addRow($btn);
        }
        // Row by row, exactly as composed. `$button` may still be the single-button shape of a job
        // queued before the list existed; keyboardRows() reads that as a list of one.
        foreach (BroadcastButton::keyboardRows($this->button, $this->deepLinkBot) as $row) {
            $kb->addRow(...$row);
        }

        return $this->keyboard = CopyButton::isEmpty($kb) ? null : $kb;
    }

    /** Is there anything to deliver at all? A draft with neither text nor photo is not sendable. */
    /** A composed text or caption that names {name}, {wallet}… — filled per recipient. */
    public function personalised(): bool
    {
        return ! $this->isCopy() && BroadcastVariables::present($this->message);
    }

    public function isEmpty(): bool
    {
        return ! $this->isCopy() && $this->message === '' && $this->photo === null;
    }

    /**
     * Deliver to one chat. Throws whatever Telegram throws — the caller decides what a failure means
     * (TelegramSender tells a 429 apart from a customer who blocked the bot; a preview just reports).
     *
     * The return type has to admit MessageId, because `copyMessage` does not return a Message —
     * Telegram answers it with a bare message id, and a mass forward goes down that branch for every
     * single recipient. Declared as `?Message`, this method delivered the copy and THEN threw a
     * TypeError on the way out, which TelegramSender counts as `failed`: a 5 188-recipient forward
     * reported «ارسال موفق: ۰ · ناموفق: ۲۳۶۲» to the seller while all 2 362 reachable customers had
     * in fact received it. Both callers only ever read `->message_id`, which MessageId carries.
     */
    /**
     * @param  callable(string): string|null  $personalise  fills the per-recipient variables in a
     *                                                      composed message (BroadcastVariables)
     */
    /**
     * @param  bool|null  $channel  overrides the delivery's own `channel` for this one chat — a post
     *                              «to the channels» can land in a group, where the rule differs
     */
    public function to(Nutgram $bot, int|string $chatId, ?callable $personalise = null, ?bool $channel = null): Message|MessageId|null
    {
        return ($channel ?? $this->channel)
            ? PremiumEmoji::inChannel(fn () => $this->send($bot, $chatId, $personalise))
            : $this->send($bot, $chatId, $personalise);
    }

    private function send(Nutgram $bot, int|string $chatId, ?callable $personalise): Message|MessageId|null
    {
        $message = ($personalise !== null && ! $this->isCopy()) ? $personalise($this->message) : $this->message;
        if ($this->isCopy()) {
            return $this->forward
                ? $bot->forwardMessage(chat_id: $chatId, from_chat_id: $this->copyFromChatId, message_id: $this->copyMessageId)
                : $bot->copyMessage(chat_id: $chatId, from_chat_id: $this->copyFromChatId, message_id: $this->copyMessageId, reply_markup: $this->keyboard());
        }

        if ($this->photo !== null) {
            $caption = $message !== '' ? $message : null;
            $parseMode = $this->parseMode;

            return match (self::mediaType($this->mediaType)) {
                'video' => $bot->sendVideo(
                    video: $this->photo,
                    chat_id: $chatId,
                    caption: $caption,
                    parse_mode: $parseMode,
                    supports_streaming: true,
                    reply_markup: $this->keyboard(),
                ),
                'animation' => $bot->sendAnimation(
                    animation: $this->photo,
                    chat_id: $chatId,
                    caption: $caption,
                    parse_mode: $parseMode,
                    reply_markup: $this->keyboard(),
                ),
                'video_note' => $bot->sendVideoNote(
                    video_note: $this->photo,
                    chat_id: $chatId,
                    reply_markup: $this->keyboard(),
                ),
                default => $bot->sendPhoto(
                    photo: $this->photo,
                    chat_id: $chatId,
                    caption: $caption,
                    parse_mode: $parseMode,
                    reply_markup: $this->keyboard(),
                ),
            };
        }

        if ($message === '') {
            return null;
        }

        return $bot->sendMessage(
            text: $message,
            chat_id: $chatId,
            parse_mode: $this->parseMode,
            disable_web_page_preview: $this->noPreview ?: null,
            reply_markup: $this->keyboard(),
        );
    }
}
