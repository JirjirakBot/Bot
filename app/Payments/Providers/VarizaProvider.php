<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Providers\Concerns\HoldsForSupport;
use App\Support\AdminNotifier;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Variza (واریزا) — rail "variza", an Iranian card-to-card gateway. Amounts are integer TOMAN.
 *
 * ── API facts (public docs https://variza.ir/developers, read 2026-12-06; nothing here ran against a live account) ──
 * Base https://variza.ir/api/v1, `Authorization: Bearer <api key>` (made under Profile → API Key, shown once),
 * 60 requests a minute. `POST /pay` {amount (Toman, ≥ 1000), return_url (https), title, expires_in} answers 201
 * {slug, pay_url, amount, title, return_url, expires_at}; 401 bad key, 422 invalid fields. The only notice of
 * payment is a WEBHOOK to the ONE `callback_url` registered in the seller's Variza profile: `POST` with
 * `X-Webhook-Signature: sha256=<hex HMAC-SHA256 of the RAW body, keyed by the webhook secret>`,
 * `X-Delivery-Id`, `X-Event: payment.paid`, body {event, slug, attempt_code, amount, base_amount, status, sent_at}.
 * `amount` is what was actually transferred (a small random addition may sit on top), `base_amount` is the link's
 * amount. 200 acknowledges; failures are retried up to 5 times. There is NO status or verify endpoint.
 *
 * ── Trust model ────────────────────────────────────────────────────────────────────────────
 * With no endpoint to ask, the signed webhook is the only proof, so it must be airtight: (1) the signature has to
 * reproduce over the raw body with THIS shop's secret; (2) it must be a `payment.paid` / `paid` event; (3) its `slug`
 * has to be OUR stored invoice's; (4) its `base_amount` has to equal OUR amount to the Toman and the transferred
 * `amount` may not be below it. A signed webhook that fails (3) is somebody else's; one that fails (4) is a real
 * payment for the wrong figure and is HELD FOR SUPPORT (HoldsForSupport), never credited. We credit the order's
 * amount, never the transferred figure. Polling and the buyer's return carry no body and settle nothing.
 *
 * The Variza callback is one URL per seller, not per invoice, so the shop registers
 * `/webhooks/variza/{tenant}` (VarizaWebhookController finds the payment by slug and hands it to the ordinary
 * payment callback path, which calls verify() here).
 */
class VarizaProvider implements PaymentProvider
{
    use HoldsForSupport;

    public const BASE = 'https://variza.ir/api/v1';

    /** Variza refuses a link under this, in Toman. */
    public const MIN_AMOUNT = 1000;

    public function rail(): string
    {
        return 'variza';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$apiKey, $secret] = $this->credentials($payment->tenant);
        if ($apiKey === '' || $secret === '') {
            throw new RuntimeException('Variza is not configured for this shop.');
        }

        $amount = (int) $payment->amount;
        if ($amount < self::MIN_AMOUNT) {
            throw new RuntimeException('Variza minimum is '.self::MIN_AMOUNT.' Toman.');
        }

        $bot = trim((string) $payment->tenant?->bot_username);
        if ($bot === '') {
            throw new RuntimeException('Variza needs an https return address and this shop has no bot username.');
        }

        try {
            $response = Http::withToken($apiKey)->acceptJson()->asJson()->timeout(20)->post(self::BASE.'/pay', [
                'amount' => $amount,
                'return_url' => "https://t.me/{$bot}",
                'title' => 'سفارش #'.$payment->order_id,
                'expires_in' => '1d',
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Variza request failed: '.Str::limit($e->getMessage(), 160));
        }

        $data = $response->json();
        $slug = is_array($data) ? trim((string) ($data['slug'] ?? '')) : '';
        $url = is_array($data) ? trim((string) ($data['pay_url'] ?? '')) : '';
        if (! $response->successful() || $slug === '' || ! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Variza request failed: HTTP '.$response->status().' '.Str::limit((string) (is_array($data) ? json_encode($data['errors'] ?? $data['message'] ?? '', JSON_UNESCAPED_UNICODE) : ''), 200));
        }

        $payment->update([
            'external_ref' => $slug,
            'payload' => array_merge($payment->payload ?? [], ['variza' => $data]),
        ]);

        return new InvoiceData(
            amount: $amount,
            payUrl: $url,
            expiresAt: $this->expiry($data['expires_at'] ?? null),
            raw: $data,
            notes: [Ui::field('💳', 'مبلغ نهایی', 'در صفحهٔ پرداخت نشان داده می‌شود')],
        );
    }

    /** A pure query — persisting the confirmation belongs to PaymentReviewService::approve(). */
    public function verify(Payment $payment): PaymentResult
    {
        // Variza retries a webhook until it gets a 200, so a repeat is routine.
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $slug = trim((string) $payment->external_ref);
        [, $secret] = $this->credentials($payment->tenant);
        $raw = (string) request()->getContent();
        $hook = json_decode($raw, true);

        // No webhook body = polling or the buyer's return: there is nothing to ask, so nothing to settle.
        if ($slug === '' || $secret === '' || ! is_array($hook) || $hook === []) {
            return new PaymentResult('pending');
        }

        if (! self::validSignature($raw, (string) request()->header('X-Webhook-Signature'), $secret)) {
            // Not a support case on its own (strangers can post anything), but a rotated or mistyped secret
            // looks exactly like this for EVERY real payment — so finance hears about it, once an hour per shop.
            $this->alertFinanceOnce($payment->tenant, 'badsig', 'امضای اعلان واریزا درست نبود؛ اگر کلید امضا را تازه عوض کرده‌اید، آن را در تنظیمات درگاه با واریزا یکی کنید.');

            // Not a 200: this notice is the only proof Variza ever sends, so it has to keep knocking until the secret is right.
            return new PaymentResult('pending', raw: ['unsigned' => true, 'unreachable' => true]);
        }

        if (($hook['event'] ?? null) !== 'payment.paid' || ($hook['status'] ?? null) !== 'paid') {
            return new PaymentResult('pending', raw: $hook);
        }

        // Authentic, but about another invoice: says nothing about this one.
        if ((string) ($hook['slug'] ?? '') !== $slug) {
            return new PaymentResult('pending', raw: $hook);
        }

        $base = $hook['base_amount'] ?? null;
        $paid = $hook['amount'] ?? null;
        if (! is_numeric($base) || ! is_numeric($paid) || (int) $base !== (int) $payment->amount || (int) $paid < (int) $base) {
            $this->holdForSupport($payment, 'variza', 'مبلغ پرداخت‌شده با مبلغ سفارش جور نیست', [
                'expected' => (int) $payment->amount,
                'base_amount' => is_numeric($base) ? (int) $base : null,
                'paid_amount' => is_numeric($paid) ? (int) $paid : null,
            ]);

            return new PaymentResult('pending', raw: ['held_for_support' => true] + $hook);
        }

        return new PaymentResult('confirmed', $slug, (int) $payment->amount, $hook);
    }

    /**
     * `sha256=` + hex HMAC-SHA256 of the RAW body — the only form Variza documents. Public so a test can pin it.
     */
    public static function signatureFor(string $rawBody, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $rawBody, $secret);
    }

    /**
     * A validly SIGNED webhook for an invoice this shop does not have. Only the real Variza can sign it, so it is a
     * genuine payment we cannot place (a deleted payment row, a wrong shop address): finance is told, once a day per
     * invoice. An unsigned one is noise and says nothing.
     */
    public function noteUnknownInvoice(?Tenant $tenant, string $raw, string $signature, string $slug): void
    {
        [, $secret] = $this->credentials($tenant);
        if ($tenant === null || $secret === '' || ! self::validSignature($raw, $signature, $secret)) {
            return;
        }

        $this->alertFinanceOnce($tenant, 'unknown:'.$slug, 'واریزا پرداختی را اعلام کرد که فاکتورش در ربات پیدا نشد (شناسه '.Str::limit($slug, 40, '').')؛ لطفاً در پنل واریزا بررسی کنید.', 86400);
    }

    private function alertFinanceOnce(?Tenant $tenant, string $key, string $reason, int $seconds = 3600): void
    {
        if ($tenant === null || ! Cache::add('variza:alert:'.$tenant->id.':'.$key, 1, $seconds)) {
            return;
        }

        try {
            AdminNotifier::send($tenant, "⚠️ هشدار واریزا\n━━━━━━━━━━━━━━\n".$reason, stream: 'orders', scope: 'finance');
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function validSignature(string $raw, string $header, string $secret): bool
    {
        $header = strtolower(trim($header));

        return $header !== '' && $raw !== '' && hash_equals(strtolower(self::signatureFor($raw, $secret)), $header);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify(), which authenticates the webhook.
        return new PaymentResult('pending', raw: $payload);
    }

    /** @return array{0:string,1:string} api key, webhook secret — THIS SHOP'S, or nothing. */
    private function credentials(?Tenant $tenant): array
    {
        $config = $tenant?->payment_config['variza'] ?? [];

        return [trim((string) ($config['api_key'] ?? '')), trim((string) ($config['webhook_secret'] ?? ''))];
    }

    private function expiry(mixed $value): ?\DateTimeInterface
    {
        try {
            return is_string($value) && $value !== '' ? now()->parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * «Does this key work?» — asked WITHOUT creating anything: `POST /pay` with an empty body is refused
     * 422 (invalid fields) by a valid key and 401 by a bad one, per the documented errors.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        [$apiKey] = $this->credentials($tenant);
        if ($apiKey === '') {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'کلید API ثبت نشده.'];
        }

        try {
            $res = Http::withToken($apiKey)->acceptJson()->asJson()->timeout(10)->post(self::BASE.'/pay', []);
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'سرور به واریزا وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        return match (true) {
            $res->status() === 401 => ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'کلید API پذیرفته نشد.'],
            $res->status() === 422 || $res->successful() => ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'کلید API معتبر است و سرویس پاسخ می‌دهد.'],
            default => ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'پاسخ نامشخص از واریزا (کد '.$res->status().').'],
        };
    }
}
