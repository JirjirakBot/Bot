<?php

namespace App\Support;

use App\Accounting\Money;
use App\Models\Order;

/**
 * How a price got from the catalogue to the number on the invoice.
 *
 * An order can be reduced twice, by two mechanisms that have nothing to do with each other: a
 * PRICING QUOTE — a customer group's percent, or a reseller's rate, applied when the order is
 * created — and then a DISCOUNT CODE the buyer applies on top. `meta['quote']['list']` records the
 * first, `meta['base_amount']` the price the second was computed off.
 *
 * ── Why this is one class and not a line in each screen ─────────────────────────────────────
 *
 * «مبالغ خرید رو ۱۵٪ کمتر براش میزنه بدون اینکه کد تخفیف وارد کنه. دلیلش چیه؟» — a seller could not
 * answer that because the invoice showed one number and named no reason for it. The invoice was
 * fixed; nothing else was. So an admin still watched a confirmed sale arrive at 160,000 against a
 * 200,000 catalogue price, and a receipt reviewer still compared a bank statement to a figure the
 * message never explained. The customer, the receipt reviewer and the sale notification are all
 * asking the same question, and there is no version of this where they should get different answers.
 *
 * ── The bug that having two copies produced ─────────────────────────────────────────────────
 *
 * The invoice's own version compared the list price against the FINAL amount, so an order carrying
 * both a group discount and a code attributed the whole reduction to the group — the code the buyer
 * had just entered vanished into a number labelled «تخفیف گروه». Splitting at `base_amount` is what
 * makes each line true: list → quote → base → code → paid.
 */
final class PriceBreakdown
{
    /**
     * The «why is this not the catalogue price» lines, or nothing at all for a full-price order.
     *
     * Only what was recorded ON the order is used. Recomputing would let a message printed today
     * explain itself with a price the seller changed yesterday, and an explanation that misstates a
     * discount is worse than one that stays quiet.
     *
     * @param  bool  $html  false for the plain-text notifications, which are sent without a parse mode
     * @return list<string>
     */
    public static function lines(Order $order, bool $html = true): array
    {
        // The split itself — which reduction was worth what — lives in Accounting\Money, because the
        // monthly «چقدر تخفیف دادم» report adds up exactly these two numbers across a period. Two
        // implementations of the same split is how the invoice and the report would come to disagree
        // about a mechanism the seller is deciding whether to keep.
        $split = Money::discountSplit($order);
        $quote = is_array($order->meta['quote'] ?? null) ? $order->meta['quote'] : null;

        $lines = [];

        if ($split['hasQuote'] && $quote !== null) {
            $lines[] = Ui::field('🏷', 'قیمت پلن', $html ? '<s>'.Ui::toman($split['list']).'</s>' : Ui::toman($split['list']));
            $lines[] = Ui::field('🎉', self::quoteReason($quote, $html), '−'.Ui::toman($split['quote']));
        }

        if ((int) ($order->meta['bonus_days_skipped'] ?? 0) > 0) {
            $lines[] = FixedTerms::NO_BONUS_DAYS;
        }

        // Shown whenever a code is on the order, even if it took nothing off: the invoice already
        // offers «❌ حذف تخفیف» in that case, and a control to remove something invisible is worse
        // than a line saying the code is there and worth zero.
        if ($split['hasCode']) {
            $code = trim((string) $order->discount_code);
            $label = 'کد تخفیف «'.($html ? e($code) : $code).'»';
            $lines[] = Ui::field('🎟', $label, '−'.Ui::toman($split['code']));
        }

        return $lines;
    }

    /**
     * What to call the first reduction. The group's own NAME is used when there is one, because
     * «تخفیف گروه ویژه» is an answer the seller can act on and «تخفیف» is not.
     *
     * @param  array<string,mixed>  $quote
     */
    private static function quoteReason(array $quote, bool $html): string
    {
        // As applied: a reseller's «12.5٪» printed as a whole «۱۳٪» did not add up to the line beside it.
        $percent = round(max(0.0, (float) ($quote['percent'] ?? 0)), 2);
        $figure = fmod($percent, 1.0) == 0.0 ? (string) (int) $percent : rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');
        $pct = $percent > 0 ? ' ('.Num::persian($figure).'٪)' : '';
        $name = trim((string) ($quote['name'] ?? ''));
        $name = $html ? e($name) : $name;

        return match ($quote['source'] ?? null) {
            'group' => 'تخفیف گروه'.($name !== '' ? ' «'.$name.'»' : ' کاربری').$pct,
            // A price the seller typed for this group and this plan — there is no percent to show.
            // The shop-wide sale: no name, the percent says it.
            'global' => 'تخفیف همگانی'.$pct,
            'group_price' => 'قیمت ویژه گروه'.($name !== '' ? ' «'.$name.'»' : ' کاربری'),
            // A reseller's name is only ever set by a «💲 سطح قیمت» (PricingService::quoteAmount):
            // «قیمت سطح «طلایی»» is the answer to «why this price», as a group's name is.
            'reseller' => $name !== '' ? 'قیمت سطح «'.$name.'»' : 'قیمت ویژه نمایندگی'.$pct,
            default => 'تخفیف'.$pct,
        };
    }
}
