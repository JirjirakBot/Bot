<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Exceptions\InvoiceRefused;
use App\Payments\Providers\Concerns\HoldsForSupport;
use App\Support\AdminNotifier;
use App\Support\PublicUrl;
use App\Support\Ui;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * «ایران‌پی» — rail "iranpay": the Tetra98 (تتراپی) payment-link gateway, online card or card-to-card. Our amounts are
 * integer TOMAN; Tetra98's are RIAL as numeric strings (×10).
 *
 * ── API facts (official docs https://tetra98.com/docs, API v1; read 2026-12-08; nothing here ran against a live
 * account) ──
 * Base https://api.tetra98.com/api/v1, `Authorization: Bearer <api_key>` (one key per gateway).
 *  • POST /payments {amount (rial string), order_id (1..64 of A-Za-z0-9_.:-), callback_url (https, on the gateway's
 *    website or its Telegram bot), description, webhook_url?} → {token, payment_url, bot_payment_url, amount,
 *    payable_amount, fee_*, expires_at}. The same order_id with the same amount answers the same link (200); another
 *    amount is 409 ORDER_CONFLICT.
 *  • POST /payments/{token}/verify — «the final result», repeatable (`verified_before`): {status created|pending|
 *    paid|expired, order_id, amount, received_amount, partial?, underpaid?…}. Deliver only for `paid` with OUR order_id
 *    and amount.
 *  • Webhook (optional, needs a «whsec_» key made in the panel): POST JSON, header
 *    `X-TetraPay-Signature: t=<unix>,v1=<hex>`, v1 = HMAC-SHA256(key, "{t}.{raw body}"), reject when t is >5 minutes off.
 *  • The browser comes back to callback_url?token=…&status=… — «for display only».
 *
 * ── Trust model ─────────────────────────────────────────────────────────────────────────────
 * The decision is ALWAYS our own authenticated `verify` call on the token we stored at creation, whose answer must say
 * `paid` for OUR order id and OUR amount. A webhook is therefore only a trigger: when it carries a signature header it
 * must authenticate against the shop's webhook key AND describe this payment, or it is ignored without spending a
 * call; a browser return carries nothing we believe. A paid answer that is not for this order/amount, or a
 * deliberately-short («partial») settlement, is HELD FOR SUPPORT — never credited, never dropped. The order is
 * credited its own amount, never the gateway's.
 *
 * The legacy API (`/api/create_order` + `/api/verify`, status 100) that older bots use is not used here.
 */
class IranPayProvider implements PaymentProvider
{
    use HoldsForSupport;

    public const BASE = 'https://api.tetra98.com/api/v1';

    /** The docs' own sample range starts at 10,000 rial; the gateway's real floor is whatever it answers (min/max). */
    public const MIN_AMOUNT = 1000;

    /** How far a webhook's timestamp may be from now (seconds), per the docs. */
    public const TOLERANCE = 300;

    public function rail(): string
    {
        return 'iranpay';
    }

    private function http(string $key)
    {
        return Http::withToken($key)->acceptJson()->asJson()->timeout(20);
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$key, $hookKey] = $this->credentials($payment->tenant);
        if ($key === '') {
            throw new RuntimeException('IranPay is not configured for this shop.');
        }

        $amount = (int) $payment->amount;
        if ($amount < self::MIN_AMOUNT) {
            throw new RuntimeException('IranPay minimum is '.self::MIN_AMOUNT.' Toman.');
        }

        $callback = PublicUrl::paymentCallback('iranpay', $payment->id);
        $bot = trim((string) $payment->tenant?->bot_username);
        $viaBot = $bot !== '' ? "https://t.me/{$bot}?start=paid-{$payment->id}" : null;

        $body = [
            'amount' => (string) ($amount * 10),
            'order_id' => (string) $payment->id,
            'description' => 'سفارش #'.$payment->order_id,
        ];
        $callbackUrl = $callback;
        // Only with the shop's webhook key: an unsigned webhook would be a trigger we cannot tell from noise.
        $webhook = $hookKey !== '' && str_starts_with($callback, 'https://') ? $callback : null;

        $response = null;
        $data = null;
        // The gateway only accepts a return address on the shop's registered website or its Telegram bot, and a
        // webhook address on the website's own domain unless a bot is registered. Neither is knowable from here, so
        // the first refusal of each is answered with the next-most-permissive form rather than with an error.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $send = $body + ['callback_url' => $callbackUrl] + ($webhook !== null ? ['webhook_url' => $webhook] : []);
            try {
                $response = $this->http($key)->post(self::BASE.'/payments', $send);
            } catch (Throwable $e) {
                throw new RuntimeException('IranPay request failed: '.Str::limit($e->getMessage(), 160));
            }

            $code = (string) $response->json('error.code');
            if (in_array($code, ['INVALID_WEBHOOK', 'WEBHOOK_NOT_CONFIGURED'], true) && $webhook !== null) {
                $webhook = null;

                continue;
            }
            if ($code === 'INVALID_CALLBACK' && $viaBot !== null && $callbackUrl !== $viaBot) {
                $callbackUrl = $viaBot;

                continue;
            }

            break;
        }

        $data = $response?->json();
        $token = is_array($data) ? trim((string) ($data['token'] ?? '')) : '';
        $url = is_array($data) ? trim((string) ($data['payment_url'] ?? '')) : '';
        if ($response && $response->json('error.code') === 'AMOUNT_OUT_OF_RANGE' && (int) $response->json('error.min') > $amount * 10) {
            // Under the gateway's own floor: the customer is told to pick another rail rather than «try later».
            throw InvoiceRefused::belowMinimum('IranPay', 'min '.$response->json('error.min').' rial');
        }
        if ($response && $response->json('error.code') === 'INVALID_CALLBACK') {
            // Neither the shop's website nor its bot is registered at Tetra98, so no return address is accepted and no link
            // can be made. Said to the shop (once in a while) and to the connection test, in words that name the fix.
            self::rememberCallbackRefusal($payment->tenant);
            throw new RuntimeException('IranPay: INVALID_CALLBACK — the shop must register its website or Telegram bot at Tetra98.');
        }
        if (! $response || ! $response->successful() || $token === '' || $url === '') {
            throw new RuntimeException('IranPay request failed: '.$this->errorMessage($response));
        }

        if ($payment->tenant) {
            Cache::forget(self::refusalKey($payment->tenant));
        }
        $payment->update([
            'external_ref' => $token,
            'payload' => array_merge($payment->payload ?? [], ['iranpay' => array_merge($data, ['webhook' => $webhook !== null])]),
        ]);

        $notes = [];
        $payable = (int) round(((float) ($data['payable_amount'] ?? 0)) / 10);
        if ($payable > 0 && $payable !== $amount) {
            // The gateway's page asks for the order total plus the customer's share of its fee.
            $notes[] = Ui::field('💳', 'مبلغ قابل پرداخت در درگاه', Ui::toman($payable));
        }

        $links = [];
        $botUrl = trim((string) ($data['bot_payment_url'] ?? ''));
        if (str_starts_with($botUrl, 'https://t.me/')) {
            $links['🤖 پرداخت در ربات تتراپی'] = $botUrl;
        }

        return new InvoiceData(amount: $amount, payUrl: $url, expiresAt: $this->expiry($data['expires_at'] ?? null), raw: $data, links: $links, notes: $notes);
    }

    public const CALLBACK_FIX = 'در پنل تتراپی، «تنظیمات» درگاه، آدرس وب‌سایت (https) یا آیدی ربات تلگرام همین فروشگاه را ثبت کنید؛ تتراپی آدرس بازگشت را فقط روی آن‌ها می‌پذیرد و تا آن موقع هیچ لینک پرداختی ساخته نمی‌شود.';

    private static function refusalKey(Tenant $tenant): string
    {
        return 'iranpay:callback_refused:'.$tenant->id;
    }

    private static function rememberCallbackRefusal(?Tenant $tenant): void
    {
        if (! $tenant) {
            return;
        }
        Cache::put(self::refusalKey($tenant), now()->toIso8601String(), now()->addDays(7));
        // One alert per six hours, however many customers hit it.
        if (Cache::add('iranpay:callback_alert:'.$tenant->id, true, now()->addHours(6))) {
            try {
                AdminNotifier::send($tenant, "⚠️ ایران‌پی لینک پرداخت نساخت\n━━━━━━━━━━━━━━\nتتراپی آدرس بازگشت را نپذیرفت (INVALID_CALLBACK).\n".self::CALLBACK_FIX, stream: 'orders', scope: 'finance');
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public function verify(Payment $payment): PaymentResult
    {
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $token = trim((string) $payment->external_ref);
        [$key, $hookKey] = $this->credentials($payment->tenant);
        if ($token === '' || $key === '') {
            return new PaymentResult('pending');
        }

        // A webhook announces itself with its signature header. One that does not authenticate or does not describe
        // THIS payment carries no verdict — 'pending', never 'failed' — and costs no call to the gateway.
        $header = trim((string) request()->header('X-TetraPay-Signature'));
        if ($header !== '') {
            $raw = (string) request()->getContent();
            $hook = json_decode($raw, true);
            if ($hookKey === '' || ! is_array($hook) || ! self::validSignature($raw, $header, $hookKey) || ! $this->hookMatches($payment, $token, $hook)) {
                return new PaymentResult('pending', raw: is_array($hook) ? $hook : []);
            }
        }

        return $this->confirmByAsking($payment, $token, $key);
    }

    /**
     * `t=<unix>,v1=<hex>` over "{t}.{raw body}", as the docs spell it. Public so the spec-signed unit test can pin it.
     */
    public static function signature(string $timestamp, string $rawBody, string $key): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$rawBody, $key);
    }

    private static function validSignature(string $raw, string $header, string $key): bool
    {
        $t = null;
        $v1 = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't') {
                $t = $value;
            } elseif ($name === 'v1') {
                $v1[] = strtolower($value);
            }
        }

        if ($t === null || ! ctype_digit($t) || $v1 === [] || abs(time() - (int) $t) > self::TOLERANCE) {
            return false;
        }

        $expected = self::signature($t, $raw, $key);
        foreach ($v1 as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A signature proves Tetra98 sent it, not that it is about THIS payment.
     *
     * @param  array<string,mixed>  $hook
     */
    private function hookMatches(Payment $payment, string $token, array $hook): bool
    {
        return ($hook['event'] ?? null) === 'payment.paid'
            && ($hook['status'] ?? null) === 'paid'
            && (string) ($hook['token'] ?? '') === $token
            && (string) ($hook['order_id'] ?? '') === (string) $payment->id
            && $this->sameRial($hook['amount'] ?? null, $payment);
    }

    private function sameRial(mixed $value, Payment $payment): bool
    {
        return is_numeric($value) && (string) (int) $value === (string) ((int) $payment->amount * 10);
    }

    private function confirmByAsking(Payment $payment, string $token, string $key): PaymentResult
    {
        try {
            $res = $this->http($key)->timeout(15)->post(self::BASE.'/payments/'.rawurlencode($token).'/verify');
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $json = $res->json();
        $d = is_array($json) ? $json : [];

        if (! $res->successful()) {
            // 404 = no such link for this key: an answer, and not «paid». 5xx / 429 / 401 / 403: no answer.
            return new PaymentResult('pending', raw: $res->status() === 404 ? $d : ['unreachable' => true] + $d);
        }
        if (! is_array($json)) {
            // A 200 that is not JSON (a maintenance page, a proxy's) is no answer either: the webhook must be retried.
            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $status = (string) ($d['status'] ?? '');

        if ($status === 'expired') {
            return new PaymentResult('failed', raw: $d);
        }

        if ($status !== 'paid') {
            // created / pending (incl. an under-payment waiting on the merchant's decision) — nothing to credit yet.
            return new PaymentResult('pending', raw: $d);
        }

        $sameOrder = (string) ($d['order_id'] ?? '') === (string) $payment->id;
        $sameAmount = $this->sameRial($d['amount'] ?? null, $payment);
        // A deliberately-short settlement announces itself with a flag on some answers and only with a `received_amount`
        // below the invoice on others (the sandbox's «پرداخت ناقص» is just `paid` + half the amount). The money that
        // actually arrived is what counts, so a shortfall in either form is the same hold. (The customer's fee share
        // makes `received_amount` LARGER than the order, never smaller.)
        $received = $d['received_amount'] ?? null;
        $partial = ($d['partial'] ?? false) === true || ($d['underpaid'] ?? false) === true
            || (is_numeric($received) && (float) $received < (int) $payment->amount * 10);

        if ($sameOrder && $sameAmount && ! $partial) {
            return new PaymentResult('confirmed', $token, (int) $payment->amount, $d);
        }

        // Paid — but not this order, not this amount, or a shortfall somebody accepted on purpose.
        $this->holdForSupport($payment, 'iranpay', $partial ? 'مبلغ کمتر از سفارش در تتراپی پذیرفته شده است' : 'پاسخ تتراپی با سفارش یا مبلغ جور نیست', [
            'expected_rial' => (int) $payment->amount * 10,
            'answered_rial' => $d['amount'] ?? null,
            'received_rial' => $d['received_amount'] ?? null,
            'order_matches' => $sameOrder,
        ]);

        return new PaymentResult('pending', raw: ['held_for_support' => true]);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify().
        return new PaymentResult('pending', raw: $payload);
    }

    /** @return array{0:string,1:string} api key, webhook key — THIS SHOP'S, or nothing. */
    private function credentials(?Tenant $tenant): array
    {
        $config = $tenant?->payment_config['iranpay'] ?? [];

        return [trim((string) ($config['api_key'] ?? '')), trim((string) ($config['webhook_key'] ?? ''))];
    }

    private function expiry(mixed $value): ?\DateTimeInterface
    {
        try {
            return is_string($value) && $value !== '' ? now()->parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function errorMessage(?Response $res): string
    {
        if (! $res) {
            return 'no answer';
        }
        $code = (string) $res->json('error.code');
        $message = (string) $res->json('error.message');

        return 'HTTP '.$res->status().($code !== '' ? ' '.$code : '').($message !== '' ? ': '.Str::limit($message, 160) : '');
    }

    /**
     * «Does this key work?» — asked WITHOUT creating anything: the status of a link that cannot exist is 404
     * NOT_FOUND for a valid key and 401 for a bad one, per the documented errors.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        [$key] = $this->credentials($tenant);
        if ($key === '') {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'کلید API ثبت نشده.'];
        }

        try {
            $res = $this->http($key)->timeout(10)->get(self::BASE.'/payments/healthcheck');
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'سرور به تتراپی وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        if (Cache::has(self::refusalKey($tenant))) {
            return ['ok' => false, 'reachable' => true, 'key' => $res->status() === 401 ? false : true, 'message' => 'آخرین تلاش برای ساخت لینک با INVALID_CALLBACK رد شد. '.self::CALLBACK_FIX];
        }

        return match (true) {
            $res->status() === 401 => ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'کلید API پذیرفته نشد.'],
            $res->status() === 404 => ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'کلید API معتبر است و سرویس پاسخ می‌دهد.'],
            default => ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'پاسخ نامشخص از تتراپی (کد '.$res->status().').'],
        };
    }
}
