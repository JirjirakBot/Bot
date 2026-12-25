<?php

namespace App\Support;

use App\Panels\Ovira\OviraErrors;
use App\Panels\PanelType;

/**
 * Why a panel could not be reached while it was being added or edited, said in one sentence the seller
 * can act on.
 *
 * The add wizard used to answer every failure with the same checklist, although the panel had usually
 * said which item it was: a refused password, a certificate nobody signed and a closed port are three
 * different fixes. The checklist is kept for the failures nothing recognises.
 */
final class PanelConnect
{
    public const CERTIFICATE = 'certificate';

    public const NOT_TLS = 'not_tls';

    public const NEEDS_TLS = 'needs_tls';

    public const UNREACHABLE = 'unreachable';

    public const LOGIN = 'login';

    public const FORBIDDEN = 'forbidden';

    public const NOT_FOUND = 'not_found';

    /** What kind of failure the panel's (or cURL's) own words describe; null when they do not say. */
    public static function kind(?string $error): ?string
    {
        $error = (string) $error;

        return match (true) {
            preg_match('/certificate|self.signed|cURL error (51|60)\b/i', $error) === 1 => self::CERTIFICATE,
            preg_match('/wrong version number|unknown protocol|packet length too long|cURL error 35\b/i', $error) === 1 => self::NOT_TLS,
            preg_match('/HTTP request (was sent )?to (an )?HTTPS/i', $error) === 1 => self::NEEDS_TLS,
            preg_match('/cURL error (5|6|7|28|52|56|97)\b|timed out|connection refused|could not resolve/i', $error) === 1 => self::UNREACHABLE,
            preg_match('/permission denied|\bHTTP 403\b/i', $error) === 1 => self::FORBIDDEN,
            preg_match('/\bHTTP 401\b|incorrect username|wrong (username|password)|login refused|could not validate credentials|not authenticated|unauthori[sz]ed/i', $error) === 1 => self::LOGIN,
            preg_match('/\bHTTP 404\b/i', $error) === 1 => self::NOT_FOUND,
            default => null,
        };
    }

    /**
     * The message of a connection that failed in the add wizard.
     *
     * @param  bool  $assumedHttps  the seller typed no scheme and https was assumed
     */
    public static function failure(string $type, ?string $error, bool $assumedHttps = false): string
    {
        [$title, $checks] = self::checklist($type);
        $kind = self::kind($error);

        // Ovira names its own refusals (a wrong IP list, an expired token, a blocked reseller).
        $reason = $type === 'ovira'
            ? OviraErrors::persian(OviraErrors::keyIn($error), $error)
            : self::reason($kind, $type);

        $lines = ["❌ {$title}؛ پنل اضافه نشد.", '━━━━━━━━━━━━━━'];
        if ($reason !== null) {
            array_push($lines, $reason, '');
        }
        if ($assumedHttps && in_array($kind, [self::NOT_TLS, self::UNREACHABLE, null], true)) {
            array_push($lines, 'ℹ️ آدرس را بدون http یا https فرستاده بودید و https امتحان شد. اگر پنل با http باز می‌شود، آدرس را با http:// بفرستید.', '');
        }
        if ($reason === null || $type === 'ovira' || $kind === self::NOT_FOUND) {
            $lines[] = 'موارد زیر را بررسی کنید:';
            foreach ($checks as $i => $check) {
                $lines[] = Num::persian((string) ($i + 1)).') '.$check;
            }
            $lines[] = '';
        }
        $lines[] = 'چیزهایی که وارد کرده‌اید نگه داشته شده؛ فقط همان بخش اشتباه را اصلاح کنید 👇';

        return implode("\n", $lines);
    }

    /** One sentence on a failure somebody can act on, or null when the error does not say. */
    public static function reason(?string $kind, string $type = ''): ?string
    {
        return match ($kind) {
            self::CERTIFICATE => '🔐 گواهی SSL این پنل معتبر نیست (خودامضا یا منقضی). اگر پنل مال خودتان است، می‌توانید بدون بررسی گواهی وصل شوید.',
            self::NOT_TLS => '🔐 پنل روی این پورت با https جواب نمی‌دهد. آدرس را با http:// بفرستید یا پورت را بررسی کنید.',
            self::NEEDS_TLS => '🔐 پنل روی این پورت فقط با https جواب می‌دهد. آدرس را با https:// بفرستید.',
            self::UNREACHABLE => '🌐 پنل از سرور ربات جواب نداد. آدرس و پورت را بررسی کنید و ببینید فایروال، سرور ربات را نبسته باشد.',
            self::LOGIN => match (true) {
                PanelType::tokenOnly($type) => '🔑 پنل این توکن را قبول نکرد. توکن باید کامل کپی شده، فعال و منقضی‌نشده باشد.',
                PanelType::keyPair($type) => '🔑 پنل این کلید را قبول نکرد. Key ID و Secret را کامل و از همان کلید بفرستید.',
                default => '🔑 پنل این اطلاعات ورود را قبول نکرد. همان نام کاربری و رمزی را بدهید که با آن وارد پنل می‌شوید.',
            },
            self::FORBIDDEN => '⛔ ورود انجام شد، ولی این حساب دسترسی لازم را در پنل ندارد. دسترسی‌اش را در پنل کامل کنید یا حساب مدیر اصلی را بدهید.',
            self::NOT_FOUND => '🔍 در این آدرس، پنلی از این نوع پیدا نشد.',
            default => null,
        };
    }

    /** @return array{0:string, 1:list<string>} what failed, and what to check when the panel did not say */
    private static function checklist(string $type): array
    {
        return match ($type) {
            'ovira' => ['ارتباط با پنل Ovira برقرار نشد', [
                'آدرس همراه با مسیر مخفی پنل باشد — بهترین راه کپی «API base URL» از Settings ← API است',
                'پورت و http/https درست باشد و پنل از این سرور در دسترس باشد',
                'توکن API کامل کپی شده (با ovk_ شروع شود) و حذف یا منقضی نشده باشد',
                'آی‌پی سرور ربات در «Allowed IPs» توکن باشد (یا آن فهرست خالی باشد)',
                'حساب صاحب توکن غیرفعال، منقضی یا بدون حجم نباشد',
            ]],
            'wgdashboard' => ['ارتباط با WGDashboard برقرار نشد', [
                'آدرس و پورت درست باشد (پیش‌فرض ۱۰۰۸۶) و داشبورد از این سرور در دسترس باشد',
                'در Settings بخش «API Keys» روشن باشد',
                'کلید API کامل کپی شده و منقضی یا حذف نشده باشد',
            ]],
            'nexora' => ['ارتباط با پنل نکسورا برقرار نشد', [
                'مسیر مخفی (base path) پنل در انتهای آدرس آمده باشد — مثل https://host:28431/secret-path',
                'پورت و http/https درست باشد و پنل از این سرور در دسترس باشد',
                'توکن API کامل کپی شده و حذف یا منقضی نشده باشد',
                'توکن دسترسی خواندن «users» داشته باشد',
            ]],
            'remnawave' => ['ارتباط با پنل Remnawave برقرار نشد', [
                'آدرس همان آدرس دامنه‌ای باشد که داشبورد با آن باز می‌شود (مثل https://panel.example.com)، بدون مسیر صفحه‌ها',
                'توکن «API Token» باشد، نه توکن ورود ادمین، و کامل کپی شده باشد',
                'توکن دسترسی خواندن «users» داشته باشد',
                'نسخهٔ پنل ۲٫۱ یا بالاتر باشد',
            ]],
            'ibsng' => ['ورود به IBSng انجام نشد', [
                'آدرس همان سایتی باشد که /IBSng/admin روی آن باز می‌شود و از این سرور در دسترس باشد',
                'نام کاربری و رمز، همان ادمینی باشند که با آن وارد IBSng می‌شوید',
                'آدرس با http یا https درست شروع شود (پورت را هم اگر غیر استاندارد است بیاورید)',
            ]],
            'wgmate' => ['ارتباط با WG-Mate برقرار نشد', [
                'آدرس پنل درست باشد، بدون /api، و از این سرور در دسترس باشد',
                'کلید API کامل کپی شده و حذف یا منقضی نشده باشد',
                'پورت و http/https درست باشد',
            ]],
            'mikrotik' => ['ارتباط با روتر MikroTik برقرار نشد', [
                'سرویس www-ssl (یا www) در IP ← Services روشن و از این سرور در دسترس باشد',
                'نام کاربری و رمز همان کاربر روتر باشد و دسترسی REST/API و policy مناسب داشته باشد',
                'RouterOS نسخهٔ ۷ باشد و بستهٔ user-manager نصب و فعال باشد',
                'گواهی SSL پیش‌فرض روتر خودامضاست؛ گواهی معتبر نصب کنید، بدون بررسی گواهی وصل شوید، یا (روی شبکهٔ خصوصی/تونل) سرویس www و آدرس http:// را به کار ببرید',
            ]],
            'wgpanel' => ['ارتباط با WGPanel جیرجیرک برقرار نشد', [
                'آدرس پنل درست باشد و از این سرور در دسترس باشد',
                'Key ID و Secret کامل کپی شده و کلید revoke نشده باشد',
                'کلید دسترسی read داشته باشد',
                'ساعت سرور ربات دقیق باشد (پنل اختلاف بیش از ۵ دقیقه را رد می‌کند)',
            ]],
            // Nothing here was typed by hand, so «check the token» is unhelpful: what can be wrong is
            // the link itself or the panel's reach.
            'hiddify' => ['ارتباط با پنل هیدیفای برقرار نشد', [
                'لینک ادمین را کامل و تازه کپی کرده باشید (مسیر مخفی پنل با هر بار تغییر تنظیمات عوض می‌شود)',
                'همان لینک در مرورگر پنل مدیریت را باز کند',
                'پنل از این سرور در دسترس باشد (فایروال/دامنه)',
                'دسترسی API در پنل فعال باشد',
            ]],
            // In the order they actually occur: the web base path is by far the most common.
            '3x-ui' => ['ارتباط با پنل برقرار نشد', [
                'مسیر پایهٔ پنل (web base path) در انتهای آدرس آمده باشد — مثل https://host:2053/aBcD1234',
                'پورت و http/https درست باشد و پنل از این سرور در دسترس باشد',
                'توکن API معتبر و کامل کپی شده باشد',
                'نسخهٔ 3x-ui ۳.۰.۰ یا بالاتر باشد (نسخه‌های قدیمی‌تر API Token ندارند)',
            ]],
            'alireza', 'vpn-ui' => ['ارتباط با پنل برقرار نشد', [
                'مسیر پایهٔ پنل (web base path) در انتهای آدرس آمده باشد — مثل https://host:2053/aBcD1234',
                'پورت و http/https درست باشد و پنل از این سرور در دسترس باشد',
                'نام کاربری و رمز، همان‌هایی باشند که با آن‌ها وارد پنل می‌شوید',
            ]],
            default => ['ارتباط با پنل برقرار نشد', [
                'آدرس و پورت همان باشد که در مرورگر باز می‌کنید و از این سرور در دسترس باشد',
                'نوع پنل را درست انتخاب کرده باشید',
                'اطلاعات ورود، همان‌هایی باشند که با آن‌ها وارد پنل می‌شوید',
            ]],
        };
    }
}
