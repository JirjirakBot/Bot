<?php

namespace App\Support;

use App\Panels\WgPanel\WgPanelRequestFailed;
use Throwable;

/**
 * A panel's refusal, turned into the sentence an operator can act on.
 *
 * Every adapter throws with the panel's own words in the message — «(HTTP 403): {"detail":
 * "Permission denied: groups.read"}» — and every caller then threw that away and printed one
 * generic line instead. For location sync that line was «آدرس و اطلاعات ورود پنل را بررسی کنید»:
 * check the address and the credentials.
 *
 * Which was, in the case that produced this class, advice to go and check the two things that were
 * definitely correct. The address was right, the password was right, authentication had already
 * SUCCEEDED — the panel simply would not let that admin account read its groups. The operator had
 * no way to learn that from the bot, and «تست اتصال» said the panel was healthy, because it was.
 *
 * A cause is worth naming only where the fix differs. 403 is «this account may not», 401 is «this
 * is not the right password», a connect error is «this address does not answer» — three different
 * afternoons. Anything unrecognised keeps the panel's raw words rather than being smoothed into a
 * guess: an unfamiliar error the operator can search for beats a familiar one that is wrong.
 */
final class PanelFailure
{
    /** Persian, actionable, and never longer than a notification can carry. */
    public static function explain(Throwable $e): string
    {
        $message = $e->getMessage();

        if ($e instanceof WgPanelRequestFailed && ($wg = $e->persian()) !== null) {
            return '❌ '.$wg;
        }

        // Before the 403 rule below, which it would otherwise be read as: PasarGuard's admin has spent
        // its own traffic quota. A permission screen would send the operator to grant one that is
        // already granted. See PasarGuardAdapter::forbiddenHint().
        if (preg_match('/admin is limited/i', $message) === 1) {
            return "📉 حجم حساب ادمین روی این پنل تمام شده است\n\n"
                .'پنل تا وقتی سقف این ادمین بالا نرود، هر ساخت، تمدید و تعویض لینکی را رد می‌کند؛ خواندن اطلاعات ادامه دارد. '
                .'مشکل رمز یا دسترسی نیست — صاحب پنل باید سقف حجم این ادمین را بالا ببرد یا مصرفش را صفر کند.';
        }

        // «Permission denied: groups.read» — the panel granted the login and refused the scope.
        if (preg_match('/Permission denied:\s*([\w.]+)/i', $message, $m) || self::isStatus($message, 403)) {
            $scope = $m[1] ?? null;

            return '⛔ حساب ادمینِ پنل اجازهٔ لازم را ندارد'
                .($scope ? " («{$scope}»)" : '')
                ."\n\n"
                .'آدرس و رمز درست هستند و ورود انجام شد؛ خودِ پنل این دسترسی را نداده است. '
                .'در پنل، به همین حساب ادمین دسترسی موردنیاز را بدهید یا از یک حساب ادمین کامل (owner/sudo) استفاده کنید.';
        }

        if (self::isStatus($message, 401)) {
            // 3x-ui (since 3.8) answers a wrong or disabled API token with 401 as well — it used to be
            // a 404 — so the sentence names the token too.
            return "🔑 اطلاعات ورود پنل پذیرفته نشد (نام کاربری/رمز یا توکن API).\n\nاطلاعات ورود را در همین صفحه دوباره وارد کنید؛ در 3x-ui توکن باید فعال و منقضی‌نشده باشد.";
        }

        if (self::isStatus($message, 404)) {
            return "🔍 این آدرس، مسیر API موردنیاز را ندارد.\n\n"
                .'آدرس پنل و نوع انتخاب‌شده را بررسی کنید — آدرس باید داشبورد پنل باشد، نه لینک اشتراک.';
        }

        if (preg_match('/cURL error|Connection refused|Could not resolve|timed out|SSL|certificate/i', $message)) {
            return "🌐 اتصال به آدرس پنل برقرار نشد.\n\n"
                .'آدرس، پورت و گواهی SSL را بررسی کنید. اگر گواهی معتبر ندارد، «بررسی گواهی SSL» را از تنظیمات پیشرفتهٔ پنل خاموش کنید.';
        }

        // Unrecognised: hand over what the panel actually said, trimmed. A raw message somebody can
        // search for is more use than a reassuring sentence that does not fit their problem.
        return "❌ پنل درخواست را نپذیرفت.\n\n".mb_substr(trim($message), 0, 300);
    }

    private static function isStatus(string $message, int $status): bool
    {
        return (bool) preg_match('/\(HTTP '.$status.'\)|\b'.$status.'\b\s*(Forbidden|Unauthorized|Not Found)/i', $message);
    }
}
