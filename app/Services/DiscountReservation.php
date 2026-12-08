<?php

namespace App\Services;

use App\Models\DiscountCode;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * A discount slot is RESERVED the moment the buyer applies the code to an order
 * (BotHandlers::applyDiscount inserts the redemption row and bumps `used_count`) — not when they
 * pay. That is what stops someone staging N orders against a one-use code and paying them all.
 *
 * The flip side is that a reservation must be handed back whenever the order can never be paid:
 * an admin rejecting the receipt, or the purge of a stale unpaid order. Without that, one rejected
 * receipt permanently burns the code — for that buyer AND against its global cap.
 *
 * Never call this for an order that was actually paid and KEPT; there the reservation is the
 * redemption. A full refund is the other case: the sale did not complete, so the slot goes back.
 */
final class DiscountReservation
{
    /** Release every discount slot this order is holding. Returns the number of slots freed. */
    public static function release(Order $order): int
    {
        $rows = DB::table('discount_code_redemptions')
            ->where('order_id', $order->id)
            ->get(['id', 'discount_code_id']);

        $released = 0;
        foreach ($rows->groupBy('discount_code_id') as $codeId => $group) {
            $ids = $group->pluck('id')->all();
            $freed = DB::table('discount_code_redemptions')->whereIn('id', $ids)->delete();
            if ($freed <= 0) {
                continue;
            }
            // Clamp at zero: never let a double-release drive the counter negative.
            DiscountCode::whereKey($codeId)->where('used_count', '>=', $freed)->decrement('used_count', $freed);
            $released += $freed;
        }

        return $released;
    }
}
