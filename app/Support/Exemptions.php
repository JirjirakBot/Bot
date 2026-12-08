<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Tenant;

/**
 * «معافیت» — who may take something from THIS shop without paying for it, and what.
 *
 * Five kinds, each about the exempt person's OWN purchase as the buyer, never about their customers:
 *
 *   purchase  a new VPN service — the catalogue or a custom build
 *   digital   a misc/digital product (`is_manual`: pool, seller- or supplier-fulfilled, per-unit)
 *   renew     a manual renewal (auto-renew keeps charging the wallet — see ExemptCheckout)
 *   upgrade   more gigabytes / days / users on an existing service, or a paid location change
 *   trial     the free test's per-person caps: count, one-per-server and the reset window
 *
 * ── Who holds them ──────────────────────────────────────────────────────────────────────────
 *
 * An ADMIN of a seller's shop holds all five by default — they run the shop, and making the owner
 * pay their own card to test their own catalogue was the complaint. A saved setting overrides the
 * default, entry by entry, in `branding.admin_exemptions[telegram id]` beside `admin_scopes`: the
 * same blob, the same person, the same screen. «No entry» is «everything», exactly as for scopes.
 *
 * A RESELLER holds none by default. The parent shop turns kinds on in `resellers.exemptions`, and they
 * apply wherever that reseller buys against the parent: in the parent's own bot (their BotUser there
 * carries the Reseller row), and in their own white-label bot — its admins buying there are buying on
 * the reseller's account, since every sale in that bot bills the reseller's credit line.
 *
 * Which is why an admin of a RESELLER's bot never gets the admin default. Their shop's stock is the
 * parent's, and «admins are free» there would let a reseller hand themselves the parent's catalogue
 * for nothing. In a reseller's bot the reseller row decides, and only the parent can change it.
 */
final class Exemptions
{
    public const PURCHASE = 'purchase';

    public const DIGITAL = 'digital';

    public const RENEW = 'renew';

    public const UPGRADE = 'upgrade';

    public const TRIAL = 'trial';

    /** Every kind, in the order the panel lists them, with its label. */
    public const KINDS = [
        self::PURCHASE => 'معافیت از پرداخت خرید',
        self::DIGITAL => 'معافیت از پرداخت سرویس‌های آماده',
        self::RENEW => 'معافیت از پرداخت تمدید',
        self::UPGRADE => 'معافیت از پرداخت ارتقاء',
        self::TRIAL => 'معافیت از محدودیت تست',
    ];

    public const ROLE_ADMIN = 'admin';

    public const ROLE_RESELLER = 'reseller';

    /**
     * Only these known kinds, deduplicated, in panel order — stored data is never trusted to be.
     *
     * @return list<string>
     */
    public static function normalise(mixed $flags): array
    {
        $flags = is_array($flags) ? $flags : [];

        return array_values(array_filter(array_keys(self::KINDS), fn (string $kind) => in_array($kind, $flags, true)));
    }

    // ── admins ──────────────────────────────────────────────────────────

    /** @return list<string> the kinds this admin is exempt from — all of them unless saved otherwise */
    public static function forAdmin(Tenant $tenant, int $telegramId): array
    {
        $stored = $tenant->branding['admin_exemptions'][(string) $telegramId] ?? null;

        return is_array($stored) ? self::normalise($stored) : array_keys(self::KINDS);
    }

    /** Has somebody saved this admin's exemptions, or are they on the default? */
    public static function adminCustomised(Tenant $tenant, int $telegramId): bool
    {
        return is_array($tenant->branding['admin_exemptions'][(string) $telegramId] ?? null);
    }

    /** @param list<string> $flags */
    public static function saveAdmin(Tenant $tenant, int $telegramId, array $flags): void
    {
        $branding = $tenant->branding ?? [];
        $all = is_array($branding['admin_exemptions'] ?? null) ? $branding['admin_exemptions'] : [];
        $all[(string) $telegramId] = self::normalise($flags);
        $branding['admin_exemptions'] = $all;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** Back to the default (everything), by forgetting the saved entry. */
    public static function resetAdmin(Tenant $tenant, int $telegramId): void
    {
        $branding = $tenant->branding ?? [];
        if (is_array($branding['admin_exemptions'] ?? null)) {
            unset($branding['admin_exemptions'][(string) $telegramId]);
        }
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    // ── resellers ───────────────────────────────────────────────────────

    /** @return list<string> */
    public static function forReseller(Reseller $reseller): array
    {
        return self::normalise($reseller->exemptions ?? []);
    }

    /** @param list<string> $flags */
    public static function saveReseller(Reseller $reseller, array $flags): void
    {
        $flags = self::normalise($flags);
        $reseller->forceFill(['exemptions' => $flags === [] ? null : $flags])->save();
    }

    // ── the question every checkout asks ────────────────────────────────

    /**
     * In what capacity — if any — this buyer is exempt in this bot, and from which kinds.
     *
     * @return array{role:string, flags:list<string>, reseller:?Reseller}|null
     */
    public static function holder(Tenant $tenant, ?BotUser $buyer): ?array
    {
        if ($buyer === null || (int) $buyer->tenant_id !== (int) $tenant->id || $buyer->is_banned) {
            return null;
        }
        $telegramId = (int) $buyer->telegram_id;
        $isAdmin = app(Guards::class)->isAdmin($tenant, $telegramId);

        if ($tenant->type === 'reseller') {
            // The reseller's own bot: its admins act for the reseller, and the parent decides.
            if (! $isAdmin) {
                return null;
            }
            $reseller = Reseller::owning($tenant);
            if (! $reseller?->isTrading()) {
                return null;
            }

            return ['role' => self::ROLE_RESELLER, 'flags' => self::forReseller($reseller), 'reseller' => $reseller];
        }

        if ($isAdmin) {
            return ['role' => self::ROLE_ADMIN, 'flags' => self::forAdmin($tenant, $telegramId), 'reseller' => null];
        }

        $reseller = $buyer->activeReseller();
        if ($reseller && (int) $reseller->parent_tenant_id === (int) $tenant->id) {
            return ['role' => self::ROLE_RESELLER, 'flags' => self::forReseller($reseller), 'reseller' => $reseller];
        }

        return null;
    }

    /**
     * The holder, when this buyer is exempt from THIS kind right now.
     *
     * @return array{role:string, flags:list<string>, reseller:?Reseller}|null
     */
    public static function allows(Tenant $tenant, ?BotUser $buyer, string $kind): ?array
    {
        $holder = self::holder($tenant, $buyer);

        return $holder !== null && in_array($kind, $holder['flags'], true) ? $holder : null;
    }

    /**
     * Which kind of purchase this order is, or null when it is not one an exemption can cover.
     *
     * A wallet top-up is money going INTO a balance, and a trial is already free — neither is ever
     * exempt. Nor is anything the system mints as already paid (it never reaches an invoice).
     */
    public static function kindOf(Order $order): ?string
    {
        $meta = $order->meta ?? [];
        if (($meta['wallet_topup'] ?? false) || ($meta['trial'] ?? false)) {
            return null;
        }
        // A «🧑‍💼 پنل نمایندگی» seat is none of the five: a reseller granted «purchase» for VPN
        // services was handed free dashboard logins on the shop's panel through it, renewals included.
        if (is_array($meta['panel_seat'] ?? null)) {
            return null;
        }

        return match ((string) $order->type) {
            'new' => $order->plan_id && $order->plan?->is_manual ? self::DIGITAL : self::PURCHASE,
            'renew' => self::RENEW,
            'topup' => (($meta['add_gb'] ?? false) || ($meta['add_days'] ?? false) || ($meta['add_users'] ?? false))
                ? self::UPGRADE
                : null,
            'migrate' => self::UPGRADE,
            default => null,
        };
    }

    /**
     * The exemption that covers this pending order for this buyer, with its kind — or null.
     *
     * @return array{role:string, flags:list<string>, reseller:?Reseller, kind:string}|null
     */
    public static function forOrder(Tenant $tenant, Order $order, ?BotUser $buyer): ?array
    {
        if ($order->status !== 'pending' || (int) $order->tenant_id !== (int) $tenant->id
            || $buyer === null || (int) $order->bot_user_id !== (int) $buyer->id) {
            return null;
        }
        $kind = self::kindOf($order);
        if ($kind === null) {
            return null;
        }
        $holder = self::allows($tenant, $buyer, $kind);

        return $holder === null ? null : $holder + ['kind' => $kind];
    }

    /** «🛡 ادمین» / «🤝 نماینده» — for the audit list. */
    public static function roleLabel(string $role): string
    {
        return $role === self::ROLE_RESELLER ? '🤝 نماینده' : '🛡 ادمین';
    }

    /** The short name of a kind, for lists: «خرید», «تمدید», … */
    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::PURCHASE => 'خرید',
            self::DIGITAL => 'سرویس‌های آماده',
            self::RENEW => 'تمدید',
            self::UPGRADE => 'ارتقاء',
            self::TRIAL => 'تست',
            default => $kind,
        };
    }
}
