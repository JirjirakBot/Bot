<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\PaymentReviewService;
use App\Support\AdminNav;
use App\Support\BotText;
use App\Support\CardInvoiceMessage;
use App\Support\CustomerNotice;
use App\Support\Journey;
use App\Support\NotificationChannels;
use App\Support\OrderPromise;
use App\Support\Pager;
use App\Support\PaymentKeyboard;
use App\Support\PaymentMessages;
use App\Support\ReceiptDecision;
use App\Support\ReceiptNotice;
use App\Support\ReceiptReuse;
use App\Support\ReceiptReview;
use App\Support\RejectNotice;
use App\Support\ReviewKeyboard;
use App\Support\Ui;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A human deciding whether a payment is real.
 *
 * The last manual step in the money path, and the one that has to be fast: a reviewer looks at a
 * photo of a bank transfer and taps approve or reject, dozens of times a day. Everything here is
 * shaped by that — the caption leads with the amount and the customer's history, the decision buttons
 * are one tap, and the message is EDITED in place afterwards so the queue does not grow a second copy
 * of every receipt.
 *
 * ── The decision is guarded by who, and re-checked on the action ────────────────────────────
 *
 * requireReviewer() gates on the `finance` scope, and `decide` re-reads the payment inside the
 * decision rather than trusting the callback: the same receipt can sit in an operator channel where
 * three people see it, and two of them tapping approve must credit once.
 */
class PaymentReviewScreen extends BotScreen
{
    /**
     * The pending payment-receipt queue.
     *
     * Not a setting and never was — it sat in this file because it hangs off the payments hub. It
     * stays behind while the four settings screens leave, because it renders a reviewer's decision
     * keyboard and that vocabulary belongs to the receipt-review domain, which has not migrated. It
     * goes when that does, rather than being copied into a screen it does not belong to.
     */
    public function queue(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $context->bot->answerCallbackQuery();

        // Each receipt is delivered as its own photo (you have to SEE the image to judge it), so
        // this pages in batches rather than as a keyboard list. It used to take(10) silently: with
        // thirty receipts waiting, twenty were unreachable — and every one of those is money the
        // shop has taken and not acted on.
        $base = Payment::where('tenant_id', $context->tenant->id)->whereIn('rail', Payment::REVIEWED_RAILS)
            ->awaitingReview();

        $total = (clone $base)->count();
        $page = Pager::clamp($page, $total);
        $pending = $base->with('order.botUser')->oldest('id')   // oldest first: longest wait, first seen
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        if ($pending->isEmpty()) {
            $context->bot->editMessageText(text: '✅ هیچ درخواست خریدی در انتظار تأیید نیست.', reply_markup: AdminNav::toRoot());

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $pg) => "areqpage:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

        $context->bot->editMessageText(
            text: "📥 درخواست‌های در انتظار تأیید\n━━━━━━━━━━━━━━\n"
                .'📄 '.Pager::label($total, $page)."\n"
                .'قدیمی‌ترین درخواست‌ها اول نمایش داده می‌شوند.',
            reply_markup: $kb,
        );

        foreach ($pending as $p) {
            self::postReceipt($context->bot, $p);
        }
    }

    /**
     * One receipt as the reviewer sees it — the photo (or the TXID card), its caption and the review
     * buttons — in the current chat, or `$chatId`. Shared by the queue and
     * an owner types.
     */
    public static function postReceipt(Nutgram $bot, Payment $p, ?int $chatId = null): void
    {
        $caption = ReceiptNotice::caption($p);
        // A TXID has no picture: the card is the text, with the explorer link on its keyboard.
        if (trim((string) $p->receipt_path) === '') {
            try {
                $bot->sendMessage(text: $caption, chat_id: $chatId, parse_mode: 'HTML', reply_markup: ReviewKeyboard::of($p));
            } catch (Throwable $e) {
                report($e);
            }

            return;
        }
        // Mini-app receipts are stored as a LOCAL file path (not a Telegram file_id) → upload the file;
        // bot receipts keep their file_id. Fall back to sendDocument if the image is rejected as a photo.
        $local = $p->receipt_path && Storage::exists($p->receipt_path);
        $media = fn () => $local
            ? InputFile::make(fopen(Storage::path($p->receipt_path), 'rb'), 'receipt.jpg')
            : $p->receipt_path;
        try {
            $bot->sendPhoto(photo: $media(), chat_id: $chatId, caption: $caption, parse_mode: 'HTML', reply_markup: ReviewKeyboard::of($p));
        } catch (Throwable $e) {
            try {
                $bot->sendDocument(document: $media(), chat_id: $chatId, caption: $caption, parse_mode: 'HTML', reply_markup: ReviewKeyboard::of($p));
            } catch (Throwable $e2) {
                report($e2);
                // The image cannot be shown — a mini-app upload whose file is no longer on disk,
                // or a file_id Telegram has expired. Post the details as TEXT anyway: the money
                // is real and pending, and an admin who cannot see the receipt still needs the
                // buttons to approve, reject or ask the customer to resend. Dropping the whole
                // entry left the payment unreviewable with nothing on screen to explain why.
                try {
                    $bot->sendMessage(
                        chat_id: $chatId,
                        text: $caption."\n\n⚠️ تصویر رسید قابل نمایش نیست. از کاربر بخواهید رسید را دوباره بفرستد یا با اطلاعات بالا بررسی کنید.",
                        parse_mode: 'HTML',
                        reply_markup: ReviewKeyboard::of($p),
                    );
                } catch (Throwable $e3) {
                    report($e3);
                }
            }
        }
    }

    // ── the wording ─────────────────────────────────────────

    /**
     * How long after a card payment is created a bare photo may still be read as its receipt
     * WITHOUT the customer having been asked for one.
     *
     * The `awaiting_payment` marker is the real signal, but it is transient meta: tapping «انصراف»,
     * finishing another wizard or letting a step expire clears it, and a customer who did that and
     * then genuinely paid still has a receipt to send. So the unmarked fallback exists — bounded, to
     * cover the trip to the bank the invoice screen itself allows for, and no further.
     */
    private const UNPROMPTED_RECEIPT_MINUTES = 360;

    /**
     * What the bot says to a photo it was not expecting.
     *
     * It names no order, no amount and no wallet, because it does not know that the photo has
     * anything to do with money — that assumption is the whole defect. It says what is true (nobody
     * asked for a receipt) and where the receipt step actually lives, for the customer who did mean
     * to send one.
     */
    private const NOT_EXPECTING = "در حال حاضر منتظر رسید پرداختی از شما نیستیم.\n"
        ."📸 اگر می‌خواهید رسید کارت‌به‌کارت بفرستید، اول سفارش را باز کنید و «کارت به کارت» را بزنید — بعد عکس رسید را همان‌جا بفرستید.\n"
        .'برای خرید: /start';

    /**
     * The payment this customer was actually TOLD to pay, or null.
     *
     * `meta['awaiting_payment']` on its own proves nothing — it is a marker somebody set, not a
     * payment that still exists. It is cleared on «انصراف» and on a filed receipt, and on nothing
     * else: an approved, rejected, expired or purged payment leaves it behind for ever. So the id is
     * re-resolved against a payment that is still `card` + `pending` and still belongs to THIS
     * customer, and a marker that resolves to nothing is treated as absent.
     *
     * Public and static because two handlers ask this question about the same marker — the photo
     * path here and the text path in `BotHandlers::handleFallback` — and two copies of «may we read
     * this as a receipt» is how the two answers drift apart. The text path had no copy at all: it
     * read the bare key, so a marker left over from a payment closed months ago answered every
     * sentence the customer typed with «فقط یک عکس از رسید بفرستید» and swallowed the message.
     */
    public static function promptedPayment(BotContext $context, BotUser $user): ?Payment
    {
        $awaitingId = (int) ($user->meta['awaiting_payment'] ?? 0);

        if ($awaitingId <= 0) {
            return null;
        }

        return Payment::where('tenant_id', $context->tenant->id)
            ->where('rail', 'card')
            ->where('status', 'pending')
            ->whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id))
            ->whereKey($awaitingId)
            ->first();
    }

    /**
     * Drop an `awaiting_payment` marker whose payment is gone, so it stops answering for it.
     *
     * Left in place, a dead marker is not inert: it is a permanent redirect on the customer's text
     * path. Cleared the moment it is found not to resolve, which is the only moment anybody looks.
     */
    public static function forgetStalePrompt(BotUser $user): void
    {
        if (($user->meta['awaiting_payment'] ?? null) === null) {
            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting_payment' => null])]);
    }

    /** Customer uploaded a card-to-card receipt photo. */
    public function receive(BotContext $context): void
    {
        $user = $context->user();

        // If an admin is composing a mass-forward, a photo IS the broadcast content (not a
        // payment receipt) — capture it here (the proven handler path for photos).
        $awaiting = (string) ($user->meta['awaiting'] ?? '');
        if (str_starts_with($awaiting, 'fwdcapture:') && $this->guards->isAdmin($context->tenant, (int) $context->bot->userId())) {
            $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
            app(BroadcastScreen::class)->captureForward($context, $user, substr($awaiting, strlen('fwdcapture:')), $context->bot->message());

            return;
        }

        // The seller's help picture for the manual crypto rail («📝 راهنمای پرداخت»): an admin standing on that step.
        if ($awaiting === 'ochelp' && $this->guards->isAdmin($context->tenant, (int) $context->bot->userId())) {
            app(OfflineCryptoScreen::class)->receiveHelpPhoto($context, $user);

            return;
        }

        // A screenshot of a manual crypto transfer: the customer was asked for proof on that invoice («ocproof:…»).
        if (str_starts_with($awaiting, 'ocproof:')) {
            app(OfflineCryptoScreen::class)->receivePhoto($context, $user, substr($awaiting, strlen('ocproof:')));

            return;
        }

        // The payment the customer was actually told to pay. Its presence is the shop's own record
        // that it asked this person for a receipt, which is what makes filing the photo safe.
        $prompted = self::promptedPayment($context, $user);
        if ($prompted === null) {
            self::forgetStalePrompt($user);
        }

        $payment = $prompted ?? Payment::where('tenant_id', $context->tenant->id)
            ->where('rail', 'card')
            ->where('status', 'pending')
            ->whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id)->where('status', 'pending'))
            ->latest('id')
            ->first();

        // ── Nobody asked for this photo ──────────────────────────────────────────────────────
        //
        // «i have no request to charge wallet. when we send photo to robot robot send request for
        // wallet charge.» An unpaid card order is abandoned far more often than it is paid, and it
        // sits `pending` for days before the purge reaches it. Reading «latest pending payment» with
        // no bound turned EVERY photo that customer ever sent — a screenshot, a meme, a picture of a
        // config — into a payment receipt: filed against that order, and pushed into the seller's
        // approval queue as money to check.
        //
        // A prompt asking «is this the receipt for order #38?» was no better: «im not in wallet
        // charge flow and just sent photo to bot. why tell me this??» The bot has no reason to think
        // the photo is about money, so it must not raise the subject — it answers the same way it
        // answers a photo from somebody with no orders at all. The customer who really did pay late
        // re-opens the order and taps «کارت به کارت», which is what arms the receipt step.
        $fresh = $prompted !== null
            || ($payment && $payment->created_at?->gt(now()->subMinutes(self::UNPROMPTED_RECEIPT_MINUTES)));

        if (! $fresh) {
            $context->bot->sendMessage(text: self::NOT_EXPECTING);

            return;
        }

        // ── Only NOW is this photo the shop's business ───────────────────────────────────────
        //
        // The album marker is a write to `bot_users.meta`, and it used to happen above the gate:
        // every album from every stranger, including the ones this method is about to tell «nobody
        // asked you for a receipt», cost an UPDATE on the customer row. Writing before deciding is
        // the exact shape of the defect this gate exists to close, one table over. Below the gate it
        // still does its job — the second photo of a pair arrives with the same gate result — and a
        // photo that is none of our business now touches nothing.
        //
        // An album is not one message: Telegram delivers a two-photo group as two updates, and this
        // handler answered BOTH — the same «✅ رسید شما دریافت شد» twice, which is what the customer
        // sees when they attach two screenshots. One group, one answer.
        if ($this->isRepeatOfSameAlbum($context, $user)) {
            return;
        }

        // The shop may have kept card-to-card for trusted customers (or hidden it from this person)
        // after this invoice was opened. A receipt not yet filed is refused with a way to a person —
        // they may already have transferred — and a way to pay otherwise. The marker goes, so their
        // next sentence is not answered with «send a photo».
        if (! PaymentKeyboard::acceptsReceiptFor($context->tenant, $user, $payment)) {
            self::forgetStalePrompt($user);
            AuditLog::record($context->tenant->id, 'payment.receipt_refused', (int) $user->telegram_id, $payment, ['reason' => 'rail_not_allowed']);
            $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'));
            if ($payment->order?->status === 'pending') {
                $kb->addRow(InlineKeyboardButton::make('💳 پرداخت با روش دیگر', callback_data: "orderback:{$payment->order_id}"));
            }
            $context->bot->sendMessage(text: PaymentKeyboard::receiptRefusal($context->tenant, $user, $payment), reply_markup: $kb);

            return;
        }

        // A receipt must be a BARE photo — no caption/text with it. Reject and tell the user
        // (the awaiting_payment marker stays set so they can resend correctly).
        if (trim((string) ($context->bot->message()?->caption ?? '')) !== '') {
            $context->bot->sendMessage(text: "📸 لطفاً رسید را فقط به‌صورت «یک عکس بدون متن» بفرستید.\nهیچ توضیح یا کپشنی همراه عکس ننویسید.");

            return;
        }

        [$fileId, $hash] = $this->photoOf($context);
        if (! $fileId) {
            $context->bot->sendMessage(text: '📸 عکس رسید نامعتبر است. لطفاً یک عکس واضح از رسید پرداخت بفرستید.');

            return;
        }

        $this->attach($context, $user, $payment, $fileId, $hash);
    }

    /** «Your payment is already confirmed» — for a late receipt, and for one re-sent on a new order. */
    private static function alreadyPaid(?Order $order): string
    {
        return "✅ پرداخت شما قبلاً تأیید شده و دیگر نیازی به فرستادن رسید نیست.\n"
            ."واریزتان به حساب فروشگاه رسید و ثبت شد؛ لطفاً برای همین خرید دوباره سفارش ثبت نکنید و پول نفرستید.\n"
            .'🏷 کد پیگیری: '.($order?->tracking_number ?? '—');
    }

    /** The same receipt, already in the seller's queue on another open order. */
    private static function alreadyFiled(?Order $order): string
    {
        return "⏳ این رسید قبلاً برای سفارش دیگری فرستاده شده و منتظر بررسی است؛ نیازی به فرستادن دوباره نیست.\n"
            ."بعد از بررسی، نتیجه همین‌جا برایتان فرستاده می‌شود.\n"
            .'🏷 کد پیگیری: '.($order?->tracking_number ?? '—');
    }

    /**
     * Telegram sends each photo of an album as its own update; this says «already answered».
     *
     * The marker is the group id, kept on the customer, so two photos posted together produce one
     * reply and two photos posted minutes apart still produce two.
     */
    private function isRepeatOfSameAlbum(BotContext $context, BotUser $user): bool
    {
        $group = trim((string) ($context->bot->message()?->media_group_id ?? ''));

        if ($group === '') {
            return false;
        }

        if ((string) ($user->meta['photo_group'] ?? '') === $group) {
            return true;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], ['photo_group' => $group])]);

        return false;
    }

    /**
     * The largest rendition of the photo on this message, and the tenant-scoped hash of its stable id.
     *
     * The hash is over `file_unique_id` (identical for a re-sent or forwarded image), not the
     * per-upload `file_id`, which is what makes a re-used receipt detectable at all.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function photoOf(BotContext $context): array
    {
        $photos = $context->bot->message()?->photo ?? [];
        $photo = ! empty($photos) ? end($photos) : null;
        $fileId = $photo?->file_id;

        if (! $fileId) {
            return [null, null];
        }

        return [
            (string) $fileId,
            $photo?->file_unique_id ? hash('sha256', $context->tenant->id.':'.$photo->file_unique_id) : null,
        ];
    }

    /**
     * The photo becomes this payment's receipt: written, acknowledged, and handed to the queue.
     *
     * Shared by the prompted path and the confirmed offer so «what happens when a receipt lands» has
     * one definition — including the duplicate guard, which is the one rule a second copy would lose.
     */
    private function attach(BotContext $context, BotUser $user, Payment $payment, string $fileId, ?string $hash): void
    {
        $holder = ReceiptReuse::holder($context->tenant->id, $hash, $payment->id);

        // The customer's OWN receipt, again: the payment it proves was just confirmed , or it is already waiting for review on another open order.
        // Filing it here put the same transfer in front of the seller twice. Not fraud, so no alert —
        // the customer is told where that money already went.
        if ($holder && (int) $holder->order?->bot_user_id === (int) $user->id
            && ($holder->status === 'pending' || $holder->confirmed_at?->gt(now()->subMinutes(ReceiptReuse::LATE_MINUTES)))) {
            $context->bot->sendMessage(
                text: $holder->status === 'confirmed' ? self::alreadyPaid($holder->order) : self::alreadyFiled($holder->order),
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    $holder->status === 'confirmed' ? CardInvoiceMessage::button($holder->order) : InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'),
                ),
            );

            return;
        }

        // Duplicate-receipt guard: block a receipt already accepted on another confirmed payment.
        if ($holder && $holder->status === 'confirmed') {
            ReceiptNotice::sendDuplicate($context->tenant, $payment, $user, $fileId, false);
            // Still awaiting the receipt (see the return below), so the customer's next photo is
            // read — but they are mid-payment and being refused, which is exactly where somebody
            // needs a person. The support door goes on the refusal, not two menus away.
            $context->bot->sendMessage(
                text: '❌ این رسید قبلاً استفاده شده است. لطفاً رسید معتبر پرداخت خود را ارسال کنید.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'),
                ),
            );

            return; // keep awaiting_payment set so the user can send the correct receipt
        }

        // Consume the awaiting-payment marker.
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting_payment' => null])]);

        $payment->update([
            'receipt_path' => $fileId,
            'receipt_hash' => $hash,
            // `receipt_at`: when the customer FILED it — the start of the review clock. The row's
            // `created_at` is when the invoice was drawn, which can be hours earlier.
            'payload' => array_merge($payment->payload ?? [], ['receipt_file_id' => $fileId, 'receipt_at' => now()->toIso8601String()]),
            // …and undelivered: DeliverReceiptForReviewJob skips a payment already marked delivered.
            'receipt_delivered_at' => null,
        ]);

        // A wallet load activates no service, and telling the customer it will is a support ticket.
        // That was fixed here first, with a single `isTopup()` test — which left every OTHER shape
        // of order («افزایش حجم», a gift bought for somebody else, a location change) still being
        // told «سرویس شما فعال می‌شود». Support\OrderPromise names them all, and the instant-payment
        // path in BuyScreen now reads the same list.
        $order = $payment->order;

        // The customer's acknowledgement is theirs to lose; the copy the admins review is not
        // recorded, so auto-delete can never touch a receipt still waiting for a decision.
        $ack = $context->bot->sendMessage(
            text: BotText::get($context->tenant, 'receipt_received')."\n"
                .($order ? 'پس از تأیید پرداخت، '.OrderPromise::afterApproval($order) : 'پس از تأیید پرداخت، نتیجه به شما اعلام می‌شود.'),
        );

        PaymentMessages::remember($context->tenant, (int) $user->telegram_id, PaymentMessages::idOf($ack), $payment, 'receipt');

        Journey::event('payment.submitted', [
            'tenant_id' => (int) $payment->tenant_id, 'payment_id' => (int) $payment->id,
            'order_id' => (int) $payment->order_id, 'rail' => (string) $payment->rail,
            'expected_amount' => (int) ($payment->expected_amount ?? $payment->amount), 'via' => 'bot',
        ]);

        $this->deliver($payment->id);
    }

    /**
     * Hand the receipt to the queue rather than sending it here.
     *
     * This used to upload the photo inline in the webhook request and swallow any failure. On a
     * route to Telegram that is routinely slow — and against Nutgram's old five-second default,
     * which a few-hundred-KB photo cannot reliably beat — that silently destroyed the only
     * notification a paying customer's receipt would ever produce. See DeliverReceiptForReviewJob.
     */
    public function decide(BotContext $context, int $paymentId, bool $approve): void
    {
        if (! $this->requireReviewer($context)) {
            return;
        }

        // Only what a reviewer is shown: a pending, receipt-carrying payment on a human-reviewed rail —
        // the same filter the mini app's approval uses. Callback data is client-supplied.
        $payment = Payment::where('tenant_id', $context->tenant->id)->awaitingReview()->whereIn('rail', Payment::REVIEWED_RAILS)->find($paymentId);

        if (! $payment) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر یا قبلاً بررسی شده.', show_alert: true);

            return;
        }

        if (! $approve) {
            $this->reasonMenu($context, $paymentId);

            return;
        }

        // Answered BEFORE the work, not after it.
        //
        // Telegram spins the button until the callback is answered, and this answer used to come
        // after the whole fulfilment chain: the claim, the audit entry, provisioning dispatch, the
        // referral payout, two cashback rules and the customer's own
        // message — six or seven round-trips to Telegram, each one a network hop from Iran. So the
        // seller tapped «✅» and watched a loading spinner for seconds, which reads as «the bot is
        // building the config» and was reported as exactly that.
        //
        // The answer is an ACK, not a verdict: what was decided is written onto the receipt itself
        // by stampReview() below, which is the record the seller comes back to weeks later anyway.
        // The «قبلاً بررسی شده» case is a second message rather than an alert, because by then the
        // ack is spent.
        $context->bot->answerCallbackQuery(text: 'تأیید شد ✅');

        // The claim, the audit entry and the fulfilment all live in PaymentReviewService now, so the
        // automatic approver takes exactly the same path an admin tap does — there is no second
        // implementation of "confirm this payment" to drift out of step.
        $result = app(PaymentReviewService::class)->approve($payment, (int) $context->bot->userId());

        if (! $result['processed']) {
            // Why a receipt that is still open was not confirmed — see ReceiptDecision::unprocessed().
            if ($notice = ReceiptDecision::unprocessed($result, $payment)) {
                $order = $result['order'];
                $context->bot->sendMessage(
                    text: $notice['text'],
                    reply_markup: InlineKeyboardMarkup::make()->addRow(
                        InlineKeyboardButton::make('👤 پروندهٔ مشتری', callback_data: 'auser:'.(int) $order?->bot_user_id),
                        InlineKeyboardButton::make('❌ رد رسید', callback_data: "reject:{$payment->id}"),
                    ),
                );

                return;
            }

            $context->bot->sendMessage(text: ReceiptDecision::CONCURRENT);

            return;
        }

        $verdict = ReceiptDecision::approvedVerdict($result, $this->actor($context));

        // The customer is told by PaymentReviewService, which this tap and every verified online
        // rail go through, so every buyer gets the same message.
        $this->stampReview($context, $payment, $verdict);
    }

    /**
     * Re-draw the reviewed receipt: the full record, plus what was decided about it.
     *
     * Rendered from the payment rather than remembered from the original send, so the archived
     * message shows today's truth about the order — and so a decision made from the mini-app, a
     * channel or the automatic approver all leave the same trail.
     */
    private function stampReview(BotContext $context, Payment $payment, string $verdict): void
    {
        $fresh = $payment->fresh() ?? $payment;
        $caption = ReceiptNotice::caption($fresh, decision: $verdict);
        CustomerNotice::editReview($context->bot, $caption, 'HTML', ReviewKeyboard::settled($fresh));

        // …and every OTHER copy of the receipt — the channel post and each reviewer's DM — so nobody
        // reads a settled payment as still waiting. Stale buttons were already harmless (the payment
        // is no longer pending); a stale «waiting» caption was not.
        $tapped = $context->bot->callbackQuery()?->message;
        ReceiptReview::settle($context->bot, $fresh, $caption, $tapped?->chat?->id, $tapped?->message_id);
    }

    /** Who tapped — so a shared channel post records the decision instead of just its outcome. */
    private function actor(BotContext $context): string
    {
        $u = $context->bot->user();

        return ReceiptDecision::actorName($u?->username, $u?->first_name, (int) $context->bot->userId());
    }

    /**
     * May the tapper act on a payment? Bot admins always can. When «orders» is wired to a
     * channel with staff review enabled, an ADMIN OF THAT CHANNEL can too — which is the point
     * of the feature: hand receipt review to staff without giving them the catalog, pricing,
     * panels and broadcast tools that branding['admin_ids'] implies.
     *
     * Inline buttons on a channel post are tappable by every member, so this check is the only
     * thing standing between a subscriber and approving their own payment. It is deliberately
     * scoped to the exact chat the button was posted in.
     */
    public function requireReviewer(BotContext $context): bool
    {
        $userId = (int) $context->bot->userId();
        // A bot admin reviews with the `finance` scope — the same test that decides who is sent a
        // receipt at all (ReceiptReview::reviewers), so a copy never lands with somebody it refuses —
        // including its fallback to every admin when nobody holds finance.
        if (ReceiptReview::mayReview($context->tenant, $userId)) {
            return true;
        }

        $chatId = $context->bot->callbackQuery()?->message?->chat?->id;
        $channel = NotificationChannels::for($context->tenant, 'orders');
        if ($channel && $channel['staff_review'] && $chatId !== null && (int) $chatId === $channel['chat_id']) {
            try {
                $member = $context->bot->getChatMember(chat_id: $channel['chat_id'], user_id: $userId);
                $status = (string) ($member->status->value ?? $member->status);
                if (in_array($status, ['administrator', 'creator'], true)) {
                    return true;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        $context->bot->answerCallbackQuery(text: 'دسترسی ندارید.', show_alert: true);

        return false;
    }

    /** Who tapped — so a shared channel post records the decision instead of just its outcome. */
    public function reject(BotContext $context, int $paymentId, string $reasonCode, bool $blockUser): void
    {
        if (! $this->requireReviewer($context)) {
            return;
        }
        if (! isset(PaymentReviewService::REASONS[$reasonCode])) {
            $context->bot->answerCallbackQuery(text: 'علت رد نامعتبر است.', show_alert: true);

            return;
        }

        // Reviewed rails only. Not awaitingReview(): the duplicate-receipt alert's reject buttons act
        // on a payment whose reused photo was never attached (ReceiptNotice::sendDuplicate).
        $payment = Payment::where('tenant_id', $context->tenant->id)->whereIn('rail', Payment::REVIEWED_RAILS)->with('order.botUser')->find($paymentId);
        if (! $payment) {
            $context->bot->answerCallbackQuery(text: 'پرداخت یافت نشد.', show_alert: true);

            return;
        }

        $targetIsAdmin = ReceiptDecision::buyerIsAdmin($this->guards, $context->tenant, $payment);
        $protectedAdmin = $blockUser && $targetIsAdmin;
        $result = app(PaymentReviewService::class)->reject(
            $payment,
            $reasonCode,
            (int) $context->bot->userId(),
            $blockUser && ! $targetIsAdmin,
        );
        if (! $result['processed']) {
            $context->bot->answerCallbackQuery(text: 'این پرداخت قبلاً بررسی شده است.', show_alert: true);

            return;
        }

        $reason = $result['reason'];
        $blocked = $result['blocked'];
        RejectNotice::tell($context->bot, $payment, $result);

        $verdict = ReceiptDecision::rejectedVerdict($result, $this->actor($context), $protectedAdmin);
        $this->stampReview($context, $payment, $verdict);
        $context->bot->answerCallbackQuery(
            text: $blocked ? 'پرداخت رد و کاربر مسدود شد ⛔' : ($protectedAdmin ? 'پرداخت رد شد؛ حساب ادمین محافظت شد.' : 'پرداخت رد شد ❌'),
            show_alert: $blocked || $protectedAdmin,
        );
    }

    public function reasonMenu(BotContext $context, int $paymentId): void
    {
        if (! $this->requireReviewer($context)) {
            return;
        }
        $payment = Payment::where('tenant_id', $context->tenant->id)->where('status', 'pending')->with('order.botUser')->find($paymentId);
        if (! $payment) {
            $context->bot->answerCallbackQuery(text: 'پرداخت یافت نشد یا قبلاً بررسی شده است.', show_alert: true);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach (PaymentReviewService::REASONS as $code => $reason) {
            if ($reason['fraud']) {
                $kb->addRow(
                    InlineKeyboardButton::make('❌ '.$reason['admin'], callback_data: "prej:{$paymentId}:{$code}"),
                    InlineKeyboardButton::make('⛔ رد + بلاک', callback_data: "prejban:{$paymentId}:{$code}", style: Ui::DESTRUCTIVE),
                );
            } else {
                $kb->addRow(InlineKeyboardButton::make('❌ '.$reason['admin'], callback_data: "prej:{$paymentId}:{$code}"));
            }
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "review:{$paymentId}"));

        // `$context`, not `$context->bot`. editReview() takes the BotContext, so passing the Nutgram
        // was a TypeError thrown before the callback could be answered — «❌ رد با علت» spun until
        // Telegram gave up and the reviewer never saw the reason list: «فیش میخوام رد بزنم ولی با علت
        // بزنم ولی کار نمیکنه». It is the only reject path that could not be reached, which is why
        // the two fraud shortcuts on the same keyboard kept working and hid it.
        $this->editReview(
            $context,
            ReceiptNotice::caption($payment)."\n\n<b>📌 علت رد را انتخاب کنید:</b>\nبرای موارد جعلی و تکراری، دکمهٔ «رد + بلاک» کاربر را همان لحظه مسدود می‌کند.",
            $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function back(BotContext $context, int $paymentId): void
    {
        if (! $this->requireReviewer($context)) {
            return;
        }
        $payment = Payment::where('tenant_id', $context->tenant->id)->where('status', 'pending')->with('order.botUser')->find($paymentId);
        if (! $payment) {
            $context->bot->answerCallbackQuery(text: 'پرداخت یافت نشد یا قبلاً بررسی شده است.', show_alert: true);

            return;
        }
        $this->editReview($context, ReceiptNotice::caption($payment), ReviewKeyboard::of($payment));
        $context->bot->answerCallbackQuery();
    }

    private function editReview(BotContext $context, string $caption, InlineKeyboardMarkup $keyboard): void
    {
        try {
            $context->bot->editMessageCaption(caption: $caption, parse_mode: 'HTML', reply_markup: $keyboard);
        } catch (Throwable) {
            try {
                $context->bot->editMessageText(text: $caption, parse_mode: 'HTML', reply_markup: $keyboard);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Hand the receipt to the queue rather than sending it here.
     *
     * This used to upload the photo inline in the webhook request and swallow any failure. On a
     * route to Telegram that is routinely slow — and against Nutgram's old five-second default,
     * which a few-hundred-KB photo cannot reliably beat — that silently destroyed the only
     * notification a paying customer's receipt would ever produce. See DeliverReceiptForReviewJob.
     */
    private function deliver(int $paymentId): void
    {
        DeliverReceiptForReviewJob::dispatch($paymentId);
    }
}
