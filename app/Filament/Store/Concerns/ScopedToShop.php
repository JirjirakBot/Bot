<?php

namespace App\Filament\Store\Concerns;

use App\Bot\Kernel\Guards;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every row this panel shows belongs to the shop that is logged in — enforced once, here.
 *
 * The reason `/store` is its own panel rather than a role inside `/admin`. Adding a tenant clause to
 * each of thirty admin resources means thirty places to forget it, and forgetting it once is one
 * shop reading another's customers, receipts and panel tokens. A resource in this panel gets the
 * clause by using this trait, and StorePanelIsolationTest asserts that every one of them does — so
 * the failure mode is a red test rather than a silent leak.
 *
 * ── Why the fallback is zero and not «everything» ───────────────────────────────────────────
 *
 * `shopKey()` answers 0 when there is no authenticated shop admin — a console route reached without a
 * session, a queued job, a test that forgot to log in. Zero matches no tenant, so the pathological
 * case is an empty screen. The other default — no clause at all — would make the same mistake return
 * the whole install, and it would look like it was working.
 */
trait ScopedToShop
{
    /** The signed-in shop admin, or null when nobody is. */
    protected static function shopAdmin(): ?TenantAdmin
    {
        $user = Filament::auth()->user();

        return $user instanceof TenantAdmin ? $user : null;
    }

    /** The shop being administered, or null. */
    protected static function shop(): ?Tenant
    {
        return self::shopAdmin()?->tenant;
    }

    /**
     * Its id, or 0 — which matches nothing rather than everything.
     *
     * Public because the create pages stamp it onto new rows: `tenant_id` is never a form field in
     * this panel, since a dropdown of shops is a way to write into somebody else's.
     */
    public static function shopKey(): int
    {
        return (int) (self::shopAdmin()?->tenant_id ?? 0);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        // Qualified with the table, so the clause still means «this shop» after a resource adds a
        // join whose other side also has a tenant_id — which is most of them.
        return $query->where($query->getModel()->qualifyColumn('tenant_id'), self::shopKey());
    }

    /**
     * The bot's own scopes decide what the console shows, so the web panel cannot be a way around them.
     *
     * A shop can delegate one section to one admin — «tickets only», «catalog only» — and the bot
     * hides the rest. Without this a ticket-only admin who asked for web credentials would get the
     * panel tokens, the price list and every customer's phone number, because Filament has no idea
     * the bot narrowed them. A resource names the scopes it belongs to in `$shopScopes`; an empty
     * list means every admin of the shop may see it.
     *
     * Hidden rather than listed-and-refused, for the reason Guards gives for the hubs: a menu where
     * half the entries say no teaches an operator not to trust the other half.
     *
     * A method and not a property: PHP refuses a trait property that a using class redeclares with a
     * different default, so «the resource states its own section» has to be an override.
     *
     * @return list<string>
     */
    public static function shopScopes(): array
    {
        return [];
    }

    /** True for the resources that exist to be READ — customers, orders, payments. */
    public static function shopReadOnly(): bool
    {
        return false;
    }

    public static function canViewAny(): bool
    {
        $admin = self::shopAdmin();
        $tenant = $admin?->tenant;

        if (! $admin || ! $tenant) {
            return false;
        }

        $scopes = static::shopScopes();

        return $scopes === []
            || app(Guards::class)->hasAnyScope($tenant, (int) $admin->telegram_id, $scopes);
    }

    /** Nothing in this panel may be edited by somebody who cannot see it. */
    public static function canCreate(): bool
    {
        return static::canViewAny() && ! static::shopReadOnly();
    }

    public static function canEdit(Model $record): bool
    {
        return static::canCreate();
    }

    public static function canDelete(Model $record): bool
    {
        return static::canCreate();
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }
}
