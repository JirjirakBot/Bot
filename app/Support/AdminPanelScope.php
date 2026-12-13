<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\Panel;
use App\Models\Tenant;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which servers' sales one admin may see — «🖥 پنل‌های قابل مشاهده» on the admin's access screen.
 *
 * A shop owner wants an admin who reads the stats without learning what one particular panel sells.
 * The list is an ALLOW list stored per admin in `branding['admin_panels'][(string) telegramId]`, so:
 *
 *  • no entry means every panel — every admin that exists today keeps exactly what they had;
 *  • a panel added later is NOT visible to a restricted admin until the owner ticks it, because the
 *    owner who hid one panel did not agree to show the next one;
 *  • a sale that belongs to no panel (a pool product, a bundle with nothing to attribute) is not
 *    visible to a restricted admin either — «unknown» is not «allowed».
 *
 * A full admin (every scope) is never restricted: they can edit the admins, their own entry included,
 * so a restriction on them would be decoration. The entry is kept, and applies again the moment they
 * lose a scope.
 *
 * What it covers: the sale and renewal notices (AdminNotifier `panels:`), the bot's stats
 * (StatsScreen), the mini app's staff stats and the web console's analytics. What it does NOT cover
 * is said on the screen itself: receipts, the customer card and the service list are the finance and
 * users sections, and an admin given those sees every panel's orders there.
 */
final class AdminPanelScope
{
    public const KEY = 'admin_panels';

    /**
     * The panel ids this admin may see, or null when they see every panel.
     *
     * @return list<int>|null
     */
    public static function panelsFor(Tenant $tenant, int $telegramId): ?array
    {
        $stored = $tenant->branding[self::KEY][(string) $telegramId] ?? null;

        if (! is_array($stored) || app(Guards::class)->isFullAdmin($tenant, $telegramId)) {
            return null;
        }

        return array_values(array_unique(array_map('intval', $stored)));
    }

    public static function restricted(Tenant $tenant, int $telegramId): bool
    {
        return self::panelsFor($tenant, $telegramId) !== null;
    }

    /** May this admin see something that belongs to this panel (null = to no panel)? */
    public static function sees(Tenant $tenant, int $telegramId, ?int $panelId): bool
    {
        $allowed = self::panelsFor($tenant, $telegramId);

        if ($allowed === null) {
            return true;
        }

        return $panelId !== null && $panelId > 0 && in_array($panelId, $allowed, true);
    }

    /**
     * Is a message about these panels hidden from at least one admin of the shop?
     *
     * What decides whether a sale may still go to a shared channel: a channel cannot show a message
     * to some of its members and not others.
     *
     * @param  list<int|null>  $panelIds
     */
    public static function hiddenFromSomeone(Tenant $tenant, array $panelIds): bool
    {
        foreach (array_map('intval', (array) ($tenant->branding['admin_ids'] ?? [])) as $adminId) {
            if (! self::seesAny($tenant, $adminId, $panelIds)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<int|null>  $panelIds  an empty list = «belongs to no panel» */
    public static function seesAny(Tenant $tenant, int $telegramId, array $panelIds): bool
    {
        if (self::panelsFor($tenant, $telegramId) === null) {
            return true;
        }

        foreach ($panelIds as $panelId) {
            if (self::sees($tenant, $telegramId, $panelId === null ? null : (int) $panelId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Show or hide one panel for one admin, and say which: true when it is now on.
     *
     * The list is read under the same lock it is written under. Reading it from the caller's tenant
     * instead let two quick taps on two panels each save their own stale copy, and the second tap put
     * the first one's panel back.
     *
     * @param  list<int>  $shopPanels  the list «every panel» turns into on the first «off»
     */
    public static function toggle(Tenant $tenant, int $telegramId, int $panelId, array $shopPanels): bool
    {
        $on = false;
        self::mutate($tenant, $telegramId, function (?array $stored, Tenant $fresh) use ($telegramId, $panelId, $shopPanels, &$on): array {
            $allowed = is_array($stored) && ! app(Guards::class)->isFullAdmin($fresh, $telegramId)
                ? array_values(array_unique(array_map('intval', $stored)))
                : array_map('intval', $shopPanels);
            $on = ! in_array($panelId, $allowed, true);

            return $on ? [...$allowed, $panelId] : array_values(array_diff($allowed, [$panelId]));
        });

        return $on;
    }

    /**
     * Save one admin's list, or clear it (null) so they see every panel again.
     *
     * Read and written under a row lock: branding is one JSON blob that many screens write, and two
     * taps on two toggles must not each save a copy that lacks the other's change.
     *
     * @param  list<int>|null  $panelIds
     */
    public static function set(Tenant $tenant, int $telegramId, ?array $panelIds): void
    {
        self::mutate($tenant, $telegramId, fn (): ?array => $panelIds);
    }

    /**
     * One admin's entry, read and written under a row lock on the shop.
     *
     * @param  Closure(?array, Tenant): (list<int>|null)  $change  gets the stored list (null: none)
     */
    private static function mutate(Tenant $tenant, int $telegramId, Closure $change): void
    {
        DB::transaction(function () use ($tenant, $telegramId, $change): void {
            $fresh = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $branding = $fresh->branding ?? [];
            // Keyed assignment, never array_merge(): a Telegram id is a numeric string that PHP turns
            // into an integer key, and array_merge renumbers those (see AdminTeamScreen::toggleScope).
            $map = (array) ($branding[self::KEY] ?? []);
            $stored = $map[(string) $telegramId] ?? null;
            $panelIds = $change(is_array($stored) ? $stored : null, $fresh);

            if ($panelIds === null) {
                unset($map[(string) $telegramId]);
            } else {
                $map[(string) $telegramId] = array_values(array_unique(array_map('intval', $panelIds)));
            }

            if ($map === []) {
                unset($branding[self::KEY]);
            } else {
                $branding[self::KEY] = $map;
            }

            $fresh->update(['branding' => $branding]);
        });

        $tenant->refresh();
    }

    /**
     * The panels the shop sells on — the parent's for a reseller's own bot, like the catalog.
     *
     * @return Collection<int, Panel>
     */
    public static function shopPanels(Tenant $tenant): Collection
    {
        return Panel::where('tenant_id', OfferCode::source($tenant)->id)->orderBy('id')->get(['id', 'name']);
    }
}
