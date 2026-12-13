<?php

namespace App\Support;

use App\Panels\Ovira\OviraErrors;
use App\Panels\WgPanel\WgPanelErrors;
use App\Services\Provisioning\ProvisioningService;

/**
 * A provisioning failure, in the seller's language and with the thing they can change.
 *
 * `ProvisionAccountJob` pastes `$e->getMessage()` straight into «⚠️ خطا در ساخت سرویس», so every
 * exception on the provisioning path is a message to a shop owner — and not one was written as
 * such. What a seller was handed reads «PasarGuard extend failed (HTTP 404): User not found», in
 * English, about a service they can see in their own bot. There is nothing in that they can act on,
 * so it comes back as «ربات کار نمی‌کند» and somebody has to open the database to answer.
 *
 * Measured over the failures recorded on one production server: 145 of them, twelve distinct
 * sentences, and a single one — «User not found» — accounting for 57%.
 *
 * ── Why a translation table and not better throw sites ──────────────────────────────────────
 *
 * The messages come from eight panel adapters plus the provisioning service, and the useful half is
 * usually the PANEL's own words relayed over HTTP. Rewriting them at the throw sites would mean
 * eight copies of this judgement, drifting apart, and would throw away the original text that makes
 * a bug report answerable. So the raw message is kept — logged, and shown under the Persian one —
 * and the translation happens once, here, at the boundary where a human reads it.
 *
 * An unrecognised message is returned as null and the raw English is shown unchanged. A wrong
 * explanation is worse than an untranslated one: it sends the seller to change the wrong setting.
 */
final class ProvisionErrorText
{
    /**
     * Ordered: the first pattern that matches wins, so the specific cases come before the generic
     * ones they would otherwise be swallowed by ( «User not found» is an HTTP 404 from a panel, and
     * «failed (HTTP …)» matches every panel error there is ).
     *
     * @var list<array{0:string, 1:string}>
     */
    private const MAP = [
        // FIRST: it arrives as an HTTP 403 whose message used to call itself a permission problem,
        // and the rules below would read «failed (HTTP 403)» the same way. It is PasarGuard telling
        // us the admin account the bot logs in with has spent its own traffic quota, and until the
        // panel's owner raises it every create, renewal and link change on that server fails.
        ['/admin is limited/i',
            'حجم حساب ادمینی که ربات با آن به این پنل وصل است تمام شده، و پنل تا وقتی سقفش بالا نرود هر ساخت، تمدید و تعویض لینکی را رد می‌کند. مشکل رمز یا دسترسی نیست: صاحب پنل باید سقف حجم این ادمین را بالا ببرد یا مصرفش را صفر کند. بعد از آن «🔄 تلاش مجدد» را بزنید.'],

        // 57% of everything. The bot has the service, the panel does not — deleted on the panel, or
        // the panel was rebuilt under it. Retrying cannot fix it, which is why saying so matters:
        // the admin notice offers «🔄 تلاش مجدد» and this is the one case where tapping it is futile.
        ['/user not found|user does not exist/i',
            'این سرویس روی پنل پیدا نشد — احتمالاً مستقیماً از خود پنل حذف شده است. «🔄 تلاش مجدد» چاره‌اش نیست؛ سرویس باید دوباره ساخته شود.'],

        // BEFORE the credential rule: a rate-limited panel answers the LOGIN call, so the message
        // arrives as «auth failed … 429 Too Many Requests». Matched the other way round, a shop
        // under load is told its password is wrong and goes and changes a working credential.
        // PasarGuard hands every WireGuard user a peer IP from the core's subnet, and refuses the
        // create once the pool is empty. That is server capacity, not a broken service: retrying
        // cannot fix it until the seller widens the subnet or adds a core.
        ['/has no free addresses/i',
            'ظرفیت WireGuard این سرور پر شده: همهٔ IPهای subnet هستهٔ WireGuard در پنل به کاربرها داده شده است. در پنل PasarGuard، آدرس (subnet) هستهٔ WireGuard را بزرگ‌تر کنید یا هستهٔ WireGuard دیگری اضافه کنید، بعد «🔄 تلاش مجدد» را بزنید.'],

        // WGDashboard's own words (said plainly by WgDashboardAdapter::addPeer): a configuration's
        // subnet is its capacity, and a restricted peer keeps its address until it is deleted.
        ['/has no free IP address left/i',
            'ظرفیت این کانفیگ WGDashboard پر شده: همهٔ IPهای subnet آن به همتاها داده شده است (همتای غیرفعال هم IP خودش را نگه می‌دارد). همتاهای منقضی را در داشبورد حذف کنید یا آدرس (subnet) کانفیگ را بزرگ‌تر کنید، بعد «🔄 تلاش مجدد» را بزنید.'],

        ['/too many requests|\(HTTP 429\)/i',
            'پنل به‌دلیل تعداد زیاد درخواست موقتاً پاسخ نمی‌دهد. چند دقیقه بعد «🔄 تلاش مجدد» را بزنید.'],

        // BEFORE the credential rule, like the 429 above and for the same reason: a login answered
        // with a 5xx is the panel (or the CDN in front of it) being down, not a wrong password.
        ['/auth failed[^:]*\(HTTP 5\d\d\)/i',
            'پنل هنگام ورود ربات پاسخ نداد (خطای سرور پنل یا CDN جلوی آن). مشکلِ رمز نیست؛ چند دقیقه بعد «🔄 تلاش مجدد» را بزنید.'],

        // BEFORE the credential rule too, and for a sharper reason: the panel is refusing the login
        // for something that is NOT the credential, and it already explains itself in Persian —
        // «MIGRATION_BLOCKED — ورود نمایندگان … بسته شد. از ربات وارد پنل جدید شوید». Matched as a
        // credential failure, this screen would tell the seller their password is wrong and send
        // them to change a working one, while the panel's own instruction — the only thing that
        // actually fixes it — sat unread underneath. So it is named, and the panel's words are left
        // to speak for themselves in the raw line below.
        ['/migration_blocked/i',
            'پنل ورود ربات را بسته است. این مشکلِ رمز نیست — متن خود پنل را در خط زیر بخوانید و طبق همان عمل کنید.'],

        // Credentials. The most actionable failure there is, and it was being shown as English JSON.
        ['/auth failed|could not validate credentials|incorrect username or password|invalid token|unauthorized|\(HTTP 401\)/i',
            'ورود به پنل انجام نشد — نام کاربری، رمز یا توکن پنل درست نیست. آن را در «🖥 مدیریت پنل‌ها» به‌روز کنید.'],

        // The panel is telling the seller their plan asks for something the panel will not do.
        ['/protocol .* is disabled|is disabled on your server/i',
            'پروتکل این پلن روی پنل خاموش است. یا پروتکل پلن را عوض کنید، یا در خود پنل فعالش کنید.'],

        ['/expire cannot exceed/i',
            'مدت این پلن از سقف مجاز پنل بیشتر است. مدت پلن را کم کنید یا محدودیت را در پنل بردارید.'],

        ['/must be pinned to one inbound|no inbound id was resolved/i',
            'برای این لوکیشن هیچ اینباندی انتخاب نشده است. در تنظیمات لوکیشن، اینباند را مشخص کنید.'],

        ['/user already exists/i',
            'روی پنل از قبل کاربری با این نام هست. ربات نام بعدی را امتحان می‌کند؛ اگر تکرار شد، نام‌گذاری خودکار سرویس‌ها را بررسی کنید.'],

        // Network. Two shapes, one meaning for the seller: the panel did not answer.
        ['/curl error 28|timed out|timeout/i',
            'پنل در مهلت مقرر پاسخ نداد. سرور پنل کند است یا بالا نیست.'],

        ['/curl error 7|could not resolve host|failed to connect|connection refused|curl error 6/i',
            'اتصال به پنل برقرار نشد — آدرس یا پورت پنل در دسترس نیست. آدرس پنل و روشن‌بودن سرور را بررسی کنید.'],

        ['/ssl|certificate/i',
            'گواهی SSL پنل معتبر نیست یا منقضی شده است.'],

        // Ours, not the panel's. The Persian half of «no location…» is appended by
        // ServiceTargets::refusalReason() and is kept, because it already names the gate that refused.
        ['/no location to provision on/i',
            'هیچ سروری برای این سفارش قابل استفاده نبود.'],

        ['/has no plan to provision/i',
            'این سفارش پلنی ندارد که ساخته شود.'],

        ['/no config left in pool/i',
            'موجودی این محصول تمام شده است. از «🛍 سرویس‌های آماده ← همان محصول ← ➕ افزودن مورد» موجودی اضافه کنید.'],

        ['/pool-sold config with no panel/i',
            'این سرویس یک کانفیگ آماده است و به پنلی وصل نیست، پس تمدید یا افزایش حجم روی آن ممکن نیست.'],

        ['/account not found for order/i',
            'سرویس مربوط به این سفارش پیدا نشد (حذف شده است). این سفارش ساخته نمی‌شود؛ با «↩️ بازپرداخت به کاربر» مبلغ را برگردانید.'],

        ['/no healthy node with free capacity/i',
            'هیچ سرور سالمی با ظرفیت آزاد برای این پلن نبود. ظرفیت لوکیشن‌ها و فعال‌بودن پنل‌ها را بررسی کنید.'],
    ];

    /**
     * The Persian explanation for a raw provisioning error, or null when it is not recognised.
     *
     * Null on purpose rather than a vague catch-all: «خطایی رخ داد» tells a seller strictly less
     * than the English sentence it would replace, and hides the text that makes the failure
     * searchable.
     */
    public static function explain(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === '—') {
            return null;
        }

        // A renewal ProvisioningService refused before touching the panel: its reason is already Persian.
        if (str_starts_with($raw, ProvisioningService::RENEW_REFUSED)) {
            return trim(substr($raw, strlen(ProvisioningService::RENEW_REFUSED)))
                .' اگر پلن را به حالت قبل برگردانید، «🔄 تلاش مجدد» تمدید را انجام می‌دهد؛ وگرنه مبلغ را برگردانید.';
        }

        // WGPanel names its refusals with a stable code, carried in the message as «[code]».
        if (preg_match('/^WGPanel .*?\[([a-z_]+)\]/', $raw, $m) === 1 && ($wg = WgPanelErrors::persian($m[1], $raw)) !== null) {
            return $wg;
        }

        // Ovira names its refusals with a code or the bad field, carried in the message as «[key]».
        if (str_starts_with($raw, 'Ovira ') && ($ovira = OviraErrors::persian(OviraErrors::keyIn($raw), $raw)) !== null) {
            return $ovira;
        }

        foreach (self::MAP as [$pattern, $message]) {
            if (preg_match($pattern, $raw) === 1) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Is this failure the server being FULL — no node with room, a WireGuard pool with no address left —
     * rather than broken? Retrying cannot fix it until somebody adds capacity, which is the one failure a
     * shop may want a paying customer's money returned for on its own (Switches «auto_refund_capacity»).
     *
     * Deliberately narrow: only wordings of a full pool are matched. A timeout, a rate limit or a bad
     * credential is a failure retrying CAN fix, and refunding those would give up a sale for nothing.
     */
    public static function isCapacity(?string $raw): bool
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return false;
        }

        if (preg_match('/^WGPanel .*?\[node_capacity_exceeded\]/', $raw) === 1) {
            return true;
        }

        return preg_match('/no healthy node with free capacity|has no free addresses|has no free IP address left/i', $raw) === 1;
    }

    /**
     * Is retrying this pointless? Used to keep «🔄 تلاش مجدد» from promising a fix it cannot deliver.
     *
     * Only for failures whose cause is a missing or mis-set THING — a deleted panel user, wrong
     * credentials, a disabled protocol. A timeout or a busy panel is exactly what retrying is for,
     * and stays retryable.
     */
    public static function isPermanent(?string $raw): bool
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return false;
        }

        // Same trap as the table above: «auth failed … 429» is transient, and marking it permanent
        // would tell the seller not to bother retrying the one failure retrying actually fixes.
        if (preg_match('/too many requests|\(HTTP 429\)|timed out|timeout|auth failed[^:]*\(HTTP 5\d\d\)/i', $raw) === 1) {
            return false;
        }

        if (preg_match('/^WGPanel .*?\[([a-z_]+)\]/', $raw, $m) === 1 && WgPanelErrors::isPermanent($m[1])) {
            return true;
        }

        if (str_starts_with($raw, 'Ovira ') && OviraErrors::isPermanent(OviraErrors::keyIn($raw))) {
            return true;
        }

        foreach ([
            '/user not found|user does not exist/i',
            '/auth failed|could not validate credentials|incorrect username or password|\(HTTP 401\)/i',
            '/protocol .* is disabled|is disabled on your server/i',
            '/expire cannot exceed/i',
            '/must be pinned to one inbound|no inbound id was resolved/i',
            '/has no plan to provision/i',
            '/pool-sold config with no panel/i',
            // The service a renewal / top-up / move was bought for has been deleted. Nothing brings
            // it back, so every retry fails identically — the order needs a refund, not a retry.
            '/account not found for order/i',
        ] as $pattern) {
            if (preg_match($pattern, $raw) === 1) {
                return true;
            }
        }

        return false;
    }
}
