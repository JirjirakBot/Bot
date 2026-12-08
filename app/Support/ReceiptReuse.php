<?php

namespace App\Support;

use App\Models\Payment;

/**
 * Which payment a receipt image already stands for.
 *
 * The same transfer screenshot must not be filed twice: not on a second open order of the same
 * customer, and not on another customer's order once a payment it proves was confirmed. A photo
 * already waiting for review on another open order is not filed a second time either.
 */
final class ReceiptReuse
{
    /**
     * How long after a confirmation the customer's own re-sent photo is answered «already paid»
     * instead of being treated as a re-use.
     */
    public const LATE_MINUTES = 360;

    /**
     * Another payment this exact image already stands for, or null.
     *
     * A confirmed payment always counts. A pending one counts only while its order is still open —
     * a receipt that sits on an order the customer has since cancelled may move to the new one.
     */
    public static function holder(int $tenantId, ?string $hash, int $exceptPaymentId): ?Payment
    {
        if (! $hash) {
            return null;
        }

        return Payment::where('tenant_id', $tenantId)
            ->where('receipt_hash', $hash)
            ->whereKeyNot($exceptPaymentId)
            ->where(fn ($q) => $q->where('status', 'confirmed')
                ->orWhere(fn ($p) => $p->where('status', 'pending')
                    ->whereHas('order', fn ($o) => $o->where('status', 'pending'))))
            ->orderByRaw("CASE WHEN status = 'confirmed' THEN 0 ELSE 1 END")
            ->latest('id')
            ->first();
    }
}
