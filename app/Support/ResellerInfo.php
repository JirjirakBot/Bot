<?php

namespace App\Support;

use App\Models\Reseller;

/**
 * Renders a reseller's own level (N / N2 ladder: credit floor, debt ceiling, expiry) and what it
 * allows. Shown in the reseller panel, the reseller's sub-bot admin and the owner's reseller card, so
 * the text is built once here.
 */
final class ResellerInfo
{
    /** The reseller-facing «سطح و محدودیت‌ها» body — same text in the parent bot and their own bot. */
    public static function resellerText(Reseller $reseller): string
    {
        $credit = (int) $reseller->credit;
        $floor = $reseller->creditFloor();
        // What they can actually spend right now: everything down to the floor (0 for N, the
        // negative debt ceiling for N2). This is the number that decides whether a sale goes through.
        $spendable = $credit - $floor;

        $lines = [
            "🎖 سطح و محدودیت‌های نمایندگی\n━━━━━━━━━━━━━━",
            '🏅 سطح: '.$reseller->tierLabel(),
            '💳 اعتبار فعلی: '.number_format($credit).' تومان',
            '🟢 قابل استفاده تا سقف: '.number_format(max(0, $spendable)).' تومان',
            '٪ تخفیف خرید شما: '.$reseller->discountLabel(),
        ];

        if ($reseller->isAdvanced()) {
            $lines[] = '🧾 سقف بدهی مجاز: '.number_format((int) $reseller->credit_ceiling).' تومان';
            $lines[] = '⏳ انقضای نمایندگی: '
                .($reseller->expires_at
                    ? Jalali::date($reseller->expires_at).($reseller->isExpired() ? ' ⛔️ منقضی' : '')
                    : 'بدون انقضا');
        } else {
            // Saying what the OTHER tier would give them is the whole point of showing a ladder.
            $lines[] = '🧾 سقف بدهی مجاز: — (فقط در سطح پیشرفته/N2)';
        }

        if ((int) $reseller->monthly_min > 0) {
            $lines[] = '🎯 کف خرید ماهانه: '.number_format((int) $reseller->monthly_min).' تومان';
        }

        $hidden = is_array($reseller->limits['hidden_panels'] ?? null) ? count($reseller->limits['hidden_panels']) : 0;
        if ($hidden > 0) {
            $lines[] = "🚫 سرورهای غیرقابل فروش برای شما: {$hidden} مورد";
        }

        $bots = $reseller->liveBots()->orderBy('id')->get();
        $names = $bots->map(fn ($b) => $b->bot_username ? '@'.$b->bot_username : '#'.$b->id)->implode('، ');
        $lines[] = '🤖 ربات‌های اختصاصی: '.($bots->isEmpty() ? 'تنظیم نشده' : $names)
            .' ('.$bots->count().' از '.$reseller->maxBots().')';

        $lines[] = "\n".self::capabilityText($reseller);

        if ($reseller->status !== 'active') {
            $lines[] = "\n⛔️ نمایندگی شما در حال حاضر فعال نیست؛ فروش انجام نمی‌شود.";
        } elseif ($spendable <= 0) {
            $lines[] = "\n⚠️ اعتبار قابل استفاده شما تمام شده — تا شارژ مجدد، فروش جدید ثبت نمی‌شود.";
        }

        return implode("\n", $lines);
    }

    /**
     * What this reseller can and cannot do, one ✅/❌ line each — only capabilities whose gate can be
     * read from real state. (`allow_sub_resellers` is deliberately absent: nothing in the bot enforces it.)
     *
     * @return list<array{0:string,1:bool,2:string}> label, on?, detail
     */
    public static function capabilities(Reseller $reseller): array
    {
        $parent = $reseller->parentTenant;
        $exempt = Exemptions::forReseller($reseller);

        // The builder is open to a reseller on a price level whatever the shop's switch says, and to
        // everybody when the parent's «سرویس دلخواه» switch is on (CustomServiceScreen::availableTo).
        $custom = $parent !== null
            && ($parent->switch('custom_service', false) || $reseller->levelPerGb() !== null);
        $customWhy = $reseller->levelPerGb() !== null
            ? 'با قیمت سطح قیمت شما'
            : ($custom ? 'فعال در فروشگاه' : 'فروشنده این قابلیت را روشن نکرده');

        return [
            ['فروش با قیمت نمایندگی', $reseller->isTrading(), $reseller->isTrading() ? '' : ($reseller->isExpired() ? 'نمایندگی منقضی شده' : 'نمایندگی فعال نیست')],
            ['ربات اختصاصی', $reseller->maxBots() > 0, $reseller->maxBots() > 0 ? 'تا '.$reseller->maxBots().' ربات' : 'سقف ربات صفر است'],
            ['سرویس دلخواه (حجم و زمان دلخواه)', $custom, $customWhy],
            ['وب‌سرویس API', (bool) $reseller->api_enabled, $reseller->api_enabled ? '' : 'برای فعال‌سازی با مدیر فروشگاه هماهنگ کنید'],
            ['کد تخفیف برای مشتریان ربات شما', ResellerDiscountCodes::allows($reseller, ResellerDiscountCodes::SUB), ''],
            ['کد تخفیف روی خرید خودتان', ResellerDiscountCodes::allows($reseller, ResellerDiscountCodes::OWN), ''],
            ['سطح قیمت (قیمت هر گیگ)', $reseller->levelPerGb() !== null, $reseller->levelPerGb() !== null ? '' : 'قیمت بر پایهٔ درصد تخفیف است'],
            ['سقف بدهی (N2)', $reseller->isAdvanced() && (int) $reseller->credit_ceiling > 0, $reseller->isAdvanced() ? '' : 'فقط سطح پیشرفته'],
            ['معافیت از پرداخت خرید', in_array(Exemptions::PURCHASE, $exempt, true), ''],
            ['معافیت از پرداخت تمدید', in_array(Exemptions::RENEW, $exempt, true), ''],
            ['معافیت از پرداخت ارتقاء', in_array(Exemptions::UPGRADE, $exempt, true), ''],
            ['معافیت از پرداخت سرویس‌های آماده', in_array(Exemptions::DIGITAL, $exempt, true), ''],
            ['معافیت از محدودیت تست', in_array(Exemptions::TRIAL, $exempt, true), ''],
        ];
    }

    /** «🧩 قابلیت‌ها» — the ✅/❌ list, shared by the reseller's own screen and the owner's card. */
    public static function capabilityText(Reseller $reseller): string
    {
        $out = ['🧩 وضعیت قابلیت‌ها'];
        foreach (self::capabilities($reseller) as [$label, $on, $why]) {
            $out[] = ($on ? '✅ ' : '❌ ').$label.($why !== '' ? " — {$why}" : '');
        }

        return implode("\n", $out);
    }
}
