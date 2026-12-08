<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Where a receipt goes for review, and keeping every copy of it telling the same story.
 *
 * ── «📍 مقصد رسیدها» ─────────────────────────────────────────────────────────────────────────
 *
 * A receipt used to go to the «orders» channel when one was connected, else to EVERY admin's DM —
 * including the support admin who may not approve a payment and the catalogue admin who would rather
 * not be woken by one. The seller now chooses (branding['receipt_review']):
 *
 *  • channel — the group/channel only (the default, and exactly what happened before). With no
 *              channel connected, or when the channel refuses the post, the reviewers' DMs are the
 *              fallback: a lost receipt is a customer waiting on money nobody has seen.
 *  • dm      — the reviewers' DMs only, even with a channel connected.
 *  • both    — the channel AND the reviewers' DMs.
 *  • chosen  — only the admins ticked on the list (each still a reviewer).
 *
 * A «reviewer» is an admin holding the `finance` scope — the one PaymentReviewScreen::requireReviewer
 * lets approve. A DM to anyone else is a button they would be refused by.
 *
 * ── Several copies, one decision ────────────────────────────────────────────────────────────
 *
 * Every copy delivered is recorded on the payment (payload['review_copies']). Approving is already
 * safe to race — PaymentReviewService claims the row under a lock and markPaid is idempotent — but the
 * copies that were NOT tapped kept their buttons and their «waiting» caption, so a second admin read
 * a receipt as pending that had been settled a minute earlier. settle() redraws every other copy with
 * the verdict and no buttons.
 */
final class ReceiptReview
{
    public const MODES = [
        'channel' => '📡 فقط گروه/کانال',
        'dm' => '👤 فقط پیوی ادمین‌ها',
        'both' => '📡👤 گروه و پیوی هر دو',
        'chosen' => '✅ فقط ادمین‌های انتخاب‌شده',
    ];

    public const DEFAULT_MODE = 'channel';

    /** The scope that may approve a receipt, and so the only one worth sending it to. */
    public const SCOPE = 'finance';

    /** Copies are bounded: an admin list is small, and a payload is not a log. */
    private const MAX_COPIES = 30;

    public static function mode(Tenant $tenant): string
    {
        $mode = (string) ($tenant->branding['receipt_review']['mode'] ?? self::DEFAULT_MODE);

        return isset(self::MODES[$mode]) ? $mode : self::DEFAULT_MODE;
    }

    /** @return list<int> the ticked admins, as stored (not yet filtered to reviewers) */
    public static function chosen(Tenant $tenant): array
    {
        $raw = $tenant->branding['receipt_review']['admins'] ?? [];

        return array_values(array_unique(array_map('intval', array_filter((array) $raw, 'is_numeric'))));
    }

    public static function setMode(Tenant $tenant, string $mode): void
    {
        if (isset(self::MODES[$mode])) {
            self::put($tenant, ['mode' => $mode]);
        }
    }

    /** Tick or untick one admin for «chosen». Returns whether they are now chosen. */
    public static function toggleChosen(Tenant $tenant, int $telegramId): bool
    {
        $chosen = self::chosen($tenant);
        $now = ! in_array($telegramId, $chosen, true);
        self::put($tenant, ['admins' => $now
            ? [...$chosen, $telegramId]
            : array_values(array_diff($chosen, [$telegramId]))]);

        return $now;
    }

    /**
     * Every admin allowed to review a payment: the ones holding `finance`.
     *
     * …unless NOBODY holds it — every admin was narrowed to other sections. The finance rule would
     * then send each receipt to no one and refuse every approve tap: a shop locked out of its own
     * incoming money by a scope screen. So it falls back to what happened before the rule existed,
     * every admin in admin_ids receives and may approve, rather than to silence.
     *
     * @return list<int>
     */
    public static function reviewers(Tenant $tenant): array
    {
        $guards = app(Guards::class);
        $admins = array_values(array_unique(array_map('intval', $tenant->branding['admin_ids'] ?? [])));
        $finance = array_values(array_filter($admins, fn (int $id): bool => $guards->hasScope($tenant, $id, self::SCOPE)));

        return $finance !== [] ? $finance : $admins;
    }

    /** May this bot admin approve or reject a receipt? The same people reviewers() sends it to. */
    public static function mayReview(Tenant $tenant, int $telegramId): bool
    {
        return in_array($telegramId, self::reviewers($tenant), true);
    }

    /**
     * Where this receipt should go.
     *
     * `channel` is the orders channel to post in (or null); `dms` are sent to as well; `fallback` is
     * used only when nothing else reached anybody. `chosen` with nobody ticked who can still review
     * falls back to every reviewer rather than to nobody.
     *
     * `fallback_channel` is the last resort of the two DM-only modes: when not one DM landed (every
     * reviewer blocked the bot, or never started it), the shop's own «orders» channel — if one is
     * connected — gets the receipt rather than nobody. «Only DMs» is a preference about where
     * receipts USUALLY go; a receipt lost after five retries is a customer's money nobody saw, which
     * no seller chose. The channel is the shop's own staff room, so nothing leaves the shop.
     *
     * @return array{channel: ?array, dms: list<int>, fallback: list<int>, fallback_channel: ?array}
     */
    public static function plan(Tenant $tenant): array
    {
        $channel = NotificationChannels::for($tenant, 'orders');
        $reviewers = self::reviewers($tenant);

        return match (self::mode($tenant)) {
            'dm' => ['channel' => null, 'dms' => $reviewers, 'fallback' => [], 'fallback_channel' => $channel],
            'both' => ['channel' => $channel, 'dms' => $reviewers, 'fallback' => [], 'fallback_channel' => null],
            'chosen' => (function () use ($tenant, $reviewers, $channel): array {
                $picked = array_values(array_intersect(self::chosen($tenant), $reviewers));

                // The chosen few may be unreachable — an admin added by id who never started the bot,
                // or one who blocked it. Then the other reviewers hear of it rather than nobody: the
                // same «a duplicate alert beats a lost receipt» rule the channel mode follows.
                return $picked !== []
                    ? ['channel' => null, 'dms' => $picked, 'fallback' => array_values(array_diff($reviewers, $picked)), 'fallback_channel' => $channel]
                    : ['channel' => null, 'dms' => $reviewers, 'fallback' => [], 'fallback_channel' => $channel];
            })(),
            default => ['channel' => $channel, 'dms' => [], 'fallback' => $reviewers, 'fallback_channel' => null],
        };
    }

    /**
     * Nothing reached anybody — say so loudly, never silently.
     *
     * Reported (so it is in the error log with the payment id) and sent on the shop's «ops» stream,
     * which has its own channel when one is connected and otherwise tries every admin's DM once more.
     * Best-effort: this is the alarm, and an alarm that throws would bury the original failure.
     */
    public static function alertUndelivered(Payment $payment, ?Throwable $cause = null): void
    {
        report($cause ?? new \RuntimeException("Receipt for payment #{$payment->id} reached no reviewer."));

        $tenant = $payment->tenant;
        if (! $tenant || $payment->status !== 'pending') {
            return;
        }
        try {
            AdminNotifier::send(
                $tenant,
                "⚠️ رسید پرداخت #{$payment->id} (سفارش ".($payment->order?->tracking_number ?: '#'.$payment->order_id).") به هیچ ادمینی نرسید.\n"
                    .'مشتری منتظر تأیید است — از «📥 درخواست‌های در انتظار تأیید» بررسی کنید، و «📍 مقصد رسیدها» را چک کنید.',
                InlineKeyboardMarkup::make()->addRow(NoticeAction::button('📥 درخواست‌های در انتظار', 'admin:requests')),
                'ops',
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Remember one delivered copy, so a decision taken on another can redraw it.
     *
     * The copy remembers WHICH photo it shows — the payment's receipt_path as the sender had it.
     * A customer can send a second photo after delivery (the delivery job, seeing the receipt already
     * delivered, posts nothing new), and a later redraw must not paint the second photo's caption
     * onto messages still showing the first.
     */
    public static function record(Payment $payment, int|string $chatId, ?int $messageId): void
    {
        if ($messageId === null) {
            return;
        }
        $receipt = (string) $payment->receipt_path;
        // Read and written under the payment's row lock. The fan-out is still posting copies while
        // the first reviewer may already be deciding on one — and the decision writes this same
        // payload (under the lock, in PaymentReviewService). An unlocked read-merge-write here could
        // put back the payload as it was before that decision and erase it.
        $payload = DB::transaction(function () use ($payment, $chatId, $messageId, $receipt): ?array {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }
            $copies = (array) ($locked->payload['review_copies'] ?? []);
            $copies[] = ['chat_id' => (int) $chatId, 'message_id' => $messageId, ...($receipt !== '' ? ['receipt' => $receipt] : [])];
            $locked->update(['payload' => array_merge($locked->payload ?? [], [
                'review_copies' => array_slice($copies, -self::MAX_COPIES),
            ])]);

            return $locked->payload;
        });

        if ($payload !== null) {
            $payment->forceFill(['payload' => $payload])->syncOriginalAttribute('payload');
        }
    }

    /**
     * After a decision made away from the bot's own buttons (the mini app): every
     * copy of the receipt in Telegram stops saying «waiting» and shows who decided what. Best effort,
     * like settle() itself — a copy that cannot be edited must not undo the decision.
     */
    public static function settleFromOutside(Tenant $tenant, Payment $payment, string $verdict): void
    {
        try {
            if ($bot = TelegramSender::bot($tenant)) {
                $fresh = $payment->fresh(['order.botUser']) ?? $payment;
                self::settle($bot, $fresh, ReceiptNotice::caption($fresh, decision: $verdict));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Redraw every OTHER copy of this receipt with the decision on it and no decision buttons.
     *
     * Best-effort by design: a copy somebody deleted, or a chat the bot has left, cannot be edited,
     * and that must not undo a decision already taken. Its stale buttons are harmless anyway — the
     * payment is no longer pending, and every review action checks that first.
     */
    public static function settle(Nutgram $bot, Payment $payment, string $caption, int|string|null $exceptChat = null, ?int $exceptMessage = null): int
    {
        $edited = 0;
        // No decision buttons, but «👤 مشتری» stays: see ReviewKeyboard::settled().
        $keyboard = ReviewKeyboard::settled($payment);
        foreach ((array) ($payment->payload['review_copies'] ?? []) as $copy) {
            $chat = (int) ($copy['chat_id'] ?? 0);
            $message = (int) ($copy['message_id'] ?? 0);
            if ($chat === 0 || $message === 0 || ($chat === (int) $exceptChat && $message === $exceptMessage)) {
                continue;
            }
            try {
                $bot->editMessageCaption(chat_id: $chat, message_id: $message, caption: $caption, parse_mode: 'HTML', reply_markup: $keyboard);
                $edited++;
            } catch (Throwable) {
                try {
                    $bot->editMessageText(text: $caption, chat_id: $chat, message_id: $message, parse_mode: 'HTML', reply_markup: $keyboard);
                    $edited++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $edited;
    }

    private static function put(Tenant $tenant, array $changes): void
    {
        $branding = $tenant->branding ?? [];
        $current = is_array($branding['receipt_review'] ?? null) ? $branding['receipt_review'] : [];
        $branding['receipt_review'] = array_merge($current, $changes);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }
}
