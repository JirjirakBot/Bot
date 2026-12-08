<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Support\BroadcastDelivery;
use App\Support\PremiumEmoji;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use Throwable;

/**
 * Publishes one composed post to a shop's channels (پست در کانال).
 *
 * Deliberately not BroadcastMessageJob. That job's whole shape — chunking, a per-tenant mutex, a
 * rate gate, marking recipients unreachable — is about tens of thousands of private chats. A shop
 * has a handful of channels, and the interesting part is the opposite one: WHICH of them accepted
 * the post. A channel that refuses (the bot was demoted, «Post Messages» was taken away, the channel
 * was deleted) is not one lost recipient among thousands, it is one of the three places the campaign
 * was supposed to appear — so every target is reported by name.
 *
 * A queue rather than the webhook, all the same: pinning is a second call per channel, Telegram can
 * be slow, and a webhook that does not return in time is RETRIED — which would post the campaign to
 * every channel twice.
 */
class ChannelPostJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * One attempt.
     *
     * A retry cannot know which channels it already posted to, so a partial failure would be
     * repaired by posting the campaign a second time in the channels that DID accept it. Every
     * failure is named in the admin's report instead, where re-sending is a decision rather than an
     * accident.
     */
    public int $tries = 1;

    public int $timeout = 300;

    /**
     * @param  list<array{id:int|string, title:string}>  $targets
     */
    /**
     * Names this dispatch for the once-only claims in handle(). Generated here, so it is serialised with
     * the job: a redelivery of THIS job carries the same id and finds its targets already claimed. Null
     * only on a job queued before the claims existed, which then runs as it always did.
     */
    public ?string $dispatchId = null;

    public function __construct(
        public int $tenantId,
        public array $targets,
        public string $message,
        public ?string $parseMode = null,
        public ?string $photo = null,
        public bool $noPreview = false,
        // The buttons under the post: a list (the composer's shape) or, from a job or schedule
        // written before the list, one button's own array. BroadcastDelivery reads either.
        public ?array $button = null,
        public bool $pin = false,
        public ?int $adminChatId = null,
        // The scheduled_broadcasts row this post came from, when it came from one — kept with the
        // message id so the post's numbers can be tied back to the schedule (last, so a job queued
        // before this parameter existed still unserializes).
        public ?int $scheduledBroadcastId = null,
    ) {
        $this->dispatchId = (string) Str::uuid();
        $this->onQueue('bulk');
    }

    public function failed(Throwable $e): void
    {
        $tenant = Tenant::find($this->tenantId);
        if ($tenant && $this->adminChatId) {
            TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
                text: "⚠️ ارسال پست به کانال‌ها انجام نشد.\n━━━━━━━━━━━━━━\n"
                    .'به‌دلیل یک خطای فنی این ارسال کامل نشد. لطفاً پست را دوباره بسازید و ارسال کنید.',
                chat_id: $this->adminChatId,
            ));
        }
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        // A post queued (or scheduled) before the shop — or its parent seller — was suspended must
        // not go out in a dead shop's name after it.
        if (! $tenant?->bot_token || ! $tenant->isOperational()) {
            return;
        }

        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            // The admin was already told «انتشار آغاز شد», but there is no way left to tell them
            // otherwise: with the token and the shop already checked above, a missing bot means the
            // bot could not be BUILT, and the admin report goes through that same bot. So it goes to
            // the log, where a post that never left is at least on record.
            report(new \RuntimeException("channel post for tenant {$tenant->id} not sent: the shop's bot could not be built"));

            return;
        }

        // Which targets are really channels. A notification chat in the picker is often a forum
        // SUPERGROUP, where an owner-Premium bot may send premium emoji; stripping them there too
        // took away emoji Telegram would have shown. Asked only when the answer changes anything:
        // a shop with premium emoji off, or declared able to send them in channels, sends the same
        // bytes either way.
        $askType = PremiumEmoji::enabled($tenant) && ! PremiumEmoji::inChannels($tenant);

        // The bot's username travels with the delivery so a menu button becomes a deep link: inside a
        // channel there is nobody for a callback button to answer.
        $delivery = new BroadcastDelivery(
            message: $this->message,
            parseMode: $this->parseMode,
            photo: $this->photo,
            noPreview: $this->noPreview,
            button: $this->button,
            deepLinkBot: $tenant->bot_username,
            channel: true,
        );

        $lines = [];
        $posted = 0;

        foreach ($this->targets as $target) {
            $title = (string) ($target['title'] ?? $target['id']);

            // One claim per channel for the whole attempt — account route AND the bot fallback. A redelivered
            // job, or the same channel listed twice, finds it taken and sends nothing: a post that may already
            // be public is never published a second time.
            if ($this->dispatchId !== null && ! Cache::add("chanpost:claim:{$this->dispatchId}:{$target['id']}", true, now()->addDay())) {
                $lines[] = "⏭ {$title} — این ارسال قبلاً انجام شده بود؛ دوباره فرستاده نشد";

                continue;
            }

            try {
                $chatId = is_numeric($target['id']) ? (int) $target['id'] : (string) $target['id'];
                $message = $delivery->to($bot, $chatId, channel: $askType ? $this->isChannel($bot, $chatId) : null);
                // to() sends nothing for a post with neither text nor photo; counting that as
                // «✅» told the seller a campaign went out that no follower ever saw.
                if ($message === null) {
                    $lines[] = "❌ {$title} — پست خالی بود (نه متن داشت نه عکس)";

                    continue;
                }
                $posted++;
                $lines[] = "✅ {$title}".self::link($target['id'], $message?->message_id);
                $this->pinPost($bot, $target, $message?->message_id ? (int) $message->message_id : null, $lines);
            } catch (Throwable $e) {
                report($e);
                // The reason, in the shop's own words. «ارسال نشد» sends a seller to support; «ربات
                // در این کانال ادمین نیست» is something they can fix in twenty seconds.
                $lines[] = "❌ {$title} — ".self::reason($e);
            }
        }

        if (! $this->adminChatId) {
            return;
        }

        $count = count($this->targets);
        TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
            text: "📮 نتیجهٔ ارسال پست\n━━━━━━━━━━━━━━\n"
                ."📡 کانال‌ها: {$posted} از {$count}\n\n"
                .implode("\n", $lines),
            chat_id: $this->adminChatId,
        ));
    }

    /**
     * Pin what was just posted: the bot pins by message id, which is the channel's own id for
     * the post whoever sent it. A failure is a note, not a failed post.
     *
     * @param  array{id:int|string}  $target
     * @param  list<string>  $lines
     */
    private function pinPost(Nutgram $bot, array $target, ?int $messageId, array &$lines): void
    {
        if (! $this->pin || ! $messageId) {
            return;
        }
        try {
            $bot->pinChatMessage(chat_id: $target['id'], message_id: $messageId, disable_notification: true);
        } catch (Throwable) {
            // Posted but not pinned — worth saying, not worth calling a failure.
            $lines[] = '   ⚠️ سنجاق نشد (دسترسی «Pin Messages» را بدهید)';
        }
    }

    /** Unknown counts as a channel: plain emoji where premium was allowed beats an empty button. */
    private function isChannel(Nutgram $bot, int|string $chatId): bool
    {
        try {
            $type = $bot->getChat(chat_id: $chatId)?->type;
        } catch (Throwable) {
            return true;
        }

        $type = $type instanceof ChatType ? $type->value : (string) $type;

        return ! in_array($type, [ChatType::SUPERGROUP->value, ChatType::GROUP->value], true);
    }

    /**
     * A t.me link to the published post.
     *
     * Channels are connected by their numeric id (-100…), never by a public username — so the old
     * «only for channels with a username» rule gave no link for any channel this screen ever
     * connected. `t.me/c/<id>/<post>`
     * opens the post for anyone in the channel, public or private, which includes the admin reading
     * this report.
     */
    public static function link(int|string $chatId, ?int $messageId): string
    {
        if (! $messageId) {
            return '';
        }
        if (is_string($chatId) && str_starts_with($chatId, '@')) {
            return ' — https://t.me/'.ltrim($chatId, '@').'/'.$messageId;
        }
        $id = (string) $chatId;
        if (str_starts_with($id, '-100') && ctype_digit(substr($id, 4))) {
            return ' — https://t.me/c/'.substr($id, 4).'/'.$messageId;
        }

        return '';
    }

    /** What a seller can do about it, chosen from what Telegram actually said. */
    public static function reason(Throwable $e): string
    {
        $m = mb_strtolower($e->getMessage());

        return match (true) {
            str_contains($m, 'not enough rights'), str_contains($m, 'need administrator'),
            str_contains($m, 'have no rights to send') => 'ربات باید ادمین کانال باشد و اجازهٔ «ارسال پیام» داشته باشد',
            str_contains($m, 'chat not found') => 'کانال پیدا نشد؛ ممکن است حذف شده یا آیدی آن تغییر کرده باشد',
            str_contains($m, 'kicked'), str_contains($m, 'bot was blocked'),
            str_contains($m, 'not a member') => 'ربات از کانال حذف شده است',
            str_contains($m, 'button_url_invalid') => 'لینک یکی از دکمه‌های زیر پست برای تلگرام معتبر نیست',
            str_contains($m, 'caption is too long') => 'متن پست همراه عکس بیش از ۱۰۲۴ کاراکتر است؛ کوتاه‌ترش کنید یا عکس را بردارید',
            str_contains($m, 'message is too long') => 'متن پست بیش از ۴۰۹۶ کاراکتر است',
            str_contains($m, 'can\'t parse entities'), str_contains($m, 'parse') => 'قالب‌بندی متن برای تلگرام قابل ارسال نبود',
            default => 'خطای تلگرام',
        };
    }
}
