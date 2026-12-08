<?php

namespace App\Support;

use App\Models\Location;
use App\Models\Order;
use App\Services\MeteredBilling;

/**
 * The invoice as the customer reads it.
 *
 * Pulled out of the bot layer because an invoice is a rendering of an order and nothing more — the
 * mini-app wants the same text, and a screen is the wrong place to keep something two front ends
 * need. Its sibling is PaymentKeyboard: this is the words, that is the buttons.
 */
final class InvoiceView
{
    /** Telegram's cap on a message, in UTF-16 units of the text after entity parsing. */
    private const LIMIT = 4096;

    /** Room left for the notices callers put above the invoice («⚠️ کد تخفیف … برداشته شد», the name preview). */
    private const CALLER_HEADROOM = 400;

    /** Pre-invoice text for a pending order — includes gift/family notes when those modes are set. */
    public static function text(Order $order): string
    {
        $plan = $order->plan;
        $loc = ($order->meta['location_id'] ?? null)
            ? Location::with('panel')->find($order->meta['location_id'])
            : null;

        // The screen where a customer decides to part with money, so it gets the same treatment as
        // every other screen instead of the bare `label: value` list it used to be: a title and rule
        // like its neighbours, an emoji per field so the eye can find the amount, and the amount
        // itself last and bold — it is the number the decision turns on.
        $lines = [];
        // Escaped: these are seller-authored names rendered into an HTML-parsed message, so a plan
        // called «A & B» would otherwise break the parse and Telegram would reject the whole send.
        if ($loc?->panel?->name) {
            $lines[] = Ui::field('🖥', 'سرور', e($loc->panel->name));
        }
        // A custom build has no plan, and used to be invoiced as «پلن: —» with «حجم: نامحدود» on any
        // redraw (a discount code, the wallet's back button) — whatever the customer had built.
        $custom = ! $plan && (bool) ($order->meta['custom'] ?? false);
        // A ready product («🛍 محصول آماده» — a gift card, an account) is not a VPN plan, and its
        // invoice stops talking like one: «محصول», and no volume line unless it really has a cap.
        $product = ProductKind::isProduct($plan);
        $lines[] = Ui::field($product ? '🛍' : '📦', $product ? 'محصول' : 'پلن', e($plan?->name ?? ($custom ? CustomServiceName::of($order->tenant) : '—')));
        if ($loc?->name) {
            $lines[] = Ui::field('📍', 'لوکیشن', e($loc->name));
        }
        if ($plan?->hasExpiry()) {
            // For a held plan the duration is the whole selling point, and this invoice is the last
            // screen before payment — the one place the customer is definitely reading. Saying it
            // afterwards, on a service card with no end date, is too late to be reassuring.
            $lines[] = Ui::field(
                '⏳',
                'مدت',
                $plan->durationLabel().($plan->start_on_first_use ? ' (از اولین اتصال شما)' : ''),
            );
        } elseif ($custom) {
            $lines[] = Ui::field('⏳', 'مدت', Num::persian((string) (int) ($order->meta['custom_days'] ?? 0)).' روز');
        } elseif ($plan?->is_manual && ! $product) {
            // A pooled config genuinely can have no expiry, and zero days is how a seller says so.
            // Said out loud rather than left as a missing line: on a product whose whole
            // specification is three fields, an absent one reads as «the shop forgot», and the
            // volume line below already states «نامحدود» in the same situation.
            $lines[] = Ui::field('⏳', 'مدت', 'بدون انقضا');
        }
        // A metered plan is not «نامحدود» — that is what the panel is told, and repeating it to the
        // customer sells them unlimited traffic for the opening fee. What they are buying is a
        // connection whose traffic is billed to their wallet, and the invoice is the last screen
        // before they pay for it.
        if ($plan?->isMetered()) {
            // Asked of MeteredBilling rather than re-derived, because that is what will actually
            // bill the wallet. The copy here read `$order->tenant->branding` directly and missed the
            // OFFER SOURCE, so inside a reseller's sub-bot — whose own branding is empty — the last
            // screen before payment promised «هزینهٔ هر گیگ: ۰ تومان» and the sync then charged the
            // owner's real rate. An invoice and a bill must not answer this differently.
            $rate = MeteredBilling::rateForPlan($plan, $order->tenant);
            $lines[] = Ui::field('📊', 'حجم', 'مصرفی — به‌اندازهٔ استفاده');
            $lines[] = Ui::field('💳', 'هزینهٔ هر گیگ', Ui::toman($rate).' (از کیف پول)');
        } elseif ($custom) {
            $gb = (float) ($order->meta['custom_gb'] ?? 0);
            $lines[] = Ui::field('📊', 'حجم', $gb > 0 ? Num::persian(Ui::gb($gb)).' گیگ' : 'نامحدود');
        } elseif (! $product || (float) ($plan->data_limit_gb ?? 0) > 0) {
            $lines[] = Ui::field('📊', 'حجم', $plan ? $plan->customerVolumeLabel() : 'نامحدود');
        }
        // «👥 تعداد کاربر» chosen at purchase — the custom wizard's step or the invoice's chooser.
        if (($users = UserCount::line($order)) !== null) {
            $lines[] = $users;
        }

        // The seller's own sentence about this plan, on the last screen before payment.
        //
        // It sits after the specification and before the amount on purpose: it is the part that
        // answers «is this the right one for me», which is the question still open at the moment
        // somebody is looking at a price and deciding. Escaped like every other seller-authored
        // value here, and its own paragraph because it is prose, not a field.
        //
        // Its line breaks are kept as line breaks. This used to run through nl2br(), and Telegram
        // does NOT accept `<br>`: its HTML mode supports one fixed set of tags (b, i, u, s, span,
        // a, code, pre, blockquote) and answers anything else with «can't parse entities», which
        // fails the WHOLE send. So a seller who pressed Enter twice while describing a plan made
        // every invoice for that plan unsendable — the customer picked a location, or answered the
        // «نام اشتراک» step, and then nothing arrived at all. A newline needs no markup here.
        if ($plan && ($about = PlanLabel::paragraph($plan)) !== '') {
            $lines[] = '';
            $lines[] = '📝 '.e($about);
        }

        // The plan's and its category's info blocks («❓ سؤال متداول», «⚠️ هشدار», …), folded into one
        // expandable quote and held to a length budget — see InfoBlocks. Inserted at the END, once the
        // rest of the invoice is known: the description, a twelve-question order form and the price
        // lines share this message, and blocks sized without them pushed a full invoice past 4096 —
        // a «message is too long» that left the customer with no invoice at all.
        $infoAt = count($lines);

        $lines[] = '';
        // Why the amount is not the price on the button.
        //
        // A discount nobody asked for reads as a mistake in the shop: «مبالغ خرید رو ۱۵٪ کمتر
        // میزنه بدون اینکه کد تخفیف وارد کنه — دلیلش چیه؟» is a real question a seller could not
        // answer, because the invoice showed one number and named no reason for it. Written only
        // when the order actually carries a reduction, so a full-price invoice is unchanged — and
        // shared with the admin notifications, which were still showing an unexplained figure.
        foreach (PriceBreakdown::lines($order) as $line) {
            $lines[] = $line;
        }
        $lines[] = Ui::field('💰', 'مبلغ قابل پرداخت', '<b>'.Ui::toman((int) $order->amount).'</b>');

        // What the customer told the shop, shown back before they pay. A form answered a few taps
        // ago is easy to have mistyped — a player id, an email — and this is the last moment it
        // costs nothing to fix. It is their own answer, so there is nothing here to withhold.
        // Inserted once the rest is known, held to what is left of the message (see below).
        $answersAt = count($lines);

        if ($plan?->isMetered()) {
            $lines[] = '';
            $lines[] = 'ℹ️ این سرویس سقف حجم ندارد؛ هزینهٔ مصرف به‌مرور از کیف پول شما کسر می‌شود.';
            $lines[] = 'با تمام‌شدن موجودی، سرویس موقتاً متوقف و پس از شارژ خودکار وصل می‌شود.';
        }

        $lines[] = '';
        $lines[] = '👇 روش پرداخت را انتخاب کنید:';

        // Twelve textarea answers are most of a message on their own, so they get what the rest of
        // the invoice leaves (display only — the order keeps every word), and the info blocks what
        // the answers leave in turn: the customer's own answers come before the shop's FAQ.
        $answers = $order->meta['answers'] ?? null;
        if (FormAnswers::lines($answers) !== []) {
            $room = self::LIMIT - self::visibleLength(Ui::screen('🧾 پیش‌فاکتور', ...$lines)) - self::CALLER_HEADROOM;
            array_splice($lines, $answersAt, 0, FormAnswers::lines($answers, html: true, budget: $room));
        }

        if ($plan) {
            $room = self::LIMIT - self::visibleLength(Ui::screen('🧾 پیش‌فاکتور', ...$lines)) - self::CALLER_HEADROOM;
            if ($room > 0 && ($info = InfoBlocks::invoiceHtml($plan, $room)) !== '') {
                array_splice($lines, $infoAt, 0, ['', $info]);
            }
        }

        return Ui::screen('🧾 پیش‌فاکتور', ...$lines);
    }

    private static function visibleLength(string $html): int
    {
        $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return intdiv(strlen(mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')), 2);
    }
}
