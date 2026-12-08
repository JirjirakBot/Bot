<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/**
 * Allocates the exact figure a card-to-card customer is asked to transfer.
 *
 * A bank statement line carries an amount, a time and a name — it does not carry an order number.
 * So the amount can be the thing that tells the reviewing admin which order a transfer belongs to:
 * the price plus a small offset, unique among everything the shop is currently waiting to be paid.
 * A deposit of exactly 250,347 then belongs to exactly one invoice.
 *
 * WHY THIS TAKES A LOCK. A collision does not fail safe — two live invoices sharing a payable amount
 * means one customer's deposit can be read as the OTHER customer's payment. Random-and-hope is the obvious implementation and
 * the wrong one: with a few hundred offsets and a busy shop, birthday-collisions arrive far sooner
 * than intuition suggests. MySQL has no partial unique index, so "unique among LIVE payments only"
 * cannot be expressed as a constraint — which leaves a serialised allocator as the honest way to
 * guarantee it.
 *
 * The offset is added, never subtracted: a customer must never be asked for less than the price.
 */
class PayableAmount
{
    /**
     * Offsets are whole Toman in a small band. Large enough that a busy shop does not exhaust it,
     * small enough that the customer sees a figure recognisably close to the price they agreed —
     * 250,347 reads as "the price, plus change", not as a different price.
     */
    private const MAX_OFFSET = 499;

    /**
     * How long an unpaid card invoice keeps its claim on an amount. Beyond this the offset is
     * recyclable: an abandoned invoice must not permanently consume one of a shop's slots.
     */
    private const CLAIM_HOURS = 24;

    /**
     * Assign this payment a payable amount that no other live payment in the tenant shares.
     *
     * Returns the amount to ask for. Falls back to the exact price when no free offset exists —
     * better a shop that keeps selling with one un-fingerprinted invoice (which simply gets
     * reviewed by hand) than a checkout that refuses to produce an invoice at all.
     */
    public function allocate(Payment $payment): int
    {
        $base = (int) $payment->amount;

        if ($payment->expected_amount) {
            return (int) $payment->expected_amount;   // already assigned; invoices are re-openable
        }

        return DB::transaction(function () use ($payment, $base): int {
            // Lock the tenant's live card payments for the duration, so two checkouts landing at
            // the same instant cannot both pick the same offset.
            $taken = Payment::where('tenant_id', $payment->tenant_id)
                ->where('rail', 'card')
                ->where('status', 'pending')
                ->where('created_at', '>=', now()->subHours(self::CLAIM_HOURS))
                ->whereNotNull('expected_amount')
                ->whereKeyNot($payment->id)
                ->lockForUpdate()
                ->pluck('expected_amount')
                ->map(fn ($a) => (int) $a)
                ->flip();

            // Scan from a random point in the band rather than from zero. Scanning upward from the
            // base hands out consecutive offsets, which lets any customer read the shop's order
            // volume off their own invoice — the third buyer of the day is asked for price + 2.
            // Starting at random and wrapping keeps the guarantee (first free slot wins) without
            // publishing the queue length.
            // Figures still asked for by OLDER open invoices. Recyclable, but a last resort: a card
            // invoice never expires, so a new invoice handed an abandoned one's figure would be
            // ambiguous for the reviewing admin.
            $stale = Payment::where('tenant_id', $payment->tenant_id)
                ->where('rail', 'card')
                ->where('status', 'pending')
                ->where('created_at', '<', now()->subHours(self::CLAIM_HOURS))
                ->whereNotNull('expected_amount')
                ->whereBetween('expected_amount', [$base, $base + self::MAX_OFFSET])
                ->pluck('expected_amount')
                ->map(fn ($a) => (int) $a)
                ->flip();

            // …and figures SETTLED in the same window: an invoice just confirmed is still a figure
            // the admin has seen on a receipt today. Last resort too.
            $settled = Payment::where('tenant_id', $payment->tenant_id)
                ->where('rail', 'card')
                ->where('status', '!=', 'pending')
                ->where('updated_at', '>=', now()->subHours(self::CLAIM_HOURS))
                ->whereNotNull('expected_amount')
                ->whereBetween('expected_amount', [$base, $base + self::MAX_OFFSET])
                ->pluck('expected_amount')
                ->map(fn ($a) => (int) $a)
                ->flip();
            $stale = $stale->union($settled);

            $amount = $base;
            $recyclable = null;
            $start = random_int(0, self::MAX_OFFSET);
            for ($i = 0; $i <= self::MAX_OFFSET; $i++) {
                $candidate = $base + (($start + $i) % (self::MAX_OFFSET + 1));
                if ($taken->has($candidate)) {
                    continue;
                }
                if ($stale->has($candidate)) {
                    $recyclable ??= $candidate;

                    continue;
                }
                $amount = $candidate;
                $recyclable = null;
                break;
            }
            $amount = $recyclable ?? $amount;

            $payment->update(['expected_amount' => $amount]);

            return $amount;
        });
    }
}
