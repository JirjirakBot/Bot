<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Providers\Concerns\HoldsForSupport;
use App\Support\PublicUrl;
use App\Support\Ui;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * CubePay (کیوب‌پی) — rail "cubepay", an Iranian card-to-card gateway driven by bank SMS. Our amounts are integer
 * TOMAN; CubePay's are RIAL (×10).
 *
 * ── API facts (public docs https://github.com/cubepy/cubepay-doc — docs/API-REFERENCE.md, read 2026-12-06; nothing
 * here ran against a live account) ──
 * Base https://cubevps.ir/smspay/api/, `Authorization: Bearer <token>` (given by @cubepy_bot after approval), 60
 * requests a minute. `POST create-payment.php` {amount (rial ≥ 1000), order_id, callback_url (public https),
 * redirect_after_payment, ttl_minutes, customer_user_id, description} answers {success, authority, payment_link,
 * pay_amount (rial, with a small random addition), pay_amount_toman, expires_at, card…}; reusing an `order_id` while
 * the earlier invoice is pending returns the same invoice. `POST verify-payment.php` {authority} answers
 * {success, order_id, amount, status "verified", match_confidence, match_flags} — and ONLY THE FIRST successful
 * call does: later ones are 409. 402 = still pending, 410 = expired/failed, 404 = unknown authority. The callback
 * (POST JSON {success, status "paid", authority, order_id, amount}; not retried; 10 s timeout) carries NO signature.
 *
 * ── Trust model ────────────────────────────────────────────────────────────────────────────
 * The callback is unsigned, so it is only a trigger: nothing in it is believed, and a body naming another
 * authority/order is ignored. The decision is our own authenticated `verify-payment.php` on our STORED authority,
 * whose answer must echo OUR order id and an amount equal to ours (rial) — or to the figure CubePay quoted us at
 * creation. Because that call is consumed by its first success, a verified-but-different answer (wrong order or
 * amount) is HELD FOR SUPPORT, not dropped: the gateway will not say it twice. A 409 for a payment we have not
 * recorded as paid means an earlier verify succeeded and its result was lost — also held for support, never
 * silently credited. The order is credited its own amount, never CubePay's quoted figure.
 */
class CubePayProvider implements PaymentProvider
{
    use HoldsForSupport;

    public const BASE = 'https://cubevps.ir/smspay/api';

    /** CubePay's floor is 1,000 rial. */
    public const MIN_AMOUNT = 100;

    public function rail(): string
    {
        return 'cubepay';
    }

    private function http(string $token)
    {
        return Http::withToken($token)->acceptJson()->asJson()->timeout(20);
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $token = $this->token($payment->tenant);
        if ($token === '') {
            throw new RuntimeException('CubePay is not configured for this shop.');
        }

        $amount = (int) $payment->amount;
        if ($amount < self::MIN_AMOUNT) {
            throw new RuntimeException('CubePay minimum is '.self::MIN_AMOUNT.' Toman.');
        }

        $callback = PublicUrl::paymentCallback('cubepay', $payment->id);
        if (! str_starts_with($callback, 'https://')) {
            throw new RuntimeException('CubePay needs a public https callback address.');
        }

        $body = [
            'amount' => $amount * 10,
            'order_id' => (string) $payment->id,
            'callback_url' => $callback,
            'redirect_after_payment' => false,
            'ttl_minutes' => 60,
            'description' => 'سفارش #'.$payment->order_id,
        ];
        if ($chatId = $payment->order?->botUser?->telegram_id) {
            $body['customer_user_id'] = (string) $chatId;
        }

        try {
            $response = $this->http($token)->post(self::BASE.'/create-payment.php', $body);
        } catch (Throwable $e) {
            throw new RuntimeException('CubePay request failed: '.Str::limit($e->getMessage(), 160));
        }

        $data = $response->json();
        $authority = is_array($data) ? trim((string) ($data['authority'] ?? '')) : '';
        $url = is_array($data) ? trim((string) ($data['payment_link'] ?? '')) : '';
        if (! $response->successful() || ($data['success'] ?? false) !== true || $authority === '' || $url === '') {
            throw new RuntimeException('CubePay request failed: HTTP '.$response->status().' '.Str::limit((string) (is_array($data) ? ($data['message'] ?? '') : ''), 200));
        }

        // The merchant's bank card is not ours to keep on every payment row, and nothing reads it.
        unset($data['card']);

        $payment->update([
            'external_ref' => $authority,
            'payload' => array_merge($payment->payload ?? [], ['cubepay' => $data]),
        ]);

        $notes = [];
        $exact = (int) ($data['pay_amount_toman'] ?? 0);
        if ($exact > 0 && $exact !== $amount) {
            $notes[] = Ui::field('💳', 'مبلغ دقیق قابل واریز', Ui::toman($exact));
        }

        return new InvoiceData(amount: $amount, payUrl: $url, expiresAt: $this->expiry($data['expires_at'] ?? null), raw: $data, notes: $notes);
    }

    public function verify(Payment $payment): PaymentResult
    {
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $authority = trim((string) $payment->external_ref);
        $token = $this->token($payment->tenant);
        if ($authority === '' || $token === '') {
            return new PaymentResult('pending');
        }

        // The callback body is a hint at best; one naming another authority or order is about something
        // else and is ignored without spending the one verify this invoice has.
        $hook = json_decode((string) request()->getContent(), true);
        if (is_array($hook) && $hook !== []) {
            if ((string) ($hook['authority'] ?? '') !== $authority || (string) ($hook['order_id'] ?? '') !== (string) $payment->id) {
                return new PaymentResult('pending', raw: $hook);
            }
        }

        // One verify at a time per invoice. CubePay answers success to the FIRST verify only, so two triggers
        // (callback + the recovery sweep, or a doubled callback) must take turns: the second then sees what the
        // first one recorded instead of a bare 409 it would mistake for a lost result.
        try {
            return Cache::lock('cubepay:verify:'.$payment->id, 30)->block(10, fn (): PaymentResult => $this->verifyOnce($payment, $authority, $token));
        } catch (LockTimeoutException) {
            return new PaymentResult('pending', raw: ['busy' => true]);
        }
    }

    private function verifyOnce(Payment $payment, string $authority, string $token): PaymentResult
    {
        // The first trigger may have settled it while this one waited for the lock.
        if (Payment::query()->whereKey($payment->id)->value('status') === 'confirmed') {
            return new PaymentResult('confirmed', $authority, (int) $payment->amount);
        }

        try {
            // Our STORED authority, never the one from the body.
            $res = $this->http($token)->timeout(15)->post(self::BASE.'/verify-payment.php', ['authority' => $authority]);
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $d = $res->json();
        $d = is_array($d) ? $d : [];

        switch (true) {
            case $res->status() === 402 || $res->status() === 404:
                return new PaymentResult('pending', raw: $d);
            case $res->status() === 410:
                return new PaymentResult('failed', raw: $d);
            case $res->status() === 409:
                // Verified once already. If that call's outcome was recorded we returned above; if not, its
                // result was lost and a person has to look.
                if (Payment::query()->whereKey($payment->id)->value('status') === 'confirmed') {
                    return new PaymentResult('confirmed', $authority, (int) $payment->amount, $d);
                }
                // Our own success a moment ago whose approve() has not committed yet: not lost, just in flight.
                // Nothing is held; if it really was lost, the recovery sweep asks again once the mark expires.
                if (Cache::has('cubepay:verified:'.$payment->id)) {
                    return new PaymentResult('pending', raw: ['in_flight' => true]);
                }
                $this->holdForSupport($payment, 'cubepay', 'پرداخت در کیوب‌پی تأیید شده بود اما در ربات ثبت نشد', ['authority_state' => 'already_verified']);

                return new PaymentResult('pending', raw: ['held_for_support' => true]);
            case ! $res->successful() || ($d['success'] ?? false) !== true:
                // 5xx / 429 / 401 / garbage: CubePay did not answer, as opposed to answering «no».
                return new PaymentResult('pending', raw: $res->serverError() || in_array($res->status(), [401, 403, 429], true) ? ['unreachable' => true] : $d);
        }

        $quoted = (int) round(((float) ($payment->payload['cubepay']['pay_amount'] ?? 0)));
        $rial = isset($d['amount']) && is_numeric($d['amount']) ? (int) $d['amount'] : null;
        $sameOrder = (string) ($d['order_id'] ?? '') === (string) $payment->id;
        $sameAmount = $rial !== null && ($rial === (int) $payment->amount * 10 || ($quoted > 0 && $rial === $quoted));

        if (($d['status'] ?? '') === 'verified' && $sameOrder && $sameAmount) {
            Cache::put('cubepay:verified:'.$payment->id, true, 120);

            return new PaymentResult('confirmed', $authority, (int) $payment->amount, $d);
        }

        // CubePay verified a payment, but not the one we asked about — and will not answer success again.
        $this->holdForSupport($payment, 'cubepay', 'پاسخ کیوب‌پی با سفارش یا مبلغ جور نیست', [
            'expected_rial' => (int) $payment->amount * 10,
            'answered_rial' => $rial,
            'order_matches' => $sameOrder,
        ]);

        return new PaymentResult('pending', raw: ['held_for_support' => true]);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify().
        return new PaymentResult('pending', raw: $payload);
    }

    private function token(?Tenant $tenant): string
    {
        return trim((string) ($tenant?->payment_config['cubepay']['api_token'] ?? ''));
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
     * «Does this token work?» — asked WITHOUT creating anything: `create-payment.php` with an empty body is refused
     * 422 (invalid amount / order id / callback) by a valid token and 401 by a bad one, per the documented errors.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        $token = $this->token($tenant);
        if ($token === '') {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'توکن ثبت نشده.'];
        }

        try {
            $res = $this->http($token)->timeout(10)->post(self::BASE.'/create-payment.php', []);
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'سرور به کیوب‌پی وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        return match (true) {
            $res->status() === 401 => ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'توکن پذیرفته نشد.'],
            $res->status() === 403 => ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'حساب هنوز تأیید نشده یا شارژ اولیه لازم است.'],
            $res->status() === 422 => ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'توکن معتبر است و سرویس پاسخ می‌دهد.'],
            default => ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'پاسخ نامشخص از کیوب‌پی (کد '.$res->status().').'],
        };
    }
}
