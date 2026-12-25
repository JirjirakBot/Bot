<?php

namespace App\Payments\Providers\Concerns;

use App\Models\AuditLog;
use App\Models\Payment;
use App\Support\AdminNotifier;
use App\Support\HeldPayments;
use Illuminate\Support\Facades\DB;

/**
 * «Held for support»: a gateway says an invoice was paid, but not the invoice — or not the amount — we asked for.
 *
 * The gateway is real and the money may be real, so neither «confirm anyway» (credit an order for a sum nobody
 * agreed to) nor «ignore» (a customer who paid is told nothing) is right. The payment stays PENDING — nothing is
 * credited — with a `held_for_support` record on its payload and ONE alert to the shop's finance staff, who decide
 * by hand (approve it, refund it at the gateway, or reject it). The hold is claimed under a row lock so a webhook
 * retried five times alerts once.
 */
trait HoldsForSupport
{
    /**
     * @param  array<string, mixed>  $details  what we expected and what the gateway said — ids and amounts only
     * @return bool true when this call placed the hold (false: it was already held)
     */
    protected function holdForSupport(Payment $payment, string $rail, string $reason, array $details): bool
    {
        $placed = DB::transaction(function () use ($payment, $reason, $details): bool {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || isset($locked->payload['held_for_support'])) {
                return false;
            }
            $locked->update(['payload' => array_merge($locked->payload ?? [], ['held_for_support' => [
                'reason' => $reason,
                'details' => $details,
                'at' => now()->toIso8601String(),
            ]])]);

            return true;
        });

        if (! $placed) {
            return false;
        }

        AuditLog::record((int) $payment->tenant_id, 'payment.held_for_support', null, $payment, ['rail' => $rail, 'reason' => $reason] + $details);

        if ($tenant = $payment->tenant) {
            try {
                AdminNotifier::send($tenant, "⚠️ پرداخت نیازمند بررسی\n━━━━━━━━━━━━━━\n"
                    ."درگاه خبر پرداخت داده، اما با سفارش جور نیست؛ چیزی به مشتری تحویل داده نشد.\n"
                    .'🧾 پرداخت #'.$payment->id.' · درگاه '.$rail."\n"
                    .'📌 علت: '.$reason."\n\n"
                    .'وضعیت را در پنل درگاه ببینید و با دکمهٔ زیر تأیید یا رد کنید.', HeldPayments::keyboard($payment), stream: 'orders', scope: 'finance');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return true;
    }
}
