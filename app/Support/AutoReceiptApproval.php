<?php

namespace App\Support;

use App\Accounting\Money;
use App\Models\BotUser;
use App\Models\Payment;
use App\Models\Tenant;
use Carbon\Carbon;

/**
 * «⏱ تأیید خودکار رسید با تأخیر» — a card-to-card receipt that nobody has decided on after the shop's delay is approved by
 * the bot itself (the capability Mirza's bot calls auto-confirm). A seller who cannot watch the queue all day no longer
 * keeps customers waiting, and every receipt still gets the delay in which an admin can approve or reject it first.
 *
 * It is a convenience for the SELLER'S OWN risk appetite, so it ships OFF and is hedged:
 *
 *   · only the card rail. A manual-crypto proof is a typed hash nobody (bot included) can read from a chain, so letting
 *     the clock approve it would sell for any 20 characters; the owner reviews those by hand.
 *   · only a receipt the reviewers were actually shown (`receipt_delivered_at`) — never one that could not be decided.
 *   · only a receipt that is still unique: its image must not stand for another confirmed payment or another open order
 *     (ReceiptReuse::holder).
 *   · optional «max amount» (0 = none) and «customer already has N approved payments» (0 = none).
 *   · never a customer with a fraud strike or a ban.
 *
 * The clock is the moment the customer FILED the receipt (`payload.receipt_at`). A replaced photo files again, so the delay
 * starts over — the thing approved is always the thing that waited out the whole delay.
 *
 * Settings: `branding['auto_receipt'] = {delay, max_amount, min_prior}`; the on/off is the `auto_receipt_approve` switch.
 */
final class AutoReceiptApproval
{
    public const SWITCH = 'auto_receipt_approve';

    public const KEY = 'auto_receipt';

    /** The source recorded on `payload.approved_via`, so reports can tell a clock from a person (a person's tap is `manual`). */
    public const SOURCE = 'auto_delay';

    public const RAIL = 'card';

    public const DEFAULT_DELAY = 15;

    public const MIN_DELAY = 1;

    /** A day: past that the customer has long since gone and the order is better reviewed by a person. */
    public const MAX_DELAY = 1440;

    public static function enabled(Tenant $tenant): bool
    {
        return Switches::enabled($tenant, self::SWITCH);
    }

    /** @return array{delay:int, max_amount:int, min_prior:int} */
    public static function settings(Tenant $tenant): array
    {
        $row = $tenant->branding[self::KEY] ?? [];
        $row = is_array($row) ? $row : [];
        $delay = (int) ($row['delay'] ?? self::DEFAULT_DELAY);

        return [
            'delay' => max(self::MIN_DELAY, min(self::MAX_DELAY, $delay)),
            'max_amount' => max(0, (int) ($row['max_amount'] ?? 0)),
            'min_prior' => max(0, min(1000, (int) ($row['min_prior'] ?? 0))),
        ];
    }

    public static function set(Tenant $tenant, string $field, int $value): void
    {
        if (! in_array($field, ['delay', 'max_amount', 'min_prior'], true)) {
            return;
        }
        $branding = $tenant->branding ?? [];
        $row = is_array($branding[self::KEY] ?? null) ? $branding[self::KEY] : [];
        $row[$field] = $value;
        $branding[self::KEY] = $row;
        $tenant->update(['branding' => $branding]);
    }

    /** When this receipt becomes approvable, or null when no filing time was ever recorded. */
    public static function dueAt(Payment $payment, Tenant $tenant): ?Carbon
    {
        return $payment->submittedAt()?->copy()->addMinutes(self::settings($tenant)['delay']);
    }

    /**
     * Why the clock must NOT approve this payment right now — a short code, or null when nothing stands in the way. Pure
     * reads, so it can be asked again under the row lock, which is what makes a replaced receipt or a late rejection safe.
     */
    public static function blocker(Payment $payment, ?Tenant $tenant = null): ?string
    {
        $tenant ??= $payment->tenant;
        if (! $tenant || ! self::enabled($tenant)) {
            return 'off';
        }
        if ($payment->rail !== self::RAIL || $payment->status !== 'pending') {
            return 'state';
        }
        if (trim((string) $payment->receipt_path) === '' || ! $payment->receipt_hash || ! $payment->receipt_delivered_at) {
            return 'no_receipt';
        }
        $due = self::dueAt($payment, $tenant);
        if ($due === null) {
            return 'untimed';
        }
        if (isset($payment->payload['held_for_support']) || isset($payment->payload['auto_receipt_skip'])) {
            return 'held';
        }
        if (ReceiptReuse::holder((int) $payment->tenant_id, $payment->receipt_hash, (int) $payment->id) !== null) {
            return 'reused';
        }

        $order = $payment->order;
        if (! $order || $order->status !== 'pending') {
            return 'order';
        }
        // Raising a reseller's credit line hands over something that cannot be taken back: a person decides that.
        if ((int) ($order->meta['reseller_credit'] ?? 0) > 0) {
            return 'reseller_credit';
        }

        $settings = self::settings($tenant);
        if ($settings['max_amount'] > 0 && (int) $payment->amount > $settings['max_amount']) {
            return 'amount';
        }

        $buyer = $order->botUser;
        if (! $buyer instanceof BotUser || $buyer->is_banned || (int) ($buyer->meta['receipt_fraud_strikes'] ?? 0) > 0) {
            return 'customer';
        }
        if ($settings['min_prior'] > 0 && self::priorApproved($buyer, (int) $payment->id) < $settings['min_prior']) {
            return 'new_customer';
        }

        // Last, so a receipt that will NEVER be auto-approved says so on its card instead of promising a countdown.
        return $due->isFuture() ? 'early' : null;
    }

    /** Confirmed payments this customer already has, on outside rails, other than the one being judged. */
    public static function priorApproved(BotUser $buyer, int $exceptPaymentId): int
    {
        return Payment::query()
            ->where('tenant_id', $buyer->tenant_id)
            ->where('status', 'confirmed')
            ->whereKeyNot($exceptPaymentId)
            ->whereIn('rail', Money::EXTERNAL_RAILS)
            ->whereHas('order', fn ($q) => $q->where('bot_user_id', $buyer->id))
            ->count();
    }

    /** «⏱ …» for the review card, or null when this receipt is not on the clock. */
    public static function cardLine(Payment $payment): ?string
    {
        $tenant = $payment->tenant;
        if (! $tenant || ! self::enabled($tenant) || $payment->status !== 'pending' || $payment->rail !== self::RAIL) {
            return null;
        }
        $due = self::dueAt($payment, $tenant);
        if ($due === null) {
            return null;
        }
        // Not on the clock at all (a duplicate, a big amount, a new customer…): say so instead of promising.
        $why = self::blocker($payment, $tenant);
        if (! in_array($why, [null, 'early', 'no_receipt'], true)) {
            return '⏱ تأیید خودکار برای این رسید انجام نمی‌شود؛ دستی بررسی کنید.';
        }
        $minutes = max(0, (int) ceil(now()->diffInSeconds($due, false) / 60));

        return $minutes > 0
            ? '⏱ تأیید خودکار در '.Num::persian((string) $minutes).' دقیقه ('.Jalali::dateTime($due).') — تا آن موقع تأیید یا رد شما مقدم است.'
            : '⏱ در نوبت تأیید خودکار؛ همین حالا تأیید یا رد کنید.';
    }
}
