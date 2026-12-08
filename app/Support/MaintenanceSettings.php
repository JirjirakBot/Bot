<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Planned-maintenance window (stored in branding['maintenance']). Shown as a banner on the
 * customer status page and announced once at start/end by the bot:maintenance-notify command.
 */
final class MaintenanceSettings
{
    /**
     * @return array{active:bool, starts_at:?string, ends_at:?string, message:string, announced_start:bool, announced_end:bool}
     */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = $tenant->branding['maintenance'] ?? [];

        return [
            'active' => (bool) ($raw['active'] ?? false),
            'starts_at' => $raw['starts_at'] ?? null,
            'ends_at' => $raw['ends_at'] ?? null,
            'message' => trim((string) ($raw['message'] ?? 'به‌زودی تعمیرات برنامه‌ریزی‌شده انجام می‌شود؛ ممکن است سرویس برای مدتی کوتاه در دسترس نباشد.')),
            'announced_start' => (bool) ($raw['announced_start'] ?? false),
            'announced_end' => (bool) ($raw['announced_end'] ?? false),
        ];
    }

    public static function save(Tenant $tenant, array $settings): void
    {
        $branding = $tenant->branding ?? [];
        $branding['maintenance'] = array_merge(self::forTenant($tenant), $settings);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    public static function clear(Tenant $tenant): void
    {
        $branding = $tenant->branding ?? [];
        unset($branding['maintenance']);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** Whether the window is currently in effect (active flag + now within [start, end]). */
    public static function inWindow(array $settings): bool
    {
        if (! $settings['active'] || ! $settings['starts_at'] || ! $settings['ends_at']) {
            return false;
        }

        return Carbon::parse($settings['starts_at'])->lte(now()) && Carbon::parse($settings['ends_at'])->gte(now());
    }
}
