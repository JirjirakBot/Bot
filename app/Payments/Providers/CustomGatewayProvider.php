<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Support\CustomGateways;
use App\Support\PanelUrlValidator;
use App\Support\PublicUrl;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Owner-defined gateways (درگاه سفارشی): the seller points at their own payment page.
 * createInvoice builds a redirect URL from a template; verification is either
 *  - server-to-server (a JSON POST to `verify_url`, expecting a paid status) — preferred, or
 *  - an HMAC token the seller computes SERVER-SIDE and echoes back on the callback:
 *      token = hmac_sha256("{payment_id}:{amount}", secret)
 *    The raw `secret` must NEVER be placed in the pay URL / exposed to the client — only
 *    the seller's backend knows it, and it only issues the token after a real payment.
 *    The token is bound to this payment+amount, so it cannot be forged for another order.
 *
 * ── One rail, many gateways ─────────────────────────────────────────────────────────────────
 *
 * A shop may now configure any number of these (see CustomGateways). They all share the rail name
 * `customgw` — and therefore one callback URL, one master switch and one cashback rule — because
 * the rail is what the bot knows how to verify, while the gateway is which of the seller's
 * processors took this particular payment. That is recorded on the payment (`payload.gw`) at the
 * moment the invoice is created, so deleting a gateway cannot re-point a payment that is still in
 * flight at a different processor's secret. A payment taken before this list existed carries no `gw`
 * at all and resolves to the shop's only gateway while it still has exactly one — which every shop
 * does the moment it upgrades. Past that, see gateway(): we stop guessing rather than ask the wrong
 * processor whether a payment it never took was paid.
 */
class CustomGatewayProvider implements PaymentProvider
{
    public function rail(): string
    {
        return 'customgw';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $gateway = $this->gateway($payment);
        $order = $payment->order;
        $callback = PublicUrl::paymentCallback('customgw', $payment->id);

        // Template placeholders the seller can use in their pay URL. NOTE: the raw {secret}
        // is intentionally NOT exposed here — leaking it to the client would let a non-paying
        // buyer forge the callback token. The seller keeps the secret on their own backend.
        //
        // The shop's own extra fields are substituted FIRST and the payment's facts second, so a
        // seller who names an extra field `amount` cannot shadow the real amount on the redirect.
        $url = strtr((string) ($gateway['pay_url'] ?? ''), [
            ...$this->placeholders($gateway['extra'] ?? []),
            '{amount}' => (string) $payment->amount,
            '{order}' => (string) ($order?->tracking_number ?? $order?->id),
            '{payment}' => (string) $payment->id,
            '{callback}' => urlencode($callback),
        ]);

        return new InvoiceData(
            amount: (int) $payment->amount,
            currency: $payment->currency,
            payUrl: $url !== '' ? $url : null,
            instructions: $url === '' ? 'درگاه سفارشی پیکربندی نشده است.' : null,
        );
    }

    /**
     * A pure query — persisting the confirmation belongs to PaymentReviewService::approve(), so an
     * online payment lands the same audit entry, the same buyer notification and the same
     * fulfilment an admin's manual approval does.
     */
    public function verify(Payment $payment): PaymentResult
    {
        // The seller's return page is trivially re-opened (back/refresh) and the token stays valid,
        // so a replay must be a cheap no-op rather than another round trip to their server.
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', (string) $payment->id, (int) $payment->amount);
        }

        $gateway = $this->gateway($payment);

        // The gateway this payment was taken through has since been deleted. We hold no secret to
        // authenticate anything with, so neither answer is available to us: 'pending' leaves the
        // payment where an admin can still approve it by hand, which is the only correct outcome.
        if ($gateway === null) {
            return new PaymentResult('pending');
        }

        $secret = (string) ($gateway['secret'] ?? '');

        // Preferred: authoritative server-to-server check.
        if (($gateway['verify_url'] ?? '') !== '') {
            // The shop's own fields go in FIRST so the four the bot owns always win — an extra
            // field named `amount` must not be able to tell the seller's endpoint a different figure
            // from the one being verified.
            $fields = [
                ...($gateway['extra'] ?? []),
                'payment' => $payment->id,
                'order' => $payment->order?->tracking_number,
                'amount' => (int) $payment->amount,
                'secret' => $secret,
            ];

            // Checked again now, not only when it was typed: the name may point at an internal address by today.
            if (($refused = PanelUrlValidator::validate((string) $gateway['verify_url'], 'invalid', true)) !== null) {
                report(new RuntimeException("Custom gateway verify_url refused for payment {$payment->id}: {$refused}"));

                return new PaymentResult('pending');
            }

            try {
                // ALWAYS a JSON POST, whatever the gateway row says. GET put every one of these
                // fields in a query string — including the shared `secret`, which then lands in the
                // seller's own access log, in every proxy between here and them, and in the Referer
                // of anything their verify page loads. A secret that travels in a URL is a secret
                // with copies. There is nothing a verify call needs that a body cannot carry, so the
                // choice is removed rather than made safer.
                $resp = $this->client($gateway)->asJson()->post($gateway['verify_url'], $fields);

                $status = strtolower((string) ($resp->json('status') ?? ''));
                if ($resp->ok() && in_array($status, ['paid', 'ok', 'success', 'confirmed'], true)) {
                    return new PaymentResult('confirmed', (string) $payment->id, (int) $payment->amount, $resp->json() ?? []);
                }

                // A 500, a 429 or a maintenance page is their server breaking, not an answer about this payment: telling
                // the buyer «پرداخت انجام نشد» over it is telling somebody who paid that they did not.
                if (! $resp->ok() || $status === '') {
                    return new PaymentResult('pending', raw: ['http' => $resp->status()]);
                }

                // The seller answered, and the answer was not "paid" — a real decline.
                return new PaymentResult('failed', raw: ['status' => $status]);
            } catch (Throwable $e) {
                // Their server is unreachable or broke. We do not know whether the money moved, so
                // the payment stays PENDING: declaring it failed would close a buyer's real payment
                // because of an outage on the seller's side.
                report($e);

                return new PaymentResult('pending');
            }
        }

        // Fallback: the seller's backend echoes a payment-bound HMAC (never the raw secret).
        // hash_equals is timing-safe, and the expected value is tied to this payment+amount,
        // so knowing one payment's token grants nothing for another order.
        $token = (string) (request()->input('token') ?? request()->query('token') ?? '');
        $expected = hash_hmac('sha256', $payment->id.':'.(int) $payment->amount, $secret);
        if ($secret !== '' && $token !== '' && hash_equals($expected, $token)) {
            return new PaymentResult('confirmed', (string) $payment->id, (int) $payment->amount);
        }

        // A missing or wrong token is not the seller telling us the payment failed — it is a request
        // we cannot authenticate at all (this endpoint is public and payment ids are sequential, so
        // anyone can send one). 'pending' keeps the verdict where it belongs: only the seller's own
        // verify_url answer above, or a valid token, says anything about this payment.
        return new PaymentResult('pending');
    }

    public function handleCallback(array $payload): PaymentResult
    {
        return new PaymentResult('pending', raw: $payload);
    }

    /**
     * The HTTP client for one gateway's verify call — its headers, and its proxy if it has one.
     *
     * «پروکسی ساکس»: a processor that only answers from inside Iran (or only to an allow-listed
     * address) is unreachable from wherever the bot happens to be hosted, and a seller in that
     * position has no other way to complete a server-to-server verification. The proxy string is
     * validated where it is typed (ProxyUrlValidator), not here — this is the point where an
     * unreachable proxy simply raises, which verify() already treats as "we do not know", leaving
     * the payment pending rather than closing it.
     */
    private function client(array $gateway): PendingRequest
    {
        // No redirects: verify_url is vetted when typed (PanelUrlValidator, always blocking private hosts), and
        // a public host answering `302 → http://169.254.169.254/` would otherwise be followed past that check.
        $request = Http::timeout(15)->connectTimeout(8)->withoutRedirecting();

        if ($headers = $gateway['headers'] ?? []) {
            $request = $request->withHeaders($headers);
        }

        if (($proxy = (string) ($gateway['proxy'] ?? '')) !== '') {
            $request = $request->withOptions(['proxy' => $proxy]);
        }

        return $request;
    }

    /**
     * The shop's extra fields as `{key}` => value, for substitution into the pay URL.
     *
     * Values are URL-encoded: they are being spliced into a URL that goes onto an inline button, and
     * Telegram rejects the whole message for a malformed one — so a value containing a space or an
     * ampersand would otherwise break the buy screen for every customer of the shop.
     */
    private function placeholders(array $extra): array
    {
        $out = [];
        foreach ($extra as $key => $value) {
            $out['{'.$key.'}'] = urlencode((string) $value);
        }

        return $out;
    }

    /**
     * Which of the shop's gateways this payment belongs to.
     *
     * Read from the payment rather than from the shop's current configuration, so the answer cannot
     * change between the invoice being issued and the customer coming back from their bank.
     */
    public function gateway(Payment $payment): ?array
    {
        $tenant = $payment->tenant;
        if (! $tenant) {
            return null;
        }

        $id = (int) ($payment->payload['gw'] ?? 0);

        if ($id > 0) {
            return CustomGateways::find($tenant, $id);
        }

        // No id at all: a payment created before a shop could have more than one gateway. It is
        // resolved ONLY while the shop still has exactly one — which is every shop the moment it
        // upgrades, so no in-flight payment is stranded by the change.
        //
        // Once a second gateway exists we stop guessing. Nothing on the payment says which
        // processor took it, and picking the first would ask the wrong one «was this paid?»: a
        // verify_url would answer no, and the buyer would be told a payment they really made did not
        // complete. Returning null leaves it pending, where an admin can approve it by hand — the
        // honest answer when the record genuinely does not say.
        $all = CustomGateways::all($tenant);

        return count($all) === 1 ? $all[0] : null;
    }
}
