<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Request as MultipayRequest;
use Shetabit\Payment\Facade\Payment as Gateway;
use Throwable;

/**
 * Iranian online gateways via shetabit/multipay. One rail, many drivers —
 * the tenant picks a driver (zarinpal, zibal, nextpay, idpay, payir, …) and its merchant
 * id in payment_config['gateway']. Amounts are Toman (currency 'T'); shetabit converts.
 */
class GatewayProvider implements PaymentProvider
{
    /**
     * The single credential the admin stores maps to a different config key per driver.
     * (shetabit's config file isn't published, so we override the credential at runtime.)
     *
     * These MUST be the key names shetabit's own driver reads off `$this->settings`, not the name
     * the gateway's API happens to use on the wire. nextpay and payping were mapped to `api_key`
     * and `token` here, which are exactly what those two APIs call the field — but both drivers
     * read `$this->settings->merchantId` (see Drivers/Nextpay/Nextpay.php:60 and
     * Drivers/Payping/Payping.php:95). So the override landed on a key nothing reads, `merchantId`
     * stayed at the package default of '', and every payment through either of them failed with
     * "api_key not sent". PaymentCallbackTest::test_every_offered_driver_credential_key_exists_in_the_shetabit_config
     * pins each mapping against the package's own config so a new driver can't repeat this.
     */
    private const CREDENTIAL_KEY = [
        'zarinpal' => 'merchantId',
        'zibal' => 'merchantId',
        'nextpay' => 'merchantId',
        'payping' => 'merchantId',
        'aqayepardakht' => 'pin',
    ];

    private const PAYPING_PAY_URL = 'https://api.payping.ir/v3/pay';

    private const PAYPING_VERIFY_URL = 'https://api.payping.ir/v3/pay/verify';

    private const AQAYE_VERIFY_URL = 'https://panel.aqayepardakht.ir/api/v2/verify';

    /** What «🩺 تست اتصال» asks the gateway to draw: small, and inside every driver's allowed range. */
    private const PROBE_TOMAN = 10000;

    public function rail(): string
    {
        return 'gateway';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$driver, $credential, $key] = $this->settings($payment);

        [$ref, $url] = $this->purchase($driver, $credential, $key, (int) $payment->amount, PublicUrl::paymentCallback('gateway', $payment->id), (string) $payment->id);
        $payment->update(['external_ref' => $ref]);

        return new InvoiceData(amount: (int) $payment->amount, currency: 'IRT', payUrl: $url);
    }

    /** @return array{0:string,1:string} the gateway's transaction id and the address the customer pays at */
    private function purchase(string $driver, string $credential, string $key, int $toman, string $callback, string $clientRef): array
    {
        if ($driver === 'payping') {
            return $this->purchasePayping($credential, $toman, $callback, $clientRef);
        }

        $ref = '';
        $redirect = Gateway::via($driver)
            ->config($key, $credential)
            ->config('currency', 'T')
            ->callbackUrl($callback)
            ->purchase((new Invoice)->amount($toman), function ($driver, string $transactionId) use (&$ref): void {
                $ref = $transactionId;
            })
            ->pay();

        // Turn the redirection form into a tappable URL for the bot.
        $url = $redirect->getAction();
        if (strtoupper($redirect->getMethod()) === 'GET' && $redirect->getInputs()) {
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($redirect->getInputs());
        }

        return [$ref, $url];
    }

    /**
     * PayPing v3 «create», asked directly: the installed shetabit driver lower-cases the whole answer and then reads
     * `paymentCode` from it, a key that no longer exists by then, so every PayPing checkout ended in an error.
     *
     * @return array{0:string,1:string}
     */
    private function purchasePayping(string $token, int $toman, string $callback, string $clientRef): array
    {
        $response = Http::withToken($token)->acceptJson()->asJson()->timeout(20)->post(self::PAYPING_PAY_URL, [
            'amount' => $toman,
            'returnUrl' => $callback,
            'clientRefId' => $clientRef,
        ]);
        $code = trim((string) ($response->json('paymentCode') ?? $response->json('code') ?? ''));

        if (! $response->successful() || $code === '') {
            throw new RuntimeException('PayPing refused the invoice ('.$response->status().'): '
                .(string) ($response->json('metaData.errors.0.message') ?? $response->json('message') ?? 'no payment code'));
        }

        return [$code, self::PAYPING_PAY_URL.'/start/'.rawurlencode($code)];
    }

    /**
     * «🩺 تست اتصال»: draw one small invoice with this shop's own key and throw it away. These gateways have no
     * «is my key valid» call, and an unpaid invoice costs nothing — while a mistyped key used to be found by a customer.
     *
     * @return array{ok:bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        $driver = (string) ($tenant->payment_config['gateway']['driver'] ?? 'zarinpal');
        $credential = self::credentialFor($tenant, $driver);
        if ($credential === '') {
            return ['ok' => false, 'message' => 'هنوز کلیدی برای این درگاه ثبت نشده است.'];
        }

        try {
            [$ref] = $this->purchase($driver, $credential, self::CREDENTIAL_KEY[$driver] ?? 'merchantId', self::PROBE_TOMAN,
                PublicUrl::paymentCallback('gateway', 0), 'test-'.now()->timestamp);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'درگاه فاکتور آزمایشی را نپذیرفت: '.Str::limit(trim(strip_tags($e->getMessage())) ?: 'بدون توضیح', 160)];
        }

        return $ref !== ''
            ? ['ok' => true, 'message' => 'درگاه با کلید شما یک فاکتور آزمایشی ساخت (پرداخت نمی‌شود و خودش باطل می‌شود).']
            : ['ok' => false, 'message' => 'درگاه پاسخ داد ولی شناسهٔ پرداخت نفرستاد.'];
    }

    /**
     * This shop's key for one driver.
     *
     * Kept per driver: switching from زرین‌پال to زیبال used to carry the old key over, so the screen said «✅» about a
     * key the new gateway refuses, and the invoices still open at the old one could no longer be verified.
     */
    public static function credentialFor(Tenant $tenant, string $driver): string
    {
        $c = $tenant->payment_config['gateway'] ?? [];
        $current = (string) ($c['driver'] ?? 'zarinpal');

        return trim((string) ($driver === $current
            ? ($c['merchant_id'] ?? $c['zarinpal_merchant_id'] ?? $c['keys'][$driver] ?? '')
            : ($c['keys'][$driver] ?? '')));
    }

    /**
     * Ask the gateway whether this payment was really made. A pure query: persisting the
     * confirmation is PaymentReviewService::approve()'s job, so that the audit entry, the
     * customer's "payment accepted" message and fulfilment all happen exactly once, on the
     * same path an admin's manual approval takes.
     */
    public function verify(Payment $payment): PaymentResult
    {
        // A gateway return page is trivially re-opened (customer hits back/refresh, or the gateway
        // re-sends). Re-verifying then earns a "previously verified" error from most drivers, which
        // would report a scary exception for an ordinary double-visit and — worse — read as a
        // FAILED payment. Once confirmed, our own record is authoritative.
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        // Nothing was ever purchased at the gateway (createInvoice never got a transaction id), so
        // there is nothing to verify. Without this the driver falls back to the Authority in the
        // query string — an attacker-supplied value — for the lookup.
        if (($payment->external_ref ?? '') === '') {
            return new PaymentResult('failed');
        }

        [$driver, $credential, $key] = $this->settings($payment);

        // shetabit's PayPing driver is not used to verify: it reads a `refid` field PayPing v3 no longer
        // sends (so every real payment came back «failed»), and it verifies whatever `refid` a request
        // carries with neither our paymentCode nor the amount — one paid reference replayed onto another
        // payment's callback would confirm it.
        if ($driver === 'payping') {
            return $this->verifyPayping($payment, $credential);
        }

        // This driver verifies the `transid` POSTed to the callback, not the transactionId set below,
        // so another payment's transid would be checked in place of ours. Read exactly what it reads;
        // Pending: a forged id says nothing. With none at all we ask about our own — see verifyAqaye().
        if ($driver === 'aqayepardakht') {
            $transid = (string) MultipayRequest::post('transid');

            return $transid !== '' && $transid !== (string) $payment->external_ref
                ? new PaymentResult('pending', $payment->external_ref)
                : $this->verifyAqaye($payment, $credential);
        }

        try {
            $receipt = Gateway::via($driver)
                ->config($key, $credential)
                ->config('currency', 'T')
                ->amount((int) $payment->amount)
                ->transactionId((string) $payment->external_ref)
                ->verify();

            return new PaymentResult(
                'confirmed',
                method_exists($receipt, 'getReferenceId') ? (string) $receipt->getReferenceId() : $payment->external_ref,
                (int) $payment->amount,
            );
        } catch (PreviouslyVerifiedException $e) {
            // The gateway says this transaction was already verified, but our record is not
            // confirmed — so the money WAS taken and we lost the first confirmation (a crash
            // between the gateway's reply and our write). Confirming is the recovery; calling it
            // "failed" would strand a paid customer.
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount, ['recovered' => $e->getMessage()]);
        } catch (InvalidPaymentException $e) {
            // A definite "not paid": the customer cancelled, or the card was declined. That is an
            // ordinary outcome rather than an application error, so it must not page anyone — but
            // it IS terminal, so the payment can be closed and the buyer told.
            return new PaymentResult('failed', $payment->external_ref, raw: ['reason' => $e->getMessage()]);
        } catch (Throwable $e) {
            // Unreachable gateway, bad credentials, malformed reply — we do not know whether the
            // money moved. Reported, and deliberately left PENDING rather than failed: closing the
            // payment here would bury a real one that a retry or reconciliation could still confirm.
            report($e);

            return new PaymentResult('pending', $payment->external_ref);
        }
    }

    /**
     * آقای پرداخت, asked about the transaction id stored when the invoice was drawn.
     *
     * The shetabit driver reads both ids from the browser's POST, so a customer who paid and closed the page could never
     * be confirmed: the sweep for lost callbacks has no browser, and got «ناموفق» about money the gateway had taken.
     */
    private function verifyAqaye(Payment $payment, string $pin): PaymentResult
    {
        $ref = (string) $payment->external_ref;

        try {
            $response = Http::acceptJson()->asJson()->timeout(20)->post(self::AQAYE_VERIFY_URL, [
                'pin' => $pin, 'amount' => (int) $payment->amount, 'transid' => $ref,
            ]);
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', $ref);
        }

        $code = $response->json('code');
        // 1: paid. 2: verified already — our own transaction, so the first answer was lost on this side.
        if (is_numeric($code) && in_array((int) $code, [1, 2], true)) {
            $tracking = trim((string) MultipayRequest::post('tracking_number'));

            return new PaymentResult('confirmed', $tracking !== '' ? $tracking : $ref, (int) $payment->amount, (int) $code === 2 ? ['recovered' => 'aqaye 2'] : []);
        }
        // 0: not paid. Anything else (a refused pin, a paused gateway, a 500) says nothing about the money.
        if (is_numeric($code) && (int) $code === 0) {
            return new PaymentResult('failed', $ref, raw: ['reason' => 'پرداخت انجام نشد.']);
        }
        report(new RuntimeException("Aqayepardakht could not verify payment {$payment->id}: HTTP {$response->status()}, code ".json_encode($code)));

        return new PaymentResult('pending', $ref);
    }

    /**
     * PayPing v3. The buyer comes back with a POST form: `status` (1 paid, 0 not) and `data`, a JSON
     * string with `paymentCode` (the code our invoice was issued, stored as external_ref) and
     * `paymentRefId` (the bank-side reference). Nothing in it is trusted: the code must be THIS
     * payment's, the reference must not already belong to another payment of the shop, and PayPing is
     * asked to verify the pair together with OUR amount. Its answer's amount, when given, must match.
     */
    private function verifyPayping(Payment $payment, string $token): PaymentResult
    {
        $request = request();
        $data = $request->input('data');
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        $code = is_array($data) ? (string) ($data['paymentCode'] ?? '') : '';
        $refId = is_array($data) ? (string) ($data['paymentRefId'] ?? '') : '';

        // Not this payment's code: a bare visit, or someone else's return. It says nothing either way.
        if ($code === '' || ! hash_equals((string) $payment->external_ref, $code)) {
            return new PaymentResult('pending', $payment->external_ref);
        }
        if ((string) $request->input('status') === '0') {
            return new PaymentResult('failed', $payment->external_ref, raw: ['reason' => 'پرداخت در درگاه پی‌پینگ انجام نشد']);
        }
        if (! ctype_digit($refId)) {
            return new PaymentResult('pending', $payment->external_ref);
        }

        // One PayPing reference pays one payment. References are the merchant's own, so the shop is the scope.
        $usedElsewhere = Payment::acrossTenants()->where('tenant_id', $payment->tenant_id)->where('rail', 'gateway')
            ->whereKeyNot($payment->id)->where('payload->reference_id', $refId)->exists();
        if ($usedElsewhere) {
            return new PaymentResult('pending', $payment->external_ref);
        }

        try {
            $response = Http::withToken($token)->acceptJson()->asJson()->timeout(20)
                ->post(self::PAYPING_VERIFY_URL, [
                    'paymentRefId' => (int) $refId,
                    'paymentCode' => $code,
                    'amount' => (int) $payment->amount,
                ]);
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', $payment->external_ref);
        }

        $status = $response->status();
        // 409 with code 110: verified already — the first confirmation was lost on our side (see the
        // PreviouslyVerifiedException branch of verify()). The pair is ours, so the money is.
        if ($status === 409 && (int) $response->json('metaData.code') === 110) {
            return new PaymentResult('confirmed', $refId, (int) $payment->amount, ['recovered' => 'payping 110']);
        }
        if ($status === 200) {
            $amount = $response->json('amount');
            $echoedRef = $response->json('paymentRefId');
            if ((is_numeric($amount) && (int) $amount !== (int) $payment->amount)
                || ($echoedRef !== null && (string) $echoedRef !== $refId)) {
                report(new RuntimeException("PayPing verified payment {$payment->id} with amount {$amount} / ref {$echoedRef}"));

                return new PaymentResult('pending', $payment->external_ref);
            }

            return new PaymentResult('confirmed', $refId, (int) $payment->amount);
        }
        // Still being settled at PayPing, or PayPing itself failing: ask again later.
        if (in_array($status, [202, 502], true) || $status >= 500) {
            return new PaymentResult('pending', $payment->external_ref);
        }

        return new PaymentResult('failed', $payment->external_ref, raw: [
            'reason' => (string) ($response->json('metaData.errors.0.message') ?? 'پرداخت در درگاه پی‌پینگ تأیید نشد'),
        ]);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Gateways redirect to the callback route; the controller calls verify() (authoritative).
        return new PaymentResult('pending', raw: $payload);
    }

    /** @return array{0:string,1:string,2:string} driver, credential, and the driver's config key. */
    private function settings(Payment $payment): array
    {
        // The driver this invoice was DRAWN with, recorded on it at creation: the shop may have moved to another since.
        $driver = (string) ($payment->provider ?? '');
        if (! isset(self::CREDENTIAL_KEY[$driver])) {
            $driver = (string) ($payment->tenant->payment_config['gateway']['driver'] ?? 'zarinpal');
        }

        return [$driver, self::credentialFor($payment->tenant, $driver), self::CREDENTIAL_KEY[$driver] ?? 'merchantId'];
    }
}
