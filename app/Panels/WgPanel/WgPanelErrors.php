<?php

namespace App\Panels\WgPanel;

/**
 * WGPanel's error codes in the seller's language (ErrorEnvelope in the panel's openapi.yaml).
 *
 * Only the codes the bot's own calls can run into, and only where the sentence names something the
 * seller can change. The rest — `internal_error`, `invalid_request` from a body this adapter built —
 * stay untranslated on purpose and are logged: a guessed explanation sends a seller to change the
 * wrong setting (see ProvisionErrorText).
 */
final class WgPanelErrors
{
    private const MESSAGES = [
        'unauthorized' => 'کلید API پنل وایرگارد پذیرفته نشد. شناسه و Secret کلید را در «✏️ ویرایش» پنل دوباره وارد کنید؛ اگر کلید را چرخانده‌اید (rotate)، Secret جدید را بگذارید.',
        'invalid_timestamp' => 'پنل وایرگارد زمان درخواست را نپذیرفت. ساعت سرور ربات باید دقیق باشد (اختلاف کمتر از ۵ دقیقه)؛ NTP سرور را بررسی کنید.',
        'stale_timestamp' => 'پنل وایرگارد زمان درخواست را نپذیرفت. ساعت سرور ربات باید دقیق باشد (اختلاف کمتر از ۵ دقیقه)؛ NTP سرور را بررسی کنید.',
        'forbidden' => 'کلید API پنل وایرگارد اجازهٔ این کار را ندارد. در پنل کلیدی با هر پنج دسترسی read، create، update، suspend و delete بسازید.',
        'node_group_not_allowed' => 'کلید API پنل وایرگارد به این گروه نود دسترسی ندارد. گروه نود (node group) کلید را در پنل بررسی کنید.',
        'account_not_found' => 'این سرویس روی پنل وایرگارد پیدا نشد — احتمالاً مستقیماً از خود پنل حذف شده است. «🔄 تلاش مجدد» چاره‌اش نیست؛ سرویس باید دوباره ساخته شود.',
        'no_available_node' => 'هیچ نود وایرگاردی جای خالی ندارد یا همهٔ نودها خاموش‌اند. در پنل نود اضافه کنید یا ظرفیت نودها را بالا ببرید، بعد «🔄 تلاش مجدد» را بزنید.',
        'node_capacity_exceeded' => 'ظرفیت این نود وایرگارد پر است. در پنل ظرفیت نود را بالا ببرید یا نود دیگری اضافه کنید، بعد «🔄 تلاش مجدد» را بزنید.',
        'node_not_registered' => 'نود وایرگارد هنوز به پنل وصل نشده است (ثبت agent کامل نشده). نصب نود را تمام کنید، بعد «🔄 تلاش مجدد» را بزنید.',
        'no_peers' => 'این سرویس هنوز روی هیچ نودی ساخته نشده، پس فایل کانفیگی ندارد. اتصال نودها را در پنل وایرگارد بررسی کنید.',
        'node_missing_public_key' => 'نود وایرگارد هنوز کلید عمومی خودش را به پنل گزارش نکرده است؛ چند دقیقه بعد دوباره امتحان کنید.',
        'external_ref_taken' => 'این سفارش قبلاً روی پنل وایرگارد ساخته شده ولی سرویسش قابل برداشتن نبود. با پشتیبانی پنل بررسی کنید.',
        'reseller_disabled' => 'حساب نمایندگی صاحب این کلید API روی پنل وایرگارد غیرفعال است.',
        'reseller_expired' => 'مهلت حساب نمایندگی صاحب این کلید API روی پنل وایرگارد تمام شده است.',
        'account_disabled' => 'حساب نمایندگی صاحب این کلید API روی پنل وایرگارد غیرفعال است.',
        // A seller's key acts inside its reseller account on the panel, with that account's limits.
        'reseller_account_limit_reached' => 'سقف تعداد سرویس حساب نمایندگی شما روی پنل وایرگارد پر شده است. از مدیر پنل بخواهید سقف را بالا ببرد یا سرویس‌های منقضی را حذف کنید، بعد «🔄 تلاش مجدد» را بزنید.',
        'reseller_data_credit_exceeded' => 'اعتبار حجم حساب نمایندگی شما روی پنل وایرگارد برای این سرویس کافی نیست. از مدیر پنل بخواهید اعتبار حجم را شارژ کند، بعد «🔄 تلاش مجدد» را بزنید.',
        'reseller_unlimited_not_allowed' => 'حساب نمایندگی شما روی پنل وایرگارد اجازهٔ سرویس «حجم نامحدود» ندارد. روی این سرور فقط پلن حجمی بفروشید.',
        'reseller_expiry_too_long' => 'مدت این سرویس از سقفی که پنل وایرگارد برای حساب نمایندگی شما گذاشته بیشتر است. پلن کوتاه‌تری روی این سرور بفروشید یا از مدیر پنل بخواهید سقف را بالا ببرد.',
        'reseller_expiry_required' => 'حساب نمایندگی شما روی پنل وایرگارد فقط سرویس زمان‌دار می‌سازد. روی این سرور پلن بدون تاریخ انقضا نفروشید.',
        'reseller_node_group_not_allowed' => 'حساب نمایندگی شما به گروه نود این سرویس دسترسی ندارد. گروه نود را در پنل بررسی کنید.',
        'quota_exhausted' => 'حجم این سرویس تمام شده و پنل وایرگارد تا حجم اضافه نشود روشنش نمی‌کند. اول «افزایش حجم» یا تمدید بزنید.',
        'account_suspended_by_admin' => 'این سرویس را مدیر پنل وایرگارد غیرفعال کرده و فقط خود او می‌تواند دوباره فعالش کند.',
        'node_not_found' => 'نودی که این لوکیشن به آن اشاره می‌کند روی پنل وایرگارد نیست. شناسهٔ لوکیشن را «auto» یا شناسهٔ درست یک نود بگذارید.',
        // v3 of the panel.
        'rate_limited' => 'پنل وایرگارد درخواست‌های ربات را موقتاً محدود کرد (تعداد درخواست در ثانیه از سقف کلید API بیشتر شده بود). ربات خودش چند بار صبر کرد و دوباره امتحان کرد؛ چند لحظه بعد «🔄 تلاش مجدد» را بزنید. اگر مکرر پیش می‌آید، سقف درخواست کلید را در صفحهٔ «کلیدهای API» پنل بالا ببرید.',
        'invalid_cursor' => 'پنل وایرگارد نشانی صفحهٔ بعدیِ فهرست سرویس‌ها را نپذیرفت. ربات فهرست را از ابتدا دوباره می‌خواند؛ چند لحظه بعد «🔄 تلاش مجدد» را بزنید.',
        'webhooks_forbidden' => 'کلید API پنل وایرگارد دسترسی «webhooks» ندارد، پس اعلان لحظه‌ای فعال نشد. این دسترسی را در صفحهٔ «کلیدهای API» پنل به کلید اضافه کنید، بعد «🔄 تلاش مجدد» را بزنید.',
        'webhook_url_blocked' => 'پنل وایرگارد نشانی ربات را نپذیرفت چون آدرس عمومی (https) نیست یا به شبکهٔ داخلی اشاره می‌کند. آدرس عمومی ربات (TELEGRAM_WEBHOOK_BASE_URL) را درست کنید، بعد «🔄 تلاش مجدد» را بزنید.',
        'webhook_not_found' => 'این وب‌هوک روی پنل وایرگارد پیدا نشد (شاید از خود پنل حذف شده). «🔄 تلاش مجدد» آن را دوباره می‌سازد.',
        // Ours, not the panel's: a 3xx, which the adapter refuses to follow (it would turn a POST into a GET).
        'redirected' => 'آدرس پنل وایرگارد به آدرس دیگری ریدایرکت می‌شود. آدرس نهایی (معمولاً با https) را در «✏️ ویرایش ← آدرس» پنل بگذارید.',
    ];

    /**
     * `invalid_request` is one code for every malformed body, so it is explained only where the panel's
     * own words name the v3 field the seller can actually change.
     */
    private const INVALID_REQUEST = [
        'hold_duration_days' => 'مدت «شروع از اولین اتصال» باید بین ۱ تا ۳۶۵۰ روز باشد. مدت پلن را در بازهٔ مجاز بگذارید یا پلن را روی «از لحظهٔ خرید» برگردانید.',
        'hold_deadline_days' => 'مهلت فعال‌سازی خودکار سرویس باید بین ۱ تا ۳۶۵۰ روز باشد.',
        'on_hold' => 'پنل وایرگارد سرویسِ «شروع از اولین اتصال» را با این تاریخ انقضا نپذیرفت. پلن را موقتاً روی «از لحظهٔ خرید» بگذارید و به پشتیبانی پنل خبر دهید.',
        'reset_strategy' => 'نوع ریست حجم این پلن را پنل وایرگارد نپذیرفت؛ فقط روزانه، هفتگی، ماهانه، سالانه یا بدون ریست ممکن است.',
    ];

    public static function persian(?string $code, ?string $message = null): ?string
    {
        if ($code === 'invalid_request' && $message !== null) {
            foreach (self::INVALID_REQUEST as $field => $text) {
                if (str_contains($message, $field)) {
                    return $text;
                }
            }
        }

        return $code !== null ? (self::MESSAGES[$code] ?? null) : null;
    }

    /** Codes that retrying the same request cannot fix. */
    public static function isPermanent(?string $code): bool
    {
        return in_array($code, [
            'unauthorized', 'forbidden', 'node_group_not_allowed', 'account_not_found', 'reseller_disabled', 'reseller_expired',
            'account_disabled', 'reseller_unlimited_not_allowed', 'reseller_expiry_required', 'reseller_expiry_too_long',
            'reseller_node_group_not_allowed', 'account_suspended_by_admin', 'node_not_found', 'redirected', 'quota_exhausted', 'webhook_url_blocked',
        ], true);
    }
}
