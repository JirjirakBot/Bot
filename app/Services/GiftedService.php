<?php

namespace App\Services;

use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A whole VPN service the shop GIVES one customer — «a 50 GB, 45-day tunnel, on us».
 *
 * The same shape every other giveaway in the bot already uses (a raffle's plan prize, a referral
 * reward, a wheel config): a ZERO-TOMAN, ALREADY-PAID `new` order that names its node, handed to
 * ProvisionAccountJob. From there it is built, delivered to the customer by the bot's normal
 * delivery, retried and alerted like any order. It deliberately does NOT go through
 * OrderService::markPaid(): that path is for money that arrived (reseller wholesale, referral and
 * cashback payouts, discount usage) and none of it has anything to act on in a free service.
 *
 * `meta.admin_gift` is what tells the provisioner the node is the shop's own choice (so «نمایش در
 * فروشگاه» does not apply, as for every giveaway), lets `gift_gb` / `gift_days` replace the plan's
 * volume and duration, and keeps the order out of the progress bar.
 *
 * ── Once ───────────────────────────────────────────────────────────────────────────────────
 *
 * `$claim` identifies ONE decision to give (the admin wizard's per-conversation nonce). The customer row is locked, an order already carrying the claim is returned instead of a
 * second one, and the per-day ceiling is counted under the same lock — so a replayed call, two
 * racing calls and a retried job all end in one service. The job itself is unique per order.
 */
final class GiftedService
{
    /** The most services one customer may be handed by hand in a day — a stray double-tap or a typo cannot empty the stock. */
    public const PER_CUSTOMER_PER_DAY = 3;

    /** Meta marker of the origin («🎈 هدیهٔ سرویس» in the admin bot), so the ceiling counts only these. */
    public const VIA_BOT = 'bot';

    /** Gifts this customer was handed by hand in the last 24 hours — what the ceiling counts. */
    public static function givenToday(Tenant $tenant, BotUser $customer, string $via = self::VIA_BOT): int
    {
        return Order::where('tenant_id', $tenant->id)->where('bot_user_id', $customer->id)
            ->where('meta->gift_via', $via)->where('created_at', '>=', now()->subDay())->count();
    }

    /**
     * @param  array{gb?: float|null, days?: int|null, note?: string|null, claim: string, via?: string, actor?: int|null}  $options
     * @return array{order: Order, created: bool}
     *
     * @throws InvalidArgumentException when the day's ceiling is reached
     */
    public static function issue(Tenant $tenant, BotUser $customer, Plan $plan, Location $location, array $options): array
    {
        $via = (string) ($options['via'] ?? self::VIA_BOT);

        $result = DB::transaction(function () use ($tenant, $customer, $plan, $location, $options, $via): array {
            // The customer row is the lock: the claim lookup and the day's count below are read-then-write.
            BotUser::acrossTenants()->where('tenant_id', $tenant->id)->whereKey($customer->id)->lockForUpdate()->first();

            $existing = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $customer->id)
                ->where('meta->gift_claim_key', $options['claim'])->first();
            if ($existing) {
                return ['order' => $existing, 'created' => false];
            }

            $today = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $customer->id)
                ->where('meta->gift_via', $via)->where('created_at', '>=', now()->subDay())->count();
            if ($today >= self::PER_CUSTOMER_PER_DAY) {
                throw new InvalidArgumentException('This customer has already been given '.self::PER_CUSTOMER_PER_DAY.' services in the last 24 hours.');
            }

            $meta = [
                'admin_gift' => true,
                'gift_via' => $via,
                'gift_claim_key' => $options['claim'],
                // The node is NAMED: the provisioner relaxes the shop-visibility rule only for the
                // node an order carries.
                'location_id' => $location->id,
            ];
            if (! empty($options['actor'])) {
                $meta['gift_by'] = (int) $options['actor'];
            }
            if (($options['gb'] ?? null) !== null) {
                $meta['gift_gb'] = round((float) $options['gb'], 3);
            }
            if (($options['days'] ?? null) !== null) {
                $meta['gift_days'] = (int) $options['days'];
            }
            if (($note = trim((string) ($options['note'] ?? ''))) !== '') {
                $meta['gift_note'] = $note;
            }

            $order = Order::create([
                'tenant_id' => $tenant->id,
                'bot_user_id' => $customer->id,
                'plan_id' => $plan->id,
                'type' => 'new',
                'status' => 'paid',
                'amount' => 0,
                'currency' => $tenant->currency ?? 'IRT',
                'meta' => $meta,
            ]);

            return ['order' => $order, 'created' => true];
        });

        if ($result['created']) {
            ProvisionAccountJob::dispatch($result['order']->id)->afterCommit();
        }

        return $result;
    }
}
