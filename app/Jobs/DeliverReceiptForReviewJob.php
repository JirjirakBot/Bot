<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Support\ReceiptNotice;
use App\Support\ReceiptReview;
use App\Support\ReviewKeyboard;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Puts a payment receipt in front of whoever reviews payments.
 *
 * This used to happen inline in the webhook request: one `sendPhoto`, exception swallowed by
 * `report()`. Which meant a single slow moment on the route to api.telegram.org — routine from Iran,
 * and guaranteed for a multipart photo upload against Nutgram's old 5-second default — silently
 * destroyed the only notification a paying customer's receipt would ever generate. The receipt was
 * stored, the payment sat `pending`, and nobody was told: no approval, no rejection, no trace beyond
 * a stack trace in the log.
 *
 * On the queue instead, a timeout is a retry rather than a loss. `receipt_delivered_at` records that
 * a human was actually reached, which is what makes an undelivered receipt findable afterwards
 * instead of merely absent.
 */
class DeliverReceiptForReviewJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A receipt is money waiting on a human, so it is worth several attempts over a slow link. */
    public int $tries = 5;

    /** 30s, 1m, 2m, 5m — long enough to ride out a network dip without spamming a dead channel. */
    public array $backoff = [30, 60, 120, 300];

    public int $timeout = 120;

    public function __construct(public int $paymentId) {}

    public function handle(): void
    {
        $payment = Payment::with('order.botUser')->find($this->paymentId);
        if (! $payment) {
            return;
        }

        // Already reviewed by hand (or by an earlier delivery) — nothing left to ask for.
        if ($payment->status !== 'pending' || $payment->receipt_delivered_at) {
            return;
        }

        $tenant = $payment->tenant;
        if (! $tenant?->bot_token) {
            return;
        }

        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return;
        }

        $caption = ReceiptNotice::caption($payment, $payment->payload['receipt_via'] ?? null);
        $keyboard = ReviewKeyboard::of($payment);
        $fileId = $payment->payload['receipt_file_id'] ?? null;
        $plan = ReceiptReview::plan($tenant);
        $bucket = (string) $tenant->id;

        // Each copy that lands is recorded, so a decision taken on one can redraw the others.
        $send = function (int|string $chatId, ?int $thread) use ($bot, $bucket, $caption, $keyboard, $fileId, $payment): bool {
            [$outcome, $message] = TelegramSender::send($bucket, fn () => $fileId
                ? $bot->sendPhoto(photo: $fileId, chat_id: $chatId, message_thread_id: $thread, caption: $caption, parse_mode: 'HTML', reply_markup: $keyboard)
                : $bot->sendMessage(text: $caption, chat_id: $chatId, message_thread_id: $thread, parse_mode: 'HTML', reply_markup: $keyboard));

            if ($outcome === 'sent') {
                ReceiptReview::record($payment, $chatId, $message?->message_id);
            }

            return $outcome === 'sent';
        };

        // «📍 مقصد رسیدها» decides who is asked (see Support\ReceiptReview): the «orders» channel —
        // one post, one visible outcome for the whole team — and/or the reviewers' DMs. Only admins
        // who may approve a payment are ever sent one.
        $reached = 0;
        $channel = $plan['channel'];
        if ($channel && $send($channel['chat_id'], $channel['thread_id'] ?? null)) {
            $reached++;
        }
        foreach ($plan['dms'] as $adminId) {
            $reached += $send((int) $adminId, null) ? 1 : 0;
        }

        // Nothing landed where it was meant to — the channel refused the post, or none is connected.
        // The reviewers' DMs are the fallback: a duplicate alert is always better than a lost receipt.
        if ($reached === 0) {
            foreach ($plan['fallback'] as $adminId) {
                $reached += $send((int) $adminId, null) ? 1 : 0;
            }
        }
        // «Only DMs» and every DM refused: the shop's own orders channel, if it has one, rather than
        // a lost receipt. See ReceiptReview::plan().
        if ($reached === 0 && ($fallbackChannel = $plan['fallback_channel'] ?? null)) {
            $reached += $send($fallbackChannel['chat_id'], $fallbackChannel['thread_id'] ?? null) ? 1 : 0;
        }

        if ($reached > 0) {
            $payment->update(['receipt_delivered_at' => now()]);

            return;
        }

        // Nobody reached. Throwing hands it back to the queue's backoff rather than marking it done.
        throw new \RuntimeException("Receipt for payment #{$payment->id} reached no reviewer.");
    }

    /**
     * Out of attempts. The receipt is still stored and the payment still pending, so the sweeper can
     * find it — but this is the point at which it stops being a transient blip and starts being a
     * customer waiting on money nobody has looked at.
     */
    public function failed(Throwable $e): void
    {
        // Reported AND told to the shop's ops stream — a receipt nobody saw must never fail silently.
        $payment = Payment::with('order')->find($this->paymentId);
        $payment ? ReceiptReview::alertUndelivered($payment, $e) : report($e);
    }
}
