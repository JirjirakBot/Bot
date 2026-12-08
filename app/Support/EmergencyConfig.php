<?php

namespace App\Support;

use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Emergency config (کانفیگ اضطراری): a small, short-lived free account handed to a customer whose
 * service has expired — so they can get online just long enough to renew (many users have no other
 * way to reach the panel/payment once their VPN lapses). Settings live in branding['emergency'].
 *
 * ── The server is chosen as a PANEL, not as an inbound ──────────────────────────────────────
 *
 * «اینم لطفا درست کن لوکیشن نباشه. پنل باشه.» The same correction the free test already had: a
 * seller decides which SERVER may hand out free accounts, because that is where the constraint
 * lives — a panel on a per-user licence cannot give them away at all, so shops keep a cheap panel
 * for exactly this. An inbound of a panel expresses nothing a seller was choosing between, and a
 * panel with four inbounds made the pinned one an arbitrary quarter of the answer.
 *
 * A location is still what gets provisioned, because that is what a panel account is created on —
 * the pin narrows the pool to one panel and any sellable location on it will do.
 */
final class EmergencyConfig
{
    /**
     * @return array{enabled:bool, gb:float, hours:int, panel_id:?int, cooldown_days:int, auto_on_expiry:bool}
     */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = $tenant->branding['emergency'] ?? [];

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'gb' => max(0.1, round((float) ($raw['gb'] ?? 0.5), 2)),
            'hours' => max(1, min(72, (int) ($raw['hours'] ?? 12))),
            'panel_id' => ! empty($raw['panel_id']) ? (int) $raw['panel_id'] : null,
            'cooldown_days' => max(0, min(90, (int) ($raw['cooldown_days'] ?? 7))),
            'auto_on_expiry' => (bool) ($raw['auto_on_expiry'] ?? true),
        ];
    }

    /**
     * The settings that GOVERN a customer of this bot — always the source (parent) tenant's, so a
     * reseller inherits its seller's emergency policy, exactly as ApplyGraceCommand does for grace.
     *
     * This must be the only thing gating or issuing a config. guardOwner() blocks a reseller from
     * ever opening the emergency admin screen, so a sub-tenant's own branding['emergency'] is
     * always absent: reading it made the button visible (visibility already checked the source)
     * but every tap return "disabled", and the auto-on-expiry cron never fired for their customers.
     */
    public static function policyFor(Tenant $tenant): array
    {
        return self::forTenant(OfferCode::source($tenant));
    }

    public static function save(Tenant $tenant, array $settings): void
    {
        $branding = $tenant->branding ?? [];
        $branding['emergency'] = array_merge(self::forTenant($tenant), $settings);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * The sentence for each outcome of issue(), in one place: the bot's two entry points (the service
     * card and the status page) and the mini app all say the same thing about the same refusal.
     */
    public static function message(string $status): string
    {
        return match ($status) {
            'ok' => '🆘 کانفیگ اضطراری در حال آماده‌سازی است؛ لینک به‌زودی ارسال می‌شود.',
            'cooldown' => 'شما اخیراً کانفیگ اضطراری دریافت کرده‌اید. لطفاً سرویس خود را تمدید کنید.',
            'unavailable' => 'در حال حاضر امکان ارائه کانفیگ اضطراری نیست.',
            default => 'کانفیگ اضطراری غیرفعال است.',
        };
    }

    /** Whether the user is still within the cooldown window since their last emergency config. */
    public static function inCooldown(BotUser $user, int $cooldownDays): bool
    {
        $last = $user->meta['emergency_last_at'] ?? null;

        return $cooldownDays > 0 && $last && Carbon::parse($last)->gt(now()->subDays($cooldownDays));
    }

    /**
     * Provision + deliver an emergency config for a customer. Returns a status string:
     * 'ok' | 'disabled' | 'cooldown' | 'unavailable'. Records the cooldown stamp on success.
     */
    public static function issue(Tenant $tenant, BotUser $user): string
    {
        // The POLICY comes from the source tenant (see policyFor); the ORDER still belongs to the
        // customer's own tenant, so a reseller keeps ownership of their customer's service.
        $settings = self::policyFor($tenant);
        if (! $settings['enabled']) {
            return 'disabled';
        }
        if (self::inCooldown($user, $settings['cooldown_days'])) {
            return 'cooldown';
        }

        // A sellable location on a healthy panel — on the PINNED panel when the seller named one.
        //
        // The fallback to any healthy panel is kept deliberately: this config exists for a customer
        // who cannot reach the payment page without it, and answering «unavailable» because the
        // pinned server is the one that is down would withhold it exactly when it is needed.
        //
        // ── «نمایش در فروشگاه» decides the FALLBACK pool, not the pin ──────────────────────
        //
        // It used to decide both, on the reasoning that a server taken out of the shop should not be
        // handing out free accounts either. That is right for a server nobody chose — it is what the
        // automatic pool below sweeps up — and backwards for the one the seller PINNED: shops keep a
        // cheap panel out of the catalogue precisely so that the free things come from it, which is
        // the same «the shop's own choice is not a sale» rule LocationSelector learned when a gift
        // could not be built on a hidden panel. A pin is an explicit instruction; the fallback is a
        // guess, and only the guess needs the guard.
        $source = OfferCode::source($tenant);
        $healthy = fn ($q) => $q->where('status', 'active')->withinSaleQuota();

        $pinned = $settings['panel_id']
            ? $source->locations()->where('sale_enabled', true)
                ->where('panel_id', $settings['panel_id'])
                ->whereHas('panel', $healthy)
                ->first()
            : null;

        $location = $pinned ?? $source->locations()->where('sale_enabled', true)
            ->whereHas('panel', fn ($q) => $healthy($q)->shopVisible())
            ->first();
        if (! $location) {
            return 'unavailable';
        }

        $order = Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'plan_id' => null,
            'type' => 'new',
            'status' => 'paid',
            'amount' => 0,
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => [
                'emergency' => true,
                'location_id' => $location->id,
                'emergency_gb' => $settings['gb'],
                'emergency_hours' => $settings['hours'],
            ],
        ]);
        $user->update(['meta' => array_merge($user->meta ?? [], ['emergency_last_at' => now()->toIso8601String()])]);
        ProvisionAccountJob::dispatch($order->id);

        return 'ok';
    }
}
