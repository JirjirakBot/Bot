<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\Payment;
use App\Models\Tenant;

/**
 * The words and small rules of a human's decision on a receipt, free of any Telegram context.
 *
 * PaymentReviewScreen draws them on the receipt a reviewer tapped; the mini app's staff pages say
 * the same things in a JSON answer and on every other copy of the receipt. They were inline in the
 * screen, so they live here
 * once, and both callers read them.
 */
final class ReceiptDecision
{
    /** Who decided, as the receipt records it: @username, else the first name, else the Telegram id. */
    public static function actorName(?string $username, ?string $firstName, int $telegramId): string
    {
        if ($username !== null && $username !== '') {
            return '@'.$username;
        }
        $name = trim((string) $firstName);

        return $name !== '' ? $name : (string) $telegramId;
    }

    /** Is the customer behind this receipt one of the shop's own admins? An admin is never blocked by a rejection. */
    public static function buyerIsAdmin(Guards $guards, Tenant $tenant, Payment $payment): bool
    {
        $buyer = $payment->order?->botUser;

        return $buyer !== null && $guards->isAdmin($tenant, (int) $buyer->telegram_id);
    }

    /**
     * What the approval left unsaid: why a receipt that is still open was NOT confirmed. Null when the
     * approval went through (or was lost to a concurrent reviewer, which has its own sentence).
     *
     * @param  array<string, mixed>  $result  PaymentReviewService::approve()'s answer
     * @return array{code: string, text: string}|null
     */
    public static function unprocessed(array $result, Payment $payment): ?array
    {
        $order = $result['order'] ?? null;

        // The receipt is still open but its order is not — paid another way (the wallet, a
        // gateway) while this transfer waited. Saying «someone else reviewed it» sent the
        // reviewer away from a customer who has, by their own approval, paid twice.
        if ($result['order_settled'] ?? false) {
            return ['code' => 'order_settled', 'text' => "⚠️ سفارش این رسید قبلاً از راه دیگری پرداخت شده و رسید روی آن اعمال نشد.\n"
                .'🏷 کد پیگیری: '.($order?->tracking_number ?? '—')."\n"
                .'💳 مبلغ رسید: '.number_format((int) $payment->amount)." تومان\n\n"
                .'اگر این مبلغ واقعاً واریز شده، آن را به کیف پول مشتری برگردانید؛ وگرنه رسید را رد کنید.'];
        }

        // The order's total went up after this receipt's invoice was drawn: nobody else decided it.
        if ($result['stale'] ?? false) {
            return ['code' => 'stale', 'text' => "⚠️ مبلغ سفارش این رسید بعد از صدور فاکتورش تغییر کرده و رسید روی آن اعمال نشد.\n"
                .'🏷 کد پیگیری: '.($order?->tracking_number ?? '—')."\n"
                .'💳 مبلغ رسید: '.number_format((int) $payment->amount)." تومان\n"
                .'💰 مبلغ فعلی سفارش: '.number_format((int) $order?->amount)." تومان\n\n"
                .'مبلغ را به کیف پول مشتری برگردانید یا سفارش را دستی تکمیل کنید.'];
        }

        return null;
    }

    /** The sentence for an approval another reviewer had already made. */
    public const CONCURRENT = '⚠️ این پرداخت را کس دیگری هم‌زمان بررسی کرده بود؛ چیزی دوباره انجام نشد.';

    /**
     * The verdict appended to the receipt after an approval.
     *
     * The verdict is appended to the receipt, not substituted for it. Replacing the caption with
     * one line threw away who paid, how much, for which order and from which card — everything a
     * seller needs when they come back to this message weeks later to trace a payment.
     *
     * @param  array<string, mixed>  $result  PaymentReviewService::approve()'s answer, processed
     */
    public static function approvedVerdict(array $result, string $by): string
    {
        $order = $result['order'];
        $verdict = $result['topup']
            ? "✅ تأیید شد توسط {$by}\n👛 کیف پول شارژ شد".($result['cashback'] ? "\n🎁 کش‌بک: ".number_format((int) $result['cashback']).' تومان' : '')
            : "✅ تأیید شد توسط {$by}\n📦 سرویس در حال آماده‌سازی است";
        // «در حال آماده‌سازی» would be a lie about a renewal whose service has been deleted: the job
        // can only fail «account not found». Said on the receipt the reviewer is looking at, with
        // what to do, rather than left for the failure alert to explain later.
        if (! $result['topup'] && MoneyInFlight::targetGone($order)) {
            $verdict = "✅ تأیید شد توسط {$by}\n⚠️ سرویس این ".MoneyInFlight::kindLabel($order)
                .' حذف شده و سفارش انجام نمی‌شود — مبلغ را از «↩️ بازپرداخت به کاربر» برگردانید.';
        }

        return $verdict."\n🗓 ".Jalali::dateTime(now());
    }

    /**
     * The verdict appended to the receipt after a rejection.
     *
     * @param  array<string, mixed>  $result  PaymentReviewService::reject()'s answer, processed
     */
    public static function rejectedVerdict(array $result, string $by, bool $protectedAdmin): string
    {
        return '❌ رد شد توسط '.$by."\n📌 علت: {$result['reason']['admin']}\n"
            .($result['blocked'] ? '⛔ کاربر مسدود شد.' : ($protectedAdmin ? '🛡 حساب ادمین مسدود نشد.' : '🟢 کاربر مسدود نشد.'))
            ."\n🗓 ".Jalali::dateTime(now());
    }
}
