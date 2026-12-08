<?php

namespace App\Support;

use App\Models\Order;

/**
 * The line the bot writes into a panel account's own note field: «115027650 | hakimham | buy».
 *
 * The companion to ServiceUsername, and the other half of the same problem. The username makes a
 * panel row recognisable at a glance; this makes it explainable — who the customer is, how they got
 * the service, and which order it came from — to an admin who is looking at the PANEL rather than at
 * the bot. That happens constantly: a support message arrives about «my config», and the panel is
 * where the traffic, the expiry and the inbound actually are.
 *
 * Positional and pipe-separated because it is read by a person in a one-line form field, not parsed.
 * The first three fields are the ones asked for; the plan and the tracking code follow because they
 * are what turns «whose is this» into «which purchase was this», which is the next question — and the
 * tracking code is the string every other admin surface in the bot is searchable by.
 *
 * Every panel gets it in whatever field it has for the purpose: `note` on Marzban, PasarGuard and
 * Marzneshin, `comment` on 3x-ui and its x-ui fork, `desc` on S-UI. A pool-sold («manual») config has
 * no panel at all, so it has nowhere to put one.
 */
final class ServiceNote
{
    /** Panels store this in a small text column; there is no point sending an essay. */
    public const MAX_LENGTH = 200;

    public static function forOrder(Order $order): string
    {
        $user = $order->botUser;
        $handle = trim((string) ($user?->username ?? '')) ?: trim((string) ($user?->first_name ?? ''));

        $parts = [
            (string) ($user?->telegram_id ?? '-'),
            $handle !== '' ? $handle : '-',
            self::kind($order),
        ];

        if ($plan = trim((string) ($order->plan?->name ?? ''))) {
            $parts[] = $plan;
        }
        if ($tracking = trim((string) ($order->tracking_number ?? ''))) {
            $parts[] = $tracking;
        }

        // A pipe inside a value would read as another field, and a newline would truncate the note in
        // most panel forms — so both are folded away, and the whitespace they leave behind is collapsed
        // rather than left as a gap that looks like a missing value.
        $parts = array_map(
            fn (string $p) => trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[|\r\n\t]+/u', ' ', $p))),
            $parts,
        );

        return mb_substr(implode(' | ', $parts), 0, self::MAX_LENGTH);
    }

    /**
     * How this service came to exist, in one word.
     *
     * Ordered most-specific first: a free trial, an emergency config and a gift are all `type = new`
     * orders, so the type alone cannot tell them apart — and «did this person pay for it» is the whole
     * reason an admin reads this field.
     */
    private static function kind(Order $order): string
    {
        $meta = $order->meta ?? [];

        return match (true) {
            (bool) ($meta['trial'] ?? false) => 'trial',
            (bool) ($meta['emergency'] ?? false) => 'emergency',
            $order->type === 'migrate' => 'move',
            (bool) ($meta['bulk_gift'] ?? false), (bool) ($meta['admin_gift'] ?? false) => 'gift',
            (bool) ($meta['custom'] ?? false) => 'custom',
            $order->reseller_id !== null => 'reseller',
            $order->type === 'renew' => 'renew',
            default => 'buy',
        };
    }
}
