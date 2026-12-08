<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Exceptions\InvoiceRefused;
use App\Payments\Providers\Concerns\HoldsForSupport;
use App\Support\PublicUrl;
use App\Support\Ui;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * «آبان گیت وی» — rail "abangateway": automated card-to-card (the buyer pays the seller's own card, the bank SMS closes
 * the invoice). Our amounts are integer TOMAN; AbanGateway's are RIAL (×10, and a multiple of 10).
 *
 * ── API facts (official docs https://github.com/AbanGateway/docs — api/README.md, invoices.md, webhooks.md and
 * openapi.json; read 2026-12-08; nothing here ran against a live account) ──
 * Base https://api.abangateway.ir, `Authorization: Bearer ag_live_…` (`ag_test_…` = sandbox, no money moves), 120
 * requests a minute per shop.
 *  • POST /api/v1/invoices {amount_rial, order_id (≤128, same id = same invoice), callback_url (the webhook, https),
 *    return_url, description, metadata, expiry_minutes} → 201 {invoice_id, status, amount_rial, payable_rial,
 *    payable_toman, card_number, bank, payment_url, expires_at, is_test…}. `payable_rial` — the amount plus a few random
 *    rials — is what the buyer must send EXACTLY; the payment page shows it.
 *  • GET /api/v1/invoices/{id} — a free read; status pending|paid|expired|cancelled.
 *  • POST /api/v1/invoices/{id}/verify — «where you deliver the order»: succeeds ONCE (200 {verified, order_id,
 *    amount_rial}); afterwards 409 already_verified, which the docs say to treat as success; 402 not_yet_paid.
 *  • Webhook `invoice.paid|expired|cancelled`: POST JSON, headers X-Event / X-Delivery-Id / X-Timestamp / X-Signature,
 *    X-Signature = hex HMAC-SHA256 over the RAW body with the shop's «کلید امضا». 5 retries; any 2xx = received.
 *
 * ── Trust model ─────────────────────────────────────────────────────────────────────────────
 * The webhook is only a trigger. A body that carries a signature header must authenticate against the shop's signing
 * key AND name this invoice/order/amount, or it is ignored without spending a call. The decision is then our own
 * authenticated pair of calls on the invoice id we stored at creation: GET must say `paid` for OUR order id and OUR
 * amount, and POST verify must succeed (or answer already_verified — the gateway's own idempotence marker). A paid
 * invoice that is not this order/amount is HELD FOR SUPPORT, never credited. The order is credited its own amount,
 * never `payable_rial`.
 */
class AbanGatewayProvider implements PaymentProvider
{
    use HoldsForSupport;

    public const BASE = 'https://api.abangateway.ir/api/v1';

    /** Rial must be a multiple of 10 and above zero; AbanGateway's panel sets the real range (amount_not_allowed). */
    public const MIN_AMOUNT = 1000;

    public static function isTestToken(string $token): bool
    {
        return str_starts_with(trim($token), 'ag_test_');
    }

    public function rail(): string
    {
        return 'abangateway';
    }

    private function http(string $token)
    {
        return Http::withToken($token)->acceptJson()->asJson()->timeout(20);
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$token] = $this->credentials($payment->tenant);
        if ($token === '') {
            throw new RuntimeException('AbanGateway is not configured for this shop.');
        }

        // A sandbox token settles invoices without moving money (`simulate-payment`): an order it «paid» would be
        // delivered for nothing. It is for the connection test only; no invoice is ever raised with it.
        if (self::isTestToken($token)) {
            throw new RuntimeException('AbanGateway: a test-mode token (ag_test_) cannot take real orders.');
        }

        $amount = (int) $payment->amount;
        if ($amount < self::MIN_AMOUNT) {
            throw new RuntimeException('AbanGateway minimum is '.self::MIN_AMOUNT.' Toman.');
        }

        $callback = PublicUrl::paymentCallback('abangateway', $payment->id);
        if (! str_starts_with($callback, 'https://')) {
            throw new RuntimeException('AbanGateway needs a public https callback address.');
        }

        $body = [
            'amount_rial' => $amount * 10,
            'order_id' => (string) $payment->id,
            'callback_url' => $callback,
            'description' => 'سفارش #'.$payment->order_id,
            'metadata' => ['payment_id' => $payment->id],
        ];
        if ($bot = trim((string) $payment->tenant?->bot_username)) {
            $body['return_url'] = "https://t.me/{$bot}";
        }

        try {
            $response = $this->http($token)->post(self::BASE.'/invoices', $body);
        } catch (Throwable $e) {
            throw new RuntimeException('AbanGateway request failed: '.Str::limit($e->getMessage(), 160));
        }

        $data = $response->json();
        $id = is_array($data) ? trim((string) ($data['invoice_id'] ?? '')) : '';
        $url = is_array($data) ? trim((string) ($data['payment_url'] ?? '')) : '';

        if ($response->json('error.code') === 'amount_not_allowed') {
            throw InvoiceRefused::belowMinimum('AbanGateway', 'amount_not_allowed');
        }
        if (! $response->successful() || $id === '' || $url === '') {
            throw new RuntimeException('AbanGateway request failed: '.$this->errorMessage($response));
        }

        // The seller's card is shown in the bot (below) but not ours to keep on every payment row.
        $card = preg_replace('/\D/', '', (string) ($data['card_number'] ?? '')) ?? '';
        $holder = trim((string) ($data['card_holder'] ?? ''));
        $bank = trim((string) ($data['bank'] ?? ''));
        unset($data['card_number'], $data['card_holder'], $data['iban'], $data['account_number']);

        $payment->update([
            'external_ref' => $id,
            'payload' => array_merge($payment->payload ?? [], ['abangateway' => $data]),
        ]);

        $notes = [];
        $payableToman = (int) ($data['payable_toman'] ?? 0);
        if ($payableToman > 0) {
            // A card-to-card invoice is matched by its exact figure: a rounded transfer cannot be recognised.
            $notes[] = Ui::field('💳', 'مبلغ دقیق قابل واریز', Ui::toman($payableToman));
            $notes[] = '⚠️ همین مبلغ را بدون گرد کردن واریز کنید؛ شمارهٔ کارت و شمارش معکوس در صفحهٔ پرداخت است.';
        }

        $expires = $this->expiry($data['expires_at'] ?? null);
        $rial = (int) ($data['payable_rial'] ?? 0);
        $minutes = $expires !== null ? (int) ceil(($expires->getTimestamp() - time()) / 60) : 0;

        // Like Mirza's bot: when the answer carries the card and the exact figure, the invoice is shown IN the bot — card,
        // holder (and bank), the exact amount in toman and rial, the minutes left — each value on a copy button, with the
        // pay page as a button. Without them (no card on the answer) it falls back to the pay link alone.
        if ($card !== '' && $rial > 0 && $payableToman > 0 && $minutes > 0) {
            $who = $holder !== '' ? e($holder).($bank !== '' ? ' ('.e($bank).')' : '') : ($bank !== '' ? e($bank) : '—');

            return new InvoiceData(
                amount: $amount,
                payUrl: $url,
                instructions: implode("\n", [
                    '🏦 پرداخت کارت‌به‌کارت',
                    '━━━━━━━━━━━━━━',
                    '🏷 کد پیگیری: <code>'.e((string) ($payment->order?->tracking_number ?? $payment->order_id)).'</code>',
                    '💳 شمارهٔ کارت: <code>'.e($card).'</code>',
                    '🧑 صاحب کارت: '.$who,
                    '💰 مبلغ دقیق: <b>'.number_format($payableToman).'</b> تومان',
                    '🔢 به ریال: <code>'.$rial.'</code>',
                    '⏳ مهلت: '.$minutes.' دقیقه',
                    '',
                    '⚠️ همین مبلغ را بدون گرد کردن واریز کنید؛ مبلغ دیگر شناسایی نمی‌شود. پس از واریز، پرداخت خودکار تأیید می‌شود.',
                ]),
                copyValue: $card,
                copyLabel: '📋 کپی شماره کارت',
                copies: ['📋 کپی مبلغ به ریال: '.$rial => (string) $rial, '📋 کپی مبلغ به تومان: '.number_format($payableToman) => (string) $payableToman],
                expiresAt: $expires,
                raw: $data,
            );
        }

        return new InvoiceData(amount: $amount, payUrl: $url, expiresAt: $expires, raw: $data, notes: $notes);
    }

    public function verify(Payment $payment): PaymentResult
    {
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $id = trim((string) $payment->external_ref);
        [$token, $secret] = $this->credentials($payment->tenant);
        if ($id === '' || $token === '') {
            return new PaymentResult('pending');
        }

        $signature = trim((string) request()->header('X-Signature'));
        if ($signature !== '') {
            $raw = (string) request()->getContent();
            $hook = json_decode($raw, true);
            if ($secret === '' || ! is_array($hook) || ! self::validSignature($raw, $signature, $secret) || ! $this->hookMatches($payment, $id, $hook)) {
                return new PaymentResult('pending', raw: is_array($hook) ? $hook : []);
            }
        }

        return $this->confirmByAsking($payment, $id, $token);
    }

    /** Hex HMAC-SHA256 over the RAW body — public so the spec-signed unit test can pin it. */
    public static function signature(string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $rawBody, $secret);
    }

    private static function validSignature(string $raw, string $header, string $secret): bool
    {
        return hash_equals(self::signature($raw, $secret), strtolower($header));
    }

    /**
     * A valid signature proves AbanGateway sent it, not that it is about THIS payment.
     *
     * @param  array<string,mixed>  $hook
     */
    private function hookMatches(Payment $payment, string $id, array $hook): bool
    {
        return ($hook['event'] ?? null) === 'invoice.paid'
            && ($hook['status'] ?? null) === 'paid'
            && (string) ($hook['invoice_id'] ?? '') === $id
            && (string) ($hook['order_id'] ?? '') === (string) $payment->id
            && is_numeric($hook['amount_rial'] ?? null) && (int) $hook['amount_rial'] === (int) $payment->amount * 10;
    }

    private function confirmByAsking(Payment $payment, string $id, string $token): PaymentResult
    {
        try {
            $get = $this->http($token)->timeout(15)->get(self::BASE.'/invoices/'.rawurlencode($id));
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $json = $get->json();
        $d = is_array($json) ? $json : [];

        if (! $get->successful()) {
            return new PaymentResult('pending', raw: $get->status() === 404 ? $d : ['unreachable' => true] + $d);
        }
        if (! is_array($json)) {
            // A 200 that is not JSON (a maintenance page, a proxy's) is no answer: the webhook must be retried.
            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $status = (string) ($d['status'] ?? '');
        if (in_array($status, ['expired', 'cancelled'], true)) {
            return new PaymentResult('failed', raw: $d);
        }
        if ($status !== 'paid') {
            return new PaymentResult('pending', raw: $d);
        }

        // Whatever the token, an invoice the gateway itself calls a test moved no money.
        if (($d['is_test'] ?? false) === true || self::isTestToken($token)) {
            $this->holdForSupport($payment, 'abangateway', 'فاکتور آزمایشی آبان‌گیت‌وی (is_test) پرداخت‌شده اعلام شد؛ پولی جابه‌جا نشده است', ['is_test' => true]);

            return new PaymentResult('pending', raw: ['held_for_support' => true]);
        }

        $sameOrder = (string) ($d['order_id'] ?? '') === (string) $payment->id;
        $sameAmount = is_numeric($d['amount_rial'] ?? null) && (int) $d['amount_rial'] === (int) $payment->amount * 10;
        if (! $sameOrder || ! $sameAmount) {
            $this->holdForSupport($payment, 'abangateway', 'پاسخ آبان‌گیت‌وی با سفارش یا مبلغ جور نیست', [
                'expected_rial' => (int) $payment->amount * 10,
                'answered_rial' => $d['amount_rial'] ?? null,
                'order_matches' => $sameOrder,
            ]);

            return new PaymentResult('pending', raw: ['held_for_support' => true]);
        }

        // Paid and ours. The gateway's own delivery marker: succeeds once, then says already_verified — which the docs
        // call a success. Anything else (402, 5xx, 429) leaves the payment to be asked again.
        try {
            $post = $this->http($token)->timeout(15)->post(self::BASE.'/invoices/'.rawurlencode($id).'/verify');
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $v = $post->json();
        $v = is_array($v) ? $v : [];

        if ($post->status() === 409 && $post->json('error.code') === 'already_verified') {
            return new PaymentResult('confirmed', $id, (int) $payment->amount, $d);
        }
        if ($post->successful() && ($v['verified'] ?? false) === true) {
            // The verify answer must say the same: one invoice, our order, our amount.
            if ((string) ($v['order_id'] ?? '') === (string) $payment->id && (int) ($v['amount_rial'] ?? 0) === (int) $payment->amount * 10) {
                return new PaymentResult('confirmed', $id, (int) $payment->amount, $v);
            }
            $this->holdForSupport($payment, 'abangateway', 'پاسخ تأیید آبان‌گیت‌وی با سفارش یا مبلغ جور نیست', [
                'expected_rial' => (int) $payment->amount * 10,
                'answered_rial' => $v['amount_rial'] ?? null,
            ]);

            return new PaymentResult('pending', raw: ['held_for_support' => true]);
        }

        return new PaymentResult('pending', raw: $post->status() === 402 ? $v : ['unreachable' => true] + $v);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify().
        return new PaymentResult('pending', raw: $payload);
    }

    /** @return array{0:string,1:string} API token, webhook signing key — THIS SHOP'S, or nothing. */
    private function credentials(?Tenant $tenant): array
    {
        $config = $tenant?->payment_config['abangateway'] ?? [];

        return [trim((string) ($config['api_token'] ?? '')), trim((string) ($config['webhook_secret'] ?? ''))];
    }

    private function expiry(mixed $value): ?\DateTimeInterface
    {
        try {
            return is_string($value) && $value !== '' ? now()->parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function errorMessage(Response $res): string
    {
        $code = (string) $res->json('error.code');
        $message = (string) ($res->json('error.message') ?: $res->json('detail'));

        return 'HTTP '.$res->status().($code !== '' ? ' '.$code : '').($message !== '' ? ': '.Str::limit($message, 160) : '');
    }

    /**
     * «Does this token work?» — asked WITHOUT creating anything: an invoice that cannot exist answers 404
     * invoice_not_found to a valid token and 401 to a bad one, per the documented errors. (`/status` is public and
     * proves nothing about the token.)
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        [$token] = $this->credentials($tenant);
        if ($token === '') {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'توکن ثبت نشده.'];
        }

        try {
            $res = $this->http($token)->timeout(10)->get(self::BASE.'/invoices/inv_healthcheck');
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'سرور به آبان‌گیت‌وی وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        $test = self::isTestToken($token);

        return match (true) {
            $res->status() === 404 && $test => ['ok' => false, 'reachable' => true, 'key' => true, 'message' => 'توکن آزمایشی (ag_test_) معتبر است ولی هیچ پولی جابه‌جا نمی‌کند؛ برای فروش واقعی توکن ag_live_ لازم است و این روش با توکن آزمایشی به مشتری نشان داده نمی‌شود.'],
            $res->status() === 401 => ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'توکن پذیرفته نشد.'],
            $res->status() === 404 => ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'توکن معتبر است و سرویس پاسخ می‌دهد.'],
            default => ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'پاسخ نامشخص از آبان‌گیت‌وی (کد '.$res->status().').'],
        };
    }
}
