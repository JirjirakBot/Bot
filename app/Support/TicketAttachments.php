<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\TicketMessage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Throwable;

/**
 * A photo or a file on a support ticket, in both directions — and, from the bot, a voice note, an
 * audio track, a video or a round video too.
 *
 * ── Where the bytes live ──────────────────────────────────────────────────────────────────────
 *
 * In Telegram. A customer's upload from the mini-app is delivered to the shop's support stream as a
 * photo or document — which is what the operator needs to see anyway — and the `file_id` that
 * delivery returns is what the message stores. An admin's photo arrives in the bot with a file_id
 * already. The bot can send either on by id, with no re-upload, and the mini-app reads them back
 * through {@see read()}.
 *
 * The one upload with no id is one the staff could not be sent at that moment (quiet hours hold the
 * stream, or every destination refused it). That file is kept on local disk instead, so nothing the
 * customer sent is lost, and the admin's «📎 پیوست‌ها» screen uploads it the first time it is opened.
 *
 * ── The bot token never leaves the server ─────────────────────────────────────────────────────
 *
 * Telegram's file URL has the token in its path. The mini-app is therefore given a signed link to
 * OUR endpoint, bound to the one customer and the one message; the endpoint re-checks ownership and
 * fetches the bytes itself. See MiniAppController::ticketFile().
 */
final class TicketAttachments
{
    /** 10 MB: a phone screenshot is under one, a log bundle or a PDF invoice under five. */
    public const MAX_KB = 10240;

    /**
     * What a customer may upload, judged from the CONTENT (Laravel's guessExtension reads the magic
     * bytes), never from the name the browser sends. An `.exe` renamed to `.pdf` guesses as what it is.
     */
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf', 'zip', 'txt'];

    /** Sent with sendPhoto; everything else — a GIF included, which sendPhoto would flatten — is a document. */
    private const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /** A customer's upload budget: ten files per ten minutes, per shop. */
    public const UPLOADS_PER_WINDOW = 10;

    public const WINDOW_SECONDS = 600;

    /** How long a signed attachment link stays good. Rounded to the hour so the URL is stable, and cacheable, within it. */
    private const LINK_HOURS = 6;

    /**
     * Why this upload is refused, in Persian — or null when it is fine.
     */
    public static function refusal(?UploadedFile $file): ?string
    {
        if (! $file || ! $file->isValid()) {
            return 'ارسال فایل ناموفق بود؛ دوباره تلاش کنید.';
        }
        if ((int) $file->getSize() > self::MAX_KB * 1024) {
            return 'حجم فایل حداکثر ۱۰ مگابایت است.';
        }
        if (! in_array(strtolower((string) $file->guessExtension()), self::EXTENSIONS, true)) {
            return 'این نوع فایل پشتیبانی نمی‌شود؛ عکس، PDF، ZIP یا TXT بفرستید.';
        }

        return null;
    }

    /** Has this customer spent their upload budget? */
    public static function throttled(Tenant $tenant, BotUser $user): bool
    {
        return RateLimiter::tooManyAttempts(self::budgetKey($tenant, $user), self::UPLOADS_PER_WINDOW);
    }

    private static function budgetKey(Tenant $tenant, BotUser $user): string
    {
        return "ticket-upload:{$tenant->id}:{$user->id}";
    }

    /**
     * Deliver a customer's upload to the support stream and describe it for Ticket::post().
     *
     * @return array{0: array<string, mixed>, 1: bool} the attachment columns, and whether any staff chat received it
     */
    public static function fromCustomer(Tenant $tenant, BotUser $user, UploadedFile $file, string $caption, ?InlineKeyboardMarkup $keyboard): array
    {
        self::spendBudget($tenant, $user);

        $ext = strtolower((string) $file->guessExtension());
        $mime = (string) $file->getMimeType();
        $name = self::cleanName((string) $file->getClientOriginalName(), $ext);
        $type = in_array($mime, self::PHOTO_MIMES, true) ? 'photo' : 'document';
        $local = (string) $file->getRealPath();

        $fileId = null;
        $reached = AdminNotifier::sendVia(
            $tenant,
            function (Nutgram $bot, int|string $chatId, ?int $thread) use (&$fileId, &$type, $local, $name, $caption, $keyboard) {
                $message = self::send($bot, $chatId, $thread, $type, $fileId ?? fn () => InputFile::make(fopen($local, 'rb'), $name), $caption, $keyboard);
                // A photo Telegram could not process goes out as a document — and is then a document.
                $type = $message?->photo ? 'photo' : ($message?->document ? 'document' : $type);
                $fileId ??= self::fileIdOf($message);

                return $message;
            },
            'tickets',
        );

        $columns = [
            'attachment_type' => $type,
            'attachment_file_id' => $fileId,
            'attachment_name' => $name,
            'attachment_mime' => mb_substr($mime, 0, 100),
            'attachment_size' => (int) $file->getSize(),
            // Kept only when there is no id to fetch it by: nobody on the staff side has it yet.
            'attachment_path' => $fileId === null
                ? $file->storeAs("ticket-attachments/{$tenant->id}", Str::random(32).'.'.$ext)
                : null,
        ];

        return [$columns, $reached > 0 && $fileId !== null];
    }

    /**
     * A photo, file, voice note, audio track, video or round video sent to the bot, as attachment
     * columns — an admin's reply or a customer's ticket message alike.
     *
     * The file stays in Telegram: what is kept is the file_id the bot can send on by, and the name,
     * type and size the thread and the mini-app need to describe it.
     *
     * @return array<string, mixed>|null null when the message carries none of them
     */
    public static function fromTelegram(?Message $message): ?array
    {
        if (! empty($message?->photo)) {
            $photos = $message->photo;
            $largest = end($photos);

            return [
                'attachment_type' => 'photo',
                'attachment_file_id' => (string) $largest->file_id,
                'attachment_name' => 'photo.jpg',
                'attachment_mime' => 'image/jpeg',
                'attachment_size' => (int) ($largest->file_size ?? 0),
            ];
        }

        $doc = $message?->document;
        if ($doc?->file_id) {
            return [
                'attachment_type' => 'document',
                'attachment_file_id' => (string) $doc->file_id,
                'attachment_name' => self::cleanName((string) ($doc->file_name ?? ''), ''),
                'attachment_mime' => mb_substr((string) ($doc->mime_type ?? 'application/octet-stream'), 0, 100),
                'attachment_size' => (int) ($doc->file_size ?? 0),
            ];
        }

        // A voice note has no name of its own; «voice.ogg» is what the mini-app offers to save it as,
        // and Telegram records every voice note as OGG/Opus.
        $voice = $message?->voice;
        if ($voice?->file_id) {
            return [
                'attachment_type' => 'voice',
                'attachment_file_id' => (string) $voice->file_id,
                'attachment_name' => 'voice.ogg',
                'attachment_mime' => mb_substr((string) ($voice->mime_type ?: 'audio/ogg'), 0, 100),
                'attachment_size' => (int) ($voice->file_size ?? 0),
            ];
        }

        $audio = $message?->audio;
        if ($audio?->file_id) {
            return [
                'attachment_type' => 'audio',
                'attachment_file_id' => (string) $audio->file_id,
                'attachment_name' => self::cleanName((string) ($audio->file_name ?: $audio->title ?: ''), 'mp3'),
                'attachment_mime' => mb_substr((string) ($audio->mime_type ?: 'audio/mpeg'), 0, 100),
                'attachment_size' => (int) ($audio->file_size ?? 0),
            ];
        }

        $video = $message?->video;
        if ($video?->file_id) {
            return [
                'attachment_type' => 'video',
                'attachment_file_id' => (string) $video->file_id,
                'attachment_name' => self::cleanName((string) ($video->file_name ?? ''), 'mp4'),
                'attachment_mime' => mb_substr((string) ($video->mime_type ?: 'video/mp4'), 0, 100),
                'attachment_size' => (int) ($video->file_size ?? 0),
            ];
        }

        // A round video carries no mime type in the Bot API; Telegram always records it as MP4.
        $note = $message?->video_note;
        if ($note?->file_id) {
            return [
                'attachment_type' => 'video_note',
                'attachment_file_id' => (string) $note->file_id,
                'attachment_name' => 'video_note.mp4',
                'attachment_mime' => 'video/mp4',
                'attachment_size' => (int) ($note->file_size ?? 0),
            ];
        }

        return null;
    }

    /**
     * Files a customer may send as a DOCUMENT in the bot, judged by name and declared type.
     *
     * Wider than the mini-app's EXTENSIONS on purpose: Telegram hands over a phone's screen recording
     * or a voice memo as a document as readily as a photo, and refusing those would push the customer
     * to describe in words what they were trying to show. Nothing here is ever executed or rendered
     * on our origin — the proxy serves anything that is not a plain image, audio or video as bytes to
     * download — so the list keeps out what has no business in a support thread (installers,
     * scripts, archives of unknown kind) rather than guarding the server.
     */
    public const BOT_DOCUMENT_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'pdf', 'zip', 'txt', 'log',
        'mp4', 'mov', 'mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav',
    ];

    /** Telegram's getFile stops at 20 MB: a bigger file could be relayed but never shown in the mini-app. */
    public const ADMIN_MAX_BYTES = 20 * 1024 * 1024;

    /**
     * Why a customer's file sent to the BOT is refused, in Persian — or null when it is fine.
     *
     * The same 10 MB ceiling as a mini-app upload, so a customer is never told two different limits
     * for the same ticket.
     *
     * @param  array<string, mixed>  $attachment  from fromTelegram()
     */
    public static function botRefusal(array $attachment): ?string
    {
        if ((int) ($attachment['attachment_size'] ?? 0) > self::MAX_KB * 1024) {
            return 'حجم فایل حداکثر ۱۰ مگابایت است. فایل کوچک‌تری بفرستید یا مشکل را بنویسید.';
        }
        if (($attachment['attachment_type'] ?? null) === 'document') {
            $name = (string) ($attachment['attachment_name'] ?? '');
            $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
            if (! in_array($ext, self::BOT_DOCUMENT_EXTENSIONS, true)) {
                return 'این نوع فایل پشتیبانی نمی‌شود؛ عکس، ویدیو، پیام صوتی، PDF، ZIP یا TXT بفرستید.';
            }
        }

        return null;
    }

    /** Spend one unit of this customer's upload budget — the bot and the mini-app share it. */
    public static function spendBudget(Tenant $tenant, BotUser $user): void
    {
        RateLimiter::hit(self::budgetKey($tenant, $user), self::WINDOW_SECONDS);
    }

    // ── Albums ──────────────────────────────────────────────────────────────────────────────────
    //
    // Telegram delivers an album as one message per item, each its own webhook, arriving together.
    // The first item answers the armed ticket step and disarms it, so without this the second photo
    // of «here are three screenshots» found no step at all and was filed as a card receipt. The
    // ticket the first item went to is remembered against the album's id for a couple of minutes,
    // and items are taken one at a time per album (a lock), so the second never races the first into
    // a ticket of its own.

    private const ALBUM_SECONDS = 120;

    /**
     * The ticket an earlier item of this album was filed on, or null — and 0 when the album's first
     * item was answered WITHOUT a ticket (an expired step, a closed ticket): the rest is covered by
     * that one answer and must not wander off to the receipt queue one photo at a time.
     *
     * `$side` keeps an admin's reply album apart from a customer's message album: one person can be
     * both, and an album filed as a staff reply must never continue as a customer message.
     */
    public static function albumTicket(Tenant $tenant, BotUser $user, ?string $groupId, string $side = 'user'): ?int
    {
        if ($groupId === null || $groupId === '') {
            return null;
        }
        $id = Cache::get(self::albumKey($tenant, $user, $groupId).":{$side}");

        return is_numeric($id) ? (int) $id : null;
    }

    public static function rememberAlbum(Tenant $tenant, BotUser $user, ?string $groupId, int $ticketId, string $side = 'user'): void
    {
        if ($groupId !== null && $groupId !== '') {
            Cache::put(self::albumKey($tenant, $user, $groupId).":{$side}", $ticketId, self::ALBUM_SECONDS);
        }
    }

    /**
     * Run `$work` with the album's items taken one at a time; immediately when it is no album.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function oneAlbumItemAtATime(Tenant $tenant, BotUser $user, ?string $groupId, callable $work): mixed
    {
        if ($groupId === null || $groupId === '') {
            return $work();
        }

        try {
            return Cache::lock(self::albumKey($tenant, $user, $groupId).':lock', 15)->block(10, $work);
        } catch (LockTimeoutException) {
            // Better a second ticket than a lost file.
            return $work();
        }
    }

    private static function albumKey(Tenant $tenant, BotUser $user, string $groupId): string
    {
        return "ticket-album:{$tenant->id}:{$user->id}:".substr(preg_replace('/[^A-Za-z0-9_-]/', '', $groupId) ?? '', 0, 40);
    }

    /**
     * Send a ticket message's attachment to the support stream, the way its text alert would go.
     *
     * For a file the bot already holds by id — a customer's photo or voice note from the bot. The
     * caption is the alert itself (who, which ticket, what they wrote), so no second text ping follows.
     *
     * @return int chats reached; 0 when quiet hours hold the stream or nobody took it
     */
    public static function announce(Tenant $tenant, TicketMessage $message, string $caption, ?InlineKeyboardMarkup $keyboard, string $stream = 'tickets'): int
    {
        if (! $message->attachment_file_id) {
            return 0;
        }

        return AdminNotifier::sendVia(
            $tenant,
            fn (Nutgram $bot, int|string $chatId, ?int $thread) => self::send($bot, $chatId, $thread, (string) $message->attachment_type, (string) $message->attachment_file_id, $caption, $keyboard),
            $stream,
        );
    }

    /**
     * Send a message's attachment to one chat — the customer's, or an admin's who asked to see it.
     *
     * A locally-kept upload is uploaded here and its new file_id written back (and the disk copy
     * removed), so it is uploaded once.
     */
    public static function deliver(Nutgram $bot, int|string $chatId, TicketMessage $message, string $caption, ?InlineKeyboardMarkup $keyboard = null): ?Message
    {
        $source = $message->attachment_file_id
            ?? fn () => InputFile::make(fopen(Storage::path((string) $message->attachment_path), 'rb'), (string) ($message->attachment_name ?: 'file'));

        $sent = self::send($bot, $chatId, null, (string) $message->attachment_type, $source, $caption, $keyboard);

        if ($message->attachment_file_id === null && ($id = self::fileIdOf($sent)) !== null) {
            // It lives in Telegram now, by id; the disk copy existed only because nobody had it yet.
            $path = $message->attachment_path;
            $message->update(['attachment_file_id' => $id, 'attachment_path' => null]);
            if ($path) {
                Storage::delete($path);
            }
        }

        return $sent;
    }

    /**
     * The attachment's bytes, for the mini-app proxy. The Telegram URL — token and all — stays here.
     *
     * @return array{0: string, 1: string}|null [bytes, mime]
     */
    public static function read(Tenant $tenant, TicketMessage $message): ?array
    {
        $mime = (string) ($message->attachment_mime ?: 'application/octet-stream');

        if ($message->attachment_path && Storage::exists($message->attachment_path)) {
            return [(string) Storage::get($message->attachment_path), $mime];
        }
        if (! $message->attachment_file_id || ! $tenant->bot_token) {
            return null;
        }

        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return null;
        }

        try {
            $url = $bot->getFile((string) $message->attachment_file_id)?->url();
            if (! $url) {
                return null;
            }
            $response = Http::timeout(20)->get($url);

            return $response->successful() ? [$response->body(), $mime] : null;
        } catch (Throwable $e) {
            report(self::withoutToken($e));

            return null;
        }
    }

    /**
     * The failure, safe to log. Both URLs read() touches carry the bot token in their path
     * (…/bot<token>/getFile, …/file/bot<token>/…) and a transport error quotes the URL it failed on,
     * so the original is not reported at all — its chain would print the token regardless.
     */
    private static function withoutToken(Throwable $e): \RuntimeException
    {
        return new \RuntimeException('Ticket attachment download failed: '.get_class($e).': '.SecretScrubber::scrub($e->getMessage()), (int) $e->getCode());
    }

    /**
     * A signed link to one attachment, for one customer. The link is the credential, so it is bound
     * to the user as well as the message and expires; the endpoint re-checks ownership regardless.
     */
    public static function url(Tenant $tenant, BotUser $user, TicketMessage $message): string
    {
        return URL::temporarySignedRoute(
            'miniapp.ticketFile',
            now()->addHours(self::LINK_HOURS)->startOfHour(),
            ['slug' => $tenant->slug, 'message' => $message->id, 'u' => $user->id],
            absolute: false,
        );
    }

    /**
     * An attachment a staff member of the mini app uploads with a reply, as columns for Ticket::post().
     *
     * Kept on disk with no file_id: TicketDesk::reply() hands it to TicketAttachments::deliver(), which
     * uploads it to the customer once, stores the id Telegram gives back and removes the disk copy —
     * the same road a customer's upload takes when no staff chat received it. The caller has already
     * judged the file with refusal().
     *
     * @return array<string, mixed>
     */
    public static function fromStaffUpload(Tenant $tenant, UploadedFile $file): array
    {
        $ext = strtolower((string) $file->guessExtension());
        $mime = (string) $file->getMimeType();

        return [
            'attachment_type' => in_array($mime, self::PHOTO_MIMES, true) ? 'photo' : 'document',
            'attachment_file_id' => null,
            'attachment_name' => self::cleanName((string) $file->getClientOriginalName(), $ext),
            'attachment_mime' => mb_substr($mime, 0, 100),
            'attachment_size' => (int) $file->getSize(),
            'attachment_path' => $file->storeAs("ticket-attachments/{$tenant->id}", Str::random(32).'.'.$ext),
        ];
    }

    /**
     * A signed link to one attachment, for one STAFF member of the mini app.
     *
     * The customer-side link is bound to the customer who owns the ticket; this one is bound to the
     * admin who opened it, and its route re-checks that they are still an admin with the `tickets`
     * scope — so a link outlives neither an admin being removed nor their scope being narrowed.
     */
    public static function staffUrl(Tenant $tenant, BotUser $staff, TicketMessage $message): string
    {
        return URL::temporarySignedRoute(
            'miniapp.staffTicketFile',
            now()->addHours(self::LINK_HOURS)->startOfHour(),
            ['slug' => $tenant->slug, 'message' => $message->id, 'u' => $staff->id],
            absolute: false,
        );
    }

    /** The staff view of an attachment, or null for a plain message. Same shape as payload(). */
    public static function staffPayload(Tenant $tenant, BotUser $staff, TicketMessage $message): ?array
    {
        $payload = self::payload($tenant, $staff, $message);

        return $payload === null ? null : array_merge($payload, ['url' => self::staffUrl($tenant, $staff, $message)]);
    }

    /** The mini-app's view of an attachment, or null for a plain message. */
    public static function payload(Tenant $tenant, BotUser $user, TicketMessage $message): ?array
    {
        if (! $message->hasAttachment()) {
            return null;
        }

        return [
            'image' => $message->isImage(),
            // «audio» / «video» when the browser can play it in place — a voice note above all, which
            // a customer should be able to hear without downloading anything. The link still works
            // as a download for a webview that cannot play the format (iOS and OGG/Opus).
            'media' => $message->playableAs(),
            'kind' => (string) $message->attachment_type,
            'name' => (string) ($message->attachment_name ?: 'فایل'),
            'size' => (int) ($message->attachment_size ?? 0),
            'url' => self::url($tenant, $user, $message),
        ];
    }

    /**
     * sendPhoto, falling back to sendDocument when Telegram refuses the picture itself.
     *
     * `$source` is a file_id, or a factory for a fresh upload — a stream is spent by the first
     * attempt, so the fallback needs a new one.
     *
     * @param  string|callable(): InputFile  $source
     */
    private static function send(Nutgram $bot, int|string $chatId, ?int $thread, string $type, string|callable $source, string $caption, ?InlineKeyboardMarkup $keyboard): ?Message
    {
        $caption = self::caption($caption);
        $input = fn () => is_string($source) ? $source : $source();

        // Voice, audio and video are only ever held by file_id (they arrive through the bot, never as
        // a mini-app upload), and a file_id is bound to its kind — a voice note's id is refused by
        // sendDocument — so each goes out by its own method, with no fallback to try.
        switch ($type) {
            case 'voice':
                return $bot->sendVoice(voice: $input(), chat_id: $chatId, message_thread_id: $thread, caption: $caption, reply_markup: $keyboard);
            case 'audio':
                return $bot->sendAudio(audio: $input(), chat_id: $chatId, message_thread_id: $thread, caption: $caption, reply_markup: $keyboard);
            case 'video':
                return $bot->sendVideo(video: $input(), chat_id: $chatId, message_thread_id: $thread, caption: $caption, reply_markup: $keyboard);
            case 'video_note':
                // A round video cannot carry a caption at all, so the words — the ticket header, whose
                // reply this is — go first as their own message, and the video follows with the buttons.
                if (trim($caption) !== '') {
                    $bot->sendMessage(text: $caption, chat_id: $chatId, message_thread_id: $thread);
                }

                return $bot->sendVideoNote(video_note: $input(), chat_id: $chatId, message_thread_id: $thread, reply_markup: $keyboard);
        }

        if ($type === 'photo') {
            try {
                return $bot->sendPhoto(photo: $input(), chat_id: $chatId, message_thread_id: $thread, caption: $caption, reply_markup: $keyboard);
            } catch (TelegramException $e) {
                // IMAGE_PROCESS_FAILED and friends: Telegram refuses the picture, not the chat, so the
                // same bytes go through as a file. Anything else is about the chat and propagates.
                if ($e->getCode() !== 400 || is_string($source)) {
                    throw $e;
                }
            }
        }

        return $bot->sendDocument(document: $input(), chat_id: $chatId, message_thread_id: $thread, caption: $caption, reply_markup: $keyboard);
    }

    /** Telegram's caption limit — in UTF-16 code units, which is how Telegram counts it. */
    public const CAPTION_UNITS = 1024;

    /**
     * A caption Telegram will accept: `$text` cut to fit, `$keep` always whole at the end.
     *
     * Counted in UTF-16 units, not characters: an emoji is two units, so a caption cut at a thousand
     * characters could still be two thousand units long and refused outright. `$keep` is what must
     * survive the cut — «✏️ ویرایش شد» on a corrected reply, which would otherwise be the first thing lost.
     */
    public static function caption(string $text, string $keep = ''): string
    {
        $units = fn (string $s): int => intdiv(strlen((string) mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
        if ($units($text.$keep) <= self::CAPTION_UNITS) {
            return $text.$keep;
        }

        $room = self::CAPTION_UNITS - $units($keep) - 1; // one unit for the «…»
        $out = '';
        $used = 0;
        foreach (mb_str_split($text) as $char) {
            $width = $units($char);
            if ($used + $width > $room) {
                break;
            }
            $out .= $char;
            $used += $width;
        }

        return rtrim($out).'…'.$keep;
    }

    private static function fileIdOf(?Message $message): ?string
    {
        if (! empty($message?->photo)) {
            $photos = $message->photo;

            return (string) end($photos)->file_id ?: null;
        }

        foreach (['document', 'voice', 'audio', 'video', 'video_note'] as $kind) {
            if ($message?->{$kind}?->file_id) {
                return (string) $message->{$kind}->file_id;
            }
        }

        return null;
    }

    /** A file name safe to show and to send: no path, no control characters, a sane length. */
    private static function cleanName(string $name, string $ext): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename($name)) ?? '');
        if ($name === '') {
            $name = 'file'.($ext !== '' ? '.'.$ext : '');
        }

        return mb_substr($name, -120);
    }
}
