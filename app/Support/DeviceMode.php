<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;

/**
 * «محدودیت دستگاه» on a 3x-ui panel — what the plan's «حداکثر کاربر/دستگاه» number is enforced as.
 *
 * 3x-ui has two unrelated per-client caps:
 *  • `limitIp`   — concurrent source IPs, counted by the panel out of the Xray access log. Every 3.x.
 *  • `limitHwid` — registered devices, bound to the SUBSCRIPTION: a device is counted when its app
 *                  fetches the sub URL with an HWID header, and a single config copied out of it is
 *                  not. Per-client `limitHwid` ships in 3.7.0 (MHSanaei/3x-ui, release notes «per-client
 *                  subscription HWID limits»; `ClientCreatePayload`/`clientPayloadWithHwid` in
 *                  internal/web/service/client.go exist in v3.7.0 and not in v3.6.0). 0 = unlimited.
 *                  It travels INSIDE the `client` object on `clients/add` and in the update body.
 *
 * A seller picks one per panel (panel meta `device_mode`):
 *  • ip   — today's behaviour and the default: only `limitIp`.
 *  • hwid — only `limitHwid`; `limitIp` is left at 0 (no IP counting, so no false «sharing» from a
 *           carrier rotating addresses — see the x-ui-IP-count-is-a-log note).
 *  • both — the same number on both.
 *
 * A panel older than 3.7.0 (or one that will not tell its version) cannot take `limitHwid`. Rather
 * than send a field it ignores — a «single-device» plan that is quietly unlimited — the adapter falls
 * back to `limitIp` there, the screen refuses to select hwid/both on a panel known to be older, and
 * effective() tells every caller which mode is REALLY in force.
 */
final class DeviceMode
{
    public const IP = 'ip';

    public const HWID = 'hwid';

    public const BOTH = 'both';

    /** First 3x-ui that has a per-client `limitHwid`. */
    public const HWID_SINCE = '3.7.0';

    public const MODES = [
        self::IP => '🌐 IP هم‌زمان',
        self::HWID => '📱 دستگاه (HWID)',
        self::BOTH => '🌐📱 هر دو',
    ];

    public const HELP = [
        self::IP => 'سقف به‌صورت limitIp ست می‌شود: تعداد آی‌پی‌های هم‌زمان که پنل از لاگ Xray می‌شمارد. روی همهٔ نسخه‌ها کار می‌کند. (پیش‌فرض)',
        self::HWID => 'سقف به‌صورت limitHwid ست می‌شود: دستگاهی شمرده می‌شود که اپش لینک اشتراک را باز کند؛ کانفیگ تکیِ کپی‌شده شمرده نمی‌شود. آی‌پی شمرده نمی‌شود. به 3x-ui نسخهٔ 3.7 یا بالاتر نیاز دارد.',
        self::BOTH => 'همان عدد هم limitIp و هم limitHwid ست می‌شود. به 3x-ui نسخهٔ 3.7 یا بالاتر نیاز دارد؛ روی نسخهٔ قدیمی‌تر فقط IP اعمال می‌شود.',
    ];

    /** Panels whose adapter can write the setting. */
    public static function supported(?Panel $panel): bool
    {
        return $panel !== null && $panel->type === '3x-ui';
    }

    /** The mode stored on the panel; unset or unknown reads as IP, the behaviour before this existed. */
    public static function of(?Panel $panel): string
    {
        $mode = is_string($panel?->meta['device_mode'] ?? null) ? $panel->meta['device_mode'] : self::IP;

        return isset(self::MODES[$mode]) && self::supported($panel) ? $mode : self::IP;
    }

    public static function save(Panel $panel, string $mode): bool
    {
        if (! isset(self::MODES[$mode]) || ! self::supported($panel)) {
            return false;
        }
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['device_mode' => $mode])]);
        $panel->refresh();

        return true;
    }

    public static function label(string $mode): string
    {
        return self::MODES[$mode] ?? self::MODES[self::IP];
    }

    public static function help(string $mode): string
    {
        return self::HELP[$mode] ?? self::HELP[self::IP];
    }

    /** Does the panel version (as read live, '' = unknown) carry `limitHwid`? */
    public static function versionCarriesHwid(string $version): bool
    {
        return $version !== '' && version_compare($version, self::HWID_SINCE, '>=');
    }

    /** The mode really sent, given what the panel's version allows: hwid/both degrade to ip on an old panel. */
    public static function effective(string $mode, string $version): string
    {
        return $mode !== self::IP && ! self::versionCarriesHwid($version) ? self::IP : $mode;
    }

    public static function usesIp(string $mode): bool
    {
        return $mode !== self::HWID;
    }

    public static function usesHwid(string $mode): bool
    {
        return $mode !== self::IP;
    }

    /** Is the number on this panel's accounts a device (HWID) count, not an IP count? */
    public static function isHwid(?Panel $panel): bool
    {
        return self::usesHwid(self::of($panel)) && self::supported($panel);
    }

    /**
     * What a customer is told the number is. «کاربر» / «اتصال هم‌زمان» is IP counting; on a panel
     * that enforces HWID the same number is a device cap and must say so, or a customer who opens
     * the app on a third device is refused by a limit the screen described as something else.
     */
    public static function customerLine(Account $account, int $devices): string
    {
        if ($devices < 1) {
            return '';
        }
        $n = Num::persian((string) $devices);
        if (self::isHwid($account->panel)) {
            return "\n📱 دستگاه (HWID): {$n} دستگاه";
        }

        return "\n👥 اتصال هم‌زمان: {$devices} کاربر";
    }

    /** One sentence for the plan wizard's hint, about this panel in hand. */
    public static function note(Panel $panel): ?string
    {
        if (! self::supported($panel)) {
            return null;
        }
        $mode = self::of($panel);

        return $mode === self::IP ? null : 'ℹ️ روی «'.trim((string) $panel->name).'» این عدد «حداکثر دستگاه (HWID)» است'
            .($mode === self::BOTH ? ' و هم‌زمان سقف IP هم می‌گیرد' : '')
            .': دستگاهی شمرده می‌شود که اپش لینک اشتراک را باز کند.';
    }
}
