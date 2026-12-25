<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Exceptions\InvoiceRefused;
use App\Support\OfflineCrypto;
use RuntimeException;

/**
 * «💎 ارز دیجیتال (واریز دستی)» — rail "offlinecrypto". The invoice shows one of the shop's own wallets (the customer picked
 * it: its id rides on `payload['oc_wallet']`), the exact coin amount at the rate in force NOW, and a memo when the wallet
 * has one. Nothing is read from a chain and nothing external is called: the customer submits a hash and/or a screenshot
 * (OfflineCryptoScreen) and an admin approves it from the ordinary review queue.
 *
 * Everything the reviewer needs is SNAPSHOTTED on the payment (`oc_*`), so editing or deleting the wallet afterwards cannot
 * change what an already-issued invoice said — the rate is frozen with it.
 */
class OfflineCryptoProvider implements PaymentProvider
{
    /** How long the invoice's figure stands: enough for an exchange withdrawal, not for the rate to walk away. */
    public const VALID_HOURS = 3;

    public function rail(): string
    {
        return OfflineCrypto::RAIL;
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $tenant = $payment->tenant;
        $wallet = OfflineCrypto::find($tenant, (int) ($payment->payload['oc_wallet'] ?? 0));

        // Refused rather than guessed: no wallet, a paused one, or no rate means no number to ask a customer for.
        if ($wallet === null || ! $wallet['active']) {
            throw new RuntimeException('offlinecrypto: the wallet is gone or switched off');
        }
        $rate = OfflineCrypto::rateFor($wallet);
        if ($rate <= 0) {
            throw new RuntimeException('offlinecrypto: no rate for '.$wallet['coin']);
        }

        if (OfflineCrypto::tooSmall((int) $payment->amount, $rate, $wallet['coin'])) {
            // Mirza's «amount too small»: the customer is told to pick another coin or rail, not to «try later».
            throw InvoiceRefused::belowMinimum('offlinecrypto', $wallet['coin'].' amount too small');
        }

        $amount = OfflineCrypto::amount((int) $payment->amount, $rate, $wallet['coin']);

        $payment->update(['payload' => array_merge($payment->fresh()?->payload ?? $payment->payload ?? [], [
            'oc_wallet' => $wallet['id'],
            'oc_coin' => $wallet['coin'],
            'oc_network' => $wallet['network'],
            'oc_address' => $wallet['address'],
            'oc_memo' => $wallet['memo'],
            'oc_amount' => $amount,
            'oc_rate' => $rate,
        ])]);
        $payment->recordForeignPrice((float) $amount, $wallet['coin'], $rate);

        $lines = [
            '💎 پرداخت با ارز دیجیتال — واریز دستی',
            '━━━━━━━━━━━━━━',
            '🪙 ارز: <b>'.e(OfflineCrypto::coinName($wallet['coin'])).'</b>',
        ];
        if ($wallet['network'] !== '') {
            $lines[] = '🌐 شبکه: <b>'.e($wallet['network']).'</b>';
        }
        $lines[] = '💰 مبلغ: <code>'.e($amount).'</code> '.e($wallet['coin']);
        $lines[] = '🏦 آدرس کیف پول:';
        $lines[] = '<code>'.e($wallet['address']).'</code>';
        if ($wallet['memo'] !== '') {
            $lines[] = '📝 ممو / تگ (حتماً وارد کنید): <code>'.e($wallet['memo']).'</code>';
        }
        $lines[] = '⏳ این مبلغ تا '.self::VALID_HOURS.' ساعت معتبر است؛ بعد از آن فاکتور تازه بگیرید.';
        $lines[] = '';
        $lines[] = '⚠️ فقط روی شبکهٔ '.($wallet['network'] !== '' ? e($wallet['network']) : 'همین ارز').' بفرستید؛ انتقال روی شبکهٔ دیگر از دست می‌رود. کارمزد شبکه با شماست.';
        $lines[] = '📨 پس از واریز، هش تراکنش یا عکس رسید را با دکمهٔ زیر بفرستید؛ بعد از بررسی تأیید می‌شود.';

        $copies = ['🏦 کپی آدرس کیف پول' => $wallet['address']];
        if ($wallet['memo'] !== '') {
            $copies['📝 کپی ممو'] = $wallet['memo'];
        }

        return new InvoiceData(
            amount: (int) $payment->amount,
            currency: $payment->currency,
            address: $wallet['address'],
            instructions: implode("\n", $lines),
            copyValue: $amount,
            copyLabel: '📋 کپی مبلغ: '.$amount.' '.$wallet['coin'],
            copies: $copies,
        );
    }

    public function verify(Payment $payment): PaymentResult
    {
        // Confirmed out-of-band, once a reviewer approves the proof the customer filed.
        return new PaymentResult(status: $payment->status);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        return new PaymentResult(status: 'pending');
    }
}
