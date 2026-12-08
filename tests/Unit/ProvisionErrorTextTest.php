<?php

namespace Tests\Unit;

use App\Support\ProvisionErrorText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every message below is a real one, taken from the failures recorded on a production server —
 * twelve distinct sentences, all shown to Persian-speaking shop owners in English.
 *
 * The cases are pinned to the raw text because that text is the contract: these strings are built
 * by eight different panel adapters, and a wording change upstream that stops matching would
 * silently put the shop back to reading `PasarGuard extend failed (HTTP 404): User not found`.
 */
class ProvisionErrorTextTest extends TestCase
{
    /** @return list<array{0:string, 1:string}> raw message, a phrase the seller must be told */
    public static function realFailures(): array
    {
        return [
            'panel user deleted (57% of all failures)' => [
                'PasarGuard extend failed (HTTP 404): User not found', 'از خود پنل حذف',
            ],
            'panel user deleted, read path' => [
                'PasarGuard getAccount failed (HTTP 404): User not found', 'از خود پنل حذف',
            ],
            'wrong panel password' => [
                'PasarGuard auth failed for panel #12: {"detail":"Incorrect username or password"}', 'رمز یا توکن پنل',
            ],
            'expired panel token' => [
                'PasarGuard createAccount failed (HTTP 401): Could not validate credentials', 'رمز یا توکن پنل',
            ],
            'panel rate limited us' => [
                'PasarGuard auth failed for panel #7: <html><title>429 Too Many Requests</title>', 'چند دقیقه بعد',
            ],
            'the login was answered by a gateway, not by the panel' => [
                'PasarGuard auth failed for panel #11 (HTTP 502): HTML error page', 'مشکلِ رمز نیست',
            ],
            'wrong panel password, with the status the adapter now names' => [
                'PasarGuard auth failed for panel #12 (HTTP 401): {"detail":"Incorrect username or password"}', 'رمز یا توکن پنل',
            ],
            'panel blocked the login for its own reason, in its own words' => [
                'PasarGuard auth failed for panel #22: {"detail":"MIGRATION_BLOCKED — ورود نمایندگان ربات آقای مرزبان به این پنل بسته شد."}',
                'این مشکلِ رمز نیست',
            ],
            'plan asks for a protocol the panel refuses' => [
                'Marzban createAccount failed (HTTP 400): Protocol ProxyTypes.VMess is disabled on your server', 'پروتکل این پلن',
            ],
            'plan longer than the panel allows' => [
                'PasarGuard extend failed (HTTP 400): Expire cannot exceed 1.17 months from now', 'سقف مجاز پنل',
            ],
            'location has no inbound chosen' => [
                '3x-ui createAccount: [sub_9] must be pinned to one inbound, but no inbound id was resolved on panel #3',
                'اینباند',
            ],
            'username collision' => [
                'PasarGuard createAccount failed (HTTP 409): User already exists', 'نام بعدی را امتحان',
            ],
            'panel did not answer' => [
                'cURL error 28: Connection timed out after 10000 milliseconds', 'پاسخ نداد',
            ],
            'panel host is gone' => [
                'cURL error 7: Failed to connect to panel.example.ir port 2053 after 21 ms', 'اتصال به پنل برقرار نشد',
            ],
            'dead dns' => [
                'cURL error 6: Could not resolve host: dash.example.ir', 'اتصال به پنل برقرار نشد',
            ],
            'no server for the order' => [
                'Order #35677: no location to provision on.', 'هیچ سروری',
            ],
            'order lost its plan' => [
                'Order #123 has no plan to provision.', 'پلنی ندارد',
            ],
            'service row missing' => [
                'Top-up: account not found for order #99.', 'پیدا نشد',
            ],
            'manual pool empty' => [
                'Manual sale: no config left in pool for plan #4.', 'موجودی این محصول',
            ],
        ];
    }

    #[DataProvider('realFailures')]
    public function test_a_real_failure_is_explained_in_the_sellers_language(string $raw, string $expected): void
    {
        $explained = ProvisionErrorText::explain($raw);

        $this->assertNotNull($explained, "no explanation for: {$raw}");
        $this->assertStringContainsString($expected, $explained);
        $this->assertDoesNotMatchRegularExpression('/HTTP \d|cURL|failed \(/i', $explained, 'the seller is not shown the raw wording again');
    }

    /**
     * An unknown failure keeps its English rather than being flattened into «خطایی رخ داد».
     * A vague catch-all tells the seller strictly less than the sentence it replaced, and hides the
     * only text that makes the failure searchable.
     */
    public function test_an_unrecognised_failure_is_left_alone(): void
    {
        $this->assertNull(ProvisionErrorText::explain('Something nobody has seen before (HTTP 418)'));
        $this->assertNull(ProvisionErrorText::explain(''));
        $this->assertNull(ProvisionErrorText::explain(null));
        $this->assertNull(ProvisionErrorText::explain('—'));
    }

    /** «User not found» wins over the generic credential/HTTP patterns that also match the string. */
    public function test_the_most_specific_explanation_wins(): void
    {
        $this->assertStringContainsString(
            'از خود پنل حذف',
            (string) ProvisionErrorText::explain('PasarGuard extend failed (HTTP 404): User not found'),
        );
    }

    /**
     * The notice carries a «🔄 تلاش مجدد» button directly under this text, so a failure that
     * retrying cannot fix has to say so — otherwise the seller taps it three times and reports the
     * bot as broken.
     */
    public function test_failures_that_retrying_cannot_fix_are_marked_as_such(): void
    {
        foreach ([
            'PasarGuard extend failed (HTTP 404): User not found',
            'PasarGuard createAccount failed (HTTP 401): Could not validate credentials',
            'Marzban createAccount failed (HTTP 400): Protocol ProxyTypes.VMess is disabled on your server',
        ] as $permanent) {
            $this->assertTrue(ProvisionErrorText::isPermanent($permanent), $permanent);
        }
    }

    /** A timeout or a busy panel is exactly what a retry is for, and stays retryable. */
    public function test_a_transient_failure_is_still_worth_retrying(): void
    {
        foreach ([
            'cURL error 28: Connection timed out after 10000 milliseconds',
            'cURL error 7: Failed to connect to panel.example.ir port 2053',
            'PasarGuard auth failed for panel #7: <html><title>429 Too Many Requests</title>',
            'PasarGuard auth failed for panel #11 (HTTP 502): HTML error page',
            'PasarGuard auth failed for panel #11 (HTTP 504): HTML error page <title>Gateway Timeout</title>',
            '',
        ] as $transient) {
            $this->assertFalse(ProvisionErrorText::isPermanent($transient), $transient);
        }
    }
}
