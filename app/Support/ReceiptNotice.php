<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\OfflineCryptoProvider;
use App\Services\PricingService;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The receipt as a reviewer sees it, and how it reaches them.
 *
 * Not a screen and never was: it is called by the bot when a customer sends a photo, and by the
 * mini-app controller when one is uploaded there. A screen would have made the HTTP path import the
 * bot layer to notify anybody, which is how `use App\Bot\BotHandlers` ends up at the top of a
 * controller.
 *
 * ── The caption is built to be READ under time pressure ─────────────────────────────────────
 *
 * A reviewer decides in seconds whether a payment is real, so the caption leads with the amount and
 * the customer's history and puts the matcher's reasoning underneath. It is also LENGTH-BUDGETED:
 * Telegram caps a photo caption, and a caption that overruns is not truncated politely — the send
 * fails and the reviewer is told nothing at all. compactCaption() is the fallback that always fits.
 *
 * `visibleLength` measures what Telegram counts rather than what strlen returns, because the caption
 * carries HTML tags that do not count toward the limit and Persian text whose bytes are not its
 * characters. Budgeting on strlen would reject captions that fit and accept ones that do not.
 */
final class ReceiptNotice
{
    /**
     * Visible-text budget for the review caption.
     *
     * Telegram caps a photo caption at 1024 characters of TEXT — HTML tags don't count, they are
     * parsed into entities and stripped. The headroom below 1024 is for what callers append: the
     * reject-reason prompt and the duplicate-receipt warning are both bolted onto the end of this.
     */
    public const CAPTION_BUDGET = 820;

    /**
     * One consistent, admin-facing receipt/payment template (HTML), in three labelled blockquote
     * sections: who is buying, what they are buying, and where the money went. Grouping matters
     * because this is what an admin reads before approving money — a flat list of a dozen lines
     * has to be parsed, whereas "is this the right card?" is answered by one glance at one block.
     *
     * The numeric id, phone, card number and tracking code are wrapped in <code> so a tap copies
     * them. `$source` labels where it came from (e.g. مینی‌اپ). Pass HTML parse_mode when sending.
     *
     * Two callers append their own text to this (the reject-reason prompt and the duplicate-receipt
     * warning), and the result is usually a photo CAPTION, so the total has to respect Telegram's
     * 1024-character cap — see self::CAPTION_BUDGET.
     */
    public static function caption(Payment $payment, ?string $source = null, ?string $decision = null): string
    {
        $order = $payment->order;
        $u = $order?->botUser;
        $isTopup = (bool) ($order?->meta['wallet_topup'] ?? false);

        $header = (isset($order?->meta['reseller_credit']) ? '🤝 درخواست شارژ اعتبار نمایندگی' : ($isTopup ? '💳 درخواست شارژ کیف پول' : '🧾 خرید جدید'))
            .' ( '.Payment::railLabel($payment->rail).' )';

        $blocks = [
            '<b>❗️ | '.$header.'</b>',
            self::quote('👥 مشخصات کاربر', self::receiptUserLines($u)),
            self::quote(
                $isTopup ? '💳 مشخصات پرداخت' : '📦 مشخصات سرویس',
                $isTopup ? self::receiptTopupLines($payment) : [...self::receiptServiceLines($payment, $order)],
            ),
        ];

        // «جواب سوال فرم کجاست؟؟» — the seller's own questions, answered before the money and read
        // HERE, because this is the first thing they see after a purchase on the card rail, and for
        // a pool-fulfilled product it is one of the only places: those never reach the delivery
        // queue at all. Its own block rather than a tail on the service one, so a form with four
        // questions does not read as four more properties of the product.
        if ($form = FormAnswers::lines($order?->meta['answers'] ?? null, html: true)) {
            $blocks[] = self::quote('📝 پاسخ‌های فرم', array_slice($form, 1));
        }

        if ($deposit = self::receiptDepositLines($payment)) {
            $blocks[] = self::quote('🏦 اطلاعات واریزی', $deposit);
        }

        // The delayed auto-approval clock, while the receipt is still on it (never once decided).
        if ($decision === null && ($clock = AutoReceiptApproval::cardLine($payment))) {
            $blocks[] = $clock;
        }

        // The decision, kept WITH the receipt rather than instead of it.
        //
        // A reviewed receipt used to have its caption replaced by one line — «✅ تأیید شد توسط …» —
        // which threw away every detail the reviewer might later need: who paid, how much, which
        // order, which card, when. «بعداً نمی‌توانم پیگیری کنم» is the whole point of a receipt
        // archive, and the photo alone does not carry any of it.
        if ($decision !== null && trim($decision) !== '') {
            $blocks[] = self::quote('🧑‍⚖️ نتیجهٔ بررسی', array_values(array_filter(
                array_map('trim', explode("\n", $decision)),
                fn (string $line) => $line !== '',
            )));
        }

        $footer = '🏷 <code>'.e($order?->tracking_number ?? '—').'</code>'
            .' · 🗓 '.Jalali::dateTime($order?->created_at ?? $payment->created_at)
            .($source ? ' · 🔹 '.e($source) : '');
        $blocks[] = $footer;

        $caption = implode("\n\n", array_filter($blocks));

        // A long plan name plus an appended prompt can push a caption past Telegram's limit, and an
        // over-long caption is a REJECTED send — which means a paying customer's receipt never
        // reaches anyone. Fall back to the compact form rather than risk that.
        return self::visibleLength($caption) > self::CAPTION_BUDGET
            ? self::compactCaption($payment, $source, $decision)
            : $caption;
    }

    /** Caption length as Telegram measures it: the text, with HTML markup removed. */
    private static function visibleLength(string $html): int
    {
        return mb_strlen(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Clamp one free-text field to a sane width for the review caption.
     *
     * Every long field here is supplied by someone else — the customer's Telegram first_name and
     * username, the card holder an admin typed, a plan name — and Telegram allows names far longer
     * than anything worth printing. Unclamped, a customer with a 400-character display name pushes
     * the caption past Telegram's 1024-character cap, and an over-long caption is a send Telegram
     * REFUSES: their receipt would reach no admin at all. Clamping at the field is what makes the
     * caption bounded by construction rather than by luck.
     */
    private static function clip(?string $value, int $max): string
    {
        return Ui::clip($value, $max);
    }

    /**
     * Wrap a titled section in a Telegram blockquote. Empty sections are dropped entirely rather
     * than rendered as an empty quote.
     *
     * @param  list<string>  $lines
     */
    private static function quote(string $title, array $lines): string
    {
        $lines = array_values(array_filter($lines));

        return $lines === [] ? '' : '<blockquote><b>'.$title.'</b>'."\n".implode("\n", $lines).'</blockquote>';
    }

    /** @return list<string> */
    private static function receiptUserLines(?BotUser $u): array
    {
        $lines = [
            '🆔 آیدی کاربر: <code>'.($u?->telegram_id ?? '—').'</code>',
            '👤 اسم کاربر: '.e(self::clip($u?->first_name, 48) ?: 'کاربر'),
        ];

        if ($u?->username) {
            $lines[] = '⚡️ نام کاربری: @'.e(self::clip($u->username, 32));
        }
        // The number to call when a receipt is wrong — only collected if the customer shared it.
        if ($phone = self::clip($u?->phone, 24)) {
            $lines[] = '📞 شماره تماس: <code>'.e($phone).'</code>';
        }
        // Wallet credit is part of the approval decision: it is what a partial payment gets topped
        // up from, and what a refund would go back to.
        $lines[] = '👛 موجودی کاربر: '.number_format((int) ($u?->wallet_balance ?? 0)).' تومان';

        $rejections = (int) ($u?->meta['receipt_rejections'] ?? 0);
        $fraudStrikes = (int) ($u?->meta['receipt_fraud_strikes'] ?? 0);
        if ($rejections > 0) {
            $lines[] = '⚠️ سابقه رد رسید: <b>'.$rejections.'</b>'.($fraudStrikes > 0 ? ' · مشکوک: <b>'.$fraudStrikes.'</b>' : '');
        }
        if ($u?->is_banned) {
            $lines[] = '⛔ وضعیت کاربر: مسدود';
        }

        return $lines;
    }

    /** @return list<string> */
    private static function receiptTopupLines(Payment $payment, bool $compact = false): array
    {
        return [
            '🛒 موضوع: شارژ کیف پول',
            '💰 مبلغ پرداختی: <b>'.number_format((int) $payment->amount).'</b> تومان',
        ];
    }

    /** @return list<string> */
    private static function receiptServiceLines(Payment $payment, ?Order $order): array
    {
        // «🧑‍💼 پنل نمایندگی» — a dashboard login, not a VPN service: the reviewer is told what the
        // money buys in its own terms, from the terms frozen on the order.
        if (is_array($seat = $order?->meta['panel_seat'] ?? null)) {
            $action = (string) ($seat['action'] ?? 'buy');
            if ($action === 'gb' || $action === 'users') {
                return [
                    '🧑‍💼 موضوع: <b>'.($action === 'gb' ? 'حجم اضافهٔ پنل نمایندگی' : 'ظرفیت کاربر پنل نمایندگی').'</b> — '
                        .(int) ($seat['qty'] ?? 0).($action === 'gb' ? ' گیگ' : ' کاربر'),
                    '💰 مبلغ پرداختی: <b>'.number_format((int) $payment->amount).'</b> تومان',
                ];
            }

            return [
                '🧑‍💼 موضوع: <b>'.($action === 'renew' ? 'تمدید پنل نمایندگی' : 'پنل نمایندگی').'</b> — '.e(self::clip((string) ($seat['name'] ?? ''), 48)),
                '📊 حجم کل: '.(int) ($seat['data_gb'] ?? 0).' گیگ · 👥 حداکثر کاربر: '
                    .((int) ($seat['max_users'] ?? 0) > 0 ? (int) $seat['max_users'] : 'نامحدود')
                    .' · ⏰ '.((int) ($seat['days'] ?? 0) > 0 ? (int) $seat['days'].' روز' : 'بدون انقضا'),
                '💰 مبلغ پرداختی: <b>'.number_format((int) $payment->amount).'</b> تومان',
            ];
        }

        $plan = $order?->plan;
        $product = $plan?->name
            ?? (($order?->meta['custom'] ?? false) ? CustomServiceName::of($order->tenant)
                : (($order?->meta['trial'] ?? false) ? 'تست رایگان' : 'سرویس'));
        $location = ($order?->meta['location_id'] ?? null)
            ? Location::with('panel')->find($order->meta['location_id'])
            : null;

        $lines = [];

        // FIRST, above everything: approving this confirms money for a change to a service that no
        // longer exists. Provisioning looks the service up by id and can only fail «account not
        // found» — a renewal was approved into exactly that and refunded six hours
        // later. The reviewer can still approve (the money is real) and refund it to the wallet, or
        // reject; what they must not do is approve it believing a renewal will happen.
        if ($order && MoneyInFlight::targetGone($order)) {
            $lines[] = '⚠️ <b>سرویس این '.MoneyInFlight::kindLabel($order).' حذف شده</b> — با تأیید، چیزی ساخته نمی‌شود؛ '
                .'مبلغ را بازپرداخت کنید یا رسید را رد کنید.';
        }

        if ($location?->panel?->name) {
            $lines[] = '🌍 سرور: '.e(self::clip($location->panel->name, 40))
                .($location->name ? ' — '.e(self::clip($location->name, 40)) : '');
        }
        $lines[] = '📝 نام سرویس: <b>'.e(self::clip($product, 64)).'</b>';

        $gb = $plan?->data_limit_gb ?? ($order?->meta['custom_gb'] ?? ($order?->meta['trial_gb'] ?? null));
        $days = $plan?->duration_days ?? ($order?->meta['custom_days'] ?? ($order?->meta['trial_days'] ?? null));
        if ($gb !== null || $days !== null) {
            $lines[] = '📊 حجم سرویس: '.($gb !== null ? (Ui::gb((float) $gb).' گیگ') : 'نامحدود');
            // A plan says its own length, hours included; a custom build or a trial is counted in days.
            $lines[] = '⏰ مدت سرویس: '.($plan ? $plan->durationLabel() : ($days !== null ? ((int) $days.' روز') : '—'));
        }
        // «👥 تعداد کاربر» chosen at purchase — it alters what gets built AND is part of the amount
        // below, so the reviewer holding a plan's price against a larger transfer can see why.
        if ($order && ($users = UserCount::line($order)) !== null) {
            $lines[] = $users;
        }

        // The reviewer is holding this message against a bank statement. A price that is lower than
        // the catalogue for a reason nobody states reads as a customer who paid too little.
        if ($order) {
            foreach (PriceBreakdown::lines($order) as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = '💰 مبلغ پرداختی: <b>'.number_format((int) $payment->amount).'</b> تومان';

        // …and whether that figure is still today's price. See priceDrift().
        if ($drift = self::priceDrift($order)) {
            $lines[] = $drift;
        }

        return $lines;
    }

    /**
     * «این کاربر همون قیمت قدیم که ۱۲۰ بوده … روی ۱۲۰ هزار تومن تخفیف گرفته»
     *
     * A card-to-card order fixes its price the moment the customer taps buy, and then waits — for
     * the transfer, for the receipt, and for a human to open it. Three days is ordinary. If the
     * seller raises the plan in that window, the reviewer approves an old quote without ever being
     * told it is old: the caption shows the plan, the discount and the amount, all of which look
     * exactly like a correct order, because they WERE correct when it was made.
     *
     * Re-pricing at approval is not the answer — the customer has already transferred the amount
     * they were quoted, and moving it afterwards is the worse wrong. So the drift is SHOWN, on the
     * one screen where somebody is deciding, and the seller can take the order or reject it.
     *
     * Deliberately not in PriceBreakdown::lines(): those lines are also rendered on the customer's
     * invoice and with their delivered config, and «the price went up since you ordered» is not a
     * thing to tell a buyer who paid what they were asked.
     *
     * Never throws and never guesses: no plan, no stored base, or a quote that cannot be rebuilt
     * (the buyer's group or reseller status has since changed, say) all mean silence.
     */
    private static function priceDrift(?Order $order): ?string
    {
        $plan = $order?->plan;
        // The PLAN's part of the base: the extra users chosen on the invoice (UserCount) are added to `base_amount` on top of the plan's quote, and compared
        // whole against today's quote every such order read as «the price changed» when it had not.
        $base = (int) ($order->meta['base_amount'] ?? 0)
            - (int) ($order->meta['users_charge'] ?? 0)
            - (int) (is_array($order->meta['bump'] ?? null) ? ($order->meta['bump']['price'] ?? 0) : 0);

        if (! $plan || $base <= 0) {
            return null;
        }

        try {
            $buyer = $order->botUser;
            $location = ($order->meta['location_id'] ?? null)
                ? Location::find($order->meta['location_id'])
                : null;

            $now = (int) app(PricingService::class)
                ->quote($plan, $location, $buyer?->activeReseller(), $buyer)['amount'];
        } catch (Throwable) {
            return null;
        }

        if ($now <= 0 || $now === $base) {
            return null;
        }

        $days = $order->created_at ? (int) $order->created_at->diffInDays(now()) : 0;
        $age = $days > 0 ? ' — سفارش '.Num::persian((string) $days).' روز پیش ثبت شده' : '';

        return '⚠️ قیمت این پلن از زمان ثبت سفارش تغییر کرده: '
            .'<b>'.number_format($base).'</b> ← <b>'.number_format($now).'</b> تومان'.$age;
    }

    /**
     * Where the money was supposed to land. The holder name was already being stored by
     * CardToCardProvider and simply never shown — yet it is half of "did they pay the right
     * account?", the question this whole message exists to answer.
     *
     * @return list<string>
     */
    private static function receiptDepositLines(Payment $payment): array
    {
        // The shop's own wallet paid BY HAND (offlinecrypto): which coin/network/address the customer was shown, the exact
        // amount, and whatever proof they filed. Nothing here was checked on a chain — the reviewer looks it up.
        if ($payment->rail === OfflineCrypto::RAIL) {
            $p = $payment->payload ?? [];
            $lines = [
                '🪙 ارز: '.e(self::clip($p['oc_coin'] ?? null, 12)).(($p['oc_network'] ?? '') !== '' ? ' · 🌐 '.e(self::clip($p['oc_network'], 30)) : ''),
                '🏦 آدرس: <code>'.e(self::clip($p['oc_address'] ?? null, 64)).'</code>',
            ];
            if (($p['oc_memo'] ?? '') !== '') {
                $lines[] = '📝 ممو: <code>'.e(self::clip($p['oc_memo'], 40)).'</code>';
            }
            $lines[] = '🎯 مبلغ فاکتور: <code>'.e(self::clip($p['oc_amount'] ?? null, 24)).'</code> '.e(self::clip($p['oc_coin'] ?? null, 12));
            if (($rate = (int) ($p['oc_rate'] ?? 0)) > 0) {
                $lines[] = '💱 نرخ: '.number_format($rate).' تومان';
            }
            // The invoice froze a rate; proof filed long after it may be worth less than the price by now.
            $filed = $payment->submittedAt();
            if ($filed && $payment->created_at && ($hours = (int) $payment->created_at->diffInHours($filed)) >= OfflineCryptoProvider::VALID_HOURS) {
                $lines[] = '⏳ مدرک '.$hours.' ساعت بعد از صدور فاکتور آمده؛ نرخ روز را با نرخ بالا مقایسه کنید.';
            }
            $txid = trim((string) ($payment->txid ?? ''));
            $lines[] = '🔗 TXID: '.($txid !== '' ? '<code>'.e(self::clip($txid, 128)).'</code>' : '—');
            $lines[] = trim((string) $payment->receipt_path) !== '' ? '📸 عکس رسید: پیوست است' : '📸 عکس رسید: —';

            return $lines;
        }

        $card = $payment->payload['card_number'] ?? null;
        if (! $card) {
            return [];
        }

        $lines = ['💳 شماره کارت: <code>'.e(self::clip($card, 32)).'</code>'];
        if ($holder = self::clip($payment->payload['card_holder'] ?? null, 48)) {
            $lines[] = '🧑 نگهدارنده کارت: '.e($holder);
        }

        // The figure the customer was told to transfer, when it differs from the plan price. The
        // reviewer is comparing this message against a bank statement, and the statement shows the
        // payable amount — so showing only the price makes them hunt for a number that isn't there.
        $expected = (int) ($payment->expected_amount ?? 0);
        if ($expected > 0 && $expected !== (int) $payment->amount) {
            $lines[] = '🎯 مبلغ دقیق درخواستی: <code>'.number_format($expected).'</code> تومان';
        }

        return $lines;
    }

    /**
     * Fallback for the rare caption that would breach Telegram's limit: same facts, no section
     * chrome. Better a dense message than a send Telegram refuses.
     */
    public static function compactCaption(Payment $payment, ?string $source = null, ?string $decision = null): string
    {
        $order = $payment->order;
        $u = $order?->botUser;
        $isTopup = (bool) ($order?->meta['wallet_topup'] ?? false);

        $lines = ['<b>❗️ | '.(isset($order?->meta['reseller_credit']) ? '🤝 شارژ اعتبار نمایندگی' : ($isTopup ? '💳 شارژ کیف پول' : '🧾 خرید جدید')).' ( '.Payment::railLabel($payment->rail).' )</b>'];
        $lines = [
            ...$lines,
            ...self::receiptUserLines($u),
            ...($isTopup ? self::receiptTopupLines($payment, compact: true) : [...self::receiptServiceLines($payment, $order)]),
            ...self::receiptDepositLines($payment),
        ];
        if ($decision === null && ($clock = AutoReceiptApproval::cardLine($payment))) {
            $lines[] = $clock;
        }
        // Even in the fallback the verdict travels with the record: this is the form a receipt with a
        // long plan name lands in, and a reviewer looking one up six weeks later needs both halves.
        if ($decision !== null && trim($decision) !== '') {
            $lines[] = '🧑‍⚖️ '.trim(str_replace("\n", ' · ', $decision));
        }

        $lines[] = '🏷 <code>'.e($order?->tracking_number ?? '—').'</code>'
            .' · 🗓 '.Jalali::dateTime($order?->created_at ?? $payment->created_at)
            .($source ? ' · 🔹 '.e($source) : '');

        return implode("\n", $lines);
    }

    /**
     * Mini-app card receipt: notify tenant admins with the uploaded image + approve/reject buttons,
     * feeding the exact same review pipeline as an in-bot receipt (decide → markPaid).
     */
    public static function send(Tenant $tenant, Payment $payment, string $absPath, BotUser $user): void
    {
        $caption = self::caption($payment, 'مینی‌اپ');
        $kb = ReviewKeyboard::of($payment);

        // TelegramSender rather than BotFactory: this fires on the PAID-ORDER path, using the same
        // token the customer's own config delivery uses. A private Nutgram here would spend that
        // token's budget outside the gate, and a 429 would count as a failure instead of being
        // waited out — losing the receipt notification for a payment that has already been made.
        $bot = TelegramSender::bot($tenant);

        if (! $bot) {
            return;
        }
        // Same destination as an in-bot receipt — «📍 مقصد رسیدها», see ReceiptReview::plan() — and
        // every copy recorded, so a decision on one redraws the rest.
        $plan = ReceiptReview::plan($tenant);
        $deliver = function (int|string $chatId, ?int $thread) use ($bot, $absPath, $caption, $kb, $payment): bool {
            try {
                $message = $bot->sendPhoto(photo: InputFile::make(fopen($absPath, 'rb'), 'receipt.jpg'), chat_id: $chatId, message_thread_id: $thread, caption: $caption, parse_mode: 'HTML', reply_markup: $kb);
            } catch (Throwable) {
                // Telegram can reject an odd/small image (IMAGE_PROCESS_FAILED) — still deliver it as a file.
                try {
                    $message = $bot->sendDocument(document: InputFile::make(fopen($absPath, 'rb'), 'receipt.jpg'), chat_id: $chatId, message_thread_id: $thread, caption: $caption, parse_mode: 'HTML', reply_markup: $kb);
                } catch (Throwable $e2) {
                    report($e2);

                    return false;
                }
            }
            ReceiptReview::record($payment, $chatId, $message?->message_id);

            return true;
        };

        $delivered = false;
        if ($plan['channel']) {
            $delivered = $deliver($plan['channel']['chat_id'], $plan['channel']['thread_id'] ?? null);
        }
        foreach ($plan['dms'] as $adminId) {
            $delivered = $deliver((int) $adminId, null) || $delivered;
        }

        // The channel refused it (demoted / deleted / rate-limited), or none is connected → fall back
        // to the reviewers' DMs so the customer is not left waiting on a review nobody can see.
        if (! $delivered) {
            foreach ($plan['fallback'] as $adminId) {
                $delivered = $deliver((int) $adminId, null) || $delivered;
            }
        }
        // «Only DMs» and every DM refused → the shop's own orders channel (ReceiptReview::plan()).
        if (! $delivered && ($fallbackChannel = $plan['fallback_channel'] ?? null)) {
            $delivered = $deliver($fallbackChannel['chat_id'], $fallbackChannel['thread_id'] ?? null);
        }
        // This path has no queue retry behind it, so nobody reached is said out loud right here.
        if ($delivered) {
            $payment->update(['receipt_delivered_at' => $payment->receipt_delivered_at ?? now()]);
        } else {
            ReceiptReview::alertUndelivered($payment);
        }
    }

    /** Alert admins once when the same receipt was already used on a confirmed payment. */
    public static function sendDuplicate(Tenant $tenant, Payment $payment, BotUser $user, string $media, bool $local): void
    {
        if ($payment->payload['duplicate_receipt_alerted_at'] ?? null) {
            return;
        }
        $payment->update(['payload' => array_merge($payment->payload ?? [], [
            'duplicate_receipt_alerted_at' => now()->toIso8601String(),
        ])]);
        $caption = self::caption($payment->fresh(), $local ? 'مینی‌اپ' : null)
            ."\n\n<b>🚨 هشدار خودکار: این تصویر قبلاً روی یک پرداخت تأییدشده استفاده شده است.</b>";
        $kb = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('❌ رد با علت تکراری', callback_data: "prej:{$payment->id}:duplicate"),
            new InlineKeyboardButton('⛔ رد + بلاک فوری', callback_data: "prejban:{$payment->id}:duplicate", style: Ui::DESTRUCTIVE),
        );

        $reviewBot = TelegramSender::bot($tenant);

        if (! $reviewBot) {
            return;
        }
        // The same people a receipt goes to — a duplicate is a receipt, and only a reviewer can act on
        // its two buttons. The channel (if the plan has one) carries its topic; a DM has none.
        $plan = ReceiptReview::plan($tenant);
        $targets = array_merge(
            $plan['channel'] ? [[$plan['channel']['chat_id'], $plan['channel']['thread_id'] ?? null]] : [],
            array_map(fn (int $id): array => [$id, null], $plan['dms'] !== [] || $plan['channel'] ? $plan['dms'] : $plan['fallback']),
        );

        foreach ($targets as [$chatId, $thread]) {
            $photo = fn () => $local ? InputFile::make(fopen($media, 'rb'), 'duplicate-receipt.jpg') : $media;
            try {
                $reviewBot->sendPhoto(photo: $photo(), chat_id: $chatId, message_thread_id: $thread, caption: $caption, parse_mode: 'HTML', reply_markup: $kb);
            } catch (Throwable) {
                try {
                    $reviewBot->sendDocument(document: $photo(), chat_id: $chatId, message_thread_id: $thread, caption: $caption, parse_mode: 'HTML', reply_markup: $kb);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }
}
