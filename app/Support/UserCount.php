<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;

/**
 * «👥 تعداد کاربر» chosen AT PURCHASE — how many devices may use the service at once.
 *
 * Until now the count was fixed by the product: a plan's `ip_limit`, or nothing at all on a custom
 * build (ProvisioningService passed null). A customer who wanted three phones on one service bought
 * it, then bought «خرید کاربر اضافه» on top — two payments for one decision. This lets the count be
 * part of the purchase itself:
 *
 *  · the custom build («سرویس دلخواه») gets a step for it, between the location and the invoice;
 *  · a plan purchase gets an optional chooser on its invoice, for the plans the seller opens it on
 *    (or every plan, shop-wide).
 *
 * Both are priced the same way «خرید کاربر اضافه» always has been — `branding['price_per_user']`
 * per user — counted above an included base: the plan's own `ip_limit`, or `base_users` from
 * CustomServiceLimits for a custom build. The range the customer may pick from is CustomServiceLimits'
 * `min_users`/`max_users`.
 *
 * ── Only where the panel enforces it ────────────────────────────────────────────────────────
 *
 * Selling «۳ کاربر» on a panel that ignores the cap sells nothing. Both entry points ask
 * Panel::supportsIpLimit() of the server the order will be built on, and offer nothing elsewhere.
 *
 * ── Renewal keeps the count, and does not charge it again ───────────────────────────────────
 *
 * The chosen count is written onto the account (`accounts.ip_limit`) and onto the panel at build
 * time. A renewal never touches either — exactly like a count raised later with «خرید کاربر اضافه»,
 * which has always been a one-off purchase that survives renewals. Charging the extra users again
 * on every renewal would make the two routes to the same count cost different amounts.
 *
 * ── Settings ────────────────────────────────────────────────────────────────────────────────
 *
 * `branding['user_count']` = ['custom' => bool, 'buy' => bool, 'plans' => [planId, …]], all off by
 * default: a shop that never opens the screen sells exactly what it sold before. Read off the OFFER
 * SOURCE, like the price list it belongs to — inside a reseller's sub-bot the parent's settings apply.
 *
 * ── After the purchase ──────────────────────────────────────────────────────────────────────
 *
 * «👥 کاربر اضافه» on a running service has its own switch, `after`: every service with a finite
 * count (the default, and what every shop did before the switch existed), only the services of the
 * plans and categories the seller picked, or nobody. sellsAfter() is the one place that decides; the
 * menu, the order builder and the mini app all ask it.
 */
final class UserCount
{
    public const KEY = 'user_count';

    /** «کاربر اضافه» after the purchase: on every service with a finite count. */
    public const AFTER_ALL = 'all';

    /** … only on services of the picked plans and categories. */
    public const AFTER_PICKED = 'picked';

    /** … on none. */
    public const AFTER_OFF = 'off';

    public const AFTER_MODES = [self::AFTER_ALL, self::AFTER_PICKED, self::AFTER_OFF];

    /** @return array{custom:bool,buy:bool,plans:list<int>,after:string,after_plans:list<int>,after_cats:list<int>} */
    public static function settings(Tenant $tenant): array
    {
        $raw = $tenant->branding[self::KEY] ?? [];
        $raw = is_array($raw) ? $raw : [];

        $ids = fn (string $key): array => array_values(array_unique(array_map('intval', array_filter((array) ($raw[$key] ?? []), 'is_numeric'))));
        $after = $raw['after'] ?? null;

        return [
            'custom' => (bool) ($raw['custom'] ?? false),
            'buy' => (bool) ($raw['buy'] ?? false),
            'plans' => $ids('plans'),
            'after' => in_array($after, [self::AFTER_PICKED, self::AFTER_OFF], true) ? $after : self::AFTER_ALL,
            'after_plans' => $ids('after_plans'),
            'after_cats' => $ids('after_cats'),
        ];
    }

    /** @param  array<string,mixed>  $changes */
    public static function save(Tenant $tenant, array $changes): void
    {
        $settings = array_merge(self::settings($tenant), array_intersect_key($changes, self::settings($tenant)));
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = $settings;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** Flip one plan in or out of the per-plan list. Returns whether it is now on. */
    public static function togglePlan(Tenant $tenant, int $planId): bool
    {
        $plans = self::settings($tenant)['plans'];
        $on = ! in_array($planId, $plans, true);
        $plans = $on ? [...$plans, $planId] : array_values(array_diff($plans, [$planId]));
        self::save($tenant, ['plans' => $plans]);

        return $on;
    }

    /** Is the chooser open on this plan — shop-wide, or for this plan in particular? */
    public static function openOnPlan(Tenant $source, int $planId): bool
    {
        $s = self::settings($source);

        return $s['buy'] || in_array($planId, $s['plans'], true);
    }

    /**
     * What one extra user costs (Toman), from the offer source — held to Panel::CUSTOM_PRICE_MAX so
     * twenty users × a mistyped price stays an int instead of a float the invoice cannot hold.
     */
    public static function perUser(Tenant $tenant): int
    {
        return min(Panel::CUSTOM_PRICE_MAX, max(0, (int) (OfferCode::source($tenant)->branding['price_per_user'] ?? 0)));
    }

    /** @return array{min:int,max:int,base:int} */
    public static function range(Tenant $tenant): array
    {
        $limits = CustomServiceLimits::forTenant(OfferCode::source($tenant));

        return ['min' => (int) $limits['min_users'], 'max' => (int) $limits['max_users'], 'base' => (int) $limits['base_users']];
    }

    // ── after the purchase ──────────────────────────────────────────────────────────────────

    /** Flip one plan or category (`after_plans` / `after_cats`) in or out. Returns whether it is now on. */
    public static function toggleAfter(Tenant $tenant, string $list, int $id): bool
    {
        $ids = self::settings($tenant)[$list];
        $on = ! in_array($id, $ids, true);
        self::save($tenant, [$list => $on ? [...$ids, $id] : array_values(array_diff($ids, [$id]))]);

        return $on;
    }

    /**
     * May this customer raise the count of this service now?
     *
     * Four conditions: the panel enforces a cap, the seller priced an extra user, the service has a
     * finite count (0/null is unlimited: adding users would turn it INTO a capped one), and the
     * seller's switch covers it.
     */
    public static function sellsAfter(Tenant $tenant, Account $account): bool
    {
        return (bool) $account->panel?->supportsIpLimit()
            && self::perUser($tenant) > 0
            && (int) ($account->ip_limit ?? 0) >= 1
            && self::afterOpenOn($tenant, $account);
    }

    /** The seller's switch alone: does it cover this service? */
    public static function afterOpenOn(Tenant $tenant, Account $account): bool
    {
        $source = OfferCode::source($tenant);
        $s = self::settings($source);
        if ($s['after'] !== self::AFTER_PICKED) {
            return $s['after'] === self::AFTER_ALL;
        }
        // A trial, a custom build and an imported service are on no plan, so no pick covers them.
        $plan = $s['after_plans'] === [] && $s['after_cats'] === [] ? null : $account->currentPlan();
        if ($plan === null) {
            return false;
        }

        return in_array((int) $plan->id, $s['after_plans'], true)
            || ($plan->category_id !== null && $s['after_cats'] !== []
                && array_intersect(CategoryTree::path((int) $plan->category_id, CategoryTree::parents((int) $source->id)), $s['after_cats']) !== []);
    }

    // ── the custom build ────────────────────────────────────────────────────────────────────

    /** Does the custom wizard ask for a count on this server? */
    public static function customStep(Tenant $tenant, ?Panel $panel): bool
    {
        return $panel !== null
            && $panel->supportsIpLimit()
            && self::settings(OfferCode::source($tenant))['custom'];
    }

    /** The extra-user part of a custom build's price, before any buyer discount. */
    public static function customCharge(Tenant $tenant, int $users): int
    {
        return max(0, $users - self::range($tenant)['base']) * self::perUser($tenant);
    }

    // ── a plan purchase ─────────────────────────────────────────────────────────────────────

    /**
     * The chooser for this pending plan order, or null when there is none to offer.
     *
     * Not on a pool product (no panel), a metered plan, a plan without a finite count (0/null is
     * «unlimited» on x-ui — offering «۳ کاربر» there would sell a restriction), and only on a server
     * that enforces the cap.
     *
     * @return array{base:int,max:int,per:int}|null
     */
    public static function planChoice(Tenant $tenant, Order $order): ?array
    {
        if ($order->status !== 'pending' || $order->type !== 'new' || ! $order->plan_id
            || ($order->meta['trial'] ?? false)) {
            return null;
        }
        $plan = $order->plan;
        if (! $plan instanceof Plan || $plan->is_manual || $plan->isMetered() || (int) ($plan->ip_limit ?? 0) < 1) {
            return null;
        }
        if (! self::openOnPlan(OfferCode::source($tenant), (int) $plan->id)) {
            return null;
        }
        $location = ($order->meta['location_id'] ?? null) ? Location::with('panel')->find($order->meta['location_id']) : null;
        if (! $location?->panel?->supportsIpLimit()) {
            return null;
        }

        $base = (int) $plan->ip_limit;
        $max = self::range($tenant)['max'];
        if ($max <= $base) {
            return null;
        }

        return ['base' => $base, 'max' => $max, 'per' => self::perUser($tenant)];
    }

    /** The count this order was bought with, or null when the product's own applies. */
    public static function chosen(Order $order): ?int
    {
        $n = (int) ($order->meta['ip_limit'] ?? 0);

        return $n > 0 ? $n : null;
    }

    /** The count, as a line on an invoice or a receipt. */
    public static function line(Order $order): ?string
    {
        $n = self::chosen($order);
        if ($n === null) {
            return null;
        }
        $extra = (int) ($order->meta['users_extra'] ?? 0);

        return Ui::field('👥', 'تعداد کاربر', Num::persian((string) $n).' کاربر'
            .($extra > 0 ? ' (شامل '.Num::persian((string) $extra).' کاربر اضافه)' : ''));
    }

    /**
     * The values a customer may tap, `$from`…`$to` inclusive, never more than the grid holds.
     *
     * @return list<int>
     */
    public static function choices(int $from, int $to): array
    {
        $to = min($to, $from + CustomServiceLimits::BOUNDS['max_users'][1] - 1);

        return $to < $from ? [] : range($from, $to);
    }
}
