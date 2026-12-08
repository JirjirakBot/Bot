<?php

namespace App\Panels\Ovira;

/**
 * Ovira's refusals in the seller's language.
 *
 * An adapter message reads «Ovira createAccount failed (HTTP 403) [account_blocked]: …». The bracketed
 * key is the panel's `code` when it sent one (token_invalid, token_ip, account_blocked …), else
 * `field_<name>` for a bad request field, else `http_<status>`. ProvisionErrorText and the add-panel
 * probe both turn that key into a sentence that names the thing the seller can change.
 *
 * Only keys the bot's own calls can run into, and only where the sentence says something to act on. The
 * rest stay untranslated on purpose and are logged: a guessed explanation sends a seller to change the
 * wrong setting.
 */
final class OviraErrors
{
    private const MESSAGES = [
        // The token itself (docs: «Token error codes»).
        'token_invalid' => 'توکن API پنل Ovira پذیرفته نشد: یا کامل کپی نشده (باید با ovk_ شروع شود)، یا در پنل حذف (Revoke) شده است. توکن تازه بسازید و در «✏️ ویرایش» پنل وارد کنید.',
        'token_expired' => 'توکن API پنل Ovira منقضی شده است. در Ovira ← Settings ← API توکن تازه بسازید (و بهتر است «Expiry» را بلندتر بگذارید) و در «✏️ ویرایش» پنل وارد کنید.',
        'token_ip' => 'پنل Ovira درخواست را رد کرد چون آی‌پی سرور ربات در فهرست «Allowed IPs» توکن نیست. آی‌پی سرور ربات را به Allowed IPs توکن اضافه کنید (یا آن فهرست را خالی بگذارید).',
        'token_forbidden' => 'این کار با توکن API در Ovira ممکن نیست (فقط با ورود به خود پنل انجام می‌شود).',
        'token_limit' => 'حساب Ovira به سقف ۲۵ توکن API رسیده است. یکی از توکن‌های قدیمی را در Settings ← API حذف کنید.',

        // Seen on the add-panel probe: the token is valid but was made without what selling needs.
        'token_perms' => 'توکن API پنل Ovira معتبر است ولی دسترسی لازم برای فروش را ندارد. توکن تازه‌ای بسازید که دست‌کم clients.view، clients.create، clients.edit و clients.reset را داشته باشد (و برای خواندن لوکیشن‌ها groups.view و inbounds.view).',

        // The account behind the token: a reseller that is switched off, expired, or out of traffic.
        'account_blocked' => 'حساب (نماینده) صاحب توکن در Ovira غیرفعال، منقضی یا بدون حجم است، پس پنل ساخت و تمدید را رد می‌کند. از مدیر پنل بخواهید حجم یا مدت حساب را تمدید کند؛ بعد «🔄 تلاش مجدد» را بزنید.',

        // A 404 that is no JSON «client not found»: the address routes nowhere (the adapter files it under this key).
        'wrong_path' => 'آدرس پنل Ovira به جایی نمی‌رسد: مسیر مخفی پنل (secret base path) اشتباه است یا در پنل عوض شده. «API base URL» را دوباره از Settings ← API کپی کنید و در «✏️ ویرایش» پنل بگذارید. تا آن موقع هیچ سرویسی «حذف‌شده» حساب نمی‌شود.',

        // A status with no code.
        'http_401' => 'ورود به پنل انجام نشد — توکن API پنل Ovira درست نیست. آن را در «✏️ ویرایش» پنل به‌روز کنید.',
        'license_limit' => 'لایسنس پنل Ovira به سقف خود رسیده است (مثلاً پلن رایگان فقط ۵ کلاینت فعال می‌دهد). کلاینت‌های اضافه را حذف کنید یا لایسنس پنل را ارتقا دهید؛ بعد «🔄 تلاش مجدد» را بزنید.',
        'http_402' => 'پنل Ovira این تغییر را رد کرد: لایسنس، حجم کل (pool) نماینده یا سقف تعداد کلاینت حساب اجازه نمی‌دهد. از مدیر پنل بخواهید حجم یا سقف را بالا ببرد.',
        'http_403' => 'توکن API پنل Ovira برای این کار دسترسی ندارد. در Settings ← API توکنی بسازید که دسترسی‌های clients.view، clients.create، clients.edit و clients.reset (و برای حذف clients.delete) را داشته باشد؛ برای خواندن لوکیشن‌ها groups.view و inbounds.view، و برای پایش نودها nodes.view هم لازم است.',
        'http_404' => 'این سرویس روی پنل Ovira پیدا نشد — احتمالاً مستقیماً از خود پنل حذف شده است. «🔄 تلاش مجدد» چاره‌اش نیست؛ سرویس باید دوباره ساخته شود.',
        'http_429' => 'پنل Ovira آی‌پی سرور ربات را به‌دلیل تعداد زیاد درخواست ناموفق (مثلاً توکن اشتباه یا آی‌پی خارج از Allowed IPs) حدود ۱۰ دقیقه مسدود کرده است. اول علت خطاها را درست کنید، بعد کمی صبر کنید و «🔄 تلاش مجدد» را بزنید.',
        'http_500' => 'پنل Ovira هنگام انجام کار به خطای داخلی خورد. چند دقیقه بعد «🔄 تلاش مجدد» را بزنید؛ اگر تکرار شد لاگ خود پنل را ببینید.',
        'http_502' => 'پنل Ovira (یا پراکسی جلوی آن) پاسخ نداد. چند دقیقه بعد «🔄 تلاش مجدد» را بزنید.',
        'http_503' => 'پنل Ovira (یا پراکسی جلوی آن) پاسخ نداد. چند دقیقه بعد «🔄 تلاش مجدد» را بزنید.',
        'http_504' => 'پنل Ovira (یا پراکسی جلوی آن) در مهلت مقرر پاسخ نداد. چند دقیقه بعد «🔄 تلاش مجدد» را بزنید.',

        // A bad request field (docs: «Reseller errors a bot must handle»).
        'field_name' => 'نام سرویس را پنل Ovira نپذیرفت (باید ۲ تا ۴۸ حرف انگلیسی، رقم یا . - _ @ باشد و با حرف یا رقم شروع شود، و در کل پنل تکراری نباشد).',
        'field_instances' => 'لوکیشن این سرویس روی پنل Ovira معتبر نیست: اینباند حذف شده، یا (برای حساب نماینده) گروه یا اینباند مجاز مشخص نشده است. لوکیشن‌ها را دوباره همگام کنید و مطمئن شوید به حساب شما داده شده است.',
        'field_groups' => 'گروه این لوکیشن روی پنل Ovira وجود ندارد (شاید حذف شده) یا برای حساب شما مجاز نیست. گروه‌ها را دوباره همگام کنید.',
        'field_trafficLimit' => 'حجم این سرویس با قوانین حساب نماینده در Ovira نمی‌خواند (سقف حجم هر کلاینت، یا «بدون سقف» اجازه داده نشده). حجم پلن را در بازهٔ مجاز بگذارید یا محدودیت را در پنل بردارید.',
        'field_expireAt' => 'تاریخ پایان این سرویس با قوانین حساب نماینده در Ovira نمی‌خواند (سرویس باید تاریخ پایان داشته باشد و از «حداکثر مدت هر کلاینت» بیشتر نباشد). مدت پلن را کوتاه‌تر کنید یا محدودیت را در پنل بردارید.',
        'field_expireAfterDays' => 'مدت این سرویس از سقف «حداکثر مدت هر کلاینت» حساب نماینده در Ovira بیشتر است. مدت پلن را کوتاه‌تر کنید یا محدودیت را در پنل بردارید.',
        'field_days' => 'مدت تمدید از سقف «حداکثر مدت هر کلاینت» حساب نماینده در Ovira بیشتر است. مدت پلن را کوتاه‌تر کنید یا محدودیت را در پنل بردارید.',
        'field_bytes' => 'حجم افزوده‌شده از سقف «حداکثر حجم هر کلاینت» حساب نماینده در Ovira بیشتر است. حجم را کمتر کنید یا محدودیت را در پنل بردارید.',
        'field_maxDevices' => 'تعداد کاربر هم‌زمان (maxDevices) از سقف حساب نماینده در Ovira بیشتر است یا خارج از بازهٔ مجاز است. عدد را در پلن کمتر کنید یا سقف را در پنل بالا ببرید.',
        'field_resetStrategy' => 'نوع ریست حجم را پنل Ovira نپذیرفت؛ فقط روزانه، هفتگی، ماهانه یا بدون ریست ممکن است.',
    ];

    /** The key a refusal is filed under in the message: the panel's code, else the bad field, else the status. */
    public static function keyFor(?string $code, ?string $field, int $status): string
    {
        if ($code !== null && $code !== '') {
            return $code;
        }
        if ($field !== null && $field !== '') {
            return 'field_'.$field;
        }

        return 'http_'.$status;
    }

    /**
     * The sentence for a key, or null when there is none. `$raw` is the full adapter message, read only for
     * the two details Ovira puts in `params` (the refused address, why the account is blocked).
     */
    public static function persian(?string $key, ?string $raw = null): ?string
    {
        $key = (string) $key;
        $text = self::MESSAGES[$key] ?? null;
        if ($text === null) {
            return null;
        }

        $raw = (string) $raw;
        if ($key === 'token_ip' && preg_match('/\(ip=([0-9a-fA-F:.]+)\)/', $raw, $m) === 1) {
            $text .= ' (آی‌پی که پنل دیده: '.$m[1].')';
        }
        if ($key === 'token_perms' && preg_match('/\(missing=([A-Za-z0-9_.,]+)\)/', $raw, $m) === 1) {
            $text .= ' (کم است: '.str_replace(',', '، ', $m[1]).')';
        }
        if ($key === 'account_blocked' && preg_match('/\(reason=([a-z]+)\)/', $raw, $m) === 1) {
            $why = ['disabled' => 'حساب خاموش شده است', 'expired' => 'مدت حساب تمام شده است', 'traffic' => 'حجم حساب تمام شده است'][$m[1]] ?? null;
            if ($why !== null) {
                $text .= " (علت: {$why})";
            }
        }

        return $text;
    }

    /** The key inside the first «[…]» of an Ovira adapter message, or null. */
    public static function keyIn(?string $raw): ?string
    {
        return preg_match('/^Ovira .*?\[([A-Za-z0-9_]+)\]/', (string) $raw, $m) === 1 ? $m[1] : null;
    }

    /** Keys whose refusal a retry cannot fix until the seller changes something. */
    public static function isPermanent(?string $key): bool
    {
        return in_array((string) $key, [
            'token_invalid', 'token_expired', 'token_ip', 'token_forbidden', 'token_perms', 'wrong_path', 'http_401', 'http_403', 'http_404',
            'field_instances', 'field_groups', 'field_trafficLimit', 'field_expireAt', 'field_expireAfterDays',
            'field_days', 'field_bytes', 'field_maxDevices', 'field_resetStrategy',
        ], true);
    }
}
