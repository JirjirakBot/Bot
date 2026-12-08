<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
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

    private const PAYPING_VERIFY_URL = 'https://api.payping.ir/v3/pay/verify';

    public function rail(): string
    {
        return 'gateway';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$driver, $credential, $key] = $this->settings($payment);

        $invoice = (new Invoice)->amount((int) $payment->amount);

        $redirect = Gateway::via($driver)
            ->config($key, $credential)
            ->config('currency', 'T')
            ->callbackUrl(PublicUrl::paymentCallback('gateway', $payment->id))
            ->purchase($invoice, function ($driver, string $transactionId) use ($payment): void {
                $payment->update(['external_ref' => $transactionId]);
            })
            ->pay();

        // Turn the redirection form into a tappable URL for the bot.
        $url = $redirect->getAction();
        if (strtoupper($redirect->getMethod()) === 'GET' && $redirect->getInputs()) {
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($redirect->getInputs());
        }

        return new InvoiceData(amount: (int) $payment->amount, currency: 'IRT', payUrl: $url);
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
        // an empty one the driver already refuses as «پرداخت ناموفق». Pending: a forged id says nothing.
        $transid = (string) MultipayRequest::post('transid');
        if ($driver === 'aqayepardakht' && $transid !== '' && $transid !== (string) $payment->external_ref) {
            return new PaymentResult('pending', $payment->external_ref);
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
                report(new \RuntimeException("PayPing verified payment {$payment->id} with amount {$amount} / ref {$echoedRef}"));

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
        $c = $payment->tenant->payment_config['gateway'] ?? [];
        $driver = $c['driver'] ?? 'zarinpal';

        return [
            $driver,
            (string) ($c['merchant_id'] ?? $c['zarinpal_merchant_id'] ?? ''),
            self::CREDENTIAL_KEY[$driver] ?? 'merchantId',
        ];
    }
}
