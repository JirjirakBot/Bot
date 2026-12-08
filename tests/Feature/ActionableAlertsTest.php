<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «بدون ابزار، مدیر چه کاری ازش برمیاد؟» — a seller, about an alert that only reported.
 *
 * The bot is good at noticing things: a paid order with no service, a server that stopped answering,
 * a quota that ran out, a ticket nobody answered, a config that never reached its buyer. It was much
 * worse at letting anybody DO something about them. Thirteen of those alerts ended with an
 * instruction — «لطفاً دستی بررسی کنید», «وضعیت پنل‌ها را بررسی کنید», «از تنظیمات پیشرفتهٔ پنل ←
 * سهمیهٔ فروش شمارنده را صفر کنید» — and carried no button at all, so an operator reading one on a
 * phone had to go and find the thing by name or by tracking number.
 *
 * The rule this file keeps: an alert that reports a PROBLEM carries the door to fixing it. A report
 * that is only news — a daily digest, «کش‌بک پرداخت شد», «بیزینس متصل شد» — does not need one, and
 * a button on it would be noise.
 *
 * Source-scanned rather than exercised, because the point is coverage across every alert in the
 * application, including the ones a future release adds.
 */
class ActionableAlertsTest extends TestCase
{
    /**
     * Every alert that reports a problem, by the file and the phrase that identifies it.
     *
     * Keyed by «what went wrong», because that is what the seller is reading.
     *
     * @return array<string, array{0:string, 1:string}>
     */
    public static function problemAlerts(): array
    {
        return [
            'سفارش پرداخت‌شده بدون سرویس' => ['app/Console/Commands/RecoverStuckOrdersCommand.php', 'provretry:'],
            'خطای تحویل سرویس (چند سفارش)' => ['app/Console/Commands/SendOpsAlertsCommand.php', 'admin:panels'],
            'سهمیهٔ فروش سرور تمام شد' => ['app/Support/PanelQuota.php', 'apanel:'],
            'سرور از دسترس خارج شد' => ['app/Jobs/CheckPanelHealthJob.php', 'apanel:'],
            'سرویسی از پنل ناپدید شد' => ['app/Jobs/SyncPanelAccountsJob.php', 'asvc:'],
            'سرویس مصرفی متوقف شد' => ['app/Services/MeteredBilling.php', 'auser:'],
            'دسترسی ربات در کانال قطع شد' => ['app/Bot/Screens/NotifyChannelScreen.php', 'admin:notifychannels'],
            'تیکت بی‌پاسخ به صف برگشت' => ['app/Console/Commands/ReleaseStaleTicketsCommand.php', 'aticket:'],
            'پرداخت استارز تأیید نشد' => ['app/Bot/Screens/StarsScreen.php', 'provretry:'],
            'اعتبار نماینده منفی شد' => ['app/Services/OrderService.php', 'adminres:'],
            'سرویس ساخته شد ولی تحویل نشد' => ['app/Jobs/ProvisionAccountJob.php', 'asvcsend:'],
        ];
    }

    #[DataProvider('problemAlerts')]
    public function test_an_alert_about_a_problem_carries_the_way_to_fix_it(string $file, string $callback): void
    {
        $src = file_get_contents(base_path($file));

        $this->assertStringContainsString(
            $callback,
            $src,
            "{$file} raises an alert about something an operator must act on, and «{$callback}» is the "
            .'screen that acts on it. An alert without it is a report the reader cannot answer.',
        );
    }

    /**
     * An alert to the SHOP never carries the customer's own buttons.
     *
     * `svc:`, `svclink:` and the rest are scoped to the REQUESTING customer on purpose — the id in a
     * callback is whatever the sender typed, so without that scope any customer could read another's
     * config. Which makes them dead for an operator: the sharing-detection alert carried
     * `ServiceKeyboard::forAccount()` and both its buttons answered «پیدا نشد», while the second one,
     * had it worked, would have re-sent the config to the very customer being reported.
     *
     * The admin equivalents are `asvc:` (the service) and `auser:` (the customer's file).
     */
    public function test_no_admin_alert_carries_a_customer_scoped_button(): void
    {
        $offenders = [];

        foreach (self::phpFiles() as $file) {
            $src = file_get_contents($file);
            $rel = str_replace(base_path().'/', '', $file);

            foreach (self::alertCalls($src) as [$line, $body]) {
                if (preg_match('/ServiceKeyboard::forAccount|"svc:|"svclink:|"svccfg:|"svcrenew:/', $body) === 1) {
                    $offenders[] = "{$rel}:{$line}";
                }
            }
        }

        $this->assertSame([], $offenders, "Admin alerts whose buttons only a customer can open:\n".implode("\n", $offenders));
    }

    /** Every AdminNotifier call in a file, as [line, whole call]. @return list<array{0:int,1:string}> */
    private static function alertCalls(string $src): array
    {
        $lines = explode("\n", $src);
        $out = [];

        foreach ($lines as $i => $line) {
            if (preg_match('/AdminNotifier::(send|sendHtml|sendTo)\s*\(/', $line) !== 1) {
                continue;
            }
            $depth = 0;
            $chunk = [];
            for ($j = $i; $j < min($i + 45, count($lines)); $j++) {
                $chunk[] = $lines[$j];
                $depth += substr_count($lines[$j], '(') - substr_count($lines[$j], ')');
                if ($depth <= 0 && $j > $i) {
                    break;
                }
            }
            $out[] = [$i + 1, implode("\n", $chunk)];
        }

        return $out;
    }

    /** @return list<string> */
    private static function phpFiles(): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'php' && $f->getFilename() !== 'AdminNotifier.php') {
                $out[] = $f->getPathname();
            }
        }
        sort($out);

        return $out;
    }
}
