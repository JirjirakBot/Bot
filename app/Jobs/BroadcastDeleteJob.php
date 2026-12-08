<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Support\BroadcastControl;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Throwable;

/**
 * «🗑 حذف از چت گیرنده‌ها» — a broadcast taken back out of every chat it reached.
 *
 * Walks the deliveries the broadcast's chunks recorded (BroadcastControl) and deletes each message,
 * through the shop's own send budget like any bulk work, then tells the admin how many went. Telegram
 * allows it for 48 hours; a message it refuses (too old, already deleted by the customer) is counted,
 * not retried.
 *
 * One try: the record is forgotten at the end, so a retry would only find nothing; and the button
 * that starts it claims the run first, so two taps start one job.
 */
class BroadcastDeleteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Long enough for a large shop at Telegram's pace (~30 a second). */
    public int $timeout = 3600;

    public function __construct(
        public int $tenantId,
        public string $ref,
        public int $adminChatId,
    ) {
        $this->onQueue('bulk');
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        // A suspended shop sends nothing — deletions included. The claim is let go, so the button
        // works again the day the shop does.
        if (! $tenant || ! $tenant->isOperational()) {
            BroadcastControl::releaseDelete($this->tenantId, $this->ref);

            return;
        }
        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            BroadcastControl::releaseDelete($this->tenantId, $this->ref);

            return;
        }
        // Asked again here, not only on the tap: a busy `bulk` queue can start this after Telegram's
        // 48 hours, and then every delete would fail one by one.
        if (! BroadcastControl::deletable($tenant->id, $this->ref)) {
            $this->tell($tenant, "🗑 حذف انجام نشد.\nبیش از ۴۸ ساعت از ارسال پیام گذشته و تلگرام دیگر اجازهٔ حذف نمی‌دهد.");

            return;
        }

        $bucket = (string) $tenant->id;
        $deleted = 0;
        $failed = 0;
        foreach (BroadcastControl::deliveries($tenant->id, $this->ref) as $seq => $map) {
            foreach ($map as $chatId => $messageId) {
                [$outcome, $ok] = TelegramSender::send($bucket, function () use ($bot, $chatId, $messageId) {
                    try {
                        return $bot->deleteMessage(chat_id: (int) $chatId, message_id: (int) $messageId);
                    } catch (TelegramException $e) {
                        // «message to delete not found» / «can't be deleted»: the customer cleared the
                        // chat, or the window closed. An answer, counted below — not an error to log
                        // once per message. A 429 still goes to the sender's back-off.
                        if ($e->getCode() === 400) {
                            return false;
                        }
                        throw $e;
                    }
                });
                $outcome === 'sent' && $ok === true ? $deleted++ : $failed++;
            }
            // A chunk done is a chunk forgotten: a run that dies later is retried on what is left.
            BroadcastControl::forgetChunk($tenant->id, $this->ref, $seq);
        }
        BroadcastControl::forget($tenant->id, $this->ref);

        $this->tell($tenant, "🗑 حذف پیام همگانی تمام شد.\n━━━━━━━━━━━━━━\n"
            ."✅ حذف‌شده از چت: {$deleted}"
            .($failed > 0 ? "\n⚠️ حذف نشد: {$failed}\nمعمولاً یعنی مشتری خودش پیام را پاک کرده، ربات را بلاک کرده یا ۴۸ ساعت گذشته است." : ''));
    }

    /** The run died (a timeout, a database fault): free the button and say so, rather than go silent. */
    public function failed(Throwable $e): void
    {
        BroadcastControl::releaseDelete($this->tenantId, $this->ref);
        if ($tenant = Tenant::find($this->tenantId)) {
            $this->tell($tenant, "⚠️ حذف پیام همگانی کامل نشد.\nدوباره از گزارش ارسال «🗑 حذف از چت گیرنده‌ها» را بزنید؛ پیام‌هایی که حذف شده‌اند دوباره شمرده نمی‌شوند.");
        }
    }

    private function tell(Tenant $tenant, string $text): void
    {
        TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($b) => $b->sendMessage(text: $text, chat_id: $this->adminChatId));
    }
}
