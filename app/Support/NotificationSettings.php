<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * Numeric thresholds for the notification/alert features (stored in branding['notify']).
 * The on/off gates themselves are master switches (Tenant::switch), keyed `notify_*`.
 */
final class NotificationSettings
{
    /** The shortest idle period a shop may set for closing tickets automatically. */
    public const AUTOCLOSE_MIN_DAYS = 3;

    /**
     * @return array{low_stock_threshold:int, capacity_threshold:int, ticket_sla_hours:int, ticket_autoclose_days:int, ticket_autoarchive_days:int, sales_drop_percent:int}
     */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = $tenant->branding['notify'] ?? [];

        return [
            'low_stock_threshold' => max(1, min(1000, (int) ($raw['low_stock_threshold'] ?? 5))),
            'capacity_threshold' => max(50, min(100, (int) ($raw['capacity_threshold'] ?? 90))),
            'ticket_sla_hours' => max(1, min(168, (int) ($raw['ticket_sla_hours'] ?? 6))),
            // 0 = off (the default). A number below the floor is not a shorter wait, it is a bug:
            // see CloseIdleTicketsCommand.
            'ticket_autoclose_days' => ($d = (int) ($raw['ticket_autoclose_days'] ?? 0)) <= 0 ? 0 : max(self::AUTOCLOSE_MIN_DAYS, min(365, $d)),
            // 0 = off (the default). See ArchiveIdleTicketsCommand.
            'ticket_autoarchive_days' => max(0, min(365, (int) ($raw['ticket_autoarchive_days'] ?? 0))),
            'sales_drop_percent' => max(10, min(100, (int) ($raw['sales_drop_percent'] ?? 50))),
        ];
    }

    public static function save(Tenant $tenant, array $settings): void
    {
        $branding = $tenant->branding ?? [];
        $branding['notify'] = array_merge(self::forTenant($tenant), $settings);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }
}
